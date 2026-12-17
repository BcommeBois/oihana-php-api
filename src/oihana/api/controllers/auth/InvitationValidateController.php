<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\AuthResponse;
use oihana\api\controllers\auth\enums\InvitationValidateReason;
use oihana\api\controllers\auth\traits\FailWithReasonTrait;
use oihana\api\controllers\auth\traits\InvitationValidationTrait;
use oihana\api\enums\SensitiveBodyField;
use oihana\api\enums\SensitiveQueryParameter;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;

use xyz\oihana\schema\auth\Invitation;
use xyz\oihana\schema\constants\Oihana;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;
use org\schema\constants\Schema;

/**
 * Public JSON validator consumed by the Next.js UI when the user lands on
 * `/invitations/confirm?token=<clearCode>` (the click target of the
 * activation email we send).
 *
 * Route handled:
 *
 * - **GET /invitations/validate?token=&lt;clearCode&gt;** — listed in
 *   `[auth].passthrough` and rate-limited via the dedicated `publicAuth`
 *   rule.
 *
 * Behaviour:
 *
 * 1. Reads the `token` query string parameter.
 * 2. Hashes it (SHA-256) and looks up the matching `invitations` document
 *    via {@see InvitationValidationTrait::findInvitationByToken()}.
 * 3. Validates the lifecycle (status must be `pending`; lazy transitions
 *    expired invitations to the `expired` status through
 *    {@see InvitationValidationTrait::markExpired()}).
 * 4. Resolves the invited user via the `object` ref and, best-effort, the
 *    inviting administrator via the `agent` ref.
 * 5. Returns one of:
 *    - **200** via {@see self::success()} wrapping a nine-field `result`
 *      payload in the canonical `{ status: "success", url, result }`
 *      envelope: `{ userId, email, givenName, familyName, inviterName,
 *      redirectUrl, expiresAt, expiresInSec, verificationCode }`.
 *    - **4xx** via {@see FailWithReasonTrait::failWithReason()}: 400 on
 *      `MISSING_TOKEN`, 410 on every other rejection (`NOT_FOUND`,
 *      `ACCEPTED`, `CANCELLED`, `EXPIRED`, `PENDING`, `INVALID_STATUS`,
 *      `ORPHAN_INVITATION`, `USER_MISSING_IDENTIFIER`).
 *    - **500** via {@see FailWithReasonTrait::failWithReason()} on
 *      uncaught exceptions, with `reason: "error"`.
 *
 * The controller never marks the invitation as `accepted` — that only
 * happens when the user submits a password through
 * `POST /invitations/accept-password`. Validation is therefore idempotent
 * and tolerates being re-fired by SPA remounts, hot reloads, back
 * navigations, and mail-client link prefetchers without consuming the
 * one-time code.
 *
 * Architecture note (Variant B, decided 2026-05-11). The invitation email
 * contains a direct link to the Next.js confirm page — not to this API
 * endpoint. The UI fetches this validator route in the background to
 * decide whether to render the password form or an in-place error state.
 * The API stays a pure JSON backend; no HTML rendering, no Twig
 * dependency on the validate surface.
 *
 * Mirror of {@see PasswordResetValidateController} for the invitation flow.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class InvitationValidateController extends DocumentsController
{
    /**
     * Creates a new InvitationValidateController.
     *
     * @param Container $container
     * @param array     $init     Supports:
     *                            - {@see Arango::MODEL}        : the invitations model
     *                            - {@see self::USERS_MODEL}    : the users model
     *                            - {@see self::REDIRECT_URL}   : default post-activation redirect (string, fallback used when the invitation document has no per-row override)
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

        $this->initializeUsersModel( $init , $container ) ;

        $this->redirectUrl = (string) ( $init[ self::REDIRECT_URL ] ?? '' ) ;
    }

    use FailWithReasonTrait       ,
        InvitationValidationTrait ,
        UsersModelTrait           ;

    /**
     * Initialization keys.
     */
    public const string REDIRECT_URL = 'redirectUrl' ;

    // ------- Config

    /**
     * Default post-activation redirect URL — used when the invitation
     * document carries no per-row `redirectUrl` override.
     */
    protected string $redirectUrl = '' ;

    /**
     * Handles GET /invitations/validate.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args
     * @param array         $init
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
                InvitationValidateReason::MISSING_TOKEN
            ) ;
        }

        try
        {
            $invitation = $this->findInvitationByToken( $clearCode ) ;

            if( !$invitation )
            {
                return $this->failWithReason
                (
                    $request ,
                    $response ,
                    HttpStatusCode::GONE ,
                    'Unknown invitation token' ,
                    InvitationValidateReason::NOT_FOUND
                ) ;
            }

            $status = (string) ( $invitation->actionStatus ?? '' ) ;

            if( $status !== Invitation::ACTION_STATUS_PENDING )
            {
                $reason = InvitationValidateReason::includes( $status )
                        ? $status
                        : InvitationValidateReason::INVALID_STATUS ;

                return $this->failWithReason
                (
                    $request ,
                    $response ,
                    HttpStatusCode::GONE ,
                    'Invitation is no longer usable' ,
                    $reason
                ) ;
            }

            if( $this->isExpired( $invitation ) )
            {
                $this->markExpired( $invitation->_key ?? null ) ;

                return $this->failWithReason
                (
                    $request ,
                    $response ,
                    HttpStatusCode::GONE ,
                    'Invitation has expired' ,
                    InvitationValidateReason::EXPIRED
                ) ;
            }

            $userKey = (string) ( $invitation->object ?? '' ) ;

            if( $userKey === '' )
            {
                return $this->failWithReason
                (
                    $request ,
                    $response ,
                    HttpStatusCode::GONE ,
                    'Invitation has no target user' ,
                    InvitationValidateReason::ORPHAN_INVITATION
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
                    InvitationValidateReason::USER_MISSING_IDENTIFIER
                ) ;
            }

            return $this->success
            (
                $request ,
                $response ,
                [
                    Oihana::USER_ID                       => (string) $identifier ,
                    Schema::EMAIL                         => (string) ( $invitation->email ?? $user->email ?? '' ) ,
                    Schema::GIVEN_NAME                    => (string) ( $user->givenName  ?? '' ) ,
                    Schema::FAMILY_NAME                   => (string) ( $user->familyName ?? '' ) ,
                    AuthResponse::INVITER_NAME            => $this->resolveInviterName( $invitation ) ,
                    Invitation::REDIRECT_URL              => $this->resolveRedirectUrl( $invitation ) ,
                    Oihana::EXPIRES_AT                    => (string) ( $invitation->endTime ?? '' ) ,
                    AuthResponse::EXPIRES_IN_SEC          => $this->computeExpiresInSec( $invitation ) ,
                    SensitiveBodyField::VERIFICATION_CODE => $clearCode ,
                ]
            ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( 'Invitation validate flow failed: ' . $e->getMessage() ) ;

            return $this->failWithReason
            (
                $request ,
                $response ,
                HttpStatusCode::INTERNAL_SERVER_ERROR ,
                'Invitation validation failed' ,
                InvitationValidateReason::ERROR
            ) ;
        }
    }

    // =========================================================================
    // Protected helpers
    // =========================================================================

    /**
     * Returns the number of seconds remaining before the invitation expires.
     *
     * Clamped to zero when the document carries no `endTime` or when the
     * timestamp fails to parse. Truthful boundary: a freshly-expired
     * invitation read at the same wall-clock second as its `endTime`
     * resolves to zero, not a negative value.
     */
    protected function computeExpiresInSec( object $invitation ) :int
    {
        $expiresAt = (string) ( $invitation->endTime ?? '' ) ;

        if( $expiresAt === '' )
        {
            return 0 ;
        }

        $epoch = strtotime( $expiresAt ) ;

        return $epoch !== false ? max( 0 , $epoch - time() ) : 0 ;
    }

    /**
     * Best-effort resolution of the inviter's display name.
     *
     * Reads the `agent` field of the invitation (a user `_key`), loads the
     * referenced user document via the users model, and concatenates
     * `givenName` + `familyName`. Falls back to the inviter's email when
     * no name parts are stored, and to an empty string when the lookup
     * yields nothing — the UI then surfaces a generic greeting.
     *
     * Errors raised by the lookup are swallowed silently: the inviter name
     * is a UX nicety, not a security predicate, and must never break the
     * validate flow.
     */
    protected function resolveInviterName( object $invitation ) :string
    {
        $agentKey = (string) ( $invitation->agent ?? '' ) ;

        if( $agentKey === '' )
        {
            return '' ;
        }

        try
        {
            $inviter = $this->usersModel?->get([ Arango::VALUE => $agentKey ]) ;

            if( !$inviter )
            {
                return '' ;
            }

            $given  = (string) ( $inviter->givenName  ?? '' ) ;
            $family = (string) ( $inviter->familyName ?? '' ) ;
            $full   = trim( "$given $family" ) ;

            return $full !== '' ? $full : (string) ( $inviter->email ?? '' ) ;
        }
        catch( Throwable )
        {
            return '' ;
        }
    }

    /**
     * Resolves the post-activation redirect URL.
     *
     * Order of precedence:
     * 1. The invitation document's per-row `redirectUrl` (set when the
     *    administrator called `POST /users/:id/invite { redirectUrl: … }`).
     * 2. The controller default wired from `[invitations].redirectUrl`.
     * 3. An empty string when neither is configured.
     */
    protected function resolveRedirectUrl( object $invitation ) :string
    {
        $perRow = (string) ( $invitation->redirectUrl ?? '' ) ;

        return $perRow !== '' ? $perRow : $this->redirectUrl ;
    }

    // `failWithReason()` is provided by FailWithReasonTrait (shared with
    // PasswordResetValidateController and PasswordResetConfirmController).
    //
    // `findInvitationByToken()`, `isExpired()` and `markExpired()` are
    // provided by InvitationValidationTrait.
}
