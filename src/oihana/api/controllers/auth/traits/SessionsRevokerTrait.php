<?php

namespace oihana\api\controllers\auth\traits;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use ReflectionException;
use Throwable;

use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\auth\traits\models\SessionsModelTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\enums\Boolean;
use oihana\enums\http\HttpStatusCode;
use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;
use oihana\exceptions\UnsupportedOperationException;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\traits\ZitadelClientTrait;

use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\Oihana;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use function oihana\http\helpers\ips\anonymizeIp;
use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\operators\equal;
use function oihana\core\strings\key;

/**
 * Reusable session revoker.
 *
 * Soft-cancels active sessions in ArangoDB (`active = false`,
 * `revokedAt = now`, `expiresAt = null`, optional `revocationReason`) using
 * the convention enforced by
 * {@see \oihana\api\controllers\auth\MeSessionsController} and the matching
 * documented invariant in the project memory.
 *
 * Two granularities are exposed:
 *
 * - {@see self::revokeActiveSessions()} — bulk revoke for every active session
 *   of a user, with an optional `excludeSessionKey` to spare the originating
 *   session (self-service flows that must keep the caller logged in on the
 *   device they used).
 * - {@see self::revokeOneSession()} — unit revoke for a single session by its
 *   ArangoDB `_key`.
 *
 * Shared between:
 *
 * - {@see \oihana\api\controllers\auth\MeSessionsController} — self-service
 *   `DELETE /me/sessions` and `DELETE /me/sessions/{id}`.
 * - {@see \oihana\api\controllers\auth\UsersSessionsController} — admin-side
 *   `DELETE /users/{id}/sessions` and `DELETE /users/{id}/sessions/{sessionId}`.
 * - {@see \oihana\api\controllers\LogoutController} — explicit user logout.
 * - {@see PasswordResetTrait} — opt-in inline revocation on password-reset
 *   request (currently disabled by all callers, deferred-revocation model).
 * - {@see \oihana\api\controllers\auth\PasswordResetConfirmController} —
 *   inline revocation at the SET step (custom flow P1 / A4).
 * - {@see \oihana\api\controllers\auth\webhooks\ZitadelPasswordChangedWebhookController}
 *   — safety-net revocation when Zitadel signals an actual password change.
 *
 * The `$reason` parameter stamps {@see Session::REVOCATION_REASON} on every
 * row touched. Callers are expected to pass a constant from
 * {@see \xyz\oihana\schema\constants\SessionRevocationReason}
 * (`ADMIN_REVOKED`, `LOGOUT`, `USER_DISABLED`, `USER_DELETED`) — never a raw
 * string.
 *
 * ## Refresh-token chain — not handled here
 *
 * This trait only flips the local Arango rows. Cutting the IdP-side refresh
 * token chain (so a target browser cannot silently refresh past the
 * revocation) is the job of {@see UserTokensRevokerTrait}, composed by the
 * bulk endpoints (`MeSessionsController::deleteAll`,
 * `UsersSessionsController::deleteAll`) on top of this trait. The surgical
 * revocation paths intentionally do NOT cut the refresh chain — the user
 * keeps their other devices alive.
 *
 * Depends on {@see SessionsModelTrait} for the `$sessionsModel` property and
 * on PSR-3 `$logger` (provided by the controller base class).
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait SessionsRevokerTrait
{
    use SessionsModelTrait ,
        ZitadelClientTrait ;

    /**
     * Default per-call timeout (seconds) for the Zitadel session-revocation
     * propagation issued from {@see self::propagateRevocationToZitadel()}.
     *
     * Kept short on purpose: the bulk paths iterate the propagation per
     * device, so a long timeout would let a single unresponsive Zitadel
     * stall the whole bulk. The local `isSidRevoked` guardrail
     * ({@see \oihana\api\middlewares\CheckJwtAuthentication}) catches any
     * silent refresh attempt that slips through a propagation failure.
     *
     * Override the runtime value via the {@see self::ZITADEL_PROPAGATION_TIMEOUT_SECONDS}
     * init key consumed by {@see self::initializeZitadelPropagationTimeout()}.
     */
    public const int DEFAULT_ZITADEL_PROPAGATION_TIMEOUT_SECONDS = 2 ;

    /**
     * Initialization key for the Zitadel propagation per-call timeout.
     *
     * Accepts an integer number of seconds; values are passed verbatim to
     * {@see \oihana\zitadel\traits\client\ZitadelClientSessionTrait::revokeSession()}.
     */
    public const string ZITADEL_PROPAGATION_TIMEOUT_SECONDS = 'zitadelPropagationTimeoutSeconds' ;

    /**
     * Per-call timeout (seconds) applied to every Zitadel
     * `DELETE /v2/sessions/{sid}` issued by
     * {@see self::propagateRevocationToZitadel()}.
     *
     * Defaults to {@see self::DEFAULT_ZITADEL_PROPAGATION_TIMEOUT_SECONDS}.
     * Hosting controllers can override this at construction time by
     * calling {@see self::initializeZitadelPropagationTimeout()} with an
     * `$init` array carrying the {@see self::ZITADEL_PROPAGATION_TIMEOUT_SECONDS}
     * key. No `config.toml` plumbing is wired yet — the override surface
     * is intentionally limited to programmatic DI definitions until a
     * concrete need surfaces.
     */
    protected int $zitadelPropagationTimeoutSeconds = self::DEFAULT_ZITADEL_PROPAGATION_TIMEOUT_SECONDS ;

    /**
     * Reads the Zitadel propagation per-call timeout from the `$init` array.
     *
     * Optional helper for hosting controllers that want to override the
     * default ({@see self::DEFAULT_ZITADEL_PROPAGATION_TIMEOUT_SECONDS})
     * through their DI definition. Silently ignores missing or non-integer
     * entries — the default stays in effect.
     *
     * @param array $init The initialization array.
     *
     * @return static
     */
    protected function initializeZitadelPropagationTimeout( array $init ) :static
    {
        $value = $init[ self::ZITADEL_PROPAGATION_TIMEOUT_SECONDS ] ?? null ;

        if( is_int( $value ) && $value > 0 )
        {
            $this->zitadelPropagationTimeoutSeconds = $value ;
        }

        return $this ;
    }

    /**
     * Soft-cancels every active session owned by `$userKey`.
     *
     * Best-effort: any database failure is logged at warning level and the
     * method returns `0` — the outer admin / lifecycle flow must never be
     * blocked by a session bookkeeping incident.
     *
     * When `$anonymize` is `true`, the trait additionally strips and
     * masks the PII carried by every revoked row : `userAgent`,
     * `tokenHash` and `metadata` are set to `null` / `{}`, `identifier`
     * is replaced by a stable `md5("anonymized:" . original)` hash, and
     * `ip` is truncated to its `/24` subnet (last octet → 0). This
     * matches the GDPR-friendly anonymisation depth used by the bulk
     * `auth:sessions:anonymize` AQL command. Reserved for terminal
     * lifecycle transitions (typically the `DELETE /users/{id}`
     * cascade) — leave it `false` on reversible flows
     * (`PATCH /users/{id}/status` disable, self-service logout) so the
     * audit trail stays readable.
     *
     * @param string      $userKey            ArangoDB `_key` of the user document.
     * @param string|null $excludeSessionKey  Optional session `_key` to spare
     *                                        from revocation (used to preserve
     *                                        the originating session of a
     *                                        self-service `/me/password` change
     *                                        — the user expects to stay logged
     *                                        in on the device they used).
     * @param string|null $reason             Optional revocation reason stamped
     *                                        on {@see Session::REVOCATION_REASON}.
     *                                        Use a constant from
     *                                        {@see \xyz\oihana\schema\constants\SessionRevocationReason}.
     * @param bool        $anonymize          When `true`, strip + mask PII on
     *                                        every revoked row in addition to
     *                                        the soft-delete shape. Defaults
     *                                        to `false` (audit-trail preserved).
     *
     * @return int Number of sessions effectively revoked.
     */
    protected function revokeActiveSessions
    (
        string  $userKey                  ,
        ?string $excludeSessionKey = null ,
        ?string $reason            = null ,
        bool    $anonymize         = false
    )
    :int
    {
        if( !$this->sessionsModel )
        {
            return 0 ;
        }

        $revoked = 0 ;

        try
        {
            $binds    = [] ;
            $sessions = $this->sessionsModel->list
            ([
                AQL::CONDITIONS =>
                [
                    equal( key( Session::USER_ID , AQL::DOC ) , aqlBind( $userKey , $binds , 'revokeUserId' ) ) ,
                    equal( key( Schema::ACTIVE   , AQL::DOC ) , Boolean::TRUE                            ) ,
                ] ,
                AQL::BINDS => $binds ,
            ]) ?? [] ;

            if( empty( $sessions ) )
            {
                return 0 ;
            }

            $now = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;

            foreach( $sessions as $session )
            {
                if( empty( $session->_key ) )
                {
                    continue ;
                }

                if( $excludeSessionKey !== null && $session->_key === $excludeSessionKey )
                {
                    continue ;
                }

                $zitadelSessionId = isset( $session->id ) ? (string) $session->id : null ;
                $anonymisation    = $anonymize ? $this->buildAnonymisationFields( $session ) : null ;

                $this->writeRevocation( (string) $session->_key , $now , $reason , $zitadelSessionId , $anonymisation ) ;

                $revoked++ ;
            }
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to revoke active sessions for user $userKey: " . $e->getMessage() ) ;
            return 0 ;
        }

        return $revoked ;
    }

    /**
     * Soft-cancels a single session by its ArangoDB `_key`.
     *
     * Best-effort: any database failure is logged at warning level and the
     * method returns `false` — the caller decides whether to surface the
     * failure to the API consumer.
     *
     * When the caller already holds the row (typical for surgical endpoints
     * that load the session to validate ownership), passing the captured
     * Zitadel `sid` via `$zitadelSessionId` triggers a `DELETE /v2/sessions/{sid}`
     * propagation right after the Arango soft-delete — see
     * {@see self::propagateRevocationToZitadel()} for the fail-soft contract.
     *
     * @param string      $sessionKey       ArangoDB `_key` of the session document.
     * @param string|null $reason           Optional revocation reason stamped on
     *                                      {@see Session::REVOCATION_REASON}. Use a
     *                                      constant from
     *                                      {@see \xyz\oihana\schema\constants\SessionRevocationReason}.
     * @param string|null $zitadelSessionId Optional Zitadel `sid` captured at session
     *                                      bootstrap. When non-empty, triggers a
     *                                      best-effort `DELETE /v2/sessions/{sid}`
     *                                      after the Arango soft-delete.
     *
     * @return bool `true` when the update was issued, `false` when the model
     *              is missing or the underlying update threw.
     */
    protected function revokeOneSession
    (
        string  $sessionKey               ,
        ?string $reason           = null  ,
        ?string $zitadelSessionId = null
    )
    :bool
    {
        if( !$this->sessionsModel || $sessionKey === '' )
        {
            return false ;
        }

        try
        {
            $this->writeRevocation( $sessionKey , gmdate( Iso8601Format::DATE_TIME_ZULU ) , $reason , $zitadelSessionId ) ;
            return true ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to revoke session $sessionKey: " . $e->getMessage() ) ;
            return false ;
        }
    }

    /**
     * Propagates a session revocation to Zitadel via `DELETE /v2/sessions/{sid}`.
     *
     * Best-effort by design — runs synchronously right after the Arango
     * soft-delete and never raises. Every failure mode degrades to a log
     * line and a return:
     *
     * - missing {@see ZitadelClient}             → silent skip (legacy / opt-in callers)
     * - `200` / `204`                            → propagation done
     * - `404`                                    → idempotent success (session already gone)
     * - `401` / `403` / `5xx` / transport error  → log warning, continue
     *
     * The local soft-delete remains authoritative regardless. The
     * `isSidRevoked` guardrail in
     * {@see \oihana\api\middlewares\CheckJwtAuthentication::lazyCreateSession()}
     * catches any silent refresh attempt that slips through a propagation
     * failure : the incoming id_token still carries the revoked `sid`,
     * which the guardrail matches against the Arango row to refuse the
     * bootstrap.
     *
     * @param string $zitadelSessionId The Zitadel `sid` captured at session bootstrap.
     * @param string $sessionKey       ArangoDB `_key` of the row, included in log context only.
     */
    private function propagateRevocationToZitadel( string $zitadelSessionId , string $sessionKey ) :void
    {
        if( $this->zitadelClient === null )
        {
            return ;
        }

        try
        {
            $result = $this->zitadelClient->revokeSession( $zitadelSessionId , $this->zitadelPropagationTimeoutSeconds ) ;

            if( $result[ ZitadelOutput::SUCCESS ] ?? false )
            {
                return ;
            }

            $status = $result[ ZitadelOutput::STATUS ] ?? 0   ;
            $error  = $result[ ZitadelOutput::ERROR  ] ?? '?' ;

            if( $status === HttpStatusCode::NOT_FOUND )
            {
                return ;
            }

            $this->logger?->warning
            (
                "SessionsRevokerTrait: Zitadel revokeSession($zitadelSessionId) failed for "
                . "Arango session $sessionKey (status=$status, error=$error). The local soft-delete "
                . "stays in effect; the isSidRevoked guardrail catches residual silent-refresh attempts."
            ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning
            (
                "SessionsRevokerTrait: Zitadel revokeSession($zitadelSessionId) threw for "
                . "Arango session $sessionKey: " . $e->getMessage()
            ) ;
        }
    }

    /**
     * Builds the PII-anonymisation delta to merge into the revocation
     * payload when `$anonymize` is `true` in {@see self::revokeActiveSessions()}.
     *
     * Implements the same anonymisation depth as the bulk
     * `auth:sessions:anonymize` command : route the IP through
     * {@see anonymizeIp()} (IPv4 → `/24`, IPv6 → `/48` per BfDI/BSI),
     * null out `userAgent` / `tokenHash` / `metadata`, and replace
     * `identifier` with a stable
     * `md5("anonymized:" . original)` hash so cross-row correlation
     * stays possible for forensic purposes without exposing the raw
     * value.
     *
     * @param object $session The hydrated session row, read from the
     *                        `sessions` model right before the soft-delete.
     *
     * @return array<string,mixed> The fields to add to the soft-delete payload.
     */
    private function buildAnonymisationFields( object $session ) :array
    {
        $rawIdentifier = (string) ( $session->identifier ?? '' ) ;

        return
        [
            Oihana::IP         => anonymizeIp( $session->ip ?? null ) ,
            Oihana::USER_AGENT => null ,
            Oihana::TOKEN_HASH => null ,
            Schema::IDENTIFIER => md5( 'anonymized:' . $rawIdentifier ) ,
            Oihana::METADATA   => (object) [] ,
        ] ;
    }

    /**
     * Writes the canonical revocation payload on the session row.
     *
     * Single source of truth for the soft-delete shape used across the
     * codebase: `active=false`, `revokedAt=now`, `expiresAt=null`,
     * `modified=now`, and optionally `revocationReason`. Keeping this in
     * one private helper guarantees that bulk and unit revocations always
     * write the exact same fields.
     *
     * When `$zitadelSessionId` is non-empty, the Arango soft-delete is
     * followed by a best-effort propagation to Zitadel through
     * {@see self::propagateRevocationToZitadel()}. The propagation is
     * fail-soft and never blocks the local revocation flow.
     *
     * When `$anonymisationFields` is non-null, its entries are merged
     * into the payload (PII strip + mask). The update call disables the
     * compress() null-stripping so the explicit `null` values on
     * `userAgent` / `tokenHash` actually reach Arango — without this,
     * the model layer would silently drop them and the anonymisation
     * would be a no-op.
     *
     * @param string             $sessionKey          ArangoDB `_key` of the session document.
     * @param string             $now                 ISO 8601 UTC timestamp shared by the whole bulk operation (so all rows of a bulk revoke get the exact same `revokedAt` / `modified` stamp).
     * @param string|null        $reason              Optional revocation reason.
     * @param string|null        $zitadelSessionId    Optional Zitadel `sid` captured at session bootstrap, triggering propagation to Zitadel when non-empty.
     * @param array<string,mixed>|null $anonymisationFields Optional PII-anonymisation
     *                                                delta produced by
     *                                                {@see self::buildAnonymisationFields()}.
     *
     * @throws Throwable
     * @throws DependencyException
     * @throws NotFoundException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ArangoException
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws Error409
     */
    private function writeRevocation
    (
        string  $sessionKey                  ,
        string  $now                         ,
        ?string $reason                      ,
        ?string $zitadelSessionId    = null  ,
        ?array  $anonymisationFields = null
    )
    :void
    {
        if( !$this->sessionsModel )
        {
            return ;
        }

        $doc =
        [
            Schema::ACTIVE      => false ,
            Session::REVOKED_AT => $now ,
            Session::EXPIRES_AT => null ,
            Schema::MODIFIED    => $now ,
        ] ;

        if( $reason !== null )
        {
            $doc[ Session::REVOCATION_REASON ] = $reason ;
        }

        if( $anonymisationFields !== null )
        {
            $doc = array_merge( $doc , $anonymisationFields ) ;
        }

        $update =
        [
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $sessionKey ,
            Arango::DOC   => $doc ,
        ] ;

        if( $anonymisationFields !== null )
        {
            // Disable the compress() null-stripping so the explicit
            // `null` values for `userAgent` / `tokenHash` actually
            // reach Arango. Without this the model layer drops them
            // silently before the write and the anonymisation is a
            // no-op for those fields.
            $update[ Arango::CONDITIONS ] = [] ;
        }

        $this->sessionsModel->update( $update ) ;

        if( $zitadelSessionId !== null && $zitadelSessionId !== '' )
        {
            $this->propagateRevocationToZitadel( $zitadelSessionId , $sessionKey ) ;
        }
    }
}
