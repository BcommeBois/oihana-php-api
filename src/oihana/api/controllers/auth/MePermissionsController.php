<?php

namespace oihana\api\controllers\auth;

use Casbin\Exceptions\CasbinException;
use DI\Container;

use DI\DependencyException;
use DI\NotFoundException;

use oihana\auth\casbin\traits\EnforcerTrait;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\controllers\Controller;
use oihana\enums\Output;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use ReflectionException;

use function oihana\auth\helpers\casbinSafeSubject;

/**
 * Returns the resolved permissions for the currently authenticated user.
 *
 * Uses Casbin's getImplicitPermissionsForUser() to return ALL permissions
 * (direct + inherited via roles) for the user identified by the JWT token.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MePermissionsController extends Controller
{
    use EnforcerTrait ;

    /**
     * Creates a new MePermissionsController instance.
     *
     * @param Container $container
     * @param array     $init Supports:
     *                        - {@see self::ENFORCER}: Casbin Enforcer service ID or instance
     *                        - {@see self::DOMAIN}: The API domain identifier string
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

        $this->initializeEnforcer( $init , $container ) ;
        $this->domain   = $init[ self::DOMAIN ] ?? '' ;
    }

    /**
     * Initialization key for the API domain identifier.
     */
    public const string DOMAIN = 'domain' ;

    /**
     * The API domain identifier.
     */
    protected string $domain = '' ;

    /**
     * Returns the resolved permissions for the current user.
     *
     * @param Request|null $request
     * @param Response|null $response
     *
     * @return mixed
     *
     * @throws CasbinException
     */
    public function get( ?Request $request = null , ?Response $response = null ) :mixed
    {
        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        if( !$userId )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        if( !$this->enforcer )
        {
            return $this->success( $request , $response , [] ) ;
        }

        $permissions = $this->enforcer->getImplicitPermissionsForUser( casbinSafeSubject( (string) $userId ) , $this->domain ) ;

        // Format: array of [sub, dom, obj, act, eft]
        $result = array_map( fn( array $p ) =>
        [
            'subject' => $p[0] ?? '' ,
            'domain'  => $p[1] ?? '' ,
            'object'  => $p[2] ?? '' ,
            'action'  => $p[3] ?? '' ,
            'effect'  => $p[4] ?? 'allow' ,
        ]
        , $permissions ) ;

        $total = count( $result ) ;

        return $this->success( $request , $response , $result , [ Output::TOTAL => $total ] ) ;
    }
}
