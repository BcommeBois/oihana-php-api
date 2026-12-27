<?php

namespace oihana\api\controllers\auth;

use ReflectionException;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\medias\controllers\traits\MediaHeldTrait;
use oihana\api\medias\enums\MediaRelation;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\controllers\enums\ControllerParam;
use oihana\controllers\enums\Skin;
use oihana\controllers\traits\prepare\PrepareSkin;
use oihana\enums\http\HttpStatusCode;
use oihana\exceptions\BindException;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Returns a single property of the currently authenticated user.
 *
 * Mirrors the generic `PropertyController` pattern (which resolves the user
 * from `$args[Schema::ID]`) but adapted to the `/me/*` routes which resolve
 * the user from the JWT subject claim.
 *
 * Typical usage:
 *
 *   - `GET /me/roles`       → `$user->roles`        (edges hydrated, skin FULL of the parent)
 *   - `GET /me/permissions` → `$user->permissions`  (direct permissions via `user_has_permissions`)
 *
 * No AQL is written here : the skin configuration of the `users` collection drives
 * what gets returned. The account is read with its FULL skin, unless the definition
 * names another one with {@see ControllerParam::SKIN_DEFAULT} — the whole account is
 * a lot to read for one property that a lighter skin serves as well. The request
 * never chooses it.
 *
 * For the Casbin-deduplicated union of roles + direct permissions, use
 * `MePermissionsController` on `/me/permissions/effective` instead — this
 * controller is purely DB-level.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MePropertyController extends Controller
{
    /**
     * Creates a new MePropertyController instance.
     *
     * @param Container            $container
     * @param array<string, mixed> $init Supports:
     *                        - {@see self::USERS_MODEL}: Documents model for `users`
     *                        - {@see self::PROPERTY}: name of the user property to expose
     *                        - {@see ControllerParam::SKIN_DEFAULT}: the skin the user is read with (optional, FULL)
     *                        - {@see MediaRelation::HELD}, {@see MediaRelation::HELD_READER}: the media of the records
     *                          held (optional), their paths told from the user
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

        $this->initializeMediaHeld ( $container , $init ) ;
        $this->initializeSkins     ( $init ) ;
        $this->initializeUsersModel( $init , $container ) ;

        $this->property = (string) ( $init[ self::PROPERTY ] ?? '' ) ;
    }

    use CurrentUserTrait ,
        MediaHeldTrait   ,
        PrepareSkin      ;

    /**
     * Initialization key for the target property name (e.g. `Prop::ROLES`, `Prop::PERMISSIONS`).
     */
    public const string PROPERTY = 'property' ;

    /**
     * The target property name on the user document.
     */
    protected string $property = '' ;

    /**
     * Returns only the configured property of the current user.
     *
     * @param Request|null  $request
     * @param Response|null $response
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function get( ?Request $request = null , ?Response $response = null ) :mixed
    {
        $userId = $this->getCurrentUserId( $request ) ;

        if( !$userId )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        if( !$this->usersModel || $this->property === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Users model or property not configured' ) ;
        }

        $user = $this->usersModel->get
        ([
            Arango::KEY   => Schema::IDENTIFIER ,
            Arango::VALUE => $userId ,
            Arango::SKIN  => $this->skinDefault ?? Skin::FULL ,
        ]) ;

        if( !$user )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
        }

        $this->showMediaHeld( $request , $user ) ;

        $value = $user->{ $this->property } ?? null ;

        return $this->success( $request , $response , $value ) ;
    }
}
