<?php

namespace oihana\api\middlewares\traits;

use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\enums\Char;

use function oihana\api\helpers\routing\matchRequestPattern;

/**
 * Shared logic for auth middlewares to check if authentication is enabled
 * and whether the current request is covered by the passthrough list.
 *
 * Consumers (e.g. `CheckJwtAuthentication`, `Authorized`) call
 * {@see self::isPassthrough()} to short-circuit authentication and
 * authorization checks for public endpoints (login flow, health probes,
 * invitation landing, static assets, etc.).
 *
 * The trait is self-contained: state flows in through
 * {@see self::initializeAuthPassthrough()} (typically from the middleware
 * constructor), which reads two init keys:
 *
 * - {@see self::AUTH_ENABLED}       — bool, the global auth toggle
 * - {@see self::PASSTHROUGH_ROUTES} — array of route patterns
 *
 * The trait does **not** reach into `$this->config` anymore; decoupling
 * from the config shape keeps middlewares testable in isolation and aligns
 * this trait with the rest of the project's init-based DI pattern.
 *
 * ### Route pattern syntax
 *
 * Each entry in the passthrough list is matched against the incoming path
 * using {@see self::matchRoute()}. Four building blocks are supported:
 *
 * | Pattern                       | Matches                                 |
 * |-------------------------------|-----------------------------------------|
 * | `/login`                      | exact `/login` only                     |
 * | `/users/:id/sessions`         | `/users/42/sessions` (one segment)      |
 * | `/assets/*`                   | `/assets/logo.svg` (one segment)        |
 * | `/assets/**`                  | `/assets/img/logo.svg` (crosses `/`)    |
 *
 * An entry may name a method : `GET /settings` lets the reading through, and
 * the change of the same address still asks for a token. Without a method, the
 * entry covers them all.
 *
 * Trailing slashes are normalised: `/foo` and `/foo/` are equivalent on
 * both sides of the comparison.
 *
 * ### Security note
 *
 * The default match is **exact**. A plain entry like `/api` will NOT let
 * `/api/users` through — use `/api/**` when a whole subtree should bypass
 * auth. This deliberate design prevents accidentally opening large
 * surfaces of the API through a single config edit.
 *
 * @package oihana\api\middlewares\traits
 * @author  Marc Alcaraz
 */
trait AuthPassthroughTrait
{
    /**
     * Initialization key for the global auth toggle.
     *
     * Value must be a bool. Defaults to `false` — fail closed when
     * the caller forgets to wire the key in the DI definition.
     */
    public const string AUTH_ENABLED = 'authEnabled' ;

    /**
     * Initialization key for the passthrough route list.
     *
     * Value must be a list of route patterns (see class PHPDoc for the
     * supported syntax). Defaults to an empty array.
     */
    public const string PASSTHROUGH_ROUTES = 'passthroughRoutes' ;

    /**
     * True when authentication is globally enabled.
     */
    protected bool $authEnabled = false ;

    /**
     * The list of route patterns that bypass authentication and
     * authorization middlewares.
     *
     * @var array<int,string>
     */
    protected array $passthroughRoutes = [] ;

    /**
     * Initializes the trait state from an `$init` array. Meant to be called
     * from the consumer's constructor:
     *
     * ```php
     * public function __construct( Container $container , array $init = [] )
     * {
     *     parent::__construct( $container , $init ) ;
     *     $this->initializeAuthPassthrough( $init ) ;
     *     // ... rest of the constructor
     * }
     * ```
     *
     * @param array $init Accepts:
     *                    - {@see self::AUTH_ENABLED}       (bool)
     *                    - {@see self::PASSTHROUGH_ROUTES} (array of strings)
     *
     * @return static For method chaining.
     */
    protected function initializeAuthPassthrough( array $init ) :static
    {
        $this->authEnabled       = (bool) ( $init[ self::AUTH_ENABLED ] ?? false ) ;
        $this->passthroughRoutes = (array) ( $init[ self::PASSTHROUGH_ROUTES ] ?? [] ) ;

        return $this ;
    }

    /**
     * Checks if authentication is globally enabled.
     *
     * @return bool True when auth is enabled, false otherwise
     *              (missing/untyped init key defaults to false — fail closed).
     */
    protected function isAuthEnabled() :bool
    {
        return $this->authEnabled ;
    }

    /**
     * Checks whether the incoming request is listed in the passthrough set.
     *
     * The request is compared, path and method, against each configured
     * route pattern via {@see self::matchRoute()}. Returns true on the
     * first match.
     *
     * @param Request $request The PSR-7 request to evaluate.
     *
     * @return bool True when the request matches at least one passthrough
     *              pattern, false otherwise.
     */
    protected function isPassthrough( Request $request ) :bool
    {
        $path   = $request->getUri()->getPath() ;
        $method = $request->getMethod() ;

        return array_any( $this->passthroughRoutes , fn( $route ) => $this->matchRoute( (string) $route , $path , $method ) ) ;
    }

    /**
     * Matches a request against a single passthrough route pattern.
     *
     * Delegates to {@see matchRequestPattern()}, which the rate limiter shares so both read the
     * passthrough list the same way : exact entries, `:name`, `*`, `**`, and the method when one is named.
     *
     * @param string $route  The pattern declared in the passthrough list.
     * @param string $path   The incoming request path.
     * @param string $method The method of the request : without it, a pattern that names one never matches.
     *
     * @return bool True when the request is covered by the pattern.
     */
    protected function matchRoute( string $route , string $path , string $method = Char::EMPTY ) :bool
    {
        return matchRequestPattern( $route , $method , $path ) ;
    }
}
