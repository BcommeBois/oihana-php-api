<?php

namespace oihana\api\controllers\auth;

use Casbin\Exceptions\CasbinException;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\auth\casbin\traits\EnforcerTrait;
use oihana\auth\enums\PermissionEffect;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\Output;
use oihana\enums\http\HttpStatusCode;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use xyz\oihana\schema\constants\Oihana;

use function oihana\auth\helpers\casbinSafeSubject;

/**
 * Returns the effective permissions of any user, resolved through Casbin.
 *
 * Mirrors MePermissionsController but for an arbitrary user identified by
 * their ArangoDB `_key`. The controller looks up the user document, reads
 * the `identifier` property (Zitadel subject) and feeds it to
 * Casbin::getImplicitPermissionsForUser() to retrieve the deduplicated
 * union of the user's direct and role-inherited permissions.
 *
 * The response shape matches `/me/permissions` for consistency — an array
 * of objects `{subject, domain, object, action, effect}` plus a `total`
 * count in the envelope.
 *
 * Guarded by the Casbin permission `users.permissions.effective:get`.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UsersPermissionsEffectiveController extends Controller
{
    use EnforcerTrait    ,
        UsersModelTrait  ;

    /**
     * Creates a new UsersPermissionsEffectiveController instance.
     *
     * @param Container $container
     * @param array     $init Supports:
     *                        - {@see self::USERS_MODEL}: Documents model for `users`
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

        $this->initializeUsersModel( $init , $container ) ;
        $this->initializeEnforcer( $init , $container ) ;
        $this->domain     = $init[ self::DOMAIN ] ?? '' ;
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
     * Returns the effective permissions for the user identified by `{id}`.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args Route placeholders. Expects `Schema::ID` (the user `_key`).
     *
     * @return mixed
     *
     * @throws CasbinException
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        $id = $args[ Schema::ID ] ?? null ;

        if( !$id )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user id' ) ;
        }

        if( !$this->usersModel )
        {
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Users model not configured' ) ;
        }

        $user = $this->usersModel->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $id ]) ;

        if( !$user )
        {
            return $this->success( $request , $response , null ) ;
        }

        $identifier = $user->identifier ?? null ;

        if( !$identifier )
        {
            // User exists but has no Zitadel identifier — no permissions can be resolved.
            return $this->success( $request , $response , [] , [ Output::TOTAL => 0 ] ) ;
        }

        if( !$this->enforcer )
        {
            return $this->success( $request , $response , [] , [ Output::TOTAL => 0 ] ) ;
        }

        $permissions = $this->enforcer->getImplicitPermissionsForUser( casbinSafeSubject( (string) $identifier ) , $this->domain ) ;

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
