<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\CasbinSyncTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\api\auth\enums\PermissionAccess;
use oihana\api\auth\PermissionHolders;
use oihana\api\controllers\auth\traits\ApiResolverTrait;
use oihana\api\medias\controllers\traits\MediaHeldTrait;
use oihana\api\medias\controllers\traits\MediaPortraitTrait;
use oihana\api\medias\enums\MediaRelation;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\enums\Arango;
use oihana\auth\enums\PermissionEffect;
use oihana\enums\Char;
use oihana\enums\http\HttpStatusCode;
use oihana\exceptions\BindException;
use oihana\exceptions\ValidationException;
use oihana\reflect\exceptions\ConstantException;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

use xyz\oihana\schema\constants\Oihana;

use function oihana\core\container\resolveDependency;

/**
 * Permissions controller with automatic resolution of `isPartOf`.
 *
 * Extends the generic DocumentsController to pre-normalize the `isPartOf`
 * field before POST reaches the validation and edge-creation pipeline:
 *
 * - If the body omits `isPartOf` (or sends an empty string), the controller
 *   falls back on the active API identifier declared in `[auth.api]` config.
 *   This is the common path for the current mono-API UI — the admin does not
 *   have to know about the `apis` collection at all.
 * - If the body carries `isPartOf` as an identifier string (e.g. `"my-api"`)
 *   rather than a raw ArangoDB `_key`, the controller resolves it to the `_key`
 *   via the `apis` model. This enables the future multi-API admin UI to work
 *   with stable human identifiers instead of opaque document keys.
 * - If the body already carries a valid `_key`, it is left untouched.
 *
 * The contract of the CustomRules::APIS_HAS_API validation rule is preserved:
 * by the time the parent controller validates, `isPartOf` is always a valid
 * `_key` when the resolution succeeds, or an unknown value that fails
 * validation with a clear 400 error.
 *
 * {@see access()} reads who holds a permission ({@see PermissionHolders}). With {@see MediaRelation::HELD}, the roles and the
 * policies it lists have their icon ; with {@see MediaRelation::PORTRAITS}, the users have their photo.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class PermissionsController extends DocumentsController
{
    /**
     * Creates a new PermissionsController instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports the parent `DocumentsController` keys plus:
     *                             - {@see ApiResolverTrait::APIS_MODEL}: service ID or instance of the `apis` Documents model
     *                             - {@see ApiResolverTrait::DEFAULT_IDENTIFIER}: identifier of the active API (from `[auth.api]`)
     *                             - {@see self::CASBIN_SYNC}: optional Casbin policy sync service. The cleanup of
     *                               derived `rbac` policies on DELETE is wired automatically via the
     *                               permissions model `beforeDelete` signal — see
     *                               `CasbinPolicySync::registerPermissionDelete`. Kept here so future
     *                               consumers of the trait can resolve the service if needed.
     *                             - {@see self::HOLDERS}: the {@see PermissionHolders}, as an instance or a service of
     *                               the container, needed by {@see access()} only
     *                             - {@see self::REQUIRES}: the subject of the permission that shows each list of
     *                               {@see access()}, in place of {@see self::READERS}
     *                             - {@see MediaRelation::HELD} and {@see MediaRelation::HELD_READER}: the media of the
     *                               records {@see access()} lists, by path — `roles`, `policies`
     *                             - {@see MediaRelation::PORTRAITS}: the photo of the users {@see access()} lists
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

        $this->initializeApiResolver   ( $init , $container ) ;
        $this->initializeCasbinSync    ( $init , $container ) ;
        $this->initializeMediaHeld     ( $container , $init ) ;
        $this->initializeMediaPortraits( $container , $init ) ;

        $holders  = resolveDependency( $init[ self::HOLDERS ] ?? null , $container ) ;
        $requires = $init[ self::REQUIRES ] ?? null ;
        $requires = is_array( $requires ) ? $requires : [] ;

        $this->holders = $holders instanceof PermissionHolders ? $holders : null ;

        foreach( self::READERS as $list => $subject )
        {
            $named = $requires[ $list ] ?? null ;

            $this->requires[ $list ] = is_string( $named ) ? $named : $subject ;
        }
    }

    use ApiResolverTrait   ,
        CasbinSyncTrait    ,
        MediaHeldTrait     ,
        MediaPortraitTrait ;

    /**
     * The method that reads who holds a permission, the one its route calls.
     */
    public const string ACCESS = 'access' ;

    /**
     * The option of the holders of a permission : a {@see PermissionHolders} instance, or its service in the container.
     */
    public const string HOLDERS = 'holders' ;

    /**
     * How many users {@see access()} gives when neither the request nor the controller tells.
     */
    public const int LIMIT = 50 ;

    /**
     * The subject of the permission that shows each list of {@see access()} : the one that lists the resource itself.
     *
     * @var array<string, string>
     */
    public const array READERS =
    [
        Oihana::ROLES    => 'roles:list'    ,
        Oihana::POLICIES => 'policies:list' ,
        Oihana::SERVICES => 'services:list' ,
        Oihana::USERS    => 'users:list'    ,
    ] ;

    /**
     * The option that names other subjects than {@see self::READERS}, by list.
     */
    public const string REQUIRES = 'requires' ;

    /**
     * Name of the body field that carries the parent API reference.
     */
    protected const string FIELD_IS_PART_OF = 'isPartOf' ;

    /**
     * Reads who holds a permission ; null when the project declares none.
     */
    protected ?PermissionHolders $holders = null ;

    /**
     * The subject of the permission that shows each list of {@see access()}.
     *
     * @var array<string, string>
     */
    protected array $requires = self::READERS ;

    /**
     * Reads who holds a permission : `GET /permissions/{id}/access` — the roles, the policies, the services and the
     * users, each told whether it is given the permission itself and through what it comes
     * ({@see PermissionHolders::read()}).
     *
     * The users come by page : `?limit=` and `?offset=`, `users.total` telling how many they are.
     *
     * A list the caller has no right to read is **absent** : without `users:list`, no `users`. It is so for every list
     * when the rights cannot be asked — no request, no account, no enforcer.
     *
     * A permission that does not exist answers `404`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the permission.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the holders without a response.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    public function access( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        if( $this->holders === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'The holders of a permission are not configured' ) ;
        }

        $id         = $args[ Schema::ID ] ?? null ;
        $permission = is_string( $id ) && $id !== '' ? $this->model->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $id ]) : null ;

        if( !is_object( $permission ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Permission not found' ) ;
        }

        $authorizer = $this->buildPermissionAuthorizer( $request ) ;
        $shown      = $authorizer === null ? [] : array_keys( array_filter( $this->requires , $authorizer ) ) ;

        $access =
        [
            PermissionAccess::PERMISSION =>
            [
                Schema::_KEY    => $id ,
                Oihana::SUBJECT => $permission->{ Oihana::SUBJECT } ?? null ,
                Oihana::EFFECT  => $permission->{ Oihana::EFFECT  } ?? PermissionEffect::ALLOW ,
            ] ,
            ...$this->holders->read
            (
                permission : $id ,
                shown      : $shown ,
                limit      : $this->prepareLimit ( $request , defaultValue : self::LIMIT ) ,
                offset     : $this->prepareOffset( $request ) ,
            )
        ] ;

        $this->showMediaHeld( $request , $access ) ;
        $this->showMediaPortraits( $access , Oihana::USERS . Char::DOT . PermissionAccess::ITEMS ) ;

        return $this->success( $request , $response , $access ) ;
    }

    /**
     * Creates a new permission. Normalizes the body's `isPartOf` field and then
     * delegates to the parent POST handler.
     *
     * @param Request|null  $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args Route placeholders.
     * @param array         $init Optional settings for the model layer.
     *
     * @return mixed The parent's response, or a validation error when the
     *               resolution cannot produce a known API.
     *
     * @throws Throwable
     */
    public function post
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        if( $request !== null )
        {
            $body = $request->getParsedBody() ;
            $body = is_array( $body ) ? $body : [] ;

            $resolved = $this->resolveApiKey( $body[ self::FIELD_IS_PART_OF ] ?? null ) ;

            if( $resolved !== null )
            {
                $body[ self::FIELD_IS_PART_OF ] = $resolved ;
                $request = $request->withParsedBody( $body ) ;
            }
        }

        return parent::post( $request , $response , $args , $init ) ;
    }
}
