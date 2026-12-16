<?php

namespace oihana\api\middlewares ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\controllers\Controller ;

use oihana\enums\http\HttpStatusCode ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;

use ReflectionException ;

use Slim\Psr7\Response ;

use function oihana\middleware\helpers\host\enforceTrustedHosts ;

/**
 * Rejects requests whose `Host` header is not part of a trusted allowlist,
 * as a defense against Host Header attacks.
 *
 * The `Host` header is written by the caller, not the server — nothing stops
 * an attacker from routing a request to this server with `Host: attacker.com`.
 * That becomes dangerous the moment the application reuses the value to build
 * a URL or a cache key :
 *
 * - **Password-reset poisoning** : a forged `Host` makes the reset link the
 *   app e-mails point to the attacker's domain, leaking the victim's token.
 * - **Cache poisoning** : a response stored with a forged `Host` is served
 *   back to legitimate users.
 *
 * Delegates to {@see enforceTrustedHosts} (from `oihana/php-middleware`),
 * which normalises the header (port stripping, case-folding per RFC 9110),
 * supports exact names and `*.domain.tld` wildcard patterns, and rejects a
 * missing or malformed `Host`. A non-trusted `Host` short-circuits the chain
 * with a `400 Bad Request`.
 *
 * Wired near the top of the chain (inside `SecurityHeaders`, `ResponseTime`
 * and Slim's error middleware, before `ClientIp`) so a poisoned `Host` is
 * rejected before any meaningful work — IP resolution, audit logging, body
 * parsing — takes place. The order is declared by
 * {@see \oihana\api\init\applicationMiddlewares()}.
 *
 * Configuration is injected via `$init` (DI factory pattern, see
 * `definitions/@api/security/middlewares.php`) — the middleware never reads
 * `$this->config[...]` directly.
 *
 * Kill switch : set {@see self::ENABLED} to `false`, OR leave
 * {@see self::ALLOWED_HOSTS} empty, to bypass the guard entirely (every
 * request passes straight to the handler). An empty allowlist is treated as
 * "guard disabled" by the helper, so the protection only activates once the
 * deployment declares its real host names.
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class TrustedHosts extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new TrustedHosts middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ENABLED}: bool
     *                             - {@see self::ALLOWED_HOSTS}: list<string> of exact names or `*.domain.tld` patterns
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $enabled      = $init[ self::ENABLED       ] ?? true ;
        $allowedHosts = $init[ self::ALLOWED_HOSTS ] ?? [] ;

        $this->enabled      = is_bool( $enabled ) ? $enabled : true ;
        $this->allowedHosts = is_array( $allowedHosts ) ? array_values( array_filter( $allowedHosts , 'is_string' ) ) : [] ;
    }

    /**
     * Initialization key for the trusted-host allowlist.
     */
    public const string ALLOWED_HOSTS = 'allowedHosts' ;

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Trusted-host allowlist (exact names or `*.domain.tld` patterns). Empty =
     * guard disabled (the helper lets every request through).
     *
     * @var list<string>
     */
    protected array $allowedHosts = [] ;

    /**
     * Whether the middleware is active. When `false`, every request is
     * forwarded to the handler untouched. Break-glass switch.
     */
    protected bool $enabled = true ;

    /**
     * Rejects the request with `400 Bad Request` when its `Host` header is not
     * part of {@see self::ALLOWED_HOSTS}.
     *
     * @param Request        $request
     * @param RequestHandler $handler
     *
     * @return ResponseInterface
     */
    public function process( Request $request , RequestHandler $handler ) : ResponseInterface
    {
        if( $this->enabled && !enforceTrustedHosts( $request , $this->allowedHosts ) )
        {
            return new Response( HttpStatusCode::BAD_REQUEST ) ;
        }

        return $handler->handle( $request ) ;
    }
}
