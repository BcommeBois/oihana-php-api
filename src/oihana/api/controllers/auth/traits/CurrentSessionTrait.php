<?php

namespace oihana\api\controllers\auth\traits;

use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\controllers\enums\ControllerParam;
use oihana\enums\HashAlgorithm;
use oihana\exceptions\BindException;
use oihana\zitadel\enums\ZitadelCookie;

use org\schema\constants\Schema;

use Psr\Http\Message\ServerRequestInterface as Request;

use Throwable;

use xyz\oihana\schema\auth\Session;

use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\operators\equal;
use function oihana\arango\db\operators\notEqual;
use function oihana\core\strings\key;
use function oihana\http\helpers\auth\getBearerToken;

/**
 * Tells, among the sessions a controller lists, the one the request comes from.
 *
 * A session is recognized by its key, which the authentication middleware gives with the request
 * ({@see CheckJwtAuthentication::ATTR_SESSION_KEY}). The model has no need to serve `tokenHash`, the hash of the access token.
 *
 * The class that uses it is a `DocumentsController` whose model holds the sessions.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait CurrentSessionTrait
{
    /**
     * Returns the key of the session the request comes from.
     *
     * The key the authentication middleware gave comes first. Without it — a test, another chain of middlewares — the session
     * is looked for by the hash of the access token.
     *
     * @param Request|null $request The request.
     *
     * @return string|null The key of the session ; null when none can be told, as for a service, which has no session.
     */
    protected function currentSessionKey( ?Request $request ) :?string
    {
        $key = $request?->getAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY ) ;

        return is_string( $key ) && $key !== '' ? $key : $this->resolveCurrentSessionKey( $request ) ;
    }

    /**
     * Writes `current` on each session : true on the one the request comes from, false on the others. A row without a key, a
     * group of `?group=`, is not a session, and is left as it is.
     *
     * @param Request|null  $request  The request.
     * @param array<object> $sessions The sessions about to be shown.
     *
     * @return void
     */
    protected function flagCurrentSession( ?Request $request , array $sessions ) :void
    {
        $current = $this->currentSessionKey( $request ) ;

        foreach( $sessions as $session )
        {
            $key = $session->{ Schema::_KEY } ?? null ;

            if( $key !== null )
            {
                $session->{ Session::CURRENT } = $key === $current ;
            }
        }
    }

    /**
     * Extracts the hash of the access token from the request.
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
     * falls back to every session the list would hold without it.
     *
     * @param Request|null $request The incoming PSR-7 request.
     * @param array        $init    The controller init array — modified in
     *                              place with `AQL::CONDITIONS` + `AQL::BINDS`
     *                              entries when a `current` clause is found.
     *
     * @return void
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

    /**
     * Resolves the ArangoDB `_key` of the session that originated the current
     * request by looking up its `tokenHash`.
     *
     * Fallback of {@see self::currentSessionKey()} when the upstream JWT
     * middleware did not populate the {@see CheckJwtAuthentication::ATTR_SESSION_KEY}
     * request attribute (e.g. tests, custom middleware chains). A lookup that
     * fails is logged, and tells no session.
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
}
