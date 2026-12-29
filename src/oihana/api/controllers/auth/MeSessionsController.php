<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\AuthResponse;
use oihana\api\controllers\auth\traits\CurrentSessionTrait;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\api\controllers\auth\traits\UserTokensRevokerTrait;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\enums\Arango;
use oihana\arango\controllers\traits\inject\InjectFilterTrait;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\enums\Param;
use oihana\exceptions\BindException;

use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\SessionRevocationReason;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

/**
 * Manages sessions for the currently authenticated user.
 *
 * Extends DocumentsController to provide full filtering, pagination,
 * sorting, and search capabilities on the sessions collection.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MeSessionsController extends DocumentsController
{
    /**
     * Creates a new MeSessionsController instance.
     *
     * Wires:
     * - the sessions Documents model under `$this->model` (parent DocumentsController),
     *   used for listing and reading session rows;
     * - the users Documents model under `$this->usersModel` via
     *   {@see CurrentUserTrait}, used to resolve the caller's `_key`;
     * - the sessions Documents model under `$this->sessionsModel` via
     *   {@see SessionsRevokerTrait}, used by the shared revocation helpers
     *   (`revokeOneSession` / `revokeActiveSessions`). The DI passes the
     *   same `Models::SESSIONS` reference under both keys; the two
     *   properties are aliases of each other on this controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      Supports all DocumentsController keys + {@see self::USERS_MODEL}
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
        $this->initializeSessionsModel ( $init , $container ) ;
        $this->initializeZitadelClient ( $init , $container ) ;
        $this->initializeExpectedLocks ( $init , $container ) ;
    }

    use CurrentSessionTrait     ,
        CurrentUserTrait        ,
        InjectFilterTrait       ,
        SessionsRevokerTrait    ,
        UserTokensRevokerTrait  ;

    /**
     * Revokes a specific session for the current user.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route.
     * @param array<string, mixed> $init     The options given to the model.
     *
     * @return mixed The answer.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws ArangoException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $userId    = $this->getCurrentUserId( $request ) ;
        $sessionId = $args[ Param::ID ] ?? null ;

        if( !$userId )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        $userKey = $this->resolveUserKey( $userId ) ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
        }

        if( !is_string( $sessionId ) || $sessionId === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing session ID' ) ;
        }

        try
        {
            $session = $this->model?->get([ Arango::VALUE => $sessionId ]) ;

            if( !$session )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Session not found' ) ;
            }

            if( ( $session->userId ?? null ) !== $userKey )
            {
                return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Access denied' ) ;
            }

            $zitadelSessionId = isset( $session->id ) ? (string) $session->id : null ;

            $this->revokeOneSession
            (
                $sessionId ,
                reason           : SessionRevocationReason::USER_REVOKED ,
                zitadelSessionId : $zitadelSessionId ,
            ) ;

            return $this->success( $request , $response , [ AuthResponse::REVOKED => $sessionId ] ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to revoke session: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to revoke session' ) ;
        }
    }

    /**
     * Revokes all sessions for the current user except the current one
     * (Arango side) and cuts the refresh-token chain on Zitadel.
     *
     * The Arango soft-delete keeps the originating session active so the
     * user does not get logged out immediately on the device they are
     * acting from. The {@see UserTokensRevokerTrait} call that follows
     * sets `user.tokensInvalidBefore = time()` and runs a lock + unlock
     * dance on Zitadel to invalidate every refresh token the user holds.
     *
     * UX trade-off (Option B of the chantier) : Zitadel cannot
     * selectively invalidate one refresh token among N on Login V1, so
     * the originating session's refresh token is also invalidated. At
     * the next silent refresh (max 15 min once the Access Token lifetime
     * is dropped), the user is logged out from their current device too
     * and must re-login. The UI should announce this trade-off when
     * surfacing the action ("Vous serez peut-être déconnecté(e) au
     * prochain refresh silencieux").
     *
     * The trait's revokeAllUserTokens is best-effort : a `false` return
     * is logged but does NOT change the 200 response — the trait's own
     * structured logging carries the diagnostic detail.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     *
     * @return mixed The answer.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws ArangoException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function deleteAll( ?Request $request = null , ?Response $response = null ) :mixed
    {
        $userId = $this->getCurrentUserId( $request ) ;

        if( !$userId )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        $userKey = $this->resolveUserKey( $userId ) ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
        }

        try
        {
            // Without a current session, every session of the user is revoked : the caller's own browser too is then
            // logged out, the safe side for such a gesture.
            $revoked = $this->revokeActiveSessions
            (
                $userKey ,
                excludeSessionKey : $this->currentSessionKey( $request ) ,
                reason            : SessionRevocationReason::USER_REVOKED ,
            ) ;

            if( !$this->revokeAllUserTokens( $userKey ) )
            {
                $this->logger?->warning
                (
                    "MeSessionsController::deleteAll — UserTokensRevokerTrait reported a failure for user $userKey (see prior log lines)."
                ) ;
            }

            return $this->success( $request , $response , [ Output::MESSAGE => 'All other sessions revoked' , AuthResponse::REVOKED => $revoked ] ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to revoke all sessions: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to revoke sessions' ) ;
        }
    }

    /**
     * Revokes the session that originated the current request — the
     * « termine ma session courante » self-service endpoint.
     *
     * Designed for external PKCE clients (NextJS, mobile, partner B2B,
     * ...) that run the logout flow on their own side and never hit
     * the `/logout` PHP controller. The client calls this endpoint in
     * best-effort right before wiping its cookies + redirecting to
     * the Zitadel `end_session` URL, so the API soft-delete and the
     * Zitadel session termination stay in sync.
     *
     * Without this call, the session row stays `active = true` on
     * Arango until natural AT expiration, breaking the
     * `/admin/users/{id}/sessions` UI consistency and leaving the
     * `isSidRevoked` guardrail toothless against a residual
     * silent-refresh attempt before AT expiry.
     *
     * Flow :
     *
     * 1. Reads the upstream-populated {@see CheckJwtAuthentication::ATTR_SESSION_KEY}
     *    attribute through {@see self::currentSessionKey()}, which falls back
     *    to a tokenHash lookup when the attribute is missing (test harnesses,
     *    custom middleware chains).
     * 2. Reloads the row by `_key` to capture its Zitadel `sid`,
     *    forwarded to the propagation branch of
     *    {@see SessionsRevokerTrait::revokeOneSession()} so
     *    `DELETE /v2/sessions/{sid}` fires at the source.
     * 3. Stamps {@see SessionRevocationReason::LOGOUT} on the row to
     *    distinguish a voluntary sign-out from `USER_REVOKED`
     *    (self-service revocation of another session through
     *    `/me/sessions/{id}`) or `ADMIN_REVOKED` (admin chirurgical).
     *
     * Returns 404 when no current session can be resolved — typically
     * an M2M (Service Account) caller that never owns a session row,
     * or an out-of-band call without a Bearer / cookie.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     *
     * @return mixed
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws ArangoException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function deleteCurrent( ?Request $request = null , ?Response $response = null ) :mixed
    {
        $userId = $this->getCurrentUserId( $request ) ;

        if( !$userId )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        $sessionKey = $this->currentSessionKey( $request ) ;

        if( $sessionKey === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'No current session to revoke' ) ;
        }

        try
        {
            $session = $this->model?->get([ Arango::VALUE => $sessionKey ]) ;

            if( !$session )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Session not found' ) ;
            }

            $zitadelSessionId = isset( $session->id ) ? (string) $session->id : null ;

            $this->revokeOneSession
            (
                $sessionKey ,
                reason           : SessionRevocationReason::LOGOUT ,
                zitadelSessionId : $zitadelSessionId ,
            ) ;

            return $this->success( $request , $response , [ AuthResponse::REVOKED => $sessionKey ] ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to revoke current session: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to revoke current session' ) ;
        }
    }

    /**
     * Lists active sessions for the current user.
     *
     * Supports the virtual `?filter=current:true|false` clause which is transparently
     * rewritten onto the persisted `tokenHash` field, letting the UI paginate the
     * current session and the other sessions independently. When no `current`
     * clause is present, every session of the user is returned.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route.
     * @param array<string, mixed> $init     The options given to the model.
     *
     * @return mixed The answer.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ArangoException
     * @throws BindException
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $userId = $this->getCurrentUserId( $request ) ;

        if( !$userId )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        $userKey = $this->resolveUserKey( $userId ) ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
        }

        $this->injectFilter                ( $init , Session::USER_ID , $userKey ) ;
        $this->injectCurrentFilterCondition( $request , $init ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }

    /**
     * Enriches documents with the `current` flag before output.
     *
     * Overrides OutputDocumentsTrait to mark the session the request
     * comes from as `current: true`.
     *
     * {@inheritDoc}
     */
    protected function outputDocuments
    (
        ?Request  $request   = null ,
        ?Response $response  = null ,
        ?array    $documents = null ,
        array     $params    = []   ,
        ?array    $options   = null
    )
    :array|object|null
    {
        if( $documents )
        {
            $this->flagCurrentSession( $request , $documents ) ;
        }

        return parent::outputDocuments( $request , $response , $documents , $params , $options ) ;
    }
}
