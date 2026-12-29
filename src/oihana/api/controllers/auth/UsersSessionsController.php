<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\AuthResponse;
use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\api\controllers\auth\traits\UserTokensRevokerTrait;
use oihana\api\enums\RouteArgument;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\traits\inject\InjectFilterTrait;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\enums\Param;
use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\SessionRevocationReason;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

/**
 * Manages sessions for any user (admin-only).
 *
 * Extends DocumentsController to provide full filtering, pagination,
 * sorting, and search capabilities on the sessions collection.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UsersSessionsController extends DocumentsController
{
    /**
     * Creates a new UsersSessionsController instance.
     *
     * Wires:
     * - the sessions Documents model under `$this->model` (parent
     *   DocumentsController), used for listing and reading session rows;
     * - the sessions Documents model under `$this->sessionsModel` via
     *   {@see SessionsRevokerTrait}, used by the shared revocation helpers
     *   (`revokeOneSession` / `revokeActiveSessions`). The DI passes the
     *   same `Models::SESSIONS` reference under both keys; the two
     *   properties are aliases of each other on this controller.
     *
     * @param Container $container
     * @param array     $init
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
        $this->initializeSessionsModel ( $init , $container ) ;
        $this->initializeUsersModel    ( $init , $container ) ;
        $this->initializeZitadelClient ( $init , $container ) ;
        $this->initializeExpectedLocks ( $init , $container ) ;
    }

    use InjectFilterTrait       ,
        SessionsRevokerTrait    ,
        UserTokensRevokerTrait  ;

    /**
     * Revokes a specific session for a given user.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args
     * @param array         $init
     *
     * @return mixed
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $userKey   = $args[ Param::ID   ] ?? null ;
        $sessionId = $args[ RouteArgument::SESSION_ID ] ?? null ;

        if( !is_string( $userKey ) || $userKey === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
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
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Session not found for this user' ) ;
            }

            $zitadelSessionId = isset( $session->id ) ? (string) $session->id : null ;

            $this->revokeOneSession
            (
                $sessionId ,
                reason           : SessionRevocationReason::ADMIN_REVOKED ,
                zitadelSessionId : $zitadelSessionId ,
            ) ;

            return $this->success( $request , $response , [ AuthResponse::REVOKED => $sessionId ] ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to revoke user session: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to revoke session' ) ;
        }
    }

    /**
     * Revokes all sessions for a given user (admin "revoke everything"),
     * stamps `tokensInvalidBefore` and cuts the refresh-token chain
     * on Zitadel via the lock + unlock dance.
     *
     * Every session row of `$userKey` is soft-deleted on Arango (no
     * exclusion — the admin wants total cut), then
     * {@see UserTokensRevokerTrait::revokeAllUserTokens()} runs to set
     * `user.tokensInvalidBefore = time()` and invalidate every active
     * refresh token of the user on Zitadel. The target user is logged
     * out everywhere within the AT lifetime window and must re-login
     * through the standard flow.
     *
     * The trait's revokeAllUserTokens is best-effort : a `false` return
     * is logged but does NOT change the 200 response — the trait's own
     * structured logging carries the diagnostic detail.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args
     *
     * @return mixed
     */
    public function deleteAll( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        $userKey = $args[ Param::ID ] ?? null ;

        if( !is_string( $userKey ) || $userKey === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
        }

        try
        {
            $revoked = $this->revokeActiveSessions( $userKey , null , SessionRevocationReason::ADMIN_REVOKED ) ;

            if( !$this->revokeAllUserTokens( $userKey ) )
            {
                $this->logger?->warning
                (
                    "UsersSessionsController::deleteAll — UserTokensRevokerTrait reported "
                    . "a failure for user $userKey (see prior log lines)."
                ) ;
            }

            return $this->success( $request , $response , [ Output::MESSAGE => 'All sessions revoked' , AuthResponse::REVOKED => $revoked ] ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to revoke all user sessions: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to revoke sessions' ) ;
        }
    }

    /**
     * Lists sessions for a given user.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @param array $init
     *
     * @return mixed
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $userKey = $args[ Param::ID ] ?? null ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
        }

        $this->injectFilter( $init , Session::USER_ID , $userKey ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }
}
