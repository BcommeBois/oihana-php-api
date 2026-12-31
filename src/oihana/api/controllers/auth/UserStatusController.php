<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use ReflectionException;
use Throwable;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\api\auth\OwnedServicesAlerter;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\LevelHierarchyGuardTrait;
use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\api\controllers\auth\traits\SuperadminGuardTrait;
use oihana\api\controllers\auth\traits\UserTokensRevokerTrait;
use oihana\api\enums\ApiReason;
use oihana\api\controllers\AddressedPropertyController;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;

use oihana\zitadel\traits\ZitadelClientTrait;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\SessionRevocationReason;
use xyz\oihana\schema\constants\UserStatus;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use function oihana\core\container\resolveDependency;

/**
 * Dedicated controller for `GET` and `PATCH /users/{id}/status`.
 *
 * Exposes the user lifecycle status (`active` / `disabled`) on its
 * own endpoint, in the same spirit as `/users/{id}/email`,
 * `/users/{id}/invite`, etc. — a single HTTP permission per route,
 * and an audit log identifiable by path (a hit on
 * `/users/{id}/status` is unambiguously a status change).
 *
 * ## Body shape (PATCH)
 *
 * ```json
 * { "status" : "disabled" }
 * ```
 *
 * Accepted values are `"active"` and `"disabled"`. Anything else
 * returns 422 with `errors.status` populated.
 *
 * ## Invariants enforced (PATCH)
 *
 * - **Level hierarchy** — the caller's level must be strictly greater
 *   than the target's level. Self-edits are forbidden by design
 *   (see anti-lockout below) so the strict comparison is never
 *   bypassed on this route.
 * - **Superadmin immutability** — a user holding the `superadmin`
 *   role cannot have their status changed through the API, even by
 *   another superadmin. Reserved to `bun auth:superadmin:*` CLI.
 * - **Anti-lockout** — a user cannot disable (or re-enable) their
 *   own account. Submitted at any status value, self-edits get 403.
 *
 * ## Side effects (PATCH active → disabled)
 *
 * On the `active → disabled` transition, the full revocation
 * doctrine fires :
 *
 * 1. Every active session of the target is flipped to
 *    `active=false` with `revocationReason=user_disabled` (no
 *    anonymisation — the audit trail stays readable for a
 *    subsequent re-enable).
 * 2. `DELETE /v2/sessions/{sid}` is propagated to Zitadel for each
 *    session that carries a captured `sid`, so the IdP side
 *    terminates the matching session and `isSidRevoked` catches
 *    any silent-refresh attempt that slips through.
 * 3. `user.tokensInvalidBefore` is stamped to the current
 *    epoch-seconds so any access token issued before that instant
 *    is rejected upstream by `CheckJwtAuthentication`, even when
 *    still cryptographically valid.
 * 4. The user account is locked then immediately unlocked on
 *    Zitadel. The lock-and-release is the canonical way to
 *    invalidate every refresh-token chain attached to the user
 *    while keeping the account usable for a future re-login.
 *
 * `user.disabledAt` keeps the date of the disable, and is emptied by
 * a re-enable. Disabling again a user already disabled does not move
 * it : the time an account is kept is counted from that date.
 *
 * The M2M services the user owns are refused from then on, and work
 * again on a later re-enable : with {@see self::SERVICES_ALERTER},
 * the team is told of it by email.
 *
 * The disable is fully reversible : the Zitadel account is never
 * deleted, only its sessions and refresh tokens are cut. On a
 * later `disabled → active` flip, the user re-logs through the
 * standard flow and a brand new session is created — past
 * revoked rows stay revoked, no resurrection.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UserStatusController extends AddressedPropertyController
{
    use CurrentUserTrait         ,
        LevelHierarchyGuardTrait ,
        SessionsRevokerTrait     ,
        SuperadminGuardTrait     ,
        UserTokensRevokerTrait   ,
        ZitadelClientTrait       ;

    /**
     * Creates a new UserStatusController instance.
     *
     * @param Container            $container
     * @param array<string, mixed> $init      Supports the standard `PropertyController`
     *                             init keys (`Arango::MODEL`, `Arango::PROPERTY`,
     *                             …) plus :
     *                             - {@see self::EXPECTED_LOCKS} (announces the lock of the lock/unlock dance on disable)
     *                             - {@see self::ROLES_MODEL}
     *                             - {@see self::SERVICES_ALERTER} (tells the team that the services of the user stop)
     *                             - {@see self::SESSIONS_MODEL}
     *                             - {@see self::USER_HAS_ROLES}
     *                             - {@see self::USERS_MODEL} (used by the cutoff stamp on disable)
     *                             - {@see self::ZITADEL_CLIENT} (used by the session propagation + lock/unlock dance on disable)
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

        $this->initializeExpectedLocks    ( $init , $container )
             ->initializeRolesModel       ( $init , $container )
             ->initializeSessionsModel    ( $init , $container )
             ->initializeUserHasRoles     ( $init , $container )
             ->initializeUsersModel       ( $init , $container )
             ->initializeZitadelClient    ( $init , $container ) ;

        $this->servicesAlerter = resolveDependency( $init[ self::SERVICES_ALERTER ] ?? null , $container ) ;
    }

    /**
     * Init key for the {@see OwnedServicesAlerter} service.
     */
    public const string SERVICES_ALERTER = 'servicesAlerter' ;

    /**
     * Body key carrying the new status value.
     */
    public const string STATUS_KEY = 'status' ;

    /**
     * What tells the team that the services of the user stop ; `null` : nobody is told.
     */
    protected ?OwnedServicesAlerter $servicesAlerter = null ;

    /**
     * Handles `PATCH /users/{id}/status`.
     *
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     * @param array         $args     Route placeholders (expects `id`).
     * @param array         $init     Optional model-layer overrides.
     *
     * @return mixed The success response, or a `fail()` response carrying
     *               the appropriate 4xx/5xx code.
     *
     * @throws Throwable
     */
    public function patch
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        try
        {
            $id = $args[ Arango::ID ] ?? null ;
            if( !is_string( $id ) || $id === '' )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::BAD_REQUEST ,
                    details  : 'Missing user id in route'
                ) ;
            }

            $body   = $request?->getParsedBody() ;
            $status = is_array( $body ) ? ( $body[ self::STATUS_KEY ] ?? null ) : null ;

            if( $status !== UserStatus::ACTIVE && $status !== UserStatus::DISABLED )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::UNPROCESSABLE_ENTITY ,
                    details  : sprintf
                    (
                        'status must be one of: %s, %s' ,
                        UserStatus::ACTIVE ,
                        UserStatus::DISABLED
                    ) ,
                    options  : [ Output::ERRORS => [ self::STATUS_KEY => 'invalid status value' ] ]
                ) ;
            }

            $current = $this->resolveLevelHierarchyTarget( $id , model: $this->model ) ;

            if( $current === null )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::NOT_FOUND ,
                    details  : 'User not found'
                ) ;
            }

            $callerSub = $request?->getAttribute( RequestAttribute::USER_ID ) ;
            $isSelf = $callerSub !== null && (string) ( $current->identifier ?? '' ) === (string) $callerSub ;

            // Anti-lockout : a user cannot enable or disable their own
            // account. Both directions are blocked — `disabled → active`
            // makes no sense for the owner of a disabled account either
            // (they could not authenticate to reach this endpoint).
            if( $isSelf )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : 'You cannot change your own status' ,
                    options  : [ Output::REASON => ApiReason::CANNOT_DISABLE_SELF ]
                ) ;
            }

            if
            (
                ( $denied = $this->ensureNotSuperadmin
                (
                    $request ,
                    $response ,
                    $id ,
                    'Superadmin users cannot be modified via the API. Use the superadmin console commands.'
                ) ) !== null
            )
            {
                return $denied ;
            }

            if( ( $denied = $this->ensureLevelHierarchy( $request , $response , $current , model: $this->model ) ) !== null )
            {
                return $denied ;
            }

            $shouldRevoke = $status === UserStatus::DISABLED && ( $current->status ?? null ) === UserStatus::ACTIVE ;

            $updated = $this->model->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $id ,
                Arango::DOC   => $this->statusPatch( $status , $current->{ User::STATUS } ?? null ) ,
            ]) ;

            if( $updated === null )
            {
                // Removed since it was read : the daily purge may take it at the same moment.
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::NOT_FOUND ,
                    details  : 'User not found'
                ) ;
            }

            if( $shouldRevoke )
            {
                // Full revocation doctrine on `active → disabled` :
                //   1. flip every active session row (Arango) +
                //      propagate DELETE /v2/sessions/{sid} to Zitadel
                //      per captured sid.
                //   2. stamp `tokensInvalidBefore` on the user row +
                //      lock + immediate-unlock the Zitadel account to
                //      invalidate the refresh-token chain.
                //
                // The disable stays fully reversible : the Zitadel
                // account is never deleted, only its sessions and
                // refresh tokens are cut, so a later `disabled →
                // active` flip lets the user re-login through the
                // standard flow.
                $this->revokeActiveSessions
                (
                    $id ,
                    reason : SessionRevocationReason::USER_DISABLED
                ) ;

                $this->revokeAllUserTokens( $id ) ;

                $this->servicesAlerter?->onAccountDisabled( $id ) ;
            }

            $document = $this->model->get
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $id ,
                Arango::IN    => $this->property ,
            ]) ;

            return $this->success
            (
                request  : $request ,
                response : $response ,
                data     : $document->{ $this->property } ?? null ,
            ) ;
        }
        catch( Throwable $e )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::fromException( $e ) ,
                details  : $e->getMessage()
            ) ;
        }
    }

    /**
     * What a change of status writes on the user : the status, and the date of the disable.
     *
     * @param string      $status  The new status.
     * @param string|null $current The status the user has.
     *
     * @return array<string, string|null> The fields to write. The date is left out when the user was disabled already.
     */
    private function statusPatch( string $status , ?string $current ) :array
    {
        $patch = [ User::STATUS => $status ] ;

        if( $status === UserStatus::ACTIVE )
        {
            $patch[ User::DISABLED_AT ] = null ;
        }
        else if( $current !== UserStatus::DISABLED )
        {
            $patch[ User::DISABLED_AT ] = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
        }

        return $patch ;
    }
}
