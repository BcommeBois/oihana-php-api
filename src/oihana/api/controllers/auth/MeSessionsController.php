<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\AuthResponse;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\api\controllers\auth\traits\UserTokensRevokerTrait;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\controllers\traits\inject\InjectFilterTrait;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\controllers\enums\ControllerParam;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\enums\Param;
use oihana\exceptions\BindException;
use oihana\zitadel\enums\ZitadelCookie;

use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\SessionRevocationReason;

use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\operators\equal;
use function oihana\arango\db\operators\notEqual;
use function oihana\core\strings\key;
use function oihana\http\helpers\auth\getBearerToken;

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
     * @param Container $container
     * @param array     $init Supports all DocumentsController keys + {@see self::USERS_MODEL}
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
    }

    use CurrentUserTrait        ,
        InjectFilterTrait       ,
        SessionsRevokerTrait    ,
        UserTokensRevokerTrait  ;

    /**
     * Revokes a specific session for the current user.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @param array $init
     *
     * @return mixed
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
     * @param Request|null $request
     * @param Response|null $response
     *
     * @return mixed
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
            // Prefer the session `_key` resolved upstream by the JWT
            // middleware (request attribute) — it is the authoritative
            // identifier of the originating session row. Fall back to a
            // local lookup-by-tokenHash for legacy code paths where the
            // attribute is unavailable (e.g. tests stubbing the auth
            // middleware out).
            $excludeKey = is_string( $request?->getAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY ) )
                ? $request->getAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY )
                : $this->resolveCurrentSessionKey( $request ) ;

            $revoked = $this->revokeActiveSessions
            (
                $userKey ,
                excludeSessionKey : $excludeKey ,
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
     *    attribute. Falls back to a tokenHash lookup via
     *    {@see self::resolveCurrentSessionKey()} when the attribute is
     *    missing (test harnesses, custom middleware chains).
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
     * @param Request|null  $request
     * @param Response|null $response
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

        $sessionKey = $request?->getAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY ) ;

        if( !is_string( $sessionKey ) || $sessionKey === '' )
        {
            $sessionKey = $this->resolveCurrentSessionKey( $request ) ;
        }

        if( !is_string( $sessionKey ) || $sessionKey === '' )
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
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @param array $init
     *
     * @return mixed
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
     * Overrides OutputDocumentsTrait to mark the session matching
     * the current access token as `current: true`.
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
            $currentHash = $this->getCurrentTokenHash( $request ) ;

            foreach( $documents as $session )
            {
                $session->current = ( $currentHash && ( $session->tokenHash ?? null ) === $currentHash ) ;
            }
        }

        return parent::outputDocuments( $request , $response , $documents , $params , $options ) ;
    }

    // =========================================================================
    // Protected
    // =========================================================================

    /**
     * Extracts the current access token hash from the request.
     *
     * @param Request|null $request The PSR-7 request.
     *
     * @return string|null The SHA-256 hash of the access token.
     */
    protected function getCurrentTokenHash( ?Request $request ) :?string
    {
        if( !$request )
        {
            return null ;
        }

        // RFC 6750 §2.1 — Authorization scheme matched case-insensitively via oihana\http\helpers\auth\getBearerToken().
        $token = getBearerToken( $request ) ?? ( $request->getCookieParams()[ ZitadelCookie::ACCESS_TOKEN ] ?? null ) ;

        return $token ? hash( HashAlgorithm::SHA256 , $token ) : null ;
    }

    /**
     * Resolves the ArangoDB `_key` of the session that originated the current
     * request by looking up its `tokenHash`.
     *
     * Fallback for `deleteAll()` when the upstream JWT middleware did not
     * populate the {@see CheckJwtAuthentication::ATTR_SESSION_KEY} request
     * attribute (e.g. tests, custom middleware chains). Returns `null` when
     * the token cannot be extracted or no matching row exists — `deleteAll()`
     * then revokes every session of the user without exclusion, which is the
     * safe default (the worst case is that the caller's own browser is also
     * logged out, which is the conservative behaviour for a privacy-sensitive
     * operation).
     *
     * @param Request|null $request The PSR-7 request.
     *
     * @return string|null The session `_key`, or null when unresolved.
     */
    protected function resolveCurrentSessionKey( ?Request $request ) :?string
    {
        $tokenHash = $this->getCurrentTokenHash( $request ) ;

        if( $tokenHash === null )
        {
            return null ;
        }

        try
        {
            $session = $this->model?->get([ Arango::KEY => Session::TOKEN_HASH , Arango::VALUE => $tokenHash ]) ;

            $key = $session->_key ?? null ;

            return is_string( $key ) && $key !== '' ? $key : null ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to resolve current session key: " . $e->getMessage() ) ;
            return null ;
        }
    }

    /**
     * Injects a `tokenHash` comparison derived from the client's current access
     * token when the URL filter contains a `current:true|false` clause.
     *
     * - `current:true`  → `doc.tokenHash == @<bind>`
     * - `current:false` → `doc.tokenHash != @<bind>`
     *
     * `tokenHash` is deliberately kept out of the sessions DI `AQL::FILTERS`
     * whitelist (it is a SHA-256 hash of the client's access token and must
     * never be exposed to a URL-level `?filter=` consumer). Using
     * `AQL::CONDITIONS` + `AQL::BINDS` bypasses the whitelist and — since
     * `$init` is not stored in `$params[FILTER]` — guarantees the hash never
     * leaks into the `url` field of the response.
     *
     * The `current` clause itself is NOT stripped from the request: a no-op
     * callable is registered for `Prop::CURRENT` in the sessions DI
     * `AQL::FILTERS` whitelist so the filter pipeline accepts it without
     * emitting a warning and keeps the original `?filter=current:...` visible
     * in the response url.
     *
     * The current token hash is always resolvable here because the request
     * has been authenticated upstream by `CheckJwtAuthentication`. If that
     * invariant ever breaks, the clause is silently dropped and the response
     * falls back to every session of the user.
     *
     * @param Request|null $request The incoming PSR-7 request.
     * @param array        $init    The controller init array — modified in
     *                              place with `AQL::CONDITIONS` + `AQL::BINDS`
     *                              entries when a `current` clause is found.
     *
     * @throws BindException
     */
    protected function injectCurrentFilterCondition( ?Request $request , array &$init ) :void
    {
        if( !$request )
        {
            return ;
        }

        $filterParam = $request->getQueryParams()[ ControllerParam::FILTER ] ?? null ;

        if( !is_string( $filterParam ) || !json_validate( $filterParam ) )
        {
            return ;
        }

        $decoded = json_decode( $filterParam , true ) ;

        if( !is_array( $decoded ) )
        {
            return ;
        }

        $clauses     = isset( $decoded[ FilterParam::KEY ] ) ? [ $decoded ] : $decoded ;
        $currentHash = $this->getCurrentTokenHash( $request ) ;

        if( !$currentHash )
        {
            return ;
        }

        foreach( $clauses as $clause )
        {
            if( !is_array( $clause ) || ( $clause[ FilterParam::KEY ] ?? null ) !== Session::CURRENT )
            {
                continue ;
            }

            $wantCurrent = filter_var( $clause[ FilterParam::VAL ] ?? null , FILTER_VALIDATE_BOOLEAN ) ;
            $localBinds  = is_array( $init[ AQL::BINDS ] ?? null ) ? $init[ AQL::BINDS ] : [] ;

            $condition = $wantCurrent
                       ? equal   ( key( Session::TOKEN_HASH , AQL::DOC ) , aqlBind( $currentHash , $localBinds , 'meSessionsCurrentHash' ) )
                       : notEqual( key( Session::TOKEN_HASH , AQL::DOC ) , aqlBind( $currentHash , $localBinds , 'meSessionsCurrentHash' ) ) ;

            $init[ AQL::CONDITIONS ][] = $condition ;
            $init[ AQL::BINDS ]        = $localBinds ;
        }
    }
}
