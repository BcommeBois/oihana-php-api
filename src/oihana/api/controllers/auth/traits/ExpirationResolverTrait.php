<?php

namespace oihana\api\controllers\auth\traits;

use DateTime;
use DateTimeZone;
use Throwable;

use org\iso\Iso8601Duration;
use org\iso\Iso8601Format;

use function org\iso\helpers\isIso8601DateTime;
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
 * admin path). The self-service `MeServicesController` does not
 * accept `expiresAt` at all — expiration is an admin-only control on
 * the duration of M2M tokens.
 *
 * Both shapes are read strictly, the way
 * `CustomRules::ISO_DATETIME_OR_DURATION` validates them : nothing is
 * guessed. `DateTime` alone would turn `tomorrow` or a date that does
 * not exist (`2027-02-30`) into a deadline nobody asked for — a caller
 * tells such a value apart with {@see \org\iso\helpers\isIso8601DateTimeOrDuration()} and
 * refuses it.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait ExpirationResolverTrait
{
    /**
     * The default expiration resolved from `[auth.applications].defaultExpiration`.
     * Should be either a valid ISO 8601 duration string, an empty string, or null.
     * Applied to POST when the body does not carry an explicit `expiresAt`.
     */
    protected ?string $defaultExpiration = null ;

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
