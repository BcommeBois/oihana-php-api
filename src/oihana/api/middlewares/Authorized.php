<?php

namespace oihana\api\middlewares;

use ReflectionException;

use Casbin\Exceptions\CasbinException;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\auth\casbin\traits\EnforcerTrait;
use oihana\api\enums\ApiReason;
use oihana\api\middlewares\traits\AuthPassthroughTrait;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

use Slim\Psr7\Response;

use function oihana\api\helpers\routing\casbinRoutePattern;
use function oihana\auth\helpers\casbinSafeSubject;

/**
 * Casbin Authorization Middleware.
 *
 * Checks if the authenticated user has permission to access the requested route
 * using the Casbin RBAC enforcer. Requires CheckJwtAuthentication to run first
 * to set the `userId` request attribute.
 *
 * All configuration is injected via the `$init` array:
 * - `enforcer` : Casbin Enforcer service ID or instance
 * - `domain`   : The API domain identifier for Casbin policies
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class Authorized extends Controller implements MiddlewareInterface
{
    use AuthPassthroughTrait ,
        EnforcerTrait        ;

    /**
     * Creates a new Authorized instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports: enforcer, domain,
     *                             {@see AuthPassthroughTrait::AUTH_ENABLED},
     *                             {@see AuthPassthroughTrait::PASSTHROUGH_ROUTES}.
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

        $this->initializeAuthPassthrough( $init ) ;

        $this->initializeEnforcer( $init , $container ) ;
        $this->domain   = $init[ self::DOMAIN ] ?? '' ;
    }

    /**
     * Initialization key for the API domain identifier.
     */
    public const string DOMAIN = 'domain' ;

    /**
     * The API domain identifier for Casbin policies.
     */
    protected string $domain = '' ;

    /**
     * Process an incoming server request and check authorization.
     *
     * @param Request $request Incoming PSR-7 request
     * @param RequestHandler $handler Next request handler
     *
     * @return ResponseInterface The resulting response
     *
     * @throws CasbinException
     */
    public function process( Request $request , RequestHandler $handler ) :ResponseInterface
    {
        // Skip if auth is disabled or route is in passthrough list
        if( !$this->isAuthEnabled() || $this->isPassthrough( $request ) )
        {
            return $handler->handle( $request ) ;
        }

        // Get user ID from request attributes (set by CheckJwtAuthentication)
        $userId = $request->getAttribute( RequestAttribute::USER_ID ) ;

        if( !$userId )
        {
            return $this->fail( $request , new Response() , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        if( !$this->enforcer )
        {
            // Enforcer not available (auth disabled at enforcer level)
            return $handler->handle( $request ) ;
        }

        // Enforce permission. The request path is canonicalised to the
        // Slim route template (`/customers/{id}` -> `/customers/:id`) so
        // the Casbin matcher can rely on strict string equality. The
        // legacy `keyMatch2` matcher used `:id` as a wildcard, which
        // silently allowed `/customers/count` through any `customers:get`
        // permission. See casbinRoutePattern() for the full rationale.
        $path   = casbinRoutePattern( $request ) ;
        $method = $request->getMethod() ;

        // Normalise the user subject to dodge PHP's numeric-string→int array
        // key coercion which otherwise breaks Casbin's in-memory role
        // manager. See casbinSafeSubject() for the rationale.
        $subject = casbinSafeSubject( (string) $userId ) ;

        $allowed = $this->enforcer->enforce( $subject , $this->domain , $path , $method ) ;

        if( !$allowed )
        {
            $this->logger?->info( "Access denied: user=$userId domain=$this->domain path=$path method=$method" ) ;
            return $this->fail( $request , new Response() , HttpStatusCode::FORBIDDEN , 'Access denied' , [ Output::REASON => ApiReason::PERMISSION_DENIED ] ) ;
        }

        return $handler->handle( $request ) ;
    }
}
