<?php

namespace oihana\api\controllers\auth;

use Casbin\Exceptions\CasbinException;
use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use InvalidArgumentException;
use LogicException;
use ReflectionException;
use Throwable;
use oihana\api\controllers\auth\traits\AccountPhotoWriteTrait;
use oihana\api\controllers\auth\traits\LevelHierarchyGuardTrait;
use oihana\api\controllers\auth\traits\SuperadminGuardTrait;
use oihana\api\medias\Catalogues;
use oihana\api\medias\MediaCopier;
use oihana\api\medias\Storages;
use oihana\api\medias\controllers\traits\MediaFileTrait;
use oihana\api\medias\controllers\traits\MediaPortraitWriteTrait;
use oihana\api\medias\enums\MediaProp;
use oihana\api\medias\enums\MediaQuery;
use oihana\api\middlewares\ConditionalRequest;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use oihana\exceptions\BindException;
use oihana\files\exceptions\FileException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use function oihana\api\medias\helpers\mediaLargestSize;
use function oihana\core\container\resolveDependency;

/**
 * The photo of a user : read by whoever sees the users, changed by who manages the account.
 *
 * - **GET /users/{id}/image** — the file. `?size=<name>` gives one of its copies ; without it, the largest one : the file
 *   sent, which may hold where the photo was taken, is never served when its catalogue makes copies.
 * - **POST /users/{id}/image** — a `multipart/form-data` form with one file under `file` : it takes the place of the photo there.
 * - **DELETE /users/{id}/image** — takes the photo out. Without one, nothing changes.
 * - **PATCH /users/{id}/image** — `{ "account" : false }` leaves the photo of the Zitadel account aside, `true` takes it back.
 *
 * The last three answer the photo to show from now on, or null.
 *
 * No right on the catalogue of the photos is asked : the permission of each route is enough, and the catalogue stays closed.
 *
 * ## Who may change it
 *
 * The rules are those of `PATCH /users/{id}` ({@see UsersController::patch()}) : the photo of a `superadmin` is changed by
 * himself only, that of anyone else by a caller of a strictly higher level ; a caller always changes his own.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UsersImageController extends Controller
{
    /**
     * Creates a new UsersImageController instance.
     *
     * @param Container            $container
     * @param array<string, mixed> $init      Accepts :
     *                                        - {@see self::CATALOGUES}, {@see self::COPIER} and {@see self::STORAGES} : to read the file
     *                                        - {@see self::USERS_MODEL}, {@see self::ROLES_MODEL} and {@see self::USER_HAS_ROLES} : to know who may change it
     *                                        - {@see self::ACCOUNT_PHOTOS} (optional) : the photo of the accounts, for `PATCH`
     *                                        - {@see self::LEVEL_HIERARCHY_BYPASS_SUBJECT} (optional)
     *                                        - {@see self::SERVICE_CALL} (optional)
     *                                        - {@see \oihana\api\medias\enums\MediaRelation::PORTRAITS} : what holds the photos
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

        $this->initializeAccounts( $container , $init ) ;

        $this->initializeAccountPhotos  ( $init , $container )
             ->initializeLevelHierarchy ( $init )
             ->initializeRolesModel     ( $init , $container )
             ->initializeUserHasRoles   ( $init , $container )
             ->initializeMediaPortraits ( $container , $init ) ;

        $catalogues = resolveDependency( $init[ self::CATALOGUES ] ?? null , $container ) ;
        $copier     = resolveDependency( $init[ self::COPIER     ] ?? null , $container ) ;
        $storages   = resolveDependency( $init[ self::STORAGES   ] ?? null , $container ) ;

        if( !$catalogues instanceof Catalogues || !$copier instanceof MediaCopier || !$storages instanceof Storages )
        {
            throw new InvalidArgumentException( 'The controller of the photo of the users needs the catalogues, the copier and the storages, as instances or services of the container.' ) ;
        }

        $this->catalogues = $catalogues ;
        $this->copier     = $copier     ;
        $this->storages   = $storages   ;
    }

    use AccountPhotoWriteTrait   ,
        LevelHierarchyGuardTrait ,
        MediaFileTrait           ,
        MediaPortraitWriteTrait  ,
        SuperadminGuardTrait     ;

    /**
     * Initialization key of the register of the catalogues : an instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * Initialization key of what makes and reads the copies : an instance, or its service in the container.
     */
    public const string COPIER = 'copier' ;

    /**
     * Initialization key of the register of the storages : an instance, or its service in the container.
     */
    public const string STORAGES = 'storages' ;

    /**
     * What a caller who may not change the photo of a superadmin is told.
     */
    private const string SUPERADMIN_RULE = 'The photo of a superadmin is changed by its owner only, through /me/image.' ;

    /**
     * The register of the catalogues.
     */
    protected Catalogues $catalogues ;

    /**
     * Handles `DELETE /users/{id}/image`.
     *
     * @param Request|null         $request  The PSR-7 request.
     * @param Response|null        $response The PSR-7 response.
     * @param array<string, mixed> $args     Route placeholders (expects `id`).
     *
     * @return mixed
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        return $this->change( $request , $response , $args , $this->clearPortrait( ... ) ) ;
    }

    /**
     * Handles `GET /users/{id}/image`. A user without a photo answers as one that does not exist : `404`.
     * So does one whose photo is that of his account : it is read at its own address.
     *
     * @param Request|null         $request  The PSR-7 request.
     * @param Response|null        $response The PSR-7 response.
     * @param array<string, mixed> $args     Route placeholders (expects `id`).
     *
     * @return Response|null Null without a response.
     *
     * @throws BindException
     * @throws CasbinException
     * @throws FileException When the file of the photo cannot be read.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] ) :?Response
    {
        if( $response === null )
        {
            return null ;
        }

        $id    = self::userKey( $args ) ;
        $photo = $id === null ? null : $this->portraits()->find( $id ) ;

        if( $photo === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $storages = $this->storages ?? throw new LogicException( 'The controller of the photo of the users needs the storages.' ) ;

        $rules = $this->catalogues->get( self::text( $photo , MediaProp::CATALOGUE ) ) ;
        $size  = $request?->getQueryParams()[ MediaQuery::SIZE ] ?? ( $rules === null ? null : mediaLargestSize( $rules , $photo )?->name ) ;

        return $size !== null
             ? $this->copy( $request , $response , $rules , $photo , $size )
             : $this->original( $request , $response , $storages , $photo , ConditionalRequest::CACHE_CONTROL_READ ) ;
    }

    /**
     * Handles `PATCH /users/{id}/image`.
     *
     * @param Request|null         $request  The PSR-7 request.
     * @param Response|null        $response The PSR-7 response.
     * @param array<string, mixed> $args     Route placeholders (expects `id`).
     *
     * @return mixed
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        return $this->change( $request , $response , $args , $this->chooseAccountPhoto( ... ) ) ;
    }

    /**
     * Handles `POST /users/{id}/image`.
     *
     * @param Request|null         $request  The PSR-7 request.
     * @param Response|null        $response The PSR-7 response.
     * @param array<string, mixed> $args     Route placeholders (expects `id`).
     *
     * @return mixed
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        return $this->change( $request , $response , $args , $this->receivePortrait( ... ) ) ;
    }

    /**
     * Checks that the caller may change the photo of a user, then changes it.
     *
     * @param Request|null                                     $request
     * @param Response|null                                    $response
     * @param array<string, mixed>                             $args
     * @param callable( ?Request , ?Response , string ) :mixed $change   What changes the photo of a person.
     *
     * @return mixed
     */
    private function change( ?Request $request , ?Response $response , array $args , callable $change ) :mixed
    {
        try
        {
            $id      = self::userKey( $args ) ;
            $current = $id === null ? null : $this->resolveLevelHierarchyTarget( $id ) ;

            if( $id === null || $current === null )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
            }

            $caller = $this->getCurrentUserId( $request ) ;

            if( $caller === null || ( $current->identifier ?? null ) !== $caller )
            {
                $denied = $this->ensureNotSuperadmin( $request , $response , $id , self::SUPERADMIN_RULE )
                       ?? $this->ensureLevelHierarchy( $request , $response , $current ) ;

                if( $denied !== null )
                {
                    return $denied ;
                }
            }

            return $change( $request , $response , $id ) ;
        }
        catch( Throwable $e )
        {
            $this->error( 'The photo of a user could not be changed : ' . $e->getMessage() ) ;

            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'The photo could not be changed' ) ;
        }
    }

    /**
     * Returns the key of the user a route names ; null without one.
     *
     * @param array<string, mixed> $args
     */
    private static function userKey( array $args ) :?string
    {
        $id = $args[ Arango::ID ] ?? null ;

        return is_string( $id ) && $id !== '' ? $id : null ;
    }
}
