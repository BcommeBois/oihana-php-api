<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\MePasswordChangeOutcome;
use oihana\api\controllers\auth\enums\ZitadelPasswordBranch;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\FailWithReasonTrait;
use oihana\api\controllers\auth\traits\PasswordOutcomeAuditTrait;
use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\api\controllers\traits\BodyExtractorTrait;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\memcached\traits\MemcachedInitTrait;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelErrorId;
use oihana\zitadel\enums\ZitadelMessageKeyword;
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

use xyz\oihana\schema\constants\SessionRevocationReason;

/**
 * Authenticated self-service password-change endpoint.
 *
 * Route handled:
 *
 * - **POST /me/password** — permission `me.password:update`, available to
 *   every authenticated role (including `guest`).
 *
 * Body contract:
 *
 * ```json
 * { "currentPassword": "<plaintext>", "newPassword": "<plaintext>" }
 * ```
 *
 * The current password is forwarded to Zitadel as the proof of knowledge
 * authorising the change — Zitadel verifies it against the stored hash
 * and either accepts the new password or returns a discriminated error
 * (wrong current password, password policy violation, etc.).
 *
 * Mapping:
 *
 * | Zitadel outcome                              | API response              |
 * | -------------------------------------------- | ------------------------- |
 * | 2xx — password changed                       | **204 No Content**        |
 * | 400 — wrong currentPassword                  | **401 Unauthorized**      |
 * | 400 — new == current, named by the provider   | **401 Unauthorized**      |
 * | new == current, refusal naming nothing        | **401 Unauthorized**      |
 * | 400 — password policy violation              | **400** + Zitadel message |
 * | 401 — Bearer service account unauthenticated | **502 Bad Gateway**       |
 * | 5xx / transport / missing service account    | **502 Bad Gateway**       |
 *
 * Session revocation. Once Zitadel accepted the new password, the controller
 * revokes the other active sessions of the user itself
 * ({@see SessionsRevokerTrait::revokeActiveSessions()}), and spares the one that
 * carried the request : the user stays logged in on the device they used. A
 * request that names no session spares none. A failed revocation is logged and
 * never turns the change into an error : the password IS changed.
 *
 * The `user.human.password.changed` webhook runs the same revocation
 * ({@see \oihana\api\controllers\auth\webhooks\ZitadelPasswordChangedWebhookController}).
 * It stays the safety net of this one, and the only one of a password changed
 * elsewhere, in the console of Zitadel for instance.
 *
 * Keep-current-session. The webhook does not know which session asked for the
 * change, so the controller writes a short-lived Memcached reservation
 * `password_change_keep_session:{identifier} = {sessionKey}` (TTL 30s)
 * BEFORE calling Zitadel. The webhook reads this key and excludes the
 * matching session from the revocation. Without it — Memcached down, or a
 * webhook later than the TTL — the webhook logs the user out from every
 * device, which is the safer default.
 *
 * Audit. Every attempt produces a `password_changed_self` entry in
 * `audit_logs`. The plaintext passwords are NEVER persisted nor logged;
 * only the target Zitadel `userId` is recorded so administrators can
 * correlate attempts.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MePasswordController extends Controller
{
    /**
     * The outcomes that name no refusal : the provider answered something this
     * surface cannot read. They are the only ones
     * {@see readAnUnchangedPassword()} is allowed to reinterpret.
     *
     * @var string[]
     */
    private const array UNNAMED_REFUSALS =
    [
        MePasswordChangeOutcome::ZITADEL_5XX ,
        MePasswordChangeOutcome::ZITADEL_OTHER ,
    ] ;

    use BodyExtractorTrait          ,
        CurrentUserTrait            , // brings UsersModelTrait + resolveUserKey
        FailWithReasonTrait         ,
        MemcachedInitTrait          ,
        PasswordOutcomeAuditTrait   ,
        SessionsRevokerTrait        , // brings SessionsModelTrait + revokeActiveSessions
        ZitadelClientTrait          ,
        ZitadelOutcomeTrait         ,
        ZitadelPasswordOutcomeTrait ;

    /**
     * Creates a new MePasswordController.
     *
     * @param Container $container
     * @param array     $init Supports:
     *                        - {@see self::AUDIT_LOGS_MODEL} : Documents model for `audit_logs`
     *                        - {@see self::MEMCACHED}        : Memcached instance or DI key
     *                        - {@see self::PURGE_AFTER}      : the days an audit entry is kept, 0 for ever
     *                        - {@see self::SESSIONS_MODEL}   : Documents model for `sessions`
     *                        - {@see self::USERS_MODEL}      : Documents model for `users`
     *                        - {@see self::ZITADEL_CLIENT}   : ZitadelClient instance or DI key
     *
     *                        Without the models of the sessions and of the users, the other
     *                        sessions are left to the password-changed webhook.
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
        $this->initializeMemcached     ( $init , $container ) ;
        $this->initializePurgeAfter    ( $init ) ;
        $this->initializeSessionsModel ( $init , $container ) ;
        $this->initializeUsersModel    ( $init , $container ) ;
        $this->initializeZitadelClient ( $init , $container ) ;
    }

    // -------------------------------------------------------------------------
    // Constants
    // -------------------------------------------------------------------------

    /**
     * Audit event tag written to every audit_logs entry produced here.
     */
    public const string EVENT = 'password_changed_self' ;

    /**
     * Memcached key prefix for the keep-current-session reservation. The
     * full key is `<prefix><zitadel sub>`; the value is the ArangoDB `_key`
     * of the session row to preserve from revocation.
     */
    public const string KEEP_SESSION_KEY_PREFIX = 'password_change_keep_session:' ;

    /**
     * TTL (seconds) of the keep-current-session reservation.
     */
    public const int KEEP_SESSION_TTL = 30 ;

    /**
     * The field of the body that holds the current password.
     */
    private const string BODY_CURRENT_PASSWORD = 'currentPassword' ;

    /**
     * The field of the body that holds the new password.
     */
    private const string BODY_NEW_PASSWORD = 'newPassword' ;

    /**
     * Audit `resource` value (matches the URL prefix `/me`).
     * Read by {@see PasswordOutcomeAuditTrait::writeAudit()} via late
     * static binding — must be at least `protected`.
     */
    protected const string RESOURCE_NAME = 'me' ;

    // -------------------------------------------------------------------------
    // Public methods
    // -------------------------------------------------------------------------

    /**
     * Handles POST /me/password.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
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
        $identifier = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        if( !is_string( $identifier ) || $identifier === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        $body            = $request?->getParsedBody() ?? [] ;
        $currentPassword = $this->extractStringField( $body , self::BODY_CURRENT_PASSWORD ) ;
        $newPassword     = $this->extractStringField( $body , self::BODY_NEW_PASSWORD ) ;

        if( $currentPassword === '' || $newPassword === '' )
        {
            $this->writeAudit
            (
                request : $request ,
                userId  : $identifier ,
                status  : HttpStatusCode::BAD_REQUEST ,
                outcome : MePasswordChangeOutcome::BAD_REQUEST
            ) ;

            return $this->failWithReason
            (
                $request ,
                $response ,
                HttpStatusCode::BAD_REQUEST ,
                'Missing required field. Expected: currentPassword, newPassword.' ,
                MePasswordChangeOutcome::BAD_REQUEST
            ) ;
        }

        $sessionKey = $request?->getAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY ) ;
        $sessionKey = is_string( $sessionKey ) && $sessionKey !== '' ? $sessionKey : null ;

        // Publish the keep-current-session reservation BEFORE the Zitadel
        // call so the webhook (which can fire as soon as Zitadel persists
        // the change) finds the marker even if the network round-trip
        // races us. Best-effort: a Memcached failure does not block the
        // password change, the user is just logged out everywhere.
        if( $sessionKey !== null )
        {
            $this->reserveKeepSession( $identifier , $sessionKey ) ;
        }

        try
        {
            $result = $this->zitadelClient?->setPasswordWithCurrentPassword
            (
                userId          : $identifier ,
                currentPassword : $currentPassword ,
                newPassword     : $newPassword
            ) ?? ZitadelOutput::failure( ZitadelError::NO_CLIENT ) ;

            $mapped = $this->readAnUnchangedPassword
            (
                $this->mapZitadelOutcome( $result ) ,
                $currentPassword ,
                $newPassword
            ) ;

            if( $mapped[ ZitadelOutcome::CODE ] === HttpStatusCode::NO_CONTENT )
            {
                $this->revokeOtherSessions( $identifier , $sessionKey ) ;
            }

            return $this->answerPasswordOutcome( $request , $response , $identifier , $mapped , $result ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( 'Me password-change flow failed: ' . $e->getMessage() ) ;

            $this->writeAudit
            (
                request : $request ,
                userId  : $identifier ,
                status  : HttpStatusCode::BAD_GATEWAY ,
                outcome : MePasswordChangeOutcome::ERROR
            ) ;

            return $this->failWithReason
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::BAD_GATEWAY ,
                details  : 'Identity provider unreachable.' ,
                reason   : MePasswordChangeOutcome::ERROR
            ) ;
        }
    }

    // -------------------------------------------------------------------------
    // Private methods
    // -------------------------------------------------------------------------

    /**
     * Heuristic — does a Zitadel 400 body refer to the supplied
     * `currentPassword` (mismatch or unchanged)?
     *
     * Two-stage discrimination (same defense-in-depth shape as
     * {@see InvitationAcceptPasswordController::isVerificationCodeError}):
     *
     * 1. Stable Zitadel error IDs in
     *    {@see ZitadelErrorId::WRONG_CURRENT_PASSWORD_IDS}.
     * 2. Keyword fallback from
     *    {@see ZitadelMessageKeyword::WRONG_CURRENT_PASSWORD} for instances
     *    that strip the ID tag.
     *
     * @param string $rawBody          The body, as Zitadel wrote it.
     * @param string $lowercaseRawBody The same body, in lower case.
     *
     * @return bool True when the refusal is about the current password.
     */
    private function isWrongCurrentPasswordError( string $rawBody , string $lowercaseRawBody ) :bool
    {
        if( ZitadelErrorId::bodyMatchesAny( $rawBody , ZitadelErrorId::WRONG_CURRENT_PASSWORD_IDS ) )
        {
            return true ;
        }

        return ZitadelMessageKeyword::bodyMatchesAny
        (
            $lowercaseRawBody ,
            ZitadelMessageKeyword::WRONG_CURRENT_PASSWORD
        ) ;
    }

    /**
     * Reads a refusal that names nothing as « the new password is the stored one ».
     *
     * 🚨 **The identity provider stopped naming this refusal.** It used to answer a
     * precondition failure the catalogue pins ; it now answers a bare internal
     * error, whose id names no failure mode and whose message carries no keyword —
     * so {@see mapZitadelOutcome()} reads it, rightly, as a fault on their side and
     * answers `502`. The caller then gets a server error for a slip of the hand.
     *
     * 🔑 **The case is knowable here without asking anybody.** For the change to be
     * authorised at all, `currentPassword` has to be the stored one — so a new
     * password equal to it **is** the stored one, and the refusal is a no-op, not an
     * outage. No provider answer is needed to tell that.
     *
     * The compensation runs **only** on the outcomes that name nothing, so every
     * refusal still named keeps its own answer :
     *
     * - a wrong current password stays a wrong current password ;
     * - a policy violation stays a policy violation, message forwarded — the stored
     *   password passed the policy when it was posed, but a policy tightened since
     *   would refuse it, and saying so is more useful than saying « unchanged » ;
     * - a provider that cannot be reached stays unreachable : nothing was refused,
     *   so there is nothing to read.
     *
     * @param array{ code: int , message: ?string , outcome: string } $mapped The answer read from Zitadel.
     * @param string $currentPassword The current password, as sent.
     * @param string $newPassword     The new password, as sent.
     *
     * @return array{ code: int , message: ?string , outcome: string } The same answer, or the one of an unchanged password.
     */
    private function readAnUnchangedPassword( array $mapped , string $currentPassword , string $newPassword ) :array
    {
        if( $newPassword !== $currentPassword )
        {
            return $mapped ;
        }

        if( !in_array( $mapped[ ZitadelOutcome::OUTCOME ] , self::UNNAMED_REFUSALS , true ) )
        {
            return $mapped ;
        }

        return ZitadelOutcome::create
        (
            HttpStatusCode::UNAUTHORIZED ,
            MePasswordChangeOutcome::PASSWORD_NOT_CHANGED ,
            'The new password must differ from the current one.' ,
        ) ;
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
            ZitadelPasswordBranch::SUCCESS         => MePasswordChangeOutcome::SUCCESS ,
            ZitadelPasswordBranch::UNREACHABLE     => MePasswordChangeOutcome::ZITADEL_UNREACHABLE ,
            ZitadelPasswordBranch::SERVER_ERROR    => MePasswordChangeOutcome::ZITADEL_5XX ,
            ZitadelPasswordBranch::UNAUTHENTICATED => MePasswordChangeOutcome::ZITADEL_UNAUTHENTICATED ,
            ZitadelPasswordBranch::PASSWORD_POLICY => MePasswordChangeOutcome::PASSWORD_POLICY ,
            ZitadelPasswordBranch::OTHER           => MePasswordChangeOutcome::ZITADEL_OTHER ,
        ] ;
    }

    /**
     * A Zitadel 400 that is about the **current** password, not about the new one.
     *
     * 🔑 This is the one divergence of this surface : there is no verification code here, so
     * the ambiguous 400 asks a different question and answers `401` instead of `410`. The
     * 401/403 hook stays at its default — a refusal from Zitadel is a `502` here, because
     * nothing the caller types can fix it.
     *
     * @param string $rawBody  The body, as Zitadel wrote it.
     * @param string $bodyText The same body, in lower case.
     *
     * @return array{ code: int , message: ?string , outcome: string }|null The answer, or null when it is about the new one.
     */
    protected function zitadelBadRequestOutcome( string $rawBody , string $bodyText ) :?array
    {
        if( !$this->isWrongCurrentPasswordError( $rawBody , $bodyText ) )
        {
            return null ;
        }

        return ZitadelOutcome::create
        (
            HttpStatusCode::UNAUTHORIZED ,
            MePasswordChangeOutcome::WRONG_CURRENT_PASSWORD ,
            'Current password is incorrect.' ,
        ) ;
    }

    // `respond()` is replaced by $this->failWithReason() (FailWithReasonTrait)
    // for the failure branches; the success branch returns 204 via withStatus().

    /**
     * Publishes the keep-current-session reservation in Memcached so the
     * password-changed webhook can exclude this session from the revocation.
     *
     * Best-effort: silently swallows Memcached failures so a cache outage
     * does not block the password change. The user simply gets logged out
     * everywhere when the webhook fires.
     *
     * @param string $identifier The identifier of the user in Zitadel.
     * @param string $sessionKey The key of the session to preserve.
     *
     * @return void
     */
    private function reserveKeepSession( string $identifier , string $sessionKey ) :void
    {
        if( !$this->memcached )
        {
            return ;
        }

        try
        {
            $this->memcached->set
            (
                self::KEEP_SESSION_KEY_PREFIX . $identifier ,
                $sessionKey ,
                self::KEEP_SESSION_TTL
            ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning
            (
                'Keep-current-session reservation failed for ' . $identifier . ': ' . $e->getMessage()
            ) ;
        }
    }

    /**
     * Revokes the active sessions of the user, except the one that asked for the change.
     *
     * Zitadel has changed the password by now : nothing here may turn the answer into a failure. What
     * cannot be done is logged, and left to the password-changed webhook.
     *
     * @param string  $identifier The identifier of the user in Zitadel.
     * @param ?string $sessionKey The key of the session to preserve, or null to revoke them all.
     *
     * @return void
     */
    private function revokeOtherSessions( string $identifier , ?string $sessionKey ) :void
    {
        if( !$this->sessionsModel || !$this->usersModel )
        {
            return ;
        }

        try
        {
            $userKey = $this->resolveUserKey( $identifier ) ;

            if( $userKey === null )
            {
                $this->logger?->warning
                (
                    'Me password-change: no account for ' . $identifier . ', its sessions are left to the password-changed webhook.'
                ) ;

                return ;
            }

            $this->revokeActiveSessions( $userKey , $sessionKey , SessionRevocationReason::PASSWORD_CHANGED ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning
            (
                'Me password-change: the other sessions of ' . $identifier . ' could not be revoked: ' . $e->getMessage()
            ) ;
        }
    }
}
