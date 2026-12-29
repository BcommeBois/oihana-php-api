<?php

namespace oihana\api\controllers\auth\traits;

use Throwable;

use oihana\api\middlewares\ClientIp;
use oihana\api\middlewares\traits\AuditRetentionTrait;
use oihana\arango\auth\traits\models\AuditLogsModelTrait;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpMethod;

use org\schema\constants\Schema;

use Psr\Http\Message\ServerRequestInterface as Request;

use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\enumerations\AuditActionType;

/**
 * Writes a single `audit_logs` entry describing a password-flow attempt
 * that proxies a Zitadel call (current password change, invitation
 * accept-password, password-reset confirm).
 *
 * Centralises the audit document shape that the three controllers in
 * `oihana\api\controllers\auth\*PasswordController` were duplicating.
 *
 * Consumer contract (late static binding):
 *
 * - `static::EVENT`        : machine-readable event tag (e.g.
 *   `password_changed_self`, `password_set_via_invitation`,
 *   `password_reset_confirmed`).
 * - `static::RESOURCE_NAME`: audit `resource` field (e.g. `me`,
 *   `invitations`, `password-reset`).
 *
 * Both must be declared as `public` (or `protected`) `const string` on the
 * host class — PHP's late static binding then resolves the right value
 * per controller.
 *
 * Security invariant: the `password` and `verificationCode` are NEVER
 * persisted; only the target Zitadel `userId` is recorded so admins can
 * correlate attempts.
 *
 * With {@see self::PURGE_AFTER}, a number of days, an entry carries the
 * date it is removed ; without it, it is kept for ever.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait PasswordOutcomeAuditTrait
{
    use AuditLogsModelTrait ,
        AuditRetentionTrait ;

    /**
     * Field name used to persist Zitadel's HTTP status alongside the
     * outcome — surfaced for ops diagnostics when triaging a Zitadel
     * incident.
     */
    private const string AUDIT_FIELD_ZITADEL_STATUS = 'zitadelStatus' ;

    /**
     * Field name used to persist Zitadel's diagnostic message verbatim
     * (e.g. `"Password is too short (COMMA-HuJf6)"`). Useful when the
     * outcome alone does not say enough to triage a failure.
     *
     * A free text : it may name the person, and `auth:audit:anonymize` clears it with the rest.
     */
    public const string AUDIT_FIELD_ZITADEL_MESSAGE = 'zitadelMessage' ;

    /**
     * Writes the audit entry.
     *
     * Never throws — audit failures are logged via the PSR-3 logger and
     * silently ignored so they cannot break the request flow.
     *
     * @param ?Request $request        Optional PSR-7 request (null in
     *                                  some unit-test paths).
     * @param string   $userId         Target Zitadel `userId` (`sub`).
     *                                  Pass `''` when the body did not
     *                                  carry one — the trait will record
     *                                  the identifier as `null`.
     * @param int      $status         HTTP status code returned to the
     *                                  caller.
     * @param string   $outcome        Machine-readable outcome (e.g.
     *                                  `success`, `bad_request`,
     *                                  `password_policy`, `invalid_code`,
     *                                  `zitadel_unreachable`, …).
     * @param int      $zitadelStatus  Optional Zitadel HTTP status; `0`
     *                                  to omit the field entirely.
     * @param ?string  $zitadelMessage Optional Zitadel diagnostic message;
     *                                  `null` / `''` to omit the field.
     *
     * @return void
     */
    protected function writeAudit
    (
        ?Request $request ,
        string   $userId ,
        int      $status ,
        string   $outcome ,
        int      $zitadelStatus  = 0 ,
        ?string  $zitadelMessage = null
    )
    :void
    {
        if( !$this->auditLogsModel )
        {
            return ;
        }

        try
        {
            $doc =
            [
                Schema::ADDITIONAL_TYPE => AuditActionType::UPDATE ,
                Schema::AGENT           => null ,
                Schema::IDENTIFIER      => $userId !== '' ? $userId : null ,
                Oihana::EVENT           => static::EVENT ,
                Oihana::IP              => ClientIp::from( $request ) ,
                Oihana::METHOD          => HttpMethod::POST ,
                Oihana::OUTCOME         => $outcome ,
                Oihana::PATH            => $request ? $request->getUri()->getPath() : '' ,
                Oihana::RESOURCE        => static::RESOURCE_NAME ,
                Oihana::RESOURCE_ID     => null ,
                Oihana::STATUS_CODE     => $status ,
            ] ;

            if( $zitadelStatus > 0 )
            {
                $doc[ self::AUDIT_FIELD_ZITADEL_STATUS ] = $zitadelStatus ;
            }

            if( $zitadelMessage !== null && $zitadelMessage !== '' )
            {
                $doc[ self::AUDIT_FIELD_ZITADEL_MESSAGE ] = $zitadelMessage ;
            }

            $this->auditLogsModel->insert([ Arango::DOC => $this->withPurgeAt( $doc ) ]) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( 'Audit write failed for ' . static::EVENT . ': ' . $e->getMessage() ) ;
        }
    }
}
