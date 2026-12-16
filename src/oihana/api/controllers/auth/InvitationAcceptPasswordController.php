<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\InvitationAcceptPasswordOutcome;
use oihana\api\controllers\auth\traits\FailWithReasonTrait;
use oihana\api\controllers\auth\traits\PasswordOutcomeAuditTrait;
use oihana\api\controllers\traits\BodyExtractorTrait;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelOutcome;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\traits\ZitadelClientTrait;
use oihana\zitadel\traits\ZitadelOutcomeTrait;
use oihana\api\controllers\auth\traits\ZitadelPasswordOutcomeTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

/**
 * Public endpoint that lets the NextJS UI set a user's first password using
 * the verification code embedded in the invitation activation URL.
 *
 * Route handled:
 *
 * - **POST /invitations/accept-password** — listed in `[auth].passthrough`
 *   and rate-limited via the dedicated `publicAuth` rule (per-IP +
 *   per-userId counters, see {@see \oihana\api\middlewares\RateLimit}).
 *
 * Background. Zitadel rejects anonymous calls to its
 * `POST /v2/users/{userId}/password` endpoint even when the
 * `verificationCode` is valid — it requires a Bearer service account on
 * every call. The NextJS UI cannot hold that service account, so this
 * endpoint acts as a thin proxy: it forwards the body to Zitadel using
 * the API's service account, then maps the Zitadel outcome back to a
 * concrete HTTP status the UI can act on.
 *
 * Mapping:
 *
 * | Zitadel outcome                              | API response                |
 * | -------------------------------------------- | --------------------------- |
 * | 2xx — password set                           | **204 No Content**          |
 * | 400 — password policy violation              | **400** + Zitadel message   |
 * | 400 — verification code malformed/invalid    | **410 Gone**                |
 * | 401/403 — verification code consumed/expired | **410 Gone**                |
 * | 401 — Bearer service account unauthenticated | **502 Bad Gateway**         |
 * | 5xx / transport / missing service account    | **502 Bad Gateway**         |
 *
 * Audit. The controller writes a single `password_set_via_invitation`
 * entry to the `audit_logs` collection on every attempt (success and
 * failure alike). The route is excluded from the generic AuditLog
 * middleware (`[audit].excludePaths += "/invitations/accept-password"`)
 * so a single writer owns the audit shape and outcome semantics.
 *
 * Security. The `password` and `verificationCode` are **never** written
 * to the audit log nor to the PSR-3 logger — only the target `userId`
 * is recorded in clear so we can correlate attempts.
 *
 * Side-effects. The controller does not mutate the `users` or
 * `invitations` collections. The flip `user.activated = true` and
 * `invitationStatus = accepted` is performed by `SessionCreatorTrait`
 * on the next OIDC login (after the user has actually authenticated
 * with the new password).
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class InvitationAcceptPasswordController extends Controller
{
    /**
     * Creates a new InvitationAcceptPasswordController.
     *
     * @param Container $container
     * @param array     $init Supports:
     *                        - {@see self::AUDIT_LOGS_MODEL} : Documents model for `audit_logs`
     *                        - {@see self::ZITADEL_CLIENT}   : ZitadelClient instance or DI key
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

        $this->initializeAuditLogsModel( $init , $container ) ;
        $this->initializeZitadelClient ( $init , $container ) ;
    }

    use BodyExtractorTrait        ,
        FailWithReasonTrait       ,
        PasswordOutcomeAuditTrait   ,
        ZitadelClientTrait          ,
        ZitadelOutcomeTrait         ,
        ZitadelPasswordOutcomeTrait ;

    /**
     * Audit event tag written to every audit_logs entry produced here.
     */
    public const string EVENT = 'password_set_via_invitation' ;

    /**
     * Audit `resource` value (matches the URL prefix `/invitations/...`).
     */
    private const string RESOURCE_NAME = 'invitations' ;

    /**
     * Field names used in the request body.
     */
    private const string BODY_USER_ID           = 'userId' ;
    private const string BODY_VERIFICATION_CODE = 'verificationCode' ;
    private const string BODY_PASSWORD          = 'password' ;

    /**
     * Handles POST /invitations/accept-password.
     *
     * @return mixed Response with one of the status codes documented in the
     *               class-level mapping table.
     */
    public function post
    (
        ?Request  $request  = null ,
        ?Response $response = null
    )
    :mixed
    {
        $body             = $request?->getParsedBody() ?? [] ;
        $userId           = $this->extractStringField( $body , self::BODY_USER_ID ) ;
        $verificationCode = $this->extractStringField( $body , self::BODY_VERIFICATION_CODE ) ;
        $password         = $this->extractStringField( $body , self::BODY_PASSWORD ) ;

        if( $userId === '' || $verificationCode === '' || $password === '' )
        {
            $this->writeAudit
            (
                request  : $request ,
                userId   : $userId ,
                status   : HttpStatusCode::BAD_REQUEST ,
                outcome  : InvitationAcceptPasswordOutcome::BAD_REQUEST
            ) ;

            return $this->failWithReason
            (
                $request ,
                $response ,
                HttpStatusCode::BAD_REQUEST ,
                'Missing required field. Expected: userId, verificationCode, password.' ,
                InvitationAcceptPasswordOutcome::BAD_REQUEST
            ) ;
        }

        try
        {
            $result = $this->zitadelClient?->setPasswordWithVerificationCode
            (
                userId           : $userId ,
                verificationCode : $verificationCode ,
                password         : $password
            ) ?? ZitadelOutput::failure( ZitadelError::NO_CLIENT ) ;

            $mapped = $this->mapZitadelOutcome( $result ) ;

            $this->writeAudit
            (
                request        : $request ,
                userId         : $userId ,
                status         : $mapped[ ZitadelOutcome::CODE ] ,
                outcome        : $mapped[ ZitadelOutcome::OUTCOME ] ,
                zitadelStatus  : $result[ ZitadelOutput::STATUS ] ?? 0 ,
                zitadelMessage : $this->extractZitadelMessage( $result )
            ) ;

            if( $mapped[ ZitadelOutcome::CODE ] === HttpStatusCode::NO_CONTENT )
            {
                return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
            }

            return $this->failWithReason
            (
                $request ,
                $response ,
                $mapped[ ZitadelOutcome::CODE ] ,
                $mapped[ ZitadelOutcome::MESSAGE ] ?? 'Password rejected by identity provider.' ,
                $mapped[ ZitadelOutcome::OUTCOME ]
            ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( 'Invitation accept-password flow failed: ' . $e->getMessage() ) ;

            $this->writeAudit
            (
                request : $request ,
                userId  : $userId ,
                status  : HttpStatusCode::BAD_GATEWAY ,
                outcome : InvitationAcceptPasswordOutcome::ERROR
            ) ;

            return $this->failWithReason
            (
                $request ,
                $response ,
                HttpStatusCode::BAD_GATEWAY ,
                'Identity provider unreachable.' ,
                InvitationAcceptPasswordOutcome::ERROR
            ) ;
        }
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * The outcome codes this surface answers with.
     *
     * @return array{
     *     success         : string ,
     *     unreachable     : string ,
     *     serverError     : string ,
     *     unauthenticated : string ,
     *     passwordPolicy  : string ,
     *     other           : string
     * }
     */
    protected function zitadelOutcomes() :array
    {
        return
        [
            'success'         => InvitationAcceptPasswordOutcome::SUCCESS ,
            'unreachable'     => InvitationAcceptPasswordOutcome::ZITADEL_UNREACHABLE ,
            'serverError'     => InvitationAcceptPasswordOutcome::ZITADEL_5XX ,
            'unauthenticated' => InvitationAcceptPasswordOutcome::ZITADEL_UNAUTHENTICATED ,
            'passwordPolicy'  => InvitationAcceptPasswordOutcome::PASSWORD_POLICY ,
            'other'           => InvitationAcceptPasswordOutcome::ZITADEL_OTHER ,
        ] ;
    }

    /**
     * A Zitadel 400 that is about the verification code, not about the password.
     *
     * @param string $rawBody
     * @param string $bodyText
     *
     * @return array{ code: int , message: ?string , outcome: string }|null
     */
    protected function zitadelBadRequestOutcome( string $rawBody , string $bodyText ) :?array
    {
        return $this->isVerificationCodeError( $rawBody , $bodyText ) ? $this->invalidCodeOutcome() : null ;
    }

    /**
     * A Zitadel 401/403 that is not our service account : here it means the verification
     * code was refused — already used, or expired — which is what it usually is.
     *
     * @param string $rawBody
     * @param string $bodyText
     *
     * @return array{ code: int , message: ?string , outcome: string }|null
     */
    protected function zitadelRefusalOutcome( string $rawBody , string $bodyText ) :?array
    {
        return $this->invalidCodeOutcome() ;
    }

    /**
     * The one answer that tells the caller to ask for a fresh link.
     *
     * @return array{ code: int , message: ?string , outcome: string }
     */
    private function invalidCodeOutcome() :array
    {
        return ZitadelOutcome::create
        (
            HttpStatusCode::GONE ,
            InvitationAcceptPasswordOutcome::INVALID_CODE ,
            'Verification code is invalid or has expired.' ,
        ) ;
    }

}
