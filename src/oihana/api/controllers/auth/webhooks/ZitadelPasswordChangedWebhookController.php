<?php

namespace oihana\api\controllers\auth\webhooks;

use Throwable;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\PasswordLogField;
use oihana\api\controllers\auth\enums\PasswordLogOutcome;
use oihana\api\controllers\auth\MePasswordController;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\api\controllers\auth\webhooks\traits\ZitadelWebhookTrait;
use oihana\api\enums\Config;
use oihana\api\mail\enums\MailVariable;
use oihana\api\mail\traits\MailerTrait;
use oihana\api\middlewares\ClientIp;
use oihana\api\webhooks\WebhookIdempotency;
use oihana\api\webhooks\ZitadelEvent;
use oihana\api\webhooks\ZitadelSignatureVerifier;
use oihana\api\webhooks\enums\SignatureVerificationResult;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use oihana\memcached\traits\MemcachedInitTrait;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;

use xyz\oihana\schema\constants\SessionRevocationReason;

use function oihana\masking\maskEmailsIn;

/**
 * Receiver for the Zitadel `user.human.password.changed` Action / Target.
 *
 * Route handled:
 *
 * - **POST /webhooks/zitadel/password-changed** — listed in
 *   `[auth].passthrough` (no JWT — Zitadel signs the body with the
 *   shared secret obtained at Cible-creation time). Receives the
 *   payload Zitadel emits whenever a human user's password has
 *   actually been changed (any path: clicking a reset link, the
 *   self-service change page, an admin `SetPassword` API call, etc.).
 *
 * The handler:
 *
 * 1. Reads the raw body BEFORE Slim's `BodyParsingMiddleware` consumes
 *    it (otherwise the HMAC would be computed against a re-serialised
 *    JSON and fail). Same trick used by the rate-limit middleware.
 * 2. Verifies the `ZITADEL-Signature` header with the configured
 *    {@see ZitadelSignatureVerifier}. Anything that doesn't return
 *    {@see SignatureVerificationResult::VALID} produces an opaque
 *    `401 Unauthorized` (the actual reason is logged internally so
 *    ops can debug, never echoed to the caller).
 * 3. Reads the event ({@see ZitadelEvent}) : what tells it from any other, and the
 *    aggregate id (= Zitadel `userId` = `users.identifier` in Arango).
 *    A missing or malformed payload is `400 Bad Request`.
 * 4. Reserves the event id in Memcached via {@see WebhookIdempotency}.
 *    A duplicate delivery (Zitadel retry) returns `200 OK` immediately
 *    so retries stop without doing the work twice. A failure gives it back.
 * 5. Resolves the user document by identifier. A missing user is `200`
 *    too — the event is for someone we don't manage, retrying won't
 *    help. The reason is audit-logged.
 * 6. Soft-cancels every active session of that user (`active=false`,
 *    `revokedAt=now`, `expiresAt=null`). Same shape as the
 *    `MeSessionsController` revoke + the existing `PasswordResetTrait`
 *    revoke — duplicated locally on purpose, the trait pulls in
 *    Zitadel/Mailer dependencies we don't need here.
 * 7. Audit-logs the run (event id, identifier, sessions revoked,
 *    duration). Always answers `200` on processed events (success,
 *    dedup, user-not-found). Throws are caught and converted to `500`.
 *
 * The endpoint never returns a body — Zitadel only checks the status
 * code in REST Webhook mode.
 *
 * @package oihana\api\controllers\auth\webhooks
 * @author  Marc Alcaraz
 */
class ZitadelPasswordChangedWebhookController extends Controller
{
    use CurrentUserTrait     ,
        MailerTrait          , // brings $mailer + initializeMailer
        MemcachedInitTrait   ,
        SessionsRevokerTrait , // brings SessionsModelTrait + revokeActiveSessions
        ZitadelWebhookTrait  ; // brings the signature, the raw body and the reservation of an event

    /**
     * Init key for the email branding/config block:
     * `{ logoUrl, companyName, loginUrl, supportEmail }`.
     */
    public const string EMAIL_CONFIG = 'emailConfig' ;

    /**
     * Subject line of the in-house "password changed" notification (FR).
     */
    public const string EMAIL_SUBJECT = 'Votre mot de passe a été modifié' ;

    /**
     * Compiled template base name resolved by the {@see \oihana\api\mail\MailerService}.
     */
    public const string EMAIL_TEMPLATE = 'password-changed' ;

    /**
     * Audit log event prefix. Mirrors the convention used by the
     * password-reset audit logs (`password_reset.public`).
     */
    public const string AUDIT_EVENT = 'webhook.zitadel.password_changed' ;

    /**
     * The name of the company, shown in the email.
     */
    protected string $companyName = '' ;

    /**
     * The address of the logo, shown in the email.
     */
    protected string $logoUrl = '' ;

    /**
     * The address of the page to sign in, given in the email.
     */
    protected string $loginUrl = '' ;

    /**
     * The address to write to for help, given in the email.
     */
    protected string $supportEmail = '' ;

    /**
     * Creates the receiver.
     *
     * @param Container            $container The container the dependencies are read from.
     * @param array<string, mixed> $init      The options : the models, the mailer, {@see self::EMAIL_CONFIG},
     *                                        {@see self::IDEMPOTENCY} and {@see self::SIGNATURE_VERIFIER}.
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

        $this->initializeMemcached     ( $init , $container )
             ->initializeSessionsModel ( $init , $container )
             ->initializeUsersModel    ( $init , $container ) ;

        $this->initializeMailer( $init , $container ) ;
        $this->initializeZitadelClient( $init , $container ) ;
        $this->initializeZitadelWebhook( $init , $container ) ;

        $emailConfig = $init[ self::EMAIL_CONFIG ] ?? [] ;

        $this->logoUrl      = (string) ( $emailConfig[ Config::LOGO_URL      ] ?? '' ) ;
        $this->companyName  = (string) ( $emailConfig[ Config::COMPANY_NAME  ] ?? '' ) ;
        $this->loginUrl     = (string) ( $emailConfig[ Config::LOGIN_URL     ] ?? '' ) ;
        $this->supportEmail = (string) ( $emailConfig[ Config::SUPPORT_EMAIL ] ?? '' ) ;
    }

    /**
     * Handles POST /webhooks/zitadel/password-changed.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     *
     * @return mixed The response, without a body.
     */
    public function post
    (
        ?Request  $request  = null ,
        ?Response $response = null
    )
    :mixed
    {
        $start = microtime( true ) ;

        if( !$request || !$response )
        {
            return $response?->withStatus( HttpStatusCode::INTERNAL_SERVER_ERROR ) ;
        }

        // ----- 1. Read the raw body BEFORE BodyParsingMiddleware consumes it.
        $rawBody = $this->readRawBody( $request ) ;

        // ----- 2. Verify the signature.
        $verification = $this->verifySignature( $request , $rawBody ) ;

        if( $verification !== SignatureVerificationResult::VALID )
        {
            $this->auditOutcome( $request , null , null , 0 , PasswordLogOutcome::SIGNATURE_PREFIX . $verification , $start ) ;
            return $response->withStatus( HttpStatusCode::UNAUTHORIZED ) ;
        }

        // ----- 3. Read the event.
        $event = ZitadelEvent::fromBody( $rawBody ) ;

        if( $event === null )
        {
            $this->auditOutcome( $request , null , null , 0 , PasswordLogOutcome::MALFORMED_PAYLOAD , $start ) ;
            return $response->withStatus( HttpStatusCode::BAD_REQUEST ) ;
        }

        $aggregateId = $event->aggregateId ;
        $eventId     = $event->id ;
        $eventType   = $event->type ;

        try
        {
            // ----- 4. Idempotency reservation.
            if( !$this->reserveEvent( $event ) )
            {
                $this->auditOutcome( $request , $eventId , $aggregateId , 0 , PasswordLogOutcome::DUPLICATE , $start , $eventType ) ;
                return $response->withStatus( HttpStatusCode::OK ) ;
            }

            // ----- 5. Resolve the user.
            $user    = $this->resolveUser( $aggregateId ) ;
            $userKey = $user->_key ?? null ;

            if( !is_string( $userKey ) || $userKey === '' )
            {
                $this->auditOutcome( $request , $eventId , $aggregateId , 0 , PasswordLogOutcome::USER_NOT_FOUND , $start , $eventType ) ;
                return $response->withStatus( HttpStatusCode::OK ) ;
            }

            // ----- 6. Revoke sessions, optionally preserving the one that
            //         initiated a self-service `/me/password` change so the
            //         user stays logged in on their current device. Each
            //         revocation also reaches Zitadel, best-effort and
            //         bounded by the propagation timeout.
            $keepSessionKey = $this->consumeKeepSessionReservation( $aggregateId ) ;
            $revoked        = $this->revokeActiveSessions( $userKey , $keepSessionKey , SessionRevocationReason::PASSWORD_CHANGED ) ;

            // ----- 7. Notify the user with our own branded mail. Best-effort:
            //         a mail failure must never bubble up to a 500, otherwise
            //         Zitadel would retry and re-run the revocation. The
            //         ClientIp here is Zitadel's server, NOT the end user, so
            //         it is deliberately left out of the message.
            $mailSent = $this->dispatchPasswordChangedMail( $user , $event->createdAt ) ;

            // ----- 8. Audit & answer.
            $this->auditOutcome( $request , $eventId , $aggregateId , $revoked , PasswordLogOutcome::OK , $start , $eventType , $mailSent ) ;

            return $response->withStatus( HttpStatusCode::OK ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( 'Zitadel password-changed webhook failed: ' . $e->getMessage() ) ;
            $this->auditOutcome( $request , $eventId , $aggregateId , 0 , PasswordLogOutcome::ERROR , $start , $eventType ) ;

            // Surface as 500, and give the event back : a new delivery must be handled.
            $this->releaseEvent( $event ) ;

            return $response->withStatus( HttpStatusCode::INTERNAL_SERVER_ERROR ) ;
        }
    }

    // =========================================================================
    // Protected
    // =========================================================================

    // `revokeActiveSessions()` is provided by SessionsRevokerTrait (shared
    // with PasswordResetTrait + PasswordResetConfirmController).

    /**
     * Reads the keep-current-session reservation deposited by
     * {@see MePasswordController} for `$identifier` and consumes it (the
     * key is deleted so a subsequent webhook for the same user does not
     * accidentally preserve a stale session).
     *
     * Best-effort: any Memcached failure is logged and treated as
     * "no reservation" so the safe default (revoke everything) takes
     * effect.
     *
     * @param string $identifier The identifier of the user in Zitadel.
     *
     * @return string|null ArangoDB `_key` of the session to preserve, or
     *                     null when no reservation was found.
     */
    protected function consumeKeepSessionReservation( string $identifier ) :?string
    {
        if( !$this->memcached || $identifier === '' )
        {
            return null ;
        }

        try
        {
            $key   = MePasswordController::KEEP_SESSION_KEY_PREFIX . $identifier ;
            $value = $this->memcached->get( $key ) ;

            if( $value === false )
            {
                return null ;
            }

            $this->memcached->delete( $key ) ;

            return is_string( $value ) && $value !== '' ? $value : null ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning
            (
                'Keep-current-session reservation lookup failed for ' . $identifier . ': ' . $e->getMessage()
            ) ;

            return null ;
        }
    }

    /**
     * Sends the in-house "your password has been changed" notification.
     *
     * Best-effort by contract: any failure (no mailer, no recipient email,
     * SMTP error, template rendering error) is logged and reported as
     * `false` so the caller can answer `200` to Zitadel regardless. The
     * `$eventTimeIso` is the Zitadel event timestamp; a missing/unparsable
     * value falls back to "now" inside {@see self::formatEventTime()}.
     *
     * @param object|null $user         Hydrated user document (needs `email`,
     *                                  optionally `givenName` / `familyName`).
     * @param string|null $eventTimeIso ISO-8601 event timestamp, or null.
     *
     * @return bool True when the mail was handed to the transport.
     */
    protected function dispatchPasswordChangedMail( ?object $user , ?string $eventTimeIso ) :bool
    {
        if( !$this->mailer || $user === null )
        {
            return false ;
        }

        $email = $user->email ?? null ;

        if( !$email )
        {
            return false ;
        }

        try
        {
            $this->mailer->sendTemplate
            (
                to        : (string) $email ,
                subject   : self::EMAIL_SUBJECT ,
                template  : self::EMAIL_TEMPLATE ,
                variables :
                [
                    MailVariable::FIRST_NAME    => trim( (string) ( $user->givenName ?? '' ) ) ,
                    MailVariable::COMPANY_NAME  => $this->companyName ,
                    MailVariable::LOGO_URL      => $this->logoUrl ,
                    MailVariable::LOGIN_URL     => $this->loginUrl ,
                    MailVariable::EVENT_TIME    => $this->formatEventTime( $eventTimeIso ) ,
                    MailVariable::SUPPORT_EMAIL => $this->supportEmail ,
                ] ,
                toName : trim( ( $user->givenName ?? '' ) . ' ' . ( $user->familyName ?? '' ) ) ?: null
            ) ;

            return true ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( 'Password-changed email dispatch failed: ' . maskEmailsIn( $e->getMessage() ) ) ;
            return false ;
        }
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Resolves the full user document from the Zitadel identifier.
     *
     * @param string $identifier The identifier of the user in Zitadel.
     *
     * @return object|null The hydrated user document, or null when absent.
     */
    private function resolveUser( string $identifier ) :?object
    {
        if( !$this->usersModel )
        {
            return null ;
        }

        $user = $this->usersModel->get
        ([
            Arango::KEY   => Schema::IDENTIFIER ,
            Arango::VALUE => $identifier ,
        ]) ;

        return is_object( $user ) ? $user : null ;
    }

    /**
     * Formats an ISO-8601 timestamp into a locale-neutral, FR-friendly
     * string (`03/06/2026 à 14:30`) using the timezone set from
     * `[app].timezone` at boot. Falls back to "now" when the input is
     * missing or unparsable.
     *
     * @param string|null $iso The timestamp, as Zitadel writes it.
     *
     * @return string The date and the time.
     */
    private function formatEventTime( ?string $iso ) :string
    {
        $timestamp = ( $iso !== null && $iso !== '' ) ? strtotime( $iso ) : false ;

        if( $timestamp === false )
        {
            $timestamp = time() ;
        }

        return date( 'd/m/Y' , $timestamp ) . ' à ' . date( 'H:i' , $timestamp ) ;
    }

    /**
     * Writes a structured audit log entry. Mirrors the shape used by the
     * public password-reset audit log.
     *
     * @param Request     $request         The request.
     * @param string|null $eventId         What tells the event from any other, if it was read.
     * @param string|null $aggregateId     The identifier of the user in Zitadel, if it was read.
     * @param int         $sessionsRevoked The number of sessions revoked.
     * @param string      $outcome         How it ended.
     * @param float       $start           When the request began.
     * @param string|null $eventType       The type of the event, if it was read.
     * @param bool|null   $mailSent        Whether the email left ; `null` when none was to send.
     *
     * @return void
     */
    private function auditOutcome
    (
        Request  $request ,
        ?string  $eventId ,
        ?string  $aggregateId ,
        int      $sessionsRevoked ,
        string   $outcome ,
        float    $start ,
        ?string  $eventType = null ,
        ?bool    $mailSent   = null
    )
    :void
    {
        $payload =
        [
            PasswordLogField::EVENT            => self::AUDIT_EVENT ,
            PasswordLogField::IP               => ClientIp::from( $request ) ,
            PasswordLogField::EVENT_ID         => $eventId ,
            PasswordLogField::EVENT_TYPE       => $eventType ,
            PasswordLogField::AGGREGATE_ID     => $aggregateId ,
            PasswordLogField::SESSIONS_REVOKED => $sessionsRevoked ,
            PasswordLogField::MAIL_SENT        => $mailSent ,
            PasswordLogField::OUTCOME          => $outcome ,
            PasswordLogField::DURATION_MS      => (int) round( ( microtime( true ) - $start ) * 1000 ) ,
        ] ;

        $this->logger?->info( self::AUDIT_EVENT , $payload ) ;
    }
}
