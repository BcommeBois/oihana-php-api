<?php

namespace oihana\api\controllers\auth\traits;

use DateTime;
use DateTimeZone;
use Throwable;

use oihana\api\enums\ApiReason;
use oihana\enums\Output;
use oihana\enums\http\HttpStatusCode;

use org\iso\Iso8601Duration;
use org\iso\Iso8601Format;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use xyz\oihana\schema\auth\Service;

use function org\iso\helpers\isIso8601DateTime;
use function org\iso\helpers\isIso8601DateTimeOrDuration;
use function org\iso\helpers\isIso8601Duration;

/**
 * Dual-format resolution for expiration timestamps.
 *
 * Accepts either :
 *
 * - An ISO 8601 date-time (e.g. `2027-01-01T00:00:00Z`) — stored
 *   verbatim after a single `DateTime` round-trip that normalises
 *   timezones to UTC.
 * - An ISO 8601 duration (e.g. `P30D`, `P1Y`, `PT1H`) — resolved relative
 *   to "now" through {@see Iso8601Duration::addTo()}.
 *
 * Storage on Arango remains a single absolute UTC ISO datetime, so the
 * M2M middleware (`strtotime` against `service.expiresAt`) is
 * unaffected.
 *
 * The trait is consumed by `ServicesController` POST / PATCH (the
 * admin path) and by `MeServicesController` POST (the self-service
 * path) : both creations read `expiresAt` the same way. Only an
 * administrator changes it afterwards.
 *
 * Both shapes are read strictly, the way
 * `CustomRules::ISO_DATETIME_OR_DURATION` validates them : nothing is
 * guessed. `DateTime` alone would turn `tomorrow` or a date that does
 * not exist (`2027-02-30`) into a deadline nobody asked for — a caller
 * tells such a value apart with {@see isResolvableExpiration()} and
 * refuses it.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait ExpirationResolverTrait
{
    /**
     * Initialization key for the optional default expiration duration
     * (ISO 8601, e.g. `P1Y`). Applied at POST when the body does not
     * carry an explicit `expiresAt`. Wired from
     * `[auth.services].defaultExpiration` in `config.toml`.
     */
    public const string DEFAULT_EXPIRATION = 'defaultExpiration' ;

    /**
     * What the caller reads when its `expiresAt` is neither of the two accepted shapes.
     */
    protected const string UNREADABLE_EXPIRATION = 'The expiresAt must be an ISO 8601 date-time (e.g. 2027-01-01T00:00:00Z) or an ISO 8601 duration (e.g. P30D)' ;

    /**
     * The default expiration resolved from `[auth.applications].defaultExpiration`.
     * Should be either a valid ISO 8601 duration string, an empty string, or null.
     * Applied to POST when the body does not carry an explicit `expiresAt`.
     */
    protected ?string $defaultExpiration = null ;

    /**
     * The 400 of an `expiresAt` that is neither an ISO 8601 date-time nor an
     * ISO 8601 duration : a stable `reason`, and the message both as
     * `details` and under the field in `errors`, where a form reads it.
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     *
     * @return Response|null The failure, null when no response was given.
     */
    protected function failUnreadableExpiration( ?Request $request , ?Response $response ) :?Response
    {
        return $this->fail
        (
            request  : $request ,
            response : $response ,
            code     : HttpStatusCode::BAD_REQUEST ,
            details  : self::UNREADABLE_EXPIRATION ,
            options  :
            [
                Output::REASON => ApiReason::EXPIRATION_INVALID ,
                Output::ERRORS => [ Service::EXPIRES_AT => self::UNREADABLE_EXPIRATION ] ,
            ]
        ) ;
    }

    /**
     * Wire the default expiration duration from the controller's $init. An empty or missing value changes nothing.
     *
     * @param array<string, mixed> $init Supports {@see self::DEFAULT_EXPIRATION}.
     */
    protected function initializeDefaultExpiration( array $init ) :void
    {
        $defaultExpiration = $init[ self::DEFAULT_EXPIRATION ] ?? null ;

        if( is_string( $defaultExpiration ) && $defaultExpiration !== '' )
        {
            $this->defaultExpiration = $defaultExpiration ;
        }
    }

    /**
     * Tells whether a body-supplied `expiresAt` value is read as written and resolves to a date.
     *
     * The value must match the strict ISO 8601 syntax — nothing trimmed, nothing
     * guessed — and the resolution must then accept it : a fractional duration
     * (`PT1.5S`) or one too large to be added to the current date matches the
     * syntax and is still refused by it. The guard of a request asks this method,
     * so such a value is refused instead of being dropped in silence.
     *
     * @param mixed $value The raw body value.
     *
     * @return bool `true` when the value is strict ISO 8601 and {@see resolveExpiresAt()} turns it into a date.
     */
    protected function isResolvableExpiration( mixed $value ) :bool
    {
        return isIso8601DateTimeOrDuration( $value , true )
            && $this->resolveExpiresAt( $value , '' ) !== null ;
    }

    /**
     * Resolves a body-supplied `expiresAt` value (or the default duration
     * when the field is absent) into a normalised absolute ISO 8601 UTC
     * datetime suitable for Arango storage.
     *
     * Returns null when the field is absent AND no default duration is
     * configured — the application is then created without expiration
     * (i.e. valid until manually disabled or deleted).
     *
     * Resolution precedence for the fallback duration :
     * 1. The explicit `$defaultDuration` argument when it is a non-empty
     *    string. Pass an empty string to bypass the instance default for
     *    this call (e.g. PATCH where the existing value must stay
     *    untouched on body omission).
     * 2. Otherwise the instance member `$this->defaultExpiration` (wired
     *    from `[auth.applications].defaultExpiration`).
     * 3. Otherwise null (no fallback at all).
     *
     * @param mixed       $bodyValue        The raw body value (may be string,
     *                                      null, or unexpected type).
     * @param string|null $defaultDuration  Optional override for the instance
     *                                      default. `null` (the default)
     *                                      means « consult `$this->defaultExpiration` ».
     *                                      `''` means « no fallback for this call ».
     *
     * @return string|null Absolute ISO 8601 UTC datetime, or null when the
     *                     field should stay unset.
     */
    protected function resolveExpiresAt( mixed $bodyValue , ?string $defaultDuration = null ) :?string
    {
        $value = is_string( $bodyValue ) ? trim( $bodyValue ) : '' ;

        if( $value === '' )
        {
            // Pick the per-call default first, fall back on the instance
            // member only when the caller did NOT pass an explicit value.
            $fallback = $defaultDuration === null
                ? $this->defaultExpiration
                : $defaultDuration ;

            $value = is_string( $fallback ) ? trim( $fallback ) : '' ;

            if( $value === '' )
            {
                return null ;
            }
        }

        if( isIso8601Duration( $value , true ) )
        {
            try
            {
                $now      = new DateTime( 'now' , new DateTimeZone( 'UTC' ) ) ;
                $resolved = new Iso8601Duration( $value )->addTo( $now ) ;
                return $resolved->format( Iso8601Format::DATE_TIME_ZULU ) ;
            }
            catch( Throwable )
            {
                return null ;
            }
        }

        if( !isIso8601DateTime( $value , true ) )
        {
            return null ;
        }

        try
        {
            $absolute = new DateTime( $value ) ;
            $absolute->setTimezone( new DateTimeZone( 'UTC' ) ) ;
            return $absolute->format( Iso8601Format::DATE_TIME_ZULU ) ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }
}
