<?php

namespace oihana\api\controllers\auth;

use Casbin\Exceptions\CasbinException;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\auth\casbin\traits\EnforcerTrait;
use oihana\auth\enums\CasbinSubject;
use oihana\auth\enums\PermissionEffect;
use oihana\arango\auth\traits\models\ServicesModelTrait;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\Output;
use oihana\enums\http\HttpStatusCode;

use oihana\exceptions\BindException;
use oihana\exceptions\ValidationException;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use xyz\oihana\schema\constants\Oihana;

use function oihana\auth\helpers\casbinSafeSubject;

/**
 * Returns the effective permissions of any service (M2M / Service Account),
 * resolved through Casbin.
 *
 * Mirrors {@see UsersPermissionsEffectiveController} but for an arbitrary
 * service identified by its ArangoDB `_key`. The controller looks up the
 * service document, reads the `identifier` property (Casbin subject of the
 * shape `service:{_key}`) and feeds it to
 * `Casbin::getImplicitPermissionsForUser()` to retrieve the deduplicated
 * union of the service's direct and policy-inherited permissions.
 *
 * The response shape matches `/me/permissions` for consistency — an array
 * of objects `{subject, domain, object, action, effect}` plus a `total`
 * count in the envelope.
 *
 * Guarded by the Casbin permission `services.permissions.effective:get`.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class ServicesPermissionsEffectiveController extends Controller
{
    use EnforcerTrait       ,
        ServicesModelTrait  ;

    /**
     * Creates a new ServicesPermissionsEffectiveController instance.
     *
     * @param Container $container
     * @param array     $init Supports:
     *                        - {@see self::SERVICES_MODEL}: Documents model for `services`
     *                        - {@see self::ENFORCER}: Casbin Enforcer service ID or instance
     *                        - {@see self::DOMAIN}: the API domain identifier string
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

        $this->initializeServicesModel( $init , $container ) ;
        $this->initializeEnforcer( $init , $container ) ;
        $this->domain = $init[ self::DOMAIN ] ?? '' ;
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
     * Returns the effective permissions for the service identified by `{id}`.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args Route placeholders. Expects `Schema::ID` (the service `_key`).
     *
     * @return mixed
     *
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ArangoException
     * @throws BindException
     * @throws ValidationException
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        $id = $args[ Schema::ID ] ?? null ;

        if( !$id )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing service id' ) ;
        }

        if( !$this->servicesModel )
        {
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Services model not configured' ) ;
        }

        $service = $this->servicesModel->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $id ]) ;

        if( !$service )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Service not found' ) ;
        }

        if( !$this->enforcer )
        {
            return $this->success( $request , $response , [] , [ Output::TOTAL => 0 ] ) ;
        }

        // M2M services use a NAMESPACED Casbin subject `service:{_key}`
        // (cf. CasbinPolicySyncServiceTrait::resolveServiceSubject) —
        // NOT the raw Zitadel identifier. The PKCE counterpart on
        // /users/{id}/permissions/effective uses the identifier
        // directly because PKCE callers keep the raw subject.
        $serviceKey = $service->_key ?? null ;

        if( !$serviceKey )
        {
            return $this->success( $request , $response , [] , [ Output::TOTAL => 0 ] ) ;
        }

        $permissions = $this->enforcer->getImplicitPermissionsForUser( casbinSafeSubject( CasbinSubject::SERVICE_PREFIX . $serviceKey ) , $this->domain ) ;

        // Format matches /me/permissions : array of [sub, dom, obj, act, eft]
        $result = array_map( fn( array $p ) =>
        [
            Oihana::SUBJECT => $p[0] ?? '' ,
            Oihana::DOMAIN  => $p[1] ?? '' ,
            Oihana::OBJECT  => $p[2] ?? '' ,
            Oihana::ACTION  => $p[3] ?? '' ,
            Oihana::EFFECT  => $p[4] ?? PermissionEffect::ALLOW ,
        ]
        , $permissions ) ;

        return $this->success( $request , $response , $result , [ Output::TOTAL => count( $result ) ] ) ;
    }
}
