<?php

namespace oihana\api\controllers\auth\traits;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use IntlDateFormatter;
use ReflectionException;
use Throwable;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\auth\EmailChangeAlerter;
use oihana\api\enums\Config;
use oihana\api\enums\ApiReason;
use oihana\api\enums\EmailChangeResult;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use oihana\api\mail\enums\MailVariable;
use oihana\api\mail\traits\MailerTrait;

use oihana\arango\auth\traits\models\InvitationsModelTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;

use oihana\controllers\enums\Skin;

use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\schema\constants\Zitadel;
use oihana\zitadel\traits\ZitadelClientTrait;

use org\iso\Iso8601Format;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\InvitationStatus;

use function oihana\core\container\resolveDependency;
use function oihana\masking\maskEmailsIn;

/**
 * Shared email-change orchestration used by the two email controllers
 * ({@see \oihana\api\controllers\auth\MeEmailController},
 *  {@see \oihana\api\controllers\auth\UsersEmailController}).
 *
 * The flow mirrors the invitation pattern: Zitadel acts as a code
 * generator (`returnCode` discriminator on UpdateUser), the API
 * delivers the code through its own MJML mail to the new address, and
 * the user clicks a link that lands on a public confirm endpoint
 * which validates the code and swaps the local mirror.
 *
 * Three phases:
 *
 * 1. {@see applyEmailChange()} — admin or self-initiated request.
 *    Calls Zitadel `setEmail` with `verification.returnCode = {}`,
 *    persists `pendingEmail` + a SHA-256 hash of the code + an
 *    expiration timestamp, then sends the request mail.
 * 2. {@see confirmEmailChange()} — public click on the mail link.
 *    Re-resolves the user by Zitadel identifier, checks the hash
 *    against the stored one, checks the expiry, calls Zitadel
 *    `verifyEmail` with the cleartext code, swaps `email ←
 *    pendingEmail`, aligns the username, sends the audit mail to
 *    the OLD address.
 * 3. {@see cancelEmailChange()} — cancellation by the user or admin.
 *    Calls Zitadel `setEmail` again to roll back the address to the
 *    current value with `isVerified=true`, then clears the
 *    `pendingEmail*` columns.
 *
 * One phase at a time runs on an account ({@see AccountReservationTrait}) :
 * two requests that cross would leave two links, and none would work. The
 * second one is refused with {@see ApiReason::ACCOUNT_BUSY}.
 *
 * Each public flow method returns a uniform array shape that the
 * calling controller converts into an HTTP response via the two
 * helpers exposed by this trait:
 *
 * - `[ EmailChangeResult::OK => true , EmailChangeResult::USER => $hydratedUser ]` on success
 *   → controller calls {@see success()} with {@see summariseUserForResponse()}.
 * - `[ EmailChangeResult::OK => false , Output::STATUS => int , Output::REASON => ?string , Output::DETAILS => string ]`
 *   on failure → controller calls {@see emailChangeFail()} which
 *   forwards to {@see Controller::fail()}.
 *
 * The `usersModel` dependency is intentionally NOT declared on this
 * trait — the consumer class must already expose it (typically via
 * {@see CurrentUserTrait} on `MeEmailController`, or via its own init
 * on `UsersEmailController`).
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait EmailChangeTrait
{
    use AccountReservationTrait ,
        InvitationsModelTrait   ,
        MailerTrait             ,
        ZitadelClientTrait      ;

    /**
     * Initialization keys (also re-exposed as public constants on each
     * consumer class — trait-name access is forbidden in PHP 8.2+).
     */
    public const string EMAIL_CONFIG         = 'emailConfig'        ;
    public const string EMAIL_CHANGE_ALERTER = 'emailChangeAlerter' ;
    public const string EMAIL_CHANGE_CONFIG  = 'emailChangeConfig'  ;

    /**
     * MJML templates (looked up without extension by the renderer).
     */
    public const string CHANGE_EMAIL_REQUEST_TEMPLATE          = 'email-change-request'          ;
    public const string CHANGE_EMAIL_REQUESTED_NOTICE_TEMPLATE = 'email-change-requested-notice' ;
    public const string CHANGE_EMAIL_CONFIRMED_TEMPLATE        = 'email-change-confirmed'        ;

    /**
     * Default subjects (FR by default — the templates themselves carry
     * the localised body).
     */
    public const string CHANGE_EMAIL_REQUEST_SUBJECT          = 'Confirmation de votre nouvelle adresse email'   ;
    public const string CHANGE_EMAIL_REQUESTED_NOTICE_SUBJECT = 'Demande de changement d\'adresse email'         ;
    public const string CHANGE_EMAIL_CONFIRMED_SUBJECT        = 'Votre adresse email a été modifiée'             ;

    /**
     * Default verification code TTL when no `[email_change].expiration`
     * is configured. Aligned on the invitation TTL (72 hours = 3 days).
     */
    public const int DEFAULT_EXPIRATION_HOURS = 72 ;

    protected string $changeEmailLogoUrl      = '' ;
    protected string $changeEmailCompanyName  = '' ;
    protected string $changeEmailSupportEmail = '' ;

    /**
     * URL template used to build the link inserted into the request
     * mail. Supports the `{userId}`, `{code}` and `{email}`
     * placeholders. Empty by default — the controller's mail step
     * skips silently when missing (the test suite exercises the
     * Zitadel + Arango chain even without a configured frontend).
     */
    protected string $changeEmailVerifyUrl    = '' ;

    /**
     * Number of hours before the verification code expires. Sourced
     * from the `[email_change].expiration` config key, falls back on
     * {@see DEFAULT_EXPIRATION_HOURS}.
     */
    protected int $changeEmailExpirationHours = self::DEFAULT_EXPIRATION_HOURS ;

    /**
     * What tells the team that the address of an administrator changes,
     * if anything does.
     */
    protected ?EmailChangeAlerter $emailChangeAlerter = null ;

    // =========================================================================
    // Protected — flow + response helpers (consumer controller calls these)
    // =========================================================================

    /**
     * Phase 1 — request a change of email for the resolved user.
     *
     * Returns a uniform result shape:
     * - `[ EmailChangeResult::OK => true , EmailChangeResult::USER => object ]` on success — the user
     *    document has been re-fetched and is ready to be serialised
     *    to the response body (carries the new pending* columns).
     * - `[ EmailChangeResult::OK => false , Output::STATUS => int , Output::REASON => ?string , Output::DETAILS => string ]`
     *    on failure (validation, conflict, Zitadel error). The
     *    controller forwards these directly to {@see fail()}.
     *
     * Current address: if `$newEmail` equals `$user->email`, nothing
     * is requested. Without a pending change the call succeeds without
     * touching Zitadel or Arango ; with one, the pending change is
     * cancelled through {@see rollBackEmailChange()} — the person keeps
     * the address, so the code sent to the other one must die with it.
     *
     * Re-request: if the user already has a `pendingEmail`, this call
     * silently overwrites it. The previous code becomes invalid as
     * soon as Zitadel issues the new one.
     *
     * @param string $userKey
     * @param string $newEmail
     *
     * @return array
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function applyEmailChange( string $userKey , string $newEmail ) :array
    {
        $newEmail = strtolower( trim( $newEmail ) ) ;

        if( $newEmail === '' || !filter_var( $newEmail , FILTER_VALIDATE_EMAIL ) )
        {
            return $this->emailChangeError( HttpStatusCode::UNPROCESSABLE_ENTITY , null , 'The email format is invalid.' ) ;
        }

        return $this->reservedEmailChange( $userKey , fn() :array => $this->requestEmailChange( $userKey , $newEmail ) ) ;
    }

    /**
     * Phase 3 — cancel a pending change. Idempotent: if no
     * `pendingEmail` is set, succeeds silently.
     *
     * Rolls back Zitadel by setting the email back to the current
     * value (with `isVerified=true` to keep it usable) — this also
     * implicitly invalidates the verification code that was issued.
     * A user bound to Zitadel is answered 503 when the Zitadel client
     * is not configured : clearing Arango alone would leave that code
     * valid.
     *
     * @param string $userKey
     *
     * @return array
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function cancelEmailChange( string $userKey ) :array
    {
        return $this->reservedEmailChange( $userKey , function() use( $userKey ) :array
        {
            $user = $this->resolveUserByKey( $userKey ) ;

            return $user === null
                 ? $this->emailChangeError( HttpStatusCode::NOT_FOUND , null , 'User not found' )
                 : $this->rollBackEmailChange( $user , $userKey ) ;
        }) ;
    }

    /**
     * Phase 2 — public confirm. Validates the code against the stored
     * hash + expiry, calls Zitadel `verifyEmail`, swaps `email ←
     * pendingEmail`, aligns the username, sends the audit mail to the
     * old address.
     *
     * Always answers with the same opaque `INVALID_OR_EXPIRED_CODE`
     * reason on validation failure regardless of the actual cause —
     * defeats user enumeration via the public endpoint.
     *
     * @param string $userId
     * @param string $code
     *
     * @return array
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function confirmEmailChange( string $userId , string $code ) :array
    {
        if( $userId === '' || $code === '' )
        {
            $this->logger?->warning( 'EmailChange/confirm rejected: missing userId or code' ) ;
            return $this->emailChangeError( HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE , 'Missing userId or code' ) ;
        }

        // The code is checked before the account is reserved : a busy account
        // is told only to who holds the code, never to who tries identifiers.
        $user = $this->findEmailChange( $userId , $code ) ;

        if( $user === null )
        {
            return $this->emailChangeError( HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE , 'Invalid or expired code' ) ;
        }

        return $this->reservedEmailChange( (string) $user->{ Schema::_KEY } , function() use( $userId , $code ) :array
        {
            $user = $this->findEmailChange( $userId , $code ) ;

            return $user === null
                 ? $this->emailChangeError( HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE , 'Invalid or expired code' )
                 : $this->completeEmailChange( $user , $userId , $code ) ;
        }) ;
    }

    /**
     * Converts the trait's uniform error shape into a
     * {@see \oihana\controllers\Controller::fail()} call on the
     * consuming controller.
     *
     * Expected shape for `$error`:
     * - `status`  (int)    — HTTP status code (defaults to 500)
     * - `details` (string) — human-readable message
     * - `reason`  (?string) — machine-readable {@see ApiReason} value
     *   or null if the failure is not categorised
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $error
     *
     * @return Response|null
     */
    protected function emailChangeFail( ?Request $request , ?Response $response , array $error ) :?Response
    {
        $options = [] ;
        $reason  = $error[ Output::REASON ] ?? null ;

        if( $reason !== null )
        {
            $options[ Output::REASON ] = $reason ;
        }

        return $this->fail
        (
            $request ,
            $response ,
            (int) ( $error[ Output::STATUS ] ?? HttpStatusCode::INTERNAL_SERVER_ERROR ) ,
            (string) ( $error[ Output::DETAILS ] ?? 'Email flow failed' ) ,
            $options
        ) ;
    }

    /**
     * Initialises the trait state. Meant to be called from the
     * consumer's constructor, right after the parent constructor.
     *
     * @param array          $init      Accepts:
     *                                  - {@see self::ACCOUNT_RESERVATIONS} (service id or instance)
     *                                  - {@see self::ZITADEL_CLIENT}      (service id or instance)
     *                                  - {@see self::MAILER}              (service id or instance)
     *                                  - {@see self::EMAIL_CONFIG}        (logoUrl / companyName / supportEmail / from)
     *                                  - {@see self::EMAIL_CHANGE_CONFIG} (expiration / verifyUrl)
     *                                  - {@see self::EMAIL_CHANGE_ALERTER} (service id or instance, optional)
     * @param Container|null $container Used to resolve service ids.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeEmailChange( array $init , ?Container $container ) :void
    {
        $this->initializeAccountReservations( $init , $container ) ;
        $this->initializeInvitationsModel   ( $init , $container ) ;
        $this->initializeMailer             ( $init , $container ) ;
        $this->initializeZitadelClient      ( $init , $container ) ;

        $this->emailChangeAlerter = resolveDependency( $init[ self::EMAIL_CHANGE_ALERTER ] ?? null , $container ) ;

        $emailConfig = $init[ self::EMAIL_CONFIG ] ?? [] ;

        $this->changeEmailLogoUrl      = (string) ( $emailConfig[ Config::LOGO_URL      ] ?? '' ) ;
        $this->changeEmailCompanyName  = (string) ( $emailConfig[ Config::COMPANY_NAME  ] ?? '' ) ;
        $this->changeEmailSupportEmail = (string) ( $emailConfig[ Config::SUPPORT_EMAIL ] ?? '' ) ;

        $changeConfig = $init[ self::EMAIL_CHANGE_CONFIG ] ?? [] ;

        $this->changeEmailVerifyUrl       = (string) ( $changeConfig[ Config::VERIFY_URL ] ?? '' ) ;
        $this->changeEmailExpirationHours = (int)    ( $changeConfig[ Config::EXPIRATION ] ?? self::DEFAULT_EXPIRATION_HOURS ) ;

        if( $this->changeEmailExpirationHours < 1 )
        {
            $this->changeEmailExpirationHours = self::DEFAULT_EXPIRATION_HOURS ;
        }
    }

    /**
     * Builds the minimal email-lifecycle payload returned by every
     * email-change endpoint of the consuming controllers. Only the
     * four columns relevant to the flow are exposed — full profile
     * data is available elsewhere (`GET /me`, `GET /users/{id}`), so
     * the email endpoints stay narrow and predictable.
     *
     * Returns an empty array when `$user` is `null` so the caller can
     * pipe the result directly to {@see Controller::success()} without
     * a null check.
     *
     * @param object|null $user The hydrated user returned by one of the
     *                          trait's flow methods, or null.
     *
     * @return array<string,mixed>
     */
    protected function summariseUserForResponse( ?object $user ) :array
    {
        if( $user === null )
        {
            return [] ;
        }

        return
        [
            Schema::EMAIL                       => $user->{ Schema::EMAIL                       } ?? null ,
            User::PENDING_EMAIL                 => $user->{ User::PENDING_EMAIL                 } ?? null ,
            User::PENDING_EMAIL_SINCE           => $user->{ User::PENDING_EMAIL_SINCE           } ?? null ,
            User::PENDING_EMAIL_CODE_EXPIRES_AT => $user->{ User::PENDING_EMAIL_CODE_EXPIRES_AT } ?? null ,
        ] ;
    }

    // =========================================================================
    // Private — internals
    // =========================================================================

    /**
     * Direct email change for an inactive user (admin-only path).
     *
     * Skips the verification ceremony entirely — Zitadel marks the new
     * address verified immediately, the username is aligned, and the
     * Arango mirror is updated in place. Any pending invitation for
     * this user is soft-cancelled once Zitadel accepted the new address,
     * so the obsolete row does not shadow the new state — and survives
     * when Zitadel refuses, the address being unchanged ; the admin
     * remains responsible for issuing
     * a fresh invitation through `POST /users/{id}/invite` if they
     * want the user to be notified.
     *
     * No mail is sent : there is no « old address » worth alerting
     * (it was never validated by the user) and no « new address »
     * confirmation needed (the admin already knows the value). The
     * team is told when the account is an administrator
     * ({@see EmailChangeAlerter::onChanged()}).
     *
     * Errors at the Zitadel boundary are logged with enough context to
     * be reconciled later by an audit pass — a dedicated audit
     * mechanism could be plugged on top if the failure rate ever
     * justifies it (none expected at the moment).
     *
     * @param object $user
     * @param string $userKey
     * @param string $identifier
     * @param string $newEmail
     *
     * @return array
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws ArangoException
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     * @throws DependencyException
     * @throws NotFoundException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws Error409
     */
    private function applyDirectEmailChange( object $user , string $userKey , string $identifier , string $newEmail ) :array
    {
        // Mark the new address verified directly on Zitadel. Any
        // failure here aborts the change and surfaces a 502 — the
        // Arango mirror stays untouched so the system remains
        // self-consistent (no drift between Zitadel and Arango on the
        // happy path).
        $zitadelResult = $this->zitadelClient?->setEmail( $identifier , $newEmail , verified : true ) ?? [] ;

        if( !( $zitadelResult[ ZitadelOutput::SUCCESS ] ?? false ) )
        {
            $this->logger?->warning
            (
                "EmailChange/direct rejected: Zitadel setEmail failed for user $userKey"
                . $this->formatZitadelError( $zitadelResult )
            ) ;

            return $this->emailChangeError
            (
                HttpStatusCode::BAD_GATEWAY ,
                ApiReason::ZITADEL_SYNC_FAILED ,
                'Identity provider refused the email update' . $this->formatZitadelError( $zitadelResult )
            ) ;
        }

        $this->cancelPendingInvitationForUser( $userKey ) ;

        // Best-effort username alignment — same trade-off as the
        // standard confirm path. A drift here leaves the login key
        // pointing at the previous address but the email itself is
        // correctly active on Zitadel ; the user can still sign in
        // through the new password-reset flow. setUsername() returns a
        // structured result instead of throwing, so the outcome must be
        // inspected explicitly — a bare try/catch here would silently
        // swallow a rejected call.
        try
        {
            $usernameResult = $this->zitadelClient?->setUsername( $identifier , $newEmail ) ?? [] ;

            if( !( $usernameResult[ ZitadelOutput::SUCCESS ] ?? false ) )
            {
                $this->logger?->warning
                (
                    "EmailChange/direct: username alignment failed for user $userKey"
                    . $this->formatZitadelError( $usernameResult )
                ) ;
            }
        }
        catch( Throwable $e )
        {
            $this->logger?->warning
            (
                "EmailChange/direct: username alignment failed for user $userKey: " . $e->getMessage()
            ) ;
        }

        $now = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;

        // Defensive clear of every pending* column. In practice an
        // inactive user has none of these set, but the wipe shields
        // against any inherited state from a prior aborted change.
        $this->usersModel?->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $userKey ,
            Arango::DOC   =>
            [
                Schema::EMAIL                       => $newEmail ,
                User::PENDING_EMAIL                 => null ,
                User::PENDING_EMAIL_SINCE           => null ,
                User::PENDING_EMAIL_CODE_HASH       => null ,
                User::PENDING_EMAIL_CODE_EXPIRES_AT => null ,
                Schema::MODIFIED                    => $now ,
            ] ,
        ]) ;

        $this->emailChangeAlerter?->onChanged( $user , $newEmail ) ;

        $refetched = $this->resolveUserByKey( $userKey ) ?? $user ;

        return [ EmailChangeResult::OK => true , EmailChangeResult::USER => $refetched ] ;
    }

    /**
     * Substitutes `{userId}`, `{code}` and `{email}` into
     * {@see $changeEmailVerifyUrl}. Returns an empty string when the
     * verify URL is not configured — callers are expected to skip
     * inserting the link in the mail body in that case.
     */
    private function buildVerifyLink( string $userId , string $code , string $email ) :string
    {
        if( $this->changeEmailVerifyUrl === '' )
        {
            return '' ;
        }

        return strtr
        (
            $this->changeEmailVerifyUrl ,
            [
                '{userId}' => rawurlencode( $userId ) ,
                '{code}'   => rawurlencode( $code   ) ,
                '{email}'  => rawurlencode( $email  ) ,
            ]
        ) ;
    }

    /**
     * Soft-cancels the user's pending invitations (if any) ahead of a
     * direct email change, then marks the user's own invitation status
     * cancelled. Best-effort : a failure here does not abort the email
     * change — the email is the primary outcome, the invitation rows are
     * bookkeeping.
     *
     * The invitations themselves go through {@see InvitationsModelTrait::cancelPendingInvitations()}.
     * The user document is marked **only when at least one invitation was cancelled** :
     * a user with nothing pending — invitation already accepted or expired, or an account created without one —
     * keeps its invitation status.
     *
     * @param string $userKey
     *
     * @return void
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     */
    private function cancelPendingInvitationForUser( string $userKey ) :void
    {
        if( !$this->usersModel || $userKey === '' )
        {
            return ;
        }

        if( $this->cancelPendingInvitations( $userKey ) === 0 )
        {
            return ;
        }

        try
        {
            $this->usersModel->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $userKey ,
                Arango::DOC   =>
                [
                    User::INVITATION_STATUS => InvitationStatus::CANCELLED ,
                    Schema::MODIFIED        => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
                ] ,
            ]) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning
            (
                "EmailChange/direct: failed to mark the invitation status of user $userKey as cancelled: " . $e->getMessage()
            ) ;
        }
    }

    /**
     * Has Zitadel verify the code, then swaps the address of the account. Runs while the account is reserved.
     *
     * @param object $user   The account, as {@see findEmailChange()} read it.
     * @param string $userId The Zitadel identifier.
     * @param string $code   The code of the link.
     *
     * @return array<string,mixed>
     *
     * @throws Throwable
     */
    private function completeEmailChange( object $user , string $userId , string $code ) :array
    {
        $newEmail = (string) ( $user->{ User::PENDING_EMAIL } ?? '' ) ;
        $oldEmail = (string) ( $user->{ Schema::EMAIL       } ?? '' ) ;
        $userKey  = (string) ( $user->{ Schema::_KEY        } ?? '' ) ;

        $verifyResult = $this->zitadelClient?->verifyEmail( $userId , $code ) ?? [] ;

        if( !( $verifyResult[ ZitadelOutput::SUCCESS ] ?? false ) )
        {
            // Discriminate "code rejected by Zitadel" (likely already
            // handled by our own hash check, but Zitadel may have
            // expired it server-side faster) from a transport / 5xx.
            $status = (int) ( $verifyResult[ ZitadelOutput::STATUS ] ?? 0 ) ;

            $this->logger?->warning( "EmailChange/confirm rejected: Zitadel verifyEmail failed for user $userKey" . $this->formatZitadelError( $verifyResult ) ) ;

            if( $status >= 400 && $status < 500 )
            {
                return $this->emailChangeError( HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE , 'Invalid or expired code' ) ;
            }

            return $this->emailChangeError
            (
                HttpStatusCode::BAD_GATEWAY ,
                ApiReason::ZITADEL_VERIFY_FAILED ,
                'Identity provider could not verify the email' . $this->formatZitadelError( $verifyResult )
            ) ;
        }

        // Best-effort username alignment — failure here would leave the
        // login key pointing at the previous address, which is wrong but
        // not catastrophic (Zitadel still routes the email correctly).
        // We log a warning rather than fail the whole confirm, because
        // the user's primary expectation is « my new email is active
        // now ». setUsername() returns a structured result instead of
        // throwing, so the outcome must be inspected explicitly — a
        // bare try/catch here would silently swallow a rejected call.
        try
        {
            $usernameResult = $this->zitadelClient?->setUsername( $userId , $newEmail ) ?? [] ;

            if( !( $usernameResult[ ZitadelOutput::SUCCESS ] ?? false ) )
            {
                $this->logger?->warning
                (
                    "Username alignment failed after email confirm for user $userKey"
                    . $this->formatZitadelError( $usernameResult )
                ) ;
            }
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Username alignment failed after email confirm for user $userKey: " . $e->getMessage() ) ;
        }

        $now = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;

        $this->usersModel?->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $userKey ,
            Arango::DOC   =>
            [
                Schema::EMAIL                         => $newEmail ,
                User::PENDING_EMAIL                 => null ,
                User::PENDING_EMAIL_SINCE           => null ,
                User::PENDING_EMAIL_CODE_HASH       => null ,
                User::PENDING_EMAIL_CODE_EXPIRES_AT => null ,
                Schema::MODIFIED                    => $now ,
            ] ,
        ]) ;

        $this->sendChangeConfirmedEmail( $user , $oldEmail , $newEmail ) ;

        $refetched = $this->resolveUserByKey( $userKey ) ?? $user ;

        return [ EmailChangeResult::OK => true , EmailChangeResult::USER => $refetched ] ;
    }

    /**
     * Builds the uniform error shape returned by every protected flow
     * method ({@see applyEmailChange()}, {@see confirmEmailChange()},
     * {@see cancelEmailChange()}). The shape is consumed by
     * {@see emailChangeFail()} on the controller side.
     */
    private function emailChangeError( int $status , ?string $reason , string $details ) :array
    {
        return
        [
            EmailChangeResult::OK => false ,
            Output::STATUS        => $status ,
            Output::REASON        => $reason ,
            Output::DETAILS       => $details ,
        ] ;
    }

    /**
     * Extracts the `verificationCode` field from a Zitadel response
     * body. Tolerates both object (`stdClass`) and array decoding —
     * the Zitadel client may return either depending on the request
     * path. Returns `null` when the field is missing or empty.
     */
    private function extractVerificationCode( array $zitadelResult ) :?string
    {
        $body = $zitadelResult[ ZitadelOutput::BODY ] ?? null ;

        if( is_object( $body ) )
        {
            $code = $body->{ Zitadel::VERIFICATION_CODE } ?? null ;

            return is_string( $code ) && $code !== '' ? $code : null ;
        }

        if( is_array( $body ) )
        {
            $code = $body[ Zitadel::VERIFICATION_CODE ] ?? null ;

            return is_string( $code ) && $code !== '' ? $code : null ;
        }

        return null ;
    }

    /**
     * Finds the account whose pending change waits for this code, or `null`.
     *
     * The cause of a refusal goes to the log, never to the caller.
     *
     * @param string $userId The Zitadel identifier.
     * @param string $code   The code of the link.
     *
     * @return object|null
     *
     * @throws Throwable
     */
    private function findEmailChange( string $userId , string $code ) :?object
    {
        $user = $this->resolveUserByIdentifier( $userId ) ;

        if( !$user )
        {
            // Opaque to caller — but log the real cause server-side
            // for diagnostics. Same applies to every branch below.
            $this->logger?->warning( "EmailChange/confirm rejected: no user resolved for identifier=$userId" ) ;
            return null ;
        }

        $storedHash = (string) ( $user->{ User::PENDING_EMAIL_CODE_HASH       } ?? '' ) ;
        $expiresAt  = (string) ( $user->{ User::PENDING_EMAIL_CODE_EXPIRES_AT } ?? '' ) ;
        $newEmail   = (string) ( $user->{ User::PENDING_EMAIL                 } ?? '' ) ;
        $userKey    = (string) ( $user->{ Schema::_KEY                        } ?? '' ) ;

        if( $storedHash === '' || $expiresAt === '' || $newEmail === '' || $userKey === '' )
        {
            $this->logger?->warning( "EmailChange/confirm rejected: missing pending state on user $userKey (hashLen=" . strlen( $storedHash ) . ", expiresAt='$expiresAt', pendingLen=" . strlen( $newEmail ) . ')' ) ;
            return null ;
        }

        if( !hash_equals( $storedHash , $this->hashCode( $code ) ) )
        {
            $this->logger?->warning( "EmailChange/confirm rejected: hash mismatch on user $userKey" ) ;
            return null ;
        }

        if( $this->isCodeExpired( $expiresAt ) )
        {
            $this->logger?->warning( "EmailChange/confirm rejected: code expired on user $userKey (expiresAt=$expiresAt)" ) ;
            return null ;
        }

        return $user ;
    }

    /**
     * Renders an ISO 8601 timestamp as a human-readable French date
     * suitable for an email body — e.g. `4 mai 2026 à 14:32`.
     *
     * Relies on `ext-intl` (declared as required in composer.json)
     * for proper localisation (month names, separator). Falls back to
     * the raw ISO string only when the timestamp itself cannot be
     * parsed — never on a missing extension.
     */
    private function formatDateForMail( string $iso8601 ) :string
    {
        $timestamp = strtotime( $iso8601 ) ;

        if( $timestamp === false )
        {
            return $iso8601 ;
        }

        $formatter = new IntlDateFormatter
        (
            'fr_FR' ,
            IntlDateFormatter::LONG ,
            IntlDateFormatter::SHORT
        ) ;

        $formatted = $formatter->format( $timestamp ) ;

        return is_string( $formatted ) ? $formatted : $iso8601 ;
    }

    /**
     * Formats a Zitadel response into a parenthesised suffix suitable
     * for appending to a log line or an error `details` field —
     * e.g. ` (status 409 — User already exists)`. Returns an empty
     * string when the response carries neither a status nor an error
     * message.
     */
    private function formatZitadelError( array $zitadelResult ) :string
    {
        $status = $zitadelResult[ ZitadelOutput::STATUS ] ?? null ;
        $error  = $zitadelResult[ ZitadelOutput::ERROR  ] ?? null ;

        if( $status === null && $error === null )
        {
            return '' ;
        }

        return ' (status ' . ( $status ?? '?' ) . ( $error ? ' — ' . $error : '' ) . ')' ;
    }

    private function hashCode( string $code ) :string
    {
        return hash( HashAlgorithm::SHA256 , $code ) ;
    }

    private function isCodeExpired( string $expiresAt ) :bool
    {
        $expires = strtotime( $expiresAt ) ;

        return $expires === false || $expires < time() ;
    }

    /**
     * Returns `true` when `$email` is already claimed by another user
     * — either as their active address or as a pending one. The
     * `$exceptUserKey` parameter excludes the user currently
     * initiating the change (so a re-request to the same pending
     * address remains valid).
     *
     * Two lookups instead of one because the unique sparse indexes are
     * keyed on `email` and `pendingEmail` separately. Neither is a
     * hot path — the email-change request endpoint is rate-limited
     * upstream — and the cost is dwarfed by the Zitadel round-trip
     * that follows.
     *
     * On any internal lookup failure we conservatively return `false`
     * rather than blocking the change : the unique index will surface
     * a hard error at write time if a real collision exists.
     */
    private function isEmailAlreadyUsed( string $email , string $exceptUserKey ) :bool
    {
        if( !$this->usersModel )
        {
            return false ;
        }

        try
        {
            // Two queries (active email + pending email) — neither hot
            // path, the unique sparse index on users.email already
            // shields us at insert/update time. This is mostly to
            // produce a clean 409 instead of a raw constraint error.
            $byActive = $this->usersModel->get
            ([
                Arango::KEY   => Schema::EMAIL ,
                Arango::VALUE => $email ,
            ]) ;

            if( $byActive && (string) ( $byActive->{ Schema::_KEY } ?? '' ) !== $exceptUserKey )
            {
                return true ;
            }

            $byPending = $this->usersModel->get
            ([
                Arango::KEY   => User::PENDING_EMAIL ,
                Arango::VALUE => $email ,
            ]) ;

            if( $byPending && (string) ( $byPending->{ Schema::_KEY } ?? '' ) !== $exceptUserKey )
            {
                return true ;
            }
        }
        catch( Throwable )
        {
            // Conservative: on lookup failure, do NOT block the user.
            // The unique index will surface a hard error if there
            // really is a collision.
            return false ;
        }

        return false ;
    }

    /**
     * Asks Zitadel for a code, keeps its hash and mails the link. Runs while the account is reserved.
     *
     * @param string $userKey
     * @param string $newEmail The address, trimmed and in lowercase.
     *
     * @return array<string,mixed>
     *
     * @throws Throwable
     */
    private function requestEmailChange( string $userKey , string $newEmail ) :array
    {
        $user = $this->resolveUserByKey( $userKey ) ;

        if( !$user )
        {
            return $this->emailChangeError( HttpStatusCode::NOT_FOUND , null , 'User not found' ) ;
        }

        if( strtolower( (string) ( $user->{ Schema::EMAIL } ?? '' ) ) === $newEmail )
        {
            return empty( $user->{ User::PENDING_EMAIL } ?? null )
                 ? [ EmailChangeResult::OK => true , EmailChangeResult::USER => $user ]
                 : $this->rollBackEmailChange( $user , $userKey ) ;
        }

        // Uniqueness check across the whole user collection (active or
        // pending). Reuses the same constraint enforced at creation by
        // the unique sparse index on users.email.
        if( $this->isEmailAlreadyUsed( $newEmail , (string) ( $user->{ Schema::_KEY } ?? '' ) ) )
        {
            return $this->emailChangeError( HttpStatusCode::CONFLICT , ApiReason::EMAIL_ALREADY_USED , 'This email address is already used by another account.' ) ;
        }

        $identifier = (string) ( $user->{ Schema::IDENTIFIER } ?? '' ) ;

        if( $identifier === '' )
        {
            // Legacy / synthetic users created before the Zitadel sync
            // landed cannot be migrated through this flow — they have no
            // counterpart on the OIDC side to drive the verification.
            return $this->emailChangeError( HttpStatusCode::CONFLICT , null , 'User has no Zitadel identifier — email change cannot be initiated.' ) ;
        }

        // Branch on the user's lifecycle state. An inactive user (one
        // that has never logged in) has no session, no password and no
        // validated identity — there is nothing for the verification
        // mail to protect against, and the « old » address is
        // potentially a typo in the first place. Admins go through a
        // direct change instead, with the new address marked verified
        // immediately on Zitadel.
        if( ( $user->{ User::ACTIVATED } ?? false ) !== true )
        {
            return $this->applyDirectEmailChange( $user , $userKey , $identifier , $newEmail ) ;
        }

        $zitadelResult = $this->zitadelClient?->setEmail( $identifier , $newEmail ) ?? [] ;

        if( !( $zitadelResult[ ZitadelOutput::SUCCESS ] ?? false ) )
        {
            return $this->emailChangeError
            (
                HttpStatusCode::BAD_GATEWAY ,
                ApiReason::ZITADEL_SYNC_FAILED ,
                'Identity provider refused the email update' . $this->formatZitadelError( $zitadelResult )
            ) ;
        }

        $code = $this->extractVerificationCode( $zitadelResult ) ;

        if( $code === null )
        {
            return $this->emailChangeError( HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_SYNC_FAILED , 'Identity provider did not return a verification code' ) ;
        }

        $now       = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
        $expiresAt = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + ( $this->changeEmailExpirationHours * 3600 ) ) ;

        $this->usersModel?->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $userKey ,
            Arango::DOC   =>
            [
                User::PENDING_EMAIL                 => $newEmail ,
                User::PENDING_EMAIL_SINCE           => $now ,
                User::PENDING_EMAIL_CODE_HASH       => $this->hashCode( $code ) ,
                User::PENDING_EMAIL_CODE_EXPIRES_AT => $expiresAt ,
                Schema::MODIFIED                    => $now ,
            ] ,
        ]) ;

        $this->sendChangeRequestEmail( $user , $newEmail , $code , $expiresAt ) ;

        // Security : also notify the OLD address that a change has been
        // requested. Gives the legitimate user a window to spot a
        // hijacked-session attack and cancel via DELETE /me/email/pending
        // BEFORE the attacker can click the verification link. Standard
        // pattern (GitHub, Stripe, Auth0). Best-effort — a failure here
        // does not roll back the change request.
        $this->sendChangeRequestedNoticeEmail( $user , $newEmail , $now , $expiresAt ) ;

        $this->emailChangeAlerter?->onRequested( $user , $newEmail , $expiresAt ) ;

        $refetched = $this->resolveUserByKey( $userKey ) ?? $user ;

        return [ EmailChangeResult::OK => true , EmailChangeResult::USER => $refetched ] ;
    }

    /**
     * Runs a phase of the flow alone on the account, or refuses it.
     *
     * @param string                          $userKey
     * @param callable(): array<string,mixed> $phase
     *
     * @return array<string,mixed>
     *
     * @throws Throwable
     */
    private function reservedEmailChange( string $userKey , callable $phase ) :array
    {
        return $this->whileAccountReserved
        (
            $userKey ,
            $phase ,
            fn() :array => $this->emailChangeError( HttpStatusCode::CONFLICT , ApiReason::ACCOUNT_BUSY , 'Another request is running on this account.' )
        ) ;
    }

    /**
     * @param string $identifier
     *
     * @return object|null
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function resolveUserByIdentifier( string $identifier ) :?object
    {
        if( !$this->usersModel || $identifier === '' )
        {
            return null ;
        }

        // SKIN=internal is required so the projection includes
        // `pendingEmailCodeHash` — the field is server-only and
        // hidden from every other skin. The HTTP layer cannot
        // request this skin (not in the controller's Arango::SKINS
        // list), so the hash never reaches the wire. See the
        // invariant on Skin::INTERNAL.
        return $this->usersModel->get
        ([
            Arango::KEY   => Schema::IDENTIFIER ,
            Arango::VALUE => $identifier ,
            Arango::SKIN  => Skin::INTERNAL ,
        ]) ;
    }

    /**
     * @param string $userKey
     * @return object|null
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function resolveUserByKey(string $userKey ) :?object
    {
        if( !$this->usersModel || $userKey === '' )
        {
            return null ;
        }

        return $this->usersModel->get
        ([
            Arango::VALUE => $userKey ,
        ]) ;
    }

    /**
     * Gives Zitadel the current address back, then clears the pending change. Runs while the account is reserved.
     *
     * @param object $user
     * @param string $userKey
     *
     * @return array<string,mixed>
     *
     * @throws Throwable
     */
    private function rollBackEmailChange( object $user , string $userKey ) :array
    {
        if( empty( $user->{ User::PENDING_EMAIL } ?? null ) )
        {
            // Nothing to cancel — return success with the current state.
            return [ EmailChangeResult::OK => true , EmailChangeResult::USER => $user ] ;
        }

        $identifier  = (string) ( $user->{ Schema::IDENTIFIER } ?? '' ) ;
        $currentEmail = strtolower( (string) ( $user->{ Schema::EMAIL } ?? '' ) ) ;

        if( $identifier !== '' && $currentEmail !== '' && $this->zitadelClient === null )
        {
            return $this->emailChangeError
            (
                HttpStatusCode::SERVICE_UNAVAILABLE ,
                ApiReason::ZITADEL_NOT_CONFIGURED ,
                'Zitadel client is not configured'
            ) ;
        }

        if( $identifier !== '' && $currentEmail !== '' && $this->zitadelClient !== null )
        {
            // Roll Zitadel back to the current address. We send a
            // plain `email.email` payload without a `verification`
            // discriminator — Zitadel keeps the existing verified
            // state on the address since it has not changed, and the
            // outstanding code is invalidated server-side.
            try
            {
                $rollback = $this->zitadelClient->setEmail( $identifier , $currentEmail ) ;

                if( !( $rollback[ ZitadelOutput::SUCCESS ] ?? false ) )
                {
                    return $this->emailChangeError
                    (
                        HttpStatusCode::BAD_GATEWAY ,
                        ApiReason::ZITADEL_ROLLBACK_FAILED ,
                        'Identity provider refused the rollback' . $this->formatZitadelError( $rollback )
                    ) ;
                }
            }
            catch( Throwable $e )
            {
                return $this->emailChangeError( HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_ROLLBACK_FAILED , $e->getMessage() ) ;
            }
        }

        $now = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;

        $this->usersModel?->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $userKey ,
            Arango::DOC   =>
            [
                User::PENDING_EMAIL                 => null ,
                User::PENDING_EMAIL_SINCE           => null ,
                User::PENDING_EMAIL_CODE_HASH       => null ,
                User::PENDING_EMAIL_CODE_EXPIRES_AT => null ,
                Schema::MODIFIED                    => $now ,
            ] ,
        ]) ;

        $refetched = $this->resolveUserByKey( $userKey ) ?? $user ;

        return [ EmailChangeResult::OK => true , EmailChangeResult::USER => $refetched ] ;
    }

    /**
     * Sends the audit mail to the OLD address after the user confirms
     * the new one. Best-effort : a failure here does not roll back
     * the swap on Arango or Zitadel — the user's primary expectation
     * is that the new address is now active.
     */
    private function sendChangeConfirmedEmail( object $user , string $oldEmail , string $newEmail ) :bool
    {
        if( !$this->mailer || $oldEmail === '' )
        {
            return false ;
        }

        try
        {
            $this->mailer->sendTemplate
            (
                to        : $oldEmail ,
                subject   : self::CHANGE_EMAIL_CONFIRMED_SUBJECT ,
                template  : self::CHANGE_EMAIL_CONFIRMED_TEMPLATE ,
                variables :
                [
                    MailVariable::FIRST_NAME    => trim( (string) ( $user->{ Schema::GIVEN_NAME } ?? '' ) ) ,
                    MailVariable::OLD_EMAIL     => $oldEmail ,
                    MailVariable::NEW_EMAIL     => $newEmail ,
                    MailVariable::CHANGED_AT    => $this->formatDateForMail( gmdate( Iso8601Format::DATE_TIME_ZULU ) ) ,
                    MailVariable::COMPANY_NAME  => $this->changeEmailCompanyName ,
                    MailVariable::LOGO_URL      => $this->changeEmailLogoUrl ,
                    MailVariable::SUPPORT_EMAIL => $this->changeEmailSupportEmail ,
                ] ,
                toName : trim( ( $user->{ Schema::GIVEN_NAME } ?? '' ) . ' ' . ( $user->{ Schema::FAMILY_NAME } ?? '' ) ) ?: null
            ) ;

            return true ;
        }
        catch( TransportExceptionInterface $e )
        {
            $this->logger?->warning( 'Email-change confirmed mail dispatch failed: ' . maskEmailsIn( $e->getMessage() ) ) ;
            return false ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( 'Email-change confirmed mail unexpected failure: ' . maskEmailsIn( $e->getMessage() ) ) ;
            return false ;
        }
    }

    /**
     * Sends the verification-code mail to the NEW address at request
     * time. Best-effort : a transport or template failure is logged
     * as a warning and the controller still returns 200 with the
     * pending state visible — the operator can retry by cancelling +
     * re-requesting once the template ships.
     */
    private function sendChangeRequestEmail( object $user , string $newEmail , string $code , string $expiresAt ) :bool
    {
        if( !$this->mailer )
        {
            return false ;
        }

        $userId = (string) ( $user->{ Schema::IDENTIFIER } ?? '' ) ;
        $link   = $this->buildVerifyLink( $userId , $code , $newEmail ) ;

        try
        {
            $this->mailer->sendTemplate
            (
                to        : $newEmail ,
                subject   : self::CHANGE_EMAIL_REQUEST_SUBJECT ,
                template  : self::CHANGE_EMAIL_REQUEST_TEMPLATE ,
                variables :
                [
                    MailVariable::FIRST_NAME    => trim( (string) ( $user->{ Schema::GIVEN_NAME } ?? '' ) ) ,
                    MailVariable::NEW_EMAIL     => $newEmail ,
                    MailVariable::VERIFY_LINK   => $link ,
                    MailVariable::EXPIRES_AT    => $this->formatDateForMail( $expiresAt ) ,
                    MailVariable::COMPANY_NAME  => $this->changeEmailCompanyName ,
                    MailVariable::LOGO_URL      => $this->changeEmailLogoUrl ,
                    MailVariable::SUPPORT_EMAIL => $this->changeEmailSupportEmail ,
                ] ,
                toName : trim( ( $user->{ Schema::GIVEN_NAME } ?? '' ) . ' ' . ( $user->{ Schema::FAMILY_NAME } ?? '' ) ) ?: null
            ) ;

            return true ;
        }
        catch( TransportExceptionInterface $e )
        {
            $this->logger?->warning( 'Email-change request mail dispatch failed: ' . maskEmailsIn( $e->getMessage() ) ) ;
            return false ;
        }
        catch( Throwable $e )
        {
            // Tolerate template-not-found and similar early-stage
            // failures so the controller still returns 200 with the
            // pending state visible — the operator can retry by
            // cancelling + re-requesting once the template ships.
            $this->logger?->warning( 'Email-change request mail unexpected failure: ' . maskEmailsIn( $e->getMessage() ) ) ;
            return false ;
        }
    }

    /**
     * Sends the security notice mail to the OLD address at request
     * time — gives the legitimate user a chance to detect a
     * hijacked-session attack BEFORE the attacker can click the
     * confirmation link sent to the new address.
     *
     * Best-effort : a failure here does not roll back the change
     * request — the legitimate user still has the option to cancel
     * via DELETE /me/email/pending from their authenticated profile.
     *
     * @param object $user        The hydrated user (carries old email + names).
     * @param string $newEmail    The new address requested.
     * @param string $requestedAt ISO 8601 timestamp of the request.
     * @param string $expiresAt   ISO 8601 timestamp of the verification code expiry.
     */
    private function sendChangeRequestedNoticeEmail( object $user , string $newEmail , string $requestedAt , string $expiresAt ) :bool
    {
        if( !$this->mailer )
        {
            return false ;
        }

        $oldEmail = (string) ( $user->{ Schema::EMAIL } ?? '' ) ;

        if( $oldEmail === '' )
        {
            // Legacy / synthetic user without a primary email — nothing
            // to alert. Should not happen in practice (POST /me/email
            // already requires an existing email), but defensive.
            return false ;
        }

        try
        {
            $this->mailer->sendTemplate
            (
                to        : $oldEmail ,
                subject   : self::CHANGE_EMAIL_REQUESTED_NOTICE_SUBJECT ,
                template  : self::CHANGE_EMAIL_REQUESTED_NOTICE_TEMPLATE ,
                variables :
                [
                    MailVariable::FIRST_NAME    => trim( (string) ( $user->{ Schema::GIVEN_NAME } ?? '' ) ) ,
                    MailVariable::OLD_EMAIL     => $oldEmail ,
                    MailVariable::NEW_EMAIL     => $newEmail ,
                    MailVariable::REQUESTED_AT  => $this->formatDateForMail( $requestedAt ) ,
                    MailVariable::EXPIRES_AT    => $this->formatDateForMail( $expiresAt ) ,
                    MailVariable::COMPANY_NAME  => $this->changeEmailCompanyName ,
                    MailVariable::LOGO_URL      => $this->changeEmailLogoUrl ,
                    MailVariable::SUPPORT_EMAIL => $this->changeEmailSupportEmail ,
                ] ,
                toName : trim( ( $user->{ Schema::GIVEN_NAME } ?? '' ) . ' ' . ( $user->{ Schema::FAMILY_NAME } ?? '' ) ) ?: null
            ) ;

            return true ;
        }
        catch( TransportExceptionInterface $e )
        {
            $this->logger?->warning( 'Email-change requested-notice mail dispatch failed: ' . maskEmailsIn( $e->getMessage() ) ) ;
            return false ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( 'Email-change requested-notice mail unexpected failure: ' . maskEmailsIn( $e->getMessage() ) ) ;
            return false ;
        }
    }
}
