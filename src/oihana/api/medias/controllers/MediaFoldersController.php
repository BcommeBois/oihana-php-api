<?php

namespace oihana\api\medias\controllers ;

use Closure ;
use InvalidArgumentException ;
use LogicException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\enums\MediaClosing ;
use oihana\api\medias\enums\MediaFolderCan ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRefusal ;
use oihana\api\medias\enums\MediaSecurityField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaDeposits ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShareRights ;
use oihana\api\medias\MediaShares ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\date\now ;

/**
 * The controller of the folders of the media library.
 *
 * A folder belongs to one catalogue and follows its rights ; `isPartOf` holds the key of its parent, null at the root
 * of the catalogue. Every query keeps only the folders of the catalogues the caller may read
 * ({@see mediaCatalogueCapability()}) :
 *
 * ```aql
 * FILTER doc.catalogue IN @mediaFoldersCatalogues
 * ```
 *
 * The list, the count and the reading of one folder are those of a documents controller, under that rule. The writing :
 *
 * - {@see post()} makes a folder — a name, a catalogue, a parent ;
 * - {@see patch()} renames it, changes its description or its color, or moves it under another parent of its catalogue ;
 * - {@see delete()} removes it, when it holds no folder and no media out of the trash.
 *
 * A folder is closed, and opened again, by `closed` ({@see post()}, {@see patch()}) : what it holds is then read and
 * changed only by the users it is shared with itself ({@see MediaAccess}). Its reading with `?closing=true` tells who
 * closes it what that would hide ({@see self::CLOSING}).
 *
 * Who may read the files sent for a folder by share links ({@see MediaFolderCan::DEPOSITS}) is told how many wait for it,
 * under {@see MediaProp::PENDING_DEPOSITS}, zero included ; the others are told nothing.
 *
 * All three ask for the capability {@see mediaManageCapability()} of the catalogue, or for a share that covers the folder
 * and lets the caller do it ({@see MediaAccess}). The folder shared itself is renamed through its share, never moved nor
 * removed ; the root of a catalogue takes the capability. Two folders of the same parent
 * never share a name (case and edge spaces ignored) : `409`. A folder never goes under itself or one of its
 * descendants : `422`.
 *
 * ```php
 * new MediaFoldersController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                       => 'medias:folders' ,
 *         MediaFoldersController::CATALOGUES  => Catalogues::class ,
 *         MediaFoldersController::FOLDERS     => MediaFolders::class ,
 *         ControllerParam::CAPABILITIES       => [ Capability::OBJECT => '/medias' ] ,
 *     ]
 * ) ;
 * ```
 *
 * The object of the capabilities is the one of the media — `/medias` —, where the capabilities of the catalogues live.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaFoldersController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::CATALOGUES} and
     *                                       {@see self::FOLDERS} ; {@see self::DEPOSITS} to count the files that wait for
     *                                       a folder ; {@see self::LINKS} to count the share links that closing a folder
     *                                       would pause.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues or the tree of the folders is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccounts( $container , $init ) ;
        $this->initializeCatalogues( $container , $init , self::CATALOGUES ) ;
        $this->initializeReadShares( $container , $init , self::SHARES ) ;

        $folders = resolveDependency( $init[ self::FOLDERS ] ?? null , $container ) ;

        if ( !$folders instanceof MediaFolders )
        {
            throw new InvalidArgumentException( 'The controller of the folders needs the tree of the folders, as an instance or a service of the container.' ) ;
        }

        $attacher = resolveDependency( $init[ self::ATTACHER ] ?? null , $container ) ;
        $deposits = resolveDependency( $init[ self::DEPOSITS ] ?? null , $container ) ;
        $links    = resolveDependency( $init[ self::LINKS    ] ?? null , $container ) ;

        $this->attacher = $attacher instanceof MediaAttacher ? $attacher : null ;
        $this->deposits = $deposits instanceof MediaDeposits ? $deposits : null ;
        $this->folders  = $folders ;
        $this->links    = $links instanceof MediaShareLinks ? $links : null ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ;

    /**
     * The option of the links between the media and the resources : a {@see MediaAttacher} instance, or its service in the
     * container. Without them, {@see self::CLOSING} counts no media used.
     */
    public const string ATTACHER = 'attacher' ;

    /**
     * The name of the bind variable that holds the catalogues the caller may read.
     */
    public const string BIND = 'mediaFoldersCatalogues' ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The parameter of the reading of a folder that adds, for who may close it, what closing it would do
     * ({@see MediaClosing}) : `GET /medias/folders/{id}?closing=true`.
     */
    public const string CLOSING = 'closing' ;

    /**
     * The properties a folder takes when it is made : its catalogue, and those it may change after.
     */
    public const array CREATE_FIELDS =
    [
        MediaProp::CATALOGUE ,
        ...self::UPDATE_FIELDS ,
    ] ;

    /**
     * The option of the files sent by share links : a {@see MediaDeposits} instance, or its service in the container. Without
     * them, no folder tells how many wait for it.
     */
    public const string DEPOSITS = 'deposits' ;

    /**
     * The option of the tree of the folders : a {@see MediaFolders} instance, or its service in the container.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * The option of the share links : a {@see MediaShareLinks} instance, or its service in the container. Without them,
     * {@see self::CLOSING} counts none.
     */
    public const string LINKS = 'links' ;

    /**
     * The fields of a folder read before it is changed : those of the tree, who made it, and its path as served — which
     * tells the closed folders above it.
     */
    public const array MANAGED_FIELDS =
    [
        ...MediaFolders::FIELDS ,
        Schema::AUTHOR       => Filter::DEFAULT ,
        MediaProp::ANCESTORS => [ Field::FILTER => Filter::JOINS , Field::ELSE => true ] ,
    ] ;

    /**
     * The option of the shares : a {@see MediaShares} instance, or its service in the container. With them, a caller
     * reads too what is shared with him ({@see CatalogueRuleTrait}) ; without them, the catalogues only.
     */
    public const string SHARES = 'shares' ;

    /**
     * The properties of a folder that change : its name, its description, its color, its parent, and whether it is closed.
     */
    public const array UPDATE_FIELDS =
    [
        MediaProp::CLOSED   ,
        MediaProp::COLOR    ,
        Schema::DESCRIPTION ,
        Schema::IS_PART_OF  ,
        Schema::NAME        ,
    ] ;

    /**
     * The links between the media and the resources ; null counts none.
     */
    protected ?MediaAttacher $attacher = null ;

    /**
     * The files sent by share links ; null counts none.
     */
    protected ?MediaDeposits $deposits = null ;

    /**
     * The tree of the folders.
     */
    protected MediaFolders $folders ;

    /**
     * The share links ; null counts none.
     */
    protected ?MediaShareLinks $links = null ;

    /**
     * Removes a folder : `DELETE /medias/folders/{id}`.
     *
     * Only an empty folder goes — no folder and no media out of the trash in it ; else `409`. A media of the trash
     * keeps the key of the folder, and goes back to the root of its catalogue when restored : a closed folder goes only
     * once its trash is purged — else `409`, `reason` = `trashed`. A folder that does not
     * exist, or that the caller cannot read, answers `404` ; one he may not take from its parent
     * ({@see MediaAccess::leaves()}), `403`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the folder.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or the folder removed without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $folder = $this->managed( $request , $args , static fn( MediaAccess $access ) :bool => $access->leaves() , $denial ) ;

        if ( $folder === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $key = $this->keyOf( $args ) ;

        if ( !$this->folders->isEmpty( $key ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , 'The folder is not empty : it holds folders or media.' , [ Output::REASON => MediaRefusal::NOT_EMPTY ] ) ;
        }

        if ( $this->isClosed( $folder ) && $this->folders->isTrashing( $key ) )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::CONFLICT ,
                'The trash holds media of the closed folder : they would lose what closes them.' ,
                [ Output::REASON => MediaProp::TRASHED ]
            ) ;
        }

        $removed = $this->model->delete( [ Arango::VALUE => $key ] ) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? $removed ;
    }

    /**
     * Renames a folder, changes its description or its color, or moves it : `PATCH /medias/folders/{id}`, a JSON body.
     *
     * 1. The body holds only `name`, `description`, `color` and `isPartOf`, each a text or null, and `closed`, true or
     *    false ; anything else — its catalogue among them — answers `422`. A name is never empty, a color is `#RRGGBB`
     *    ({@see Catalogue::COLOR_PATTERN}).
     * 2. The folder : one that does not exist, or that the caller cannot read, answers `404` ; one he may not change
     *    ({@see MediaAccess::updates()}), `403`. To move it asks more : to take it from its parent
     *    ({@see MediaAccess::leaves()}), and to put it in the new one — without the capability of the catalogue, `404`
     *    for a parent he does not read, `403` for one no share lets him send into, and for the root. A closed folder
     *    asks for a share that manages it, whatever his capabilities.
     * 3. The new parent is a folder of the same catalogue, and never the folder itself or one of its descendants :
     *    else `422`.
     * 4. The name, new or kept, is free under the parent, new or kept : else `409`.
     *
     * 5. `closed` closes the folder, or opens it again : `403` without the capability {@see mediaManageCapability()} of
     *    the catalogue — and, in a closed folder, a share that manages it —, and for a service, which could hold no share.
     *    Closing gives the caller the share that manages the folder, without an end ({@see MediaShares::hold()}), and
     *    marks all it holds ; the folder and its content change together, or not at all. A folder is not moved by the
     *    same body : `422`.
     *
     * A body that names the parent writes the path of the folder, `ancestors` ; a folder that changes of parent
     * carries the path of everything it holds ({@see MediaFolders::carry()}).
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the folder.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the folder without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $fields = $this->readBody( $request , self::UPDATE_FIELDS , $error ) ;

        if ( $fields === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $error ) ;
        }

        $folder = $this->managed( $request , $args , static fn( MediaAccess $access ) :bool => $access->updates() , $denial , $access ) ;

        if ( $folder === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $key       = $this->keyOf( $args ) ;
        $catalogue = $folder->{ MediaProp::CATALOGUE } ?? null ;
        $catalogue = is_string( $catalogue ) ? $catalogue : '' ;
        $placed    = array_key_exists( Schema::IS_PART_OF , $fields ) ;
        $parent    = $placed ? $fields[ Schema::IS_PART_OF ] : $this->parentOf( $folder ) ;
        $parent    = is_string( $parent ) ? $parent : null ;
        $name      = array_key_exists( Schema::NAME , $fields ) ? $fields[ Schema::NAME ] : ( $folder->{ Schema::NAME } ?? null ) ;

        $moved = $placed && $parent !== $this->parentOf( $folder ) ;

        $wasClosed = $this->isClosed( $folder ) ;
        $closed    = ( $fields[ MediaProp::CLOSED ] ?? $wasClosed ) === true ;
        $turned    = $closed !== $wasClosed ;

        unset( $fields[ MediaProp::CLOSED ] ) ;

        if ( $turned && $moved )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'A folder is not moved while it is closed or opened : ask one, then the other.' ) ;
        }

        if ( $turned && ( $access?->manages !== true || $this->account( $request ) === null ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Closing the folder, or opening it, is not allowed.' , [ Output::REASON => MediaRefusal::CLOSING ] ) ;
        }

        if ( $turned && $closed && !$this->closedFoldersIn( $catalogue ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( self::NO_CLOSED_FOLDERS , $catalogue ) , [ Output::REASON => MediaSecurityField::CLOSED_FOLDERS ] ) ;
        }

        if ( $moved )
        {
            $capable = $access?->manages === true || $this->granted( $request , mediaManageCapability( $catalogue ) ) ;
            $denial  = $access?->leaves() === true ? $this->folderDenial( $request , $this->folders , $parent , $capable ) : HttpStatusCode::FORBIDDEN ;

            if ( $denial !== null )
            {
                $foreign = $denial === HttpStatusCode::UNPROCESSABLE_ENTITY ;

                return $this->fail
                (
                    $request ,
                    $response ,
                    $denial ,
                    $foreign ? self::FOREIGN_PARENT : 'Moving the folder there is not allowed.' ,
                    [ Output::REASON => $foreign ? MediaRefusal::FOREIGN_FOLDER : MediaRefusal::PLACE ]
                ) ;
            }
        }

        if ( $parent !== null && ( !$this->folders->belongsTo( $parent , $catalogue ) || $this->folders->isWithin( $parent , $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , self::FOREIGN_PARENT , [ Output::REASON => MediaRefusal::FOREIGN_FOLDER ] ) ;
        }

        if ( is_string( $name ) && $this->folders->nameTaken( $catalogue , $parent , $name , $key ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , sprintf( 'A folder named "%s" is already there.' , $name ) , [ Output::REASON => MediaRefusal::NAME_TAKEN ] ) ;
        }

        $this->folders->atomic
        (
            fn() :mixed => $this->write( $request , $folder , $fields , $parent , $placed , $moved , $turned ? $closed : null ) ,
            $turned
        ) ;

        if ( $turned )
        {
            $this->forgetCaller( $request ) ;
        }

        return $this->success( $request , $response , $this->readFolder( $request , $key ) ) ;
    }

    /**
     * Makes a folder : `POST /medias/folders`, a JSON body.
     *
     * 1. The body holds `name` (required, not empty), `catalogue` (required), and maybe `description`, `color`
     *    (`#RRGGBB`), `isPartOf` — the key of its parent, null or absent at the root of the catalogue — and `closed`, to
     *    make it closed at once. Anything else answers `422`.
     * 2. The right : the capability {@see mediaManageCapability()} of the catalogue, or a share that lets the caller
     *    send into the parent. Without them, `403` — whether the catalogue exists or not —, or `404` for a parent he
     *    does not read. A closed parent asks for a share that lets him send into it ; a folder made closed, for the right
     *    to close it ({@see patch()}).
     * 3. The parent is a folder of the same catalogue : else `422`.
     * 4. The name is free under the parent : else `409`.
     *
     * The folder keeps who made it : `author`, the `_key` of the user ; `service`, the `_key` of the service (M2M) that
     * made it — a service is not its author. It keeps its path, `ancestors` ({@see MediaFolders::ancestorsOf()}). The
     * answer is the folder : `201`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the folder without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $fields = $this->readBody( $request , self::CREATE_FIELDS , $error ) ;

        if ( $fields === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $error ) ;
        }

        $catalogue = $fields[ MediaProp::CATALOGUE ] ?? null ;
        $name      = $fields[ Schema::NAME ] ?? null ;
        $parent    = $fields[ Schema::IS_PART_OF ] ?? null ;
        $parent    = is_string( $parent ) ? $parent : null ;
        $closed    = ( $fields[ MediaProp::CLOSED ] ?? false ) === true ;

        unset( $fields[ MediaProp::CLOSED ] ) ;

        if ( !is_string( $catalogue ) || !is_string( $name ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'A folder needs a name and a catalogue.' ) ;
        }

        $denial = match ( true )
        {
            !$this->catalogues->has( $catalogue ) => HttpStatusCode::FORBIDDEN ,
            default                               => $this->folderDenial( $request , $this->folders , $parent , $this->granted( $request , mediaManageCapability( $catalogue ) ) ) ,
        } ;

        if ( $denial !== null )
        {
            $foreign = $denial === HttpStatusCode::UNPROCESSABLE_ENTITY ;

            return $this->fail
            (
                $request ,
                $response ,
                $denial ,
                $foreign ? self::FOREIGN_PLACE : sprintf( 'Making a folder there, in the catalogue "%s", is not allowed.' , $catalogue ) ,
                [ Output::REASON => $foreign ? MediaRefusal::FOREIGN_FOLDER : MediaRefusal::PLACE ]
            ) ;
        }

        if ( !$this->folders->belongsTo( $parent , $catalogue ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , self::FOREIGN_PLACE , [ Output::REASON => MediaRefusal::FOREIGN_FOLDER ] ) ;
        }

        if ( $closed && !$this->closesIn( $request , $catalogue , $parent ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Making a closed folder there is not allowed.' , [ Output::REASON => MediaRefusal::CLOSING ] ) ;
        }

        if ( $closed && !$this->closedFoldersIn( $catalogue ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( self::NO_CLOSED_FOLDERS , $catalogue ) , [ Output::REASON => MediaSecurityField::CLOSED_FOLDERS ] ) ;
        }

        if ( $this->folders->nameTaken( $catalogue , $parent , $name ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , sprintf( 'A folder named "%s" is already there.' , $name ) , [ Output::REASON => MediaRefusal::NAME_TAKEN ] ) ;
        }

        $folder = $this->folders->atomic( fn() :mixed => $this->make( $request , $fields , $parent , $closed ) , $closed ) ;

        if ( $closed )
        {
            $this->forgetCaller( $request ) ;
        }

        $key = is_object( $folder ) ? ( $folder->{ Schema::_KEY } ?? null ) : null ;

        return $this->success
        (
            $request ,
            $response ,
            is_string( $key ) ? $this->readFolder( $request , $key ) : $folder ,
            [ Output::STATUS => HttpStatusCode::CREATED ]
        ) ;
    }

    /**
     * Cuts the path of the folders read through the shares only ({@see cutAncestors()}), tells what the caller may do with
     * each ({@see addCan()}), and how many files wait for it ({@see addPendingDeposits()}).
     *
     * @param Request|null        $request The current request.
     * @param array<mixed>        $init    The init array given to the model (by reference).
     * @param mixed               $result  The result of the model (by reference).
     *
     * @return void
     *
     * @throws BindException
     * @throws CasbinException
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) : void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        $this->cutAncestors( $request , $result ) ;
        $this->addCan( $request , $result , MediaShareObject::FOLDER ) ;
        $this->addPendingDeposits( $result ) ;

        $can = is_object( $result ) ? ( $result->{ MediaProp::CAN } ?? null ) : null ;

        if ( is_object( $result ) && is_array( $can ) && ( $can[ MediaFolderCan::CLOSE ] ?? false ) === true && ( $request?->getQueryParams()[ self::CLOSING ] ?? null ) === 'true' )
        {
            $result->{ MediaProp::CLOSING } = $this->closing( $request , $result ) ;
        }
    }

    /**
     * Adds the rule of the catalogues to every query of the model, after the authorizer of the projection.
     *
     * @param Request|null        $request The current request.
     * @param array<string,mixed> $init    The init array forwarded to the model (by reference).
     *
     * @return void
     *
     * @throws BindException If the bind variable of the rule is already bound to another value.
     */
    protected function beforeModelCall( ?Request $request , array &$init ) : void
    {
        parent::beforeModelCall( $request , $init ) ;

        $this->addCatalogueRule( $request , $init , self::BIND ) ;
    }

    /**
     * What a parent that is not one answers, when a folder is moved. A closed folder the caller does not enter answers
     * the same.
     */
    private const string FOREIGN_PARENT = 'The parent must be a folder of the same catalogue, and never the folder itself or one of its descendants.' ;

    /**
     * What a parent that is not one answers, when a folder is made. A closed folder the caller does not enter answers the
     * same.
     */
    private const string FOREIGN_PLACE = 'The parent must be a folder of the same catalogue.' ;

    /**
     * The message of a folder closed in a catalogue whose security keeps its folders open
     * ({@see MediaSecurity::$closedFolders}).
     */
    private const string NO_CLOSED_FOLDERS = 'The catalogue "%s" does not let its folders be closed.' ;

    /**
     * Whether the library takes files by a share link ; false without the option {@see self::LINKS}.
     *
     * @return bool
     */
    protected function takesDeposits() :bool
    {
        return $this->links?->takesDeposits() === true ;
    }

    /**
     * Tells how many files wait for each folder whose deposits the caller may read ({@see MediaFolderCan::DEPOSITS}), under
     * {@see MediaProp::PENDING_DEPOSITS} : one reading for them all, and none when there is no such folder. Comes after
     * {@see addCan()}, which says who may.
     *
     * @param mixed $result The folder, or the list of the folders.
     *
     * @return void
     *
     * @throws BindException
     */
    private function addPendingDeposits( mixed $result ) :void
    {
        if ( $this->deposits === null )
        {
            return ;
        }

        $folders = [] ;

        foreach ( is_array( $result ) ? $result : [ $result ] as $folder )
        {
            $can = is_object( $folder ) ? ( $folder->{ MediaProp::CAN } ?? null ) : null ;

            if ( is_object( $folder ) && is_array( $can ) && ( $can[ MediaFolderCan::DEPOSITS ] ?? false ) === true )
            {
                $folders[] = $folder ;
            }
        }

        $counts = $this->deposits->waiting( array_map( MediaShareRights::keyOf( ... ) , $folders ) ) ;

        foreach ( $folders as $folder )
        {
            $folder->{ MediaProp::PENDING_DEPOSITS } = $counts[ MediaShareRights::keyOf( $folder ) ] ?? 0 ;
        }
    }

    /**
     * Whether the security of a catalogue lets its folders be closed ({@see MediaSecurity::$closedFolders}).
     *
     * @param string $catalogue The key of the catalogue.
     *
     * @return bool True for a catalogue the register does not know : its refusal comes from elsewhere.
     */
    private function closedFoldersIn( string $catalogue ) :bool
    {
        return $this->catalogues->get( $catalogue )?->security->closedFolders !== false ;
    }

    /**
     * Whether the caller makes a closed folder in a parent : a user who holds the capability of the catalogue, and in a
     * closed parent, a share that manages it.
     *
     * @param Request|null $request   The request.
     * @param string       $catalogue The key of the catalogue.
     * @param string|null  $parent    The key of the parent ; null for the root.
     *
     * @return bool
     *
     * @throws BindException
     * @throws CasbinException When the capability cannot be checked.
     */
    private function closesIn( ?Request $request , string $catalogue , ?string $parent ) :bool
    {
        if ( $this->account( $request ) === null || !$this->granted( $request , mediaManageCapability( $catalogue ) ) )
        {
            return false ;
        }

        $folder = $parent === null ? null : $this->folders->find( $parent ) ;

        return $folder === null || $this->accessOf( $request , $folder , MediaShareObject::FOLDER )->manages ;
    }

    /**
     * Returns what closing a folder would do ({@see MediaClosing}) : the media it would hide, those of them the caller
     * does not own, those that are published, those the resources use, the shares and the share links it would pause.
     *
     * @param Request|null $request The request.
     * @param object       $folder  The folder, as served.
     *
     * @return array<string,int>
     *
     * @throws BindException
     */
    private function closing( ?Request $request , object $folder ) :array
    {
        $key     = MediaShareRights::keyOf( $folder ) ;
        $from    = MediaShareRights::keyOf( $folder->{ MediaProp::CLOSED_IN } ?? null ) ;
        $account = $this->account( $request ) ;
        $fields  =
        [
            Schema::DATE_PUBLISHED => Filter::DEFAULT ,
            Schema::OWNER          => Filter::DEFAULT ,
            MediaProp::TRASHED     => Filter::DEFAULT ,
        ] ;

        [ $medias , $folders ] = $this->folders->enclosed( $key , $from === '' ? null : $from , $fields ) ;

        $kept = array_filter( $medias , static fn( object $media ) :bool => ( $media->{ MediaProp::TRASHED } ?? null ) === null ) ;

        $folders = array_map( MediaShareRights::keyOf( ... ) , $folders ) ;
        $medias  = array_map( MediaShareRights::keyOf( ... ) , $medias  ) ;

        return
        [
            MediaClosing::LINKS     => array_sum( $this->links?->countActive( MediaShareObject::FOLDER , [ $key , ...$folders ] ) ?? [] )
                                     + array_sum( $this->links?->countActive( MediaShareObject::MEDIA  , $medias                ) ?? [] ) ,
            MediaClosing::MEDIAS    => count( $kept ) ,
            MediaClosing::OTHERS    => count( array_filter( $kept , static fn( object $media ) :bool => ( $media->{ Schema::OWNER          } ?? null ) !== $account ) ) ,
            MediaClosing::PUBLISHED => count( array_filter( $kept , static fn( object $media ) :bool => ( $media->{ Schema::DATE_PUBLISHED } ?? null ) !== null     ) ) ,
            MediaClosing::SHARES    => $this->readShares?->countPaused( $key , $folders , $medias ) ?? 0 ,
            MediaClosing::USED      => $this->attacher?->used( array_values( array_map( MediaShareRights::keyOf( ... ) , $kept ) ) ) ?? 0 ,
        ] ;
    }

    /**
     * Whether a folder is closed itself.
     *
     * @param object $folder The folder.
     *
     * @return bool
     */
    private function isClosed( object $folder ) :bool
    {
        return ( $folder->{ MediaProp::CLOSED } ?? null ) === true ;
    }

    /**
     * Writes a new folder — and closes it, when it is made closed.
     *
     * @param Request|null        $request The request.
     * @param array<string,mixed> $fields  Its name, its catalogue, its description, its color.
     * @param string|null         $parent  The key of its parent.
     * @param bool                $closed  Whether it is made closed.
     *
     * @return mixed The folder.
     *
     * @throws BindException
     * @throws LogicException When it is made closed, and the controller has no shares.
     */
    private function make( ?Request $request , array $fields , ?string $parent , bool $closed ) :mixed
    {
        $account = $this->account( $request ) ;
        $folder  = $this->folders->make( $fields , $parent , $account , $this->service() ) ;
        $key     = is_object( $folder ) ? ( $folder->{ Schema::_KEY } ?? null ) : null ;

        if ( $closed && is_object( $folder ) && is_string( $key ) )
        {
            $this->hold( $folder , $account ) ;
            $this->model->update( [ Arango::DOC => [ MediaProp::CLOSED => true , MediaProp::CLOSED_DATE => now() , MediaProp::CLOSED_IN => $key ] , Arango::VALUE => $key ] ) ;
        }

        return $folder ;
    }

    /**
     * Gives the one who closes a folder the share that manages it.
     *
     * @param object      $folder  The folder.
     * @param string|null $account The key of the user.
     *
     * @return void
     *
     * @throws BindException
     * @throws LogicException Without the shares, or a user : a folder nobody enters would be closed.
     */
    private function hold( object $folder , ?string $account ) :void
    {
        if ( $this->readShares === null || $account === null )
        {
            throw new LogicException( 'The controller of the folders needs the shares, and a user, to close a folder.' ) ;
        }

        $this->readShares->hold( $folder , $account ) ;
    }

    /**
     * Returns the folder a caller asks to change — read under the rule of reading — when he may do what he asks with it.
     *
     * @param Request|null              $request The request.
     * @param array<string,mixed>       $args    The arguments of the route : `id`, the key of the folder.
     * @param Closure(MediaAccess):bool $allowed Whether what he may do covers what he asks.
     * @param int|null                  $denial  Set to `403` when he reads the folder but may not do it.
     * @param MediaAccess|null          $access  Set to what he may do with it.
     *
     * @return object|null The folder, with the fields of {@see self::MANAGED_FIELDS} ; null when it is not found or not
     *                     his to change.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    private function managed( ?Request $request , array $args , Closure $allowed , ?int &$denial = null , ?MediaAccess &$access = null ) :?object
    {
        $init =
        [
            Arango::KEY          => Schema::_KEY ,
            Arango::OPERATION    => ModelOperation::GET ,
            Arango::QUERY_FIELDS => self::MANAGED_FIELDS ,
            Arango::VALUE        => $this->keyOf( $args ) ,
        ] ;

        return $this->readManaged( $request , $init , MediaShareObject::FOLDER , $allowed , $denial , $access ) ;
    }

    /**
     * Returns the key of the parent of a folder, or null at the root.
     *
     * @param object $folder The folder.
     *
     * @return string|null
     */
    private function parentOf( object $folder ) :?string
    {
        $parent = $folder->{ Schema::IS_PART_OF } ?? null ;

        return is_string( $parent ) && $parent !== '' ? $parent : null ;
    }

    /**
     * Reads the body of a request : only the properties given, each a text or null — an empty text is null —, a name
     * never empty, a color as `#RRGGBB`, and `closed` true or false.
     *
     * @param Request|null $request The request.
     * @param list<string> $allowed The properties the body may hold.
     * @param string|null  $error   Set to the reason of the refusal.
     *
     * @return array<string,string|bool|null>|null The properties, trimmed ; null when the body is refused.
     */
    private function readBody( ?Request $request , array $allowed , ?string &$error = null ) :?array
    {
        $error = null ;
        $body  = $request?->getParsedBody() ;
        $body  = is_array( $body ) ? $body : [] ;

        if ( $body === [] )
        {
            $error = 'The body changes nothing.' ;
            return null ;
        }

        $unknown = array_diff( array_map( strval( ... ) , array_keys( $body ) ) , $allowed ) ;

        if ( $unknown !== [] )
        {
            $error = sprintf( 'The body holds properties a folder does not take, or that cannot change : %s.' , implode( ', ' , $unknown ) ) ;
            return null ;
        }

        $fields = [] ;

        foreach ( $body as $field => $value )
        {
            if ( $field === MediaProp::CLOSED )
            {
                if ( !is_bool( $value ) )
                {
                    $error = sprintf( 'The property "%s" must be true or false.' , MediaProp::CLOSED ) ;
                    return null ;
                }

                $fields[ MediaProp::CLOSED ] = $value ;
                continue ;
            }

            if ( $value !== null && !is_string( $value ) )
            {
                $error = sprintf( 'The property "%s" must be a text or null.' , $field ) ;
                return null ;
            }

            $value = $value === null ? null : trim( $value ) ;
            $value = $value === '' ? null : $value ;

            if ( $field === Schema::NAME && $value === null )
            {
                $error = 'The name of a folder is never empty.' ;
                return null ;
            }

            if ( $field === MediaProp::COLOR && $value !== null && preg_match( Catalogue::COLOR_PATTERN , $value ) !== 1 )
            {
                $error = 'The color of a folder is written "#RRGGBB", or null.' ;
                return null ;
            }

            $fields[ (string) $field ] = $value ;
        }

        return $fields ;
    }

    /**
     * Reads a folder, as the caller reads it : its path cut, what he may do with it, and how many files wait for it.
     *
     * @param Request|null $request The request.
     * @param string       $key     The key of the folder.
     *
     * @return mixed The folder.
     *
     * @throws BindException If the bind variable of the rule is already bound to another value.
     */
    private function readFolder( ?Request $request , string $key ) :mixed
    {
        $init =
        [
            Arango::KEY       => Schema::_KEY ,
            Arango::OPERATION => ModelOperation::GET ,
            Arango::VALUE     => $key ,
        ] ;

        $this->beforeModelCall( $request , $init ) ;

        $folder = $this->model->get( $init ) ;

        $this->cutAncestors( $request , $folder ) ;
        $this->addCan( $request , $folder , MediaShareObject::FOLDER ) ;
        $this->addPendingDeposits( $folder ) ;

        return $folder ;
    }

    /**
     * Writes the change of a folder, with the path and the closed folder of all it holds.
     *
     * @param Request|null        $request The request.
     * @param object              $folder  The folder, with the fields of {@see self::MANAGED_FIELDS}.
     * @param array<string,mixed> $fields  The properties changed.
     * @param string|null         $parent  The key of its parent, new or kept.
     * @param bool                $placed  Whether the body names the parent.
     * @param bool                $moved   Whether the parent changes.
     * @param bool|null           $closed  True to close it, false to open it ; null leaves it as it is.
     *
     * @return null
     *
     * @throws BindException
     * @throws LogicException When it is closed, and the controller has no shares.
     */
    private function write( ?Request $request , object $folder , array $fields , ?string $parent , bool $placed , bool $moved , ?bool $closed ) :null
    {
        $key       = MediaShareRights::keyOf( $folder ) ;
        $from      = MediaShareRights::keyOf( $folder->{ MediaProp::CLOSED_IN } ?? null ) ;
        $from      = $from === '' ? null : $from ;
        $ancestors = $placed || $closed !== null ? $this->folders->ancestorsOf( $parent ) : [] ;

        $to = match ( true )
        {
            !$moved && $closed === null           => $from ,
            $closed ?? $this->isClosed( $folder ) => $key ,
            default                               => $this->folders->closedInOf( $parent ) ,
        } ;

        if ( $placed )
        {
            $fields[ MediaProp::ANCESTORS ] = $ancestors ;
        }

        if ( $closed !== null )
        {
            $fields[ MediaProp::CLOSED ] = $closed ;
        }

        if ( $to !== $from )
        {
            $fields[ MediaProp::CLOSED_IN ] = $to ;
        }

        if ( $closed === true )
        {
            $fields[ MediaProp::CLOSED_DATE ] = now() ;

            $this->hold( $folder , $this->account( $request ) ) ;
        }

        if ( $fields !== [] )
        {
            $this->model->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;
        }

        if ( $moved || $closed !== null )
        {
            $this->folders->carry( $key , $ancestors , $from , $to ) ;
        }

        return null ;
    }
}
