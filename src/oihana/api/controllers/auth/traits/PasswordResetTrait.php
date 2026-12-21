<?php

namespace oihana\api\controllers\auth\traits;

use Throwable;

use DI\Container;

use oihana\api\controllers\auth\enums\PasswordResetSummary;
use oihana\api\enums\Config;
use oihana\api\mail\enums\MailVariable;
use oihana\api\mail\traits\MailerTrait;
use oihana\arango\auth\traits\models\PasswordResetsModelTrait;
use oihana\arango\enums\Arango;

use oihana\enums\HashAlgorithm;
use oihana\zitadel\traits\ZitadelClientTrait;

use org\schema\constants\Schema;
use org\iso\Iso8601Format;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

use xyz\oihana\schema\auth\PasswordReset;

use function oihana\api\mail\helpers\maskEmailsIn;

/**
 * Shared password-reset orchestration used by the three reset controllers
 * ({@see \oihana\api\controllers\auth\MePasswordResetController},
 *  {@see \oihana\api\controllers\auth\UsersPasswordResetController},
 *  {@see \oihana\api\controllers\auth\PublicPasswordResetController}).
 *
 * Custom flow (P1) — no Zitadel email, no Zitadel UI:
 *
 * 1. Ask Zitadel to issue a one-time verification code via
 *    {@see ZitadelClient::requestPasswordResetCode()}. Zitadel returns the
 *    clear code to the API and does NOT send any email.
 * 2. Hash the code (SHA-256), persist a `password_resets` document with
 *    status `pending`, `endTime` = now + TTL, target user, audit fields.
 * 3. Build a custom URL of the form
 *    `<acceptUrl>?token=<clearCode>` pointing to the API's accept route,
 *    which redirects the user to the NextJS confirmation page.
 * 4. Send the custom MJML email containing that link.
 * 5. Optionally revoke every active session of the target user (opt-in
 *    via the `$revokeSessions` argument of
 *    {@see self::performPasswordReset()}). **All three current callers
 *    opt out** (`revokeSessions: false`): session revocation is fully
 *    delegated to the confirmation controller (commit A4), which revokes
 *    sessions inline at the moment of the actual password change. The
 *    Zitadel `user.human.password.changed` webhook remains active as a
 *    safety net for changes happening through other channels (admin via
 *    Zitadel console, direct Zitadel API call, etc.).
 *
 * Steps 2-4 are best-effort: a failure on email dispatch does NOT roll
 * back the code generation or the persistence. Each failure is logged
 * via the controller's PSR-3 logger and surfaced in the returned
 * counters.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait PasswordResetTrait
{
    use MailerTrait              ,
        PasswordResetsModelTrait ,
        SessionsRevokerTrait     , // brings SessionsModelTrait + revokeActiveSessions
        ZitadelClientTrait       ;

    /**
     * Initialization keys (also re-exposed as public constants on each
     * consumer class — trait-name access is forbidden in PHP 8.2+).
     */
    public const string EMAIL_CONFIG = 'emailConfig' ;

    /**
     * Initialization key for the `[passwordReset]` config section
     * ({@see self::passwordResetConfig}).
     */
    public const string PASSWORD_RESET_CONFIG = 'passwordResetConfig' ;

    /**
     * Default email subject used by the reset-request template.
     */
    public const string RESET_EMAIL_SUBJECT  = 'Réinitialisation de mot de passe' ;

    /**
     * Name of the MJML template (looked up without extension by the renderer).
     */
    public const string RESET_EMAIL_TEMPLATE = 'password-reset-request' ;

    /**
     * Default TTL (seconds) applied to a password-reset code when no
     * `[passwordReset].ttlSeconds` is configured. 1 hour.
     */
    public const int DEFAULT_TTL_SECONDS = 3600 ;

    protected string $resetLogoUrl      = '' ;
    protected string $resetCompanyName  = '' ;
    protected string $resetSupportEmail = '' ;

    /**
     * Resolved `[passwordReset]` config: { ttlSeconds:int, confirmUrl:string }.
     *
     * @var array<string,mixed>
     */
    protected array $passwordResetConfig = [] ;

    /**
     * Initialises the trait state. Meant to be called from the consumer's
     * constructor, typically right after the parent constructor.
     *
     * @param array          $init      Accepts:
     *                                  - {@see self::ZITADEL_CLIENT}         (service id or instance)
     *                                  - {@see self::MAILER}                 (service id or instance)
     *                                  - {@see self::SESSIONS_MODEL}         (service id or instance)
     *                                  - {@see self::PASSWORD_RESETS_MODEL}  (service id or instance)
     *                                  - {@see self::EMAIL_CONFIG}           (array with logoUrl / companyName / supportEmail)
     *                                  - {@see self::PASSWORD_RESET_CONFIG}  (array with ttlSeconds / confirmUrl)
     * @param Container|null $container The DI container used to resolve
     *                                  service ids when the init values
     *                                  are strings rather than instances.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializePasswordReset( array $init , ?Container $container ) :void
    {
        $this->initializeMailer             ( $init , $container ) ;
        $this->initializePasswordResetsModel( $init , $container ) ;
        $this->initializeSessionsModel      ( $init , $container ) ;
        $this->initializeZitadelClient      ( $init , $container ) ;

        $emailConfig = $init[ self::EMAIL_CONFIG ] ?? [] ;

        $this->resetLogoUrl      = (string) ( $emailConfig[ Config::LOGO_URL      ] ?? '' ) ;
        $this->resetCompanyName  = (string) ( $emailConfig[ Config::COMPANY_NAME  ] ?? '' ) ;
        $this->resetSupportEmail = (string) ( $emailConfig[ Config::SUPPORT_EMAIL ] ?? '' ) ;

        $this->passwordResetConfig = is_array( $init[ self::PASSWORD_RESET_CONFIG ] ?? null )
                                   ? $init[ self::PASSWORD_RESET_CONFIG ]
                                   : [] ;
    }

    /**
     * Executes the full reset flow for a resolved user.
     *
     * @param object $user            A hydrated User document with at
     *                                least `_key`, `identifier` (Zitadel
     *                                sub), and `email`.
     * @param bool   $revokeSessions  When true (default), every active
     *                                session of the user is soft-cancelled
     *                                immediately. **No current caller
     *                                uses this** — all three controllers
     *                                opt out (`false`) and defer revocation
     *                                to the confirmation controller (the
     *                                actual SET, commit A4). The opt-in
     *                                is preserved on the signature for
     *                                future explicit force-kick variants.
     *                                See class docblock.
     *
     * @return array{ zitadel:bool, sessionsRevoked:int, emailSent:bool }
     *               A summary of what actually happened. Suitable for the
     *               public endpoint's audit log. `sessionsRevoked` is
     *               always 0 when `$revokeSessions` is false.
     */
    protected function performPasswordReset( object $user , bool $revokeSessions = true ) :array
    {
        $summary =
        [
            PasswordResetSummary::ZITADEL          => false ,
            PasswordResetSummary::SESSIONS_REVOKED => 0 ,
            PasswordResetSummary::EMAIL_SENT       => false ,
        ] ;

        $identifier = $user->identifier ?? null ;
        $userKey    = $user->_key       ?? null ;
        $email      = $user->email      ?? null ;

        if( !$identifier || !$userKey || !$email )
        {
            return $summary ;
        }

        // Step 1 — Ask Zitadel for a one-time verification code (no email).
        $clearCode = null ;

        if( $this->zitadelClient )
        {
            try
            {
                $clearCode = $this->zitadelClient->requestPasswordResetCode( (string) $identifier ) ;
            }
            catch( Throwable $e )
            {
                $this->logger?->warning( "Zitadel requestPasswordResetCode failed for user $userKey: " . $e->getMessage() ) ;
            }
        }

        $summary[ PasswordResetSummary::ZITADEL ] = ( $clearCode !== null && $clearCode !== '' ) ;

        if( !$summary[ PasswordResetSummary::ZITADEL ] )
        {
            // Zitadel KO: bail out before persisting anything or sending mail.
            return $summary ;
        }

        // Step 2 — Persist the password_resets record.
        $this->persistPasswordReset( (string) $userKey , (string) $email , $clearCode ) ;

        // Step 3 — Build the public URL the user will click in their email.
        $resetUrl = $this->buildResetUrl( $clearCode ) ;

        // Step 4 — Optional inline revocation (opt-in; all current callers opt out).
        if( $revokeSessions )
        {
            $summary[ PasswordResetSummary::SESSIONS_REVOKED ] = $this->revokeActiveSessions( (string) $userKey ) ;
        }

        // Step 5 — Custom MJML email carrying the reset link.
        $summary[ PasswordResetSummary::EMAIL_SENT ] = $this->sendPasswordResetEmail( $user , $resetUrl ) ;

        return $summary ;
    }

    /**
     * Persists a new `pending` password_resets document for the user.
     *
     * Best-effort: a Memcached / Arango failure is logged and silently
     * swallowed so the caller still receives `zitadel: true`. The user
     * will receive a link that fails on the accept route (404 / not_found)
     * — which is the safer outcome compared to crashing the request.
     */
    protected function persistPasswordReset( string $userKey , string $email , string $clearCode ) :void
    {
        if( !$this->passwordResetsModel )
        {
            return ;
        }

        try
        {
            $now     = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
            $endTime = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + $this->resolveTtlSeconds() ) ;

            $this->passwordResetsModel->insert
            ([
                Arango::DOC =>
                [
                    Schema::AGENT              => null , // anonymous / self / admin — not tracked here yet
                    Schema::OBJECT             => $userKey ,
                    Schema::ACTION_STATUS      => PasswordReset::ACTION_STATUS_PENDING ,
                    Schema::START_TIME         => $now ,
                    Schema::END_TIME           => $endTime ,
                    PasswordReset::EMAIL       => $email ,
                    PasswordReset::SENT_AT     => $now ,
                    PasswordReset::TOKEN       => hash( HashAlgorithm::SHA256 , $clearCode ) ,
                    Schema::CREATED            => $now ,
                    Schema::MODIFIED           => $now ,
                ] ,
            ]) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to persist password_reset for user $userKey: " . $e->getMessage() ) ;
        }
    }

    /**
     * Builds the public URL the user clicks in the email. The link targets
     * the NextJS confirm page directly (Variant B architecture, decided
     * 2026-05-11) — the UI then validates the token via
     * `GET /password-reset/validate?token=...` in the background.
     *
     * Expects `[passwordReset].confirmUrl` as a template carrying the
     * `{token}` placeholder. Falls back to a sane default if the config
     * is empty so the dispatch path is exercised in dev environments.
     */
    protected function buildResetUrl( string $clearCode ) :string
    {
        $template = (string) ( $this->passwordResetConfig[ Config::CONFIRM_URL ] ?? '' ) ;

        if( $template === '' )
        {
            return '/password-reset/confirm?token=' . rawurlencode( $clearCode ) ;
        }

        return strtr( $template , [ '{token}' => rawurlencode( $clearCode ) ] ) ;
    }

    // `revokeActiveSessions()` is provided by SessionsRevokerTrait (shared
    // with PasswordResetConfirmController and the password-changed webhook).

    /**
     * Sends the custom "reset requested" email containing the clickable link.
     *
     * @param object $user
     * @param string $resetUrl  The full URL the user clicks to start the
     *                          confirmation flow on the NextJS UI.
     *
     * @return bool True on successful SMTP dispatch, false otherwise.
     */
    protected function sendPasswordResetEmail( object $user , string $resetUrl ) :bool
    {
        if( !$this->mailer )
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
            $firstName       = trim( (string) ( $user->givenName ?? '' ) ) ;
            $expirationHours = (int) ceil( $this->resolveTtlSeconds() / 3600 ) ;

            $this->mailer->sendTemplate
            (
                to        : (string) $email ,
                subject   : self::RESET_EMAIL_SUBJECT ,
                template  : self::RESET_EMAIL_TEMPLATE ,
                variables :
                [
                    MailVariable::FIRST_NAME       => $firstName ,
                    MailVariable::COMPANY_NAME     => $this->resetCompanyName ,
                    MailVariable::LOGO_URL         => $this->resetLogoUrl ,
                    MailVariable::RESET_URL        => $resetUrl ,
                    MailVariable::EXPIRATION_HOURS => $expirationHours ,
                    MailVariable::SUPPORT_EMAIL    => $this->resetSupportEmail ,
                ] ,
                toName : trim( ( $user->givenName ?? '' ) . ' ' . ( $user->familyName ?? '' ) ) ?: null
            ) ;

            return true ;
        }
        catch( TransportExceptionInterface $e )
        {
            $this->logger?->warning( 'Password-reset email dispatch failed: ' . maskEmailsIn( $e->getMessage() ) ) ;
            return false ;
        }
    }

    /**
     * Convenience: stable hash of an email address, used by the public
     * reset audit log to avoid storing plaintext emails on disk.
     */
    protected function hashEmailForAudit( string $email ) :string
    {
        return hash( HashAlgorithm::SHA256 , strtolower( $email ) ) ;
    }

    /**
     * Resolves the effective TTL (seconds) for the password-reset code.
     * Falls back to {@see self::DEFAULT_TTL_SECONDS} when no value is
     * configured.
     */
    private function resolveTtlSeconds() :int
    {
        $ttl = $this->passwordResetConfig[ Config::TTL_SECONDS ] ?? null ;

        if( is_int( $ttl ) && $ttl > 0 )
        {
            return $ttl ;
        }

        if( is_numeric( $ttl ) && (int) $ttl > 0 )
        {
            return (int) $ttl ;
        }

        return self::DEFAULT_TTL_SECONDS ;
    }
}
