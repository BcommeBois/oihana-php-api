<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\PasswordLogField;
use oihana\api\controllers\auth\enums\PasswordLogOutcome;
use oihana\api\controllers\auth\enums\PasswordResetSummary;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\PasswordResetTrait;
use oihana\api\middlewares\ClientIp;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Random\RandomException;
use Throwable;

/**
 * Public "forgot my password" endpoint.
 *
 * Route handled:
 *
 * - **POST /password-reset** — listed in `[auth].passthrough` and rate-limited
 *   via the dedicated `publicAuth` rule (per-IP + per-email counters, see
 *   {@see \oihana\api\middlewares\RateLimit}). Accepts `{ "email": "..." }`
 *   and **always** returns **204 No Content** to prevent user enumeration.
 *
 * When the email matches an existing, already-activated user:
 * {@see PasswordResetTrait::performPasswordReset()} is invoked with
 * `$revokeSessions = false` — Zitadel `requestPasswordResetCode`
 * (one-time code returned to the API, no Zitadel email) → SHA-256
 * persisted in `password_resets` → custom MJML email pointing to the
 * NextJS confirm page. Active sessions are intentionally NOT revoked
 * here: the caller is anonymous and the request is unverified, so
 * honouring it would let any stranger forcibly log out a victim by
 * knowing their email. True session revocation happens later, at the
 * actual SET step ({@see PasswordResetConfirmController}) once the
 * target user clicks the link and picks a new password.
 *
 * When the email does not match any user, a random 200-500 ms sleep is
 * inserted so the response time of the success and failure branches is
 * indistinguishable. Both branches audit the attempt via the PSR-3
 * logger with a SHA-256-hashed email (no plaintext PII written to logs).
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class PublicPasswordResetController extends Controller
{
    use CurrentUserTrait ,
        PasswordResetTrait ;

    /**
     * The event of the line logged for each public request of a reset.
     */
    public const string AUDIT_EVENT = 'password_reset.public' ;

    /**
     * Minimum simulated delay (milliseconds) when the email is not found.
     */
    private const int SIMULATED_DELAY_MIN_MS = 200 ;

    /**
     * Maximum simulated delay (milliseconds) when the email is not found.
     */
    private const int SIMULATED_DELAY_MAX_MS = 500 ;

    /**
     * Creates a new PublicPasswordResetController.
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

        $this->initializeUsersModel    ( $init , $container ) ;
        $this->initializePasswordReset( $init , $container ) ;
    }

    /**
     * Handles POST /password-reset.
     *
     * @param Request|null  $request
     * @param Response|null $response
     *
     * @return mixed Always 204 No Content (even on bad input). The
     *               response carries no body — the reset is a no-op
     *               indistinguishable from success from the caller's
     *               point of view.
     */
    public function post
    (
        ?Request  $request  = null ,
        ?Response $response = null
    )
    :mixed
    {
        $start = microtime( true ) ;

        $body  = $request?->getParsedBody() ?? [] ;
        $email = is_array( $body ) ? (string) ( $body[ Schema::EMAIL ] ?? '' ) : '' ;
        $email = trim( strtolower( $email ) ) ;

        if( $email === '' )
        {
            // No email in body — still audit + 204 (don't leak the shape).
            $this->auditAttempt( $request , '' , false , microtime( true ) - $start , PasswordLogOutcome::MISSING_EMAIL ) ;
            return $this->noContent( $response ) ;
        }

        try
        {
            $user = $this->usersModel?->get
            ([
                Arango::KEY   => Schema::EMAIL ,
                Arango::VALUE => $email ,
            ]) ;

            if( !$user )
            {
                $this->simulateDelay() ;
                $this->auditAttempt( $request , $email , false , microtime( true ) - $start , PasswordLogOutcome::NOT_FOUND ) ;
                return $this->noContent( $response ) ;
            }

            if( ( $user->activated ?? false ) !== true )
            {
                // Not-yet-activated user → password-reset is the wrong flow;
                // stay silent externally, log internally so ops can detect
                // suspicious patterns (someone probing invited accounts).
                $this->simulateDelay() ;
                $this->auditAttempt( $request , $email , true , microtime( true ) - $start , PasswordLogOutcome::USER_NOT_ACTIVATED ) ;
                return $this->noContent( $response ) ;
            }

            // Opt out of session revocation: anonymous caller, unverified request.
            // Sessions are revoked later via the Zitadel password-changed webhook.
            $summary = $this->performPasswordReset( $user , revokeSessions: false ) ;

            $this->auditAttempt
            (
                $request ,
                $email ,
                true ,
                microtime( true ) - $start ,
                $summary[ PasswordResetSummary::ZITADEL ] ? PasswordLogOutcome::OK : PasswordLogOutcome::ZITADEL_REFUSED ,
                $summary
            ) ;

            return $this->noContent( $response ) ;
        }
        catch( Throwable $e )
        {
            // Never leak the exception — still respond 204 to the caller.
            $this->logger?->error( 'Public password-reset flow failed: ' . $e->getMessage() ) ;
            $this->auditAttempt( $request , $email , false , microtime( true ) - $start , PasswordLogOutcome::ERROR ) ;

            return $this->noContent( $response ) ;
        }
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Returns a canonical 204 response with no body.
     */
    private function noContent( ?Response $response ) :mixed
    {
        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
    }

    /**
     * Sleeps a random 200-500 ms so the response time of the "not found"
     * branch matches the typical cost of the successful one. Rough, not
     * a substitute for a proper constant-time flow, but sufficient to
     * defeat casual timing-based user enumeration.
     */
    private function simulateDelay() :void
    {
        try
        {
            $ms = random_int( self::SIMULATED_DELAY_MIN_MS , self::SIMULATED_DELAY_MAX_MS ) ;
        }
        catch( RandomException )
        {
            $ms = self::SIMULATED_DELAY_MIN_MS ;
        }

        usleep( $ms * 1000 ) ;
    }

    /**
     * Writes a structured INFO log entry describing the attempt.
     *
     * Avoids storing plaintext emails — the email is hashed with SHA-256
     * via {@see PasswordResetTrait::hashEmailForAudit()}. IP is read from
     * the request attribute stamped by {@see ClientIp}.
     *
     * @param array<string,mixed> $extra Optional extra fields (e.g. the
     *                                   summary returned by
     *                                   {@see PasswordResetTrait::performPasswordReset()}).
     */
    private function auditAttempt
    (
        ?Request $request ,
        string   $email ,
        bool     $found ,
        float    $durationSec ,
        string   $outcome ,
        array    $extra = []
    )
    :void
    {
        $payload =
        [
            PasswordLogField::EVENT       => self::AUDIT_EVENT ,
            PasswordLogField::IP          => ClientIp::from( $request ) ,
            PasswordLogField::EMAIL_HASH  => $email !== '' ? $this->hashEmailForAudit( $email ) : null ,
            PasswordLogField::FOUND       => $found ,
            PasswordLogField::OUTCOME     => $outcome ,
            PasswordLogField::DURATION_MS => (int) round( $durationSec * 1000 ) ,
        ] ;

        if( !empty( $extra ) )
        {
            $payload[ PasswordLogField::SUMMARY ] = $extra ;
        }

        $this->logger?->info( self::AUDIT_EVENT , $payload ) ;
    }
}
