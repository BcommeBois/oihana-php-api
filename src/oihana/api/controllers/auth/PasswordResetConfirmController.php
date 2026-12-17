<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\PasswordResetConfirmOutcome;
use oihana\api\controllers\auth\traits\FailWithReasonTrait;
use oihana\api\controllers\auth\traits\PasswordOutcomeAuditTrait;
use oihana\arango\auth\traits\models\PasswordResetsModelTrait;
use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\api\controllers\traits\BodyExtractorTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\reflect\exceptions\ConstantException;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelOutcome;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\traits\ZitadelClientTrait;
use oihana\zitadel\traits\ZitadelOutcomeTrait;
use oihana\api\controllers\auth\traits\AddressedTokenTrait;
use oihana\api\controllers\auth\traits\ZitadelPasswordOutcomeTrait;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

use xyz\oihana\schema\auth\PasswordReset;

/**
 * Public endpoint that lets the NextJS UI submit a new password using the
 * verification code embedded in the password-reset link the user clicked.
 *
 * Route handled:
 *
 * - **POST /password-reset/confirm** — listed in `[auth].passthrough` and
 *   rate-limited via the dedicated `publicAuth` rule (per-IP + per-userId
 *   counters, see {@see \oihana\api\middlewares\RateLimit}).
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
 * | Zitadel outcome                              | API response               |
 * | -------------------------------------------- | -------------------------- |
 * | 2xx — password set                           | **204 No Content**         |
 * | 400 — password policy violation              | **400** + Zitadel message  |
 * | 400 — verification code malformed/invalid    | **410 Gone**               |
 * | 401/403 — verification code consumed/expired | **410 Gone**               |
 * | 401 — Bearer service account unauthenticated | **502 Bad Gateway**        |
 * | 5xx / transport / missing service account    | **502 Bad Gateway**        |
 *
 * Side-effects on success (204). Three things happen, in this order:
 *
 * 1. The matching `password_resets` document (looked up by the SHA-256
 *    hash of the clear verification code) is marked as `consumed`. This
 *    is what makes any subsequent `GET /password-reset/validate` return
 *    `410 consumed` for the same token.
 * 2. Every active session of the target user is soft-cancelled inline
 *    via {@see SessionsRevokerTrait::revokeActiveSessions()}. The
 *    `user.human.password.changed` webhook will also fire and run the
 *    same revocation — it's a no-op the second time because nothing
 *    is left active; the webhook remains armed as a safety net for
 *    password changes performed through other channels (admin via the
 *    Zitadel console, direct Zitadel API call, etc.).
 * 3. An audit log entry is written with the success outcome.
 *
 * On any non-2xx Zitadel response, none of the side-effects above run —
 * the `password_resets` document stays `pending`, sessions stay active,
 * the user can retry. An audit entry is written for the failure too.
 *
 * Audit. The controller writes a single `password_reset_confirmed`
 * entry to the `audit_logs` collection on every attempt (success and
 * failure alike). The route is excluded from the generic AuditLog
 * middleware (`[audit].excludePaths += "/password-reset/confirm"`) so
 * a single writer owns the audit shape and outcome semantics.
 *
 * Security. The `password` and `verificationCode` are **never** written
 * to the audit log nor to the PSR-3 logger — only the target `userId`
 * is recorded in clear so we can correlate attempts.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class PasswordResetConfirmController extends Controller
{
    use BodyExtractorTrait        ,
        FailWithReasonTrait       ,
        PasswordOutcomeAuditTrait , // brings AuditLogsModelTrait + writeAudit
        AddressedTokenTrait       ,
        PasswordResetsModelTrait  ,
        SessionsRevokerTrait      ,
        ZitadelClientTrait          ,
        ZitadelOutcomeTrait         ,
        ZitadelPasswordOutcomeTrait ;

    /**
     * Creates a new PasswordResetConfirmController.
     *
     * @param Container $container
     * @param array     $init Supports:
     *                        - {@see self::AUDIT_LOGS_MODEL}      : Documents model for `audit_logs`
     *                        - {@see self::PASSWORD_RESETS_MODEL} : Documents model for `password_resets`
     *                        - {@see self::SESSIONS_MODEL}        : Documents model for `sessions`
     *                        - {@see self::ZITADEL_CLIENT}        : ZitadelClient instance or DI key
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

        $this->initializeAuditLogsModel      ( $init , $container ) ;
        $this->initializePasswordResetsModel ( $init , $container ) ;
        $this->initializeSessionsModel       ( $init , $container ) ;
        $this->initializeZitadelClient       ( $init , $container ) ;
    }

    // -------------------------------------------------------------------------
    // Constants
    // -------------------------------------------------------------------------

    /**
     * Audit event tag written to every audit_logs entry produced here.
     */
    public const string EVENT = 'password_reset_confirmed' ;

    /**
     * Audit `resource` value (matches the URL prefix `/password-reset`).
     * Read by {@see PasswordOutcomeAuditTrait::writeAudit()} via late
     * static binding — must be at least `protected`.
     */
    protected const string RESOURCE_NAME = 'password-reset' ;

    private const string BODY_USER_ID           = 'userId' ;
    private const string BODY_VERIFICATION_CODE = 'verificationCode' ;
    private const string BODY_PASSWORD          = 'password' ;

    // -------------------------------------------------------------------------
    // Public
    // -------------------------------------------------------------------------

    /**
     * Handles POST /password-reset/confirm.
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
                request : $request ,
                userId  : $userId ,
                status  : HttpStatusCode::BAD_REQUEST ,
                outcome : PasswordResetConfirmOutcome::BAD_REQUEST
            ) ;

            return $this->failWithReason
            (
                $request ,
                $response ,
                HttpStatusCode::BAD_REQUEST ,
                'Missing required field. Expected: userId, verificationCode, password.' ,
                PasswordResetConfirmOutcome::BAD_REQUEST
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

            if( $mapped[ ZitadelOutcome::CODE ] === HttpStatusCode::NO_CONTENT )
            {
                // Side-effects only on success. 🔑 The row is read **once** : it used to be
                // looked up by its token hash twice, once to stamp it consumed and once to
                // find whose sessions to revoke. Zitadel has changed the password by now :
                // none of these steps may turn the answer into a failure.
                $reset   = $this->findResetByToken( $verificationCode ) ;
                $userKey = $this->userKeyOf( $reset ) ;

                $this->markConsumed( $reset ) ;

                if( $userKey !== null )
                {
                    $this->revokeActiveSessions( $userKey ) ;
                }
                else
                {
                    $this->logger?->warning
                    (
                        'Password-reset confirm: no reset row names the user, their sessions are left to the password-changed webhook.'
                    ) ;
                }
            }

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
            $this->logger?->error( 'Password-reset confirm flow failed: ' . $e->getMessage() ) ;

            $this->writeAudit
            (
                request : $request ,
                userId  : $userId ,
                status  : HttpStatusCode::BAD_GATEWAY ,
                outcome : PasswordResetConfirmOutcome::ERROR
            ) ;

            return $this->failWithReason
            (
                $request ,
                $response ,
                HttpStatusCode::BAD_GATEWAY ,
                'Identity provider unreachable.' ,
                PasswordResetConfirmOutcome::ERROR
            ) ;
        }
    }

    // -------------------------------------------------------------------------
    // Private
    // -------------------------------------------------------------------------

    // `extractStringField()` is provided by BodyExtractorTrait.
    // `extractZitadelMessage()` is provided by ZitadelOutcomeTrait.


    /**
     * Looks up a password-reset document by the SHA-256 hash of the clear
     * verification code. Used both to flip the document to `consumed` and
     * to resolve the target user's `_key` for the inline session revocation.
     *
     * It runs once Zitadel has changed the password : a failed read is logged and
     * answered as no row, so the change is still answered as a success.
     *
     * Note: duplicated with {@see PasswordResetValidateController::findResetByToken()}.
     * Extract to a shared trait if a third consumer appears.
     *
     * @param string $clearCode The clear verification code.
     *
     * @return ?object The reset row, or null when none matches or the read failed.
     */
    private function findResetByToken( string $clearCode ) :?object
    {
        try
        {
            return $this->findByTokenHash( $this->passwordResetsModel , PasswordReset::TOKEN , $clearCode ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( 'Password-reset confirm: the reset row could not be read: ' . $e->getMessage() ) ;
            return null ;
        }
    }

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
            'success'         => PasswordResetConfirmOutcome::SUCCESS ,
            'unreachable'     => PasswordResetConfirmOutcome::ZITADEL_UNREACHABLE ,
            'serverError'     => PasswordResetConfirmOutcome::ZITADEL_5XX ,
            'unauthenticated' => PasswordResetConfirmOutcome::ZITADEL_UNAUTHENTICATED ,
            'passwordPolicy'  => PasswordResetConfirmOutcome::PASSWORD_POLICY ,
            'other'           => PasswordResetConfirmOutcome::ZITADEL_OTHER ,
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
            PasswordResetConfirmOutcome::INVALID_CODE ,
            'Verification code is invalid or has expired.' ,
        ) ;
    }

    /**
     * Marks the matching `password_resets` document as `consumed`. No-op
     * when the model is missing or the lookup fails — best-effort.
     *
     * @param object|null $reset The reset row, already read by the caller.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     */
    private function markConsumed( ?object $reset ) :void
    {
        if( !$reset || empty( $reset->_key ) )
        {
            return ;
        }

        try
        {
            $this->passwordResetsModel?->update
            ([
                Arango::KEY   => '_key' ,
                Arango::VALUE => $reset->_key ,
                Arango::DOC   =>
                [
                    Schema::ACTION_STATUS => PasswordReset::ACTION_STATUS_CONSUMED ,
                    Schema::MODIFIED      => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
                ] ,
            ]) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning
            (
                "Failed to mark password_reset $reset->_key as consumed: " . $e->getMessage()
            ) ;
        }
    }

    /**
     * Resolves the target user's ArangoDB `_key` from the verification
     * code, by looking the matching `password_resets` document up.
     * Returns null when nothing matches — the inline revocation step is
     * then skipped, and the password-changed webhook stays the safety net.
     *
     * @param object|null $reset The reset row, already read by the caller.
     *
     * @return string|null
     */
    private function userKeyOf( ?object $reset ) :?string
    {
        if( !$reset )
        {
            return null ;
        }

        $object = $reset->object ?? null ;

        return ( is_string( $object ) && $object !== '' ) ? $object : null ;
    }

    // `failWithReason()` is provided by FailWithReasonTrait.
    // `writeAudit()` is provided by PasswordOutcomeAuditTrait.
}
