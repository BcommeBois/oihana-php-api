<?php

namespace oihana\api\middlewares ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\controllers\Controller ;
use oihana\enums\http\RequestAttribute ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;

use ReflectionException ;

use function oihana\http\helpers\ips\getClientIp ;

/**
 * Resolves the real client IP address once, at the outermost edge of the
 * chain, and stamps it on the request as the {@see self::ATTRIBUTE}
 * attribute so every downstream consumer reads the same trusted value.
 *
 * The resolution delegates to {@see getClientIp} with the configured
 * trusted-proxy allowlist :
 *
 * - **Empty `trustedProxies`** → legacy behaviour : the `X-Forwarded-For`
 *   / `X-Real-IP` / `CF-Connecting-IP` headers are trusted as-is. Fine for
 *   development and direct-TLS deployments, but **spoofable** — a client
 *   can forge any of those headers.
 * - **Non-empty `trustedProxies`** → anti-spoofing : the forwarded chain
 *   is walked right-to-left, trusted hops are skipped, and the first
 *   non-trusted entry is the real client. Headers are honoured only when
 *   the direct hop (`REMOTE_ADDR`) is itself a trusted proxy.
 *
 * ⚠️ **Ordering invariant** : this middleware must sit OUTSIDE every
 * consumer of the client IP (rate limiting, audit logging, session IP,
 * webhook / password audits). Its place is declared by
 * {@see \oihana\api\init\applicationMiddlewares()}, ahead of `RateLimit`
 * (the outermost consumer).
 *
 * ⚠️ **Configuration invariant** : the `trustedProxies` list must contain
 * the actual front proxy (nginx, reverse proxy, load balancer). A list
 * that omits the real proxy makes `getClientIp` fall back to the proxy's
 * own address for every request — collapsing all clients onto a single
 * rate-limit bucket. Leave the list empty unless the deployment sits
 * behind a known proxy.
 *
 * Configuration is injected via `$init` (DI factory pattern, see
 * `definitions/@api/security/middlewares.php`) — the middleware never
 * reads `$this->config[...]` directly.
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class ClientIp extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new ClientIp middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::TRUSTED_PROXIES}: list<string> of bare IPs or CIDR ranges
     *                             - {@see self::ALLOW_PRIVATE}: bool (when false, private / reserved ranges are rejected)
     *                             - {@see self::USE_FORWARDED}: bool (parse the RFC 7239 `Forwarded` header)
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

        $trustedProxies = $init[ self::TRUSTED_PROXIES ] ?? [] ;

        $this->allowPrivate   = (bool) ( $init[ self::ALLOW_PRIVATE ] ?? true ) ;
        $this->trustedProxies = is_array( $trustedProxies ) ? array_values( array_filter( $trustedProxies , 'is_string' ) ) : [] ;
        $this->useForwarded   = (bool) ( $init[ self::USE_FORWARDED ] ?? false ) ;
    }

    /**
     * Initialization key for the allow-private flag.
     */
    public const string ALLOW_PRIVATE = 'allowPrivate' ;

    /**
     * Name of the request attribute carrying the resolved client IP.
     */
    public const string ATTRIBUTE = RequestAttribute::CLIENT_IP ;

    /**
     * Initialization key for the trusted-proxy allowlist.
     */
    public const string TRUSTED_PROXIES = 'trustedProxies' ;

    /**
     * Initialization key for the RFC 7239 `Forwarded` parsing flag.
     */
    public const string USE_FORWARDED = 'useForwarded' ;

    /**
     * Whether private / reserved ranges are accepted as a client IP.
     */
    protected bool $allowPrivate = true ;

    /**
     * Trusted-proxy allowlist (bare IPs or CIDR ranges). Empty = legacy
     * header-trusting behaviour.
     *
     * @var list<string>
     */
    protected array $trustedProxies = [] ;

    /**
     * Whether the RFC 7239 `Forwarded` header is parsed.
     */
    protected bool $useForwarded = false ;

    /**
     * Reads the resolved client IP stamped by this middleware off a PSR-7
     * request. Returns a non-empty string, or `null` when the attribute is
     * absent (middleware not run) or empty.
     *
     * Canonical, type-safe accessor for every downstream consumer — avoids
     * leaking the `mixed` return type of `getAttribute()`.
     */
    public static function from( ?Request $request ) : ?string
    {
        $ip = $request?->getAttribute( self::ATTRIBUTE ) ;

        return is_string( $ip ) && $ip !== '' ? $ip : null ;
    }

    /**
     * Resolves the client IP once and stamps it on the request.
     *
     * @param Request        $request
     * @param RequestHandler $handler
     *
     * @return ResponseInterface
     */
    public function process( Request $request , RequestHandler $handler ) : ResponseInterface
    {
        $ip = getClientIp( $request , $this->trustedProxies , $this->allowPrivate , $this->useForwarded ) ;

        return $handler->handle( $request->withAttribute( self::ATTRIBUTE , $ip ) ) ;
    }
}
