<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\PasswordResetValidateReason;
use oihana\api\controllers\auth\traits\FailWithReasonTrait;
use oihana\arango\auth\traits\models\PasswordResetsModelTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\exceptions\BindException;
use oihana\api\controllers\auth\traits\AddressedTokenTrait;
use oihana\api\enums\SensitiveQueryParameter;

use Throwable;

use xyz\oihana\schema\auth\PasswordReset;
use xyz\oihana\schema\constants\Oihana;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use org\schema\constants\Schema;

/**
 * Public JSON validator consumed by the NextJS UI when the user lands on
 * `/password-reset/confirm?token=<clearCode>` (the click target of the
 * password-reset email we send).
 *
 * Route handled:
 *
 * - **GET /password-reset/validate?token=&lt;clearCode&gt;** — listed in
 *   `[auth].passthrough` and rate-limited via the dedicated `publicAuth`
 *   rule.
 *
 * Behaviour:
 *
 * 1. Reads the `token` query string parameter.
 * 2. Hashes it (SHA-256) and looks up the matching `password_resets`
 *    document.
 * 3. Validates the lifecycle (status must be `pending`; lazy transitions
 *    expired requests to the `expired` status).
 * 4. Resolves the target user via the `object` ref + the users model.
 * 5. Returns one of:
 *    - **200** via {@see self::success()} wrapping `{ userId, email }` in
 *      the canonical `{ status: "success", url, result }` envelope.
 *    - **4xx** via {@see self::fail()}: `{ status: "clientError", code,
 *      message, details, reason }` where `reason` is a stable machine
 *      code from {@see PasswordResetValidateReason}.
 *    - **500** via {@see self::fail()} on uncaught exceptions, same shape
 *      with `reason: "error"`.
 *
 * The controller never consumes the token — that only happens at the SET
 * step (`POST /password-reset/confirm`, commit A4). This separation lets
 * the UI safely re-validate the token on remount / hot reload / back
 * navigation without burning the code.
 *
 * Architecture note (Variant B, decided 2026-05-11). The password-reset
 * email contains a direct link to the NextJS confirm page — not to this
 * API endpoint. The UI fetches this validator route in the background to
 * decide whether to render the form or an error state. The API stays a
 * pure JSON backend; no HTML rendering, no Twig dependency.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class PasswordResetValidateController extends DocumentsController
{
    use AddressedTokenTrait      ,
        FailWithReasonTrait      ,
        PasswordResetsModelTrait ,
        UsersModelTrait          ;

    /**
     * Creates a new PasswordResetValidateController.
     *
     * @param Container $container
     * @param array     $init     Supports:
     *                            - {@see Arango::MODEL}                 : the password_resets model (also accepted via {@see self::PASSWORD_RESETS_MODEL})
     *                            - {@see self::USERS_MODEL}             : the users model
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;
        $this->initializeUsersModel          ( $init , $container ) ;
        $this->initializePasswordResetsModel ( $init , $container ) ;
    }

    /**
     * Handles GET /password-reset/validate.
     *
     * @return mixed JSON response — see class docblock.
     */
    public function get
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        if( !$response )
        {
            return null ;
        }

        $params    = $request?->getQueryParams() ?? [] ;
        $clearCode = isset( $params[ SensitiveQueryParameter::TOKEN ] ) ? trim( (string) $params[ SensitiveQueryParameter::TOKEN ] ) : '' ;

        if( $clearCode === '' )
        {
            return $this->failWithReason
            (
                $request ,
                $response ,
                HttpStatusCode::BAD_REQUEST ,
                'Missing token query parameter' ,
                PasswordResetValidateReason::MISSING_TOKEN
            ) ;
        }

        try
        {
            $reset = $this->findResetByToken( $clearCode ) ;

            if( !$reset )
            {
                return $this->failWithReason
                (
                    $request ,
                    $response ,
                    HttpStatusCode::GONE ,
                    'Unknown reset token' ,
                    PasswordResetValidateReason::NOT_FOUND
                ) ;
            }

            $status = (string) ( $reset->actionStatus ?? '' ) ;

            if( $status !== PasswordReset::ACTION_STATUS_PENDING )
            {
                $reason = PasswordResetValidateReason::includes( $status )
                        ? $status
                        : PasswordResetValidateReason::INVALID_STATUS ;

                return $this->failWithReason
                (
                    $request ,
                    $response ,
                    HttpStatusCode::GONE ,
                    'Reset token is no longer usable' ,
                    $reason
                ) ;
            }

            if( $this->isExpired( $reset ) )
            {
                $this->markExpired( $reset->_key ?? null ) ;

                return $this->failWithReason
                (
                    $request ,
                    $response ,
                    HttpStatusCode::GONE ,
                    'Reset token has expired' ,
                    PasswordResetValidateReason::EXPIRED
                ) ;
            }

            $userKey = (string) ( $reset->object ?? '' ) ;

            if( $userKey === '' )
            {
                return $this->failWithReason
                (
                    $request ,
                    $response ,
                    HttpStatusCode::GONE ,
                    'Reset token has no target user' ,
                    PasswordResetValidateReason::ORPHAN
                ) ;
            }

            $user       = $this->usersModel?->get([ Arango::VALUE => $userKey ]) ;
            $identifier = $user->identifier ?? null ;

            if( !$identifier )
            {
                return $this->failWithReason
                (
                    $request ,
                    $response ,
                    HttpStatusCode::GONE ,
                    'Target user has no Zitadel identifier' ,
                    PasswordResetValidateReason::USER_MISSING_IDENTIFIER
                ) ;
            }

            return $this->success
            (
                $request ,
                $response ,
                [
                    Oihana::USER_ID => (string) $identifier ,
                    Schema::EMAIL   => (string) ( $reset->email ?? $user->email ?? '' ) ,
                ]
            ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( 'Password-reset validate flow failed: ' . $e->getMessage() ) ;

            return $this->failWithReason
            (
                $request ,
                $response ,
                HttpStatusCode::INTERNAL_SERVER_ERROR ,
                'Password-reset validation failed' ,
                PasswordResetValidateReason::ERROR
            ) ;
        }
    }

    // =========================================================================
    // Protected helpers
    // =========================================================================

    /**
     * Looks up a password-reset document by the SHA-256 hash of the clear
     * token. The `token` field is deliberately kept out of any FILTERS
     * whitelist so it stays opaque to URL-level filter consumers.
     *
     * @param string $clearCode
     *
     * @return ?object
     *
     * @throws BindException
     */
    protected function findResetByToken( string $clearCode ) :?object
    {
        return $this->findByTokenHash( $this->passwordResetsModel , PasswordReset::TOKEN , $clearCode ) ;
    }

    /**
     * Writes that this password reset has run out, and never throws.
     *
     * @param string|null $key The Arango key of the reset row.
     *
     * @return bool `true` when the write landed.
     *
     * @throws ReflectionException
     */
    protected function markExpired( ?string $key ) :bool
    {
        return $this->markTokenExpired( $this->passwordResetsModel , $key , PasswordReset::ACTION_STATUS_EXPIRED , PasswordReset::class ) ;
    }
}
