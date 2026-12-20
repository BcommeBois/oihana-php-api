<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaShares ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\enums\Arango ;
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
 * - {@see patch()} renames it, changes its description, or moves it under another parent of its catalogue ;
 * - {@see delete()} removes it, when it holds no folder and no media out of the trash.
 *
 * All three ask for the capability {@see mediaManageCapability()} of the catalogue. Two folders of the same parent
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
     *                                       {@see self::FOLDERS}.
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

        $this->folders = $folders ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ;

    /**
     * The name of the bind variable that holds the catalogues the caller may read.
     */
    public const string BIND = 'mediaFoldersCatalogues' ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The properties a folder takes when it is made : its catalogue, and those it may change after.
     */
    public const array CREATE_FIELDS =
    [
        MediaProp::CATALOGUE ,
        ...self::UPDATE_FIELDS ,
    ] ;

    /**
     * The option of the tree of the folders : a {@see MediaFolders} instance, or its service in the container.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * The option of the shares : a {@see MediaShares} instance, or its service in the container. With them, a caller
     * reads too what is shared with him ({@see CatalogueRuleTrait}) ; without them, the catalogues only.
     */
    public const string SHARES = 'shares' ;

    /**
     * The properties of a folder that change : its name, its description, its parent.
     */
    public const array UPDATE_FIELDS =
    [
        Schema::DESCRIPTION ,
        Schema::IS_PART_OF  ,
        Schema::NAME        ,
    ] ;

    /**
     * The tree of the folders.
     */
    protected MediaFolders $folders ;

    /**
     * Removes a folder : `DELETE /medias/folders/{id}`.
     *
     * Only an empty folder goes — no folder and no media out of the trash in it ; else `409`. A media of the trash
     * keeps the key of the folder, and goes back to the root of its catalogue when restored. A folder that does not
     * exist, or of a catalogue the caller cannot read, answers `404` ; without the capability
     * {@see mediaManageCapability()} of its catalogue, `403`.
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
        $folder = $this->managed( $request , $args , $denial ) ;

        if ( $folder === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $key = $this->keyOf( $args ) ;

        if ( !$this->folders->isEmpty( $key ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , 'The folder is not empty : it holds folders or media.' ) ;
        }

        $removed = $this->model->delete( [ Arango::VALUE => $key ] ) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? $removed ;
    }

    /**
     * Renames a folder, changes its description, or moves it : `PATCH /medias/folders/{id}`, a JSON body.
     *
     * 1. The body holds only `name`, `description` and `isPartOf`, each a text or null ; anything else — its
     *    catalogue among them — answers `422`. A name is never empty.
     * 2. The folder : one that does not exist, or of a catalogue the caller cannot read, answers `404` ; without the
     *    capability {@see mediaManageCapability()} of its catalogue, `403`.
     * 3. The new parent is a folder of the same catalogue, and never the folder itself or one of its descendants :
     *    else `422`.
     * 4. The name, new or kept, is free under the parent, new or kept : else `409`.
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

        $folder = $this->managed( $request , $args , $denial ) ;

        if ( $folder === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $key       = $this->keyOf( $args ) ;
        $catalogue = $folder->{ MediaProp::CATALOGUE } ?? null ;
        $catalogue = is_string( $catalogue ) ? $catalogue : '' ;
        $parent    = array_key_exists( Schema::IS_PART_OF , $fields ) ? $fields[ Schema::IS_PART_OF ] : $this->parentOf( $folder ) ;
        $name      = array_key_exists( Schema::NAME , $fields ) ? $fields[ Schema::NAME ] : ( $folder->{ Schema::NAME } ?? null ) ;

        if ( $parent !== null && ( !$this->folders->belongsTo( $parent , $catalogue ) || $this->folders->isWithin( $parent , $key ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The parent must be a folder of the same catalogue, and never the folder itself or one of its descendants.' ) ;
        }

        if ( is_string( $name ) && $this->folders->nameTaken( $catalogue , $parent , $name , $key ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , sprintf( 'A folder named "%s" is already there.' , $name ) ) ;
        }

        $placed    = array_key_exists( Schema::IS_PART_OF , $fields ) ;
        $ancestors = $placed ? $this->folders->ancestorsOf( $parent ) : [] ;

        if ( $placed )
        {
            $fields[ MediaProp::ANCESTORS ] = $ancestors ;
        }

        $this->model->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;

        if ( $placed && $parent !== $this->parentOf( $folder ) )
        {
            $this->folders->carry( $key , $ancestors ) ;
        }

        return $this->success( $request , $response , $this->readFolder( $request , $key ) ) ;
    }

    /**
     * Makes a folder : `POST /medias/folders`, a JSON body.
     *
     * 1. The body holds `name` (required, not empty), `catalogue` (required), and maybe `description` and `isPartOf`
     *    — the key of its parent, null or absent at the root of the catalogue. Anything else answers `422`.
     * 2. The right : the capability {@see mediaManageCapability()} of the catalogue. Without it, `403` — whether the
     *    catalogue exists or not.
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

        if ( !is_string( $catalogue ) || !is_string( $name ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'A folder needs a name and a catalogue.' ) ;
        }

        if ( !$this->catalogues->has( $catalogue ) || !$this->granted( $request , mediaManageCapability( $catalogue ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , sprintf( 'Managing the catalogue "%s" is not allowed.' , $catalogue ) ) ;
        }

        if ( !$this->folders->belongsTo( $parent , $catalogue ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The parent must be a folder of the same catalogue.' ) ;
        }

        if ( $this->folders->nameTaken( $catalogue , $parent , $name ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , sprintf( 'A folder named "%s" is already there.' , $name ) ) ;
        }

        $folder = $this->model->insert
        ([
            Arango::DOC =>
            [
                ...$fields ,
                Schema::IS_PART_OF   => $parent ,
                MediaProp::ANCESTORS => $this->folders->ancestorsOf( $parent ) ,
                Schema::AUTHOR       => $this->account( $request ) ,
                MediaProp::SERVICE   => $this->service() ,
            ] ,
        ]) ;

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
     * Cuts the path of the folders read through the shares only ({@see cutAncestors()}), and tells what the caller may
     * do with each ({@see addCan()}).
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
     * Returns the folder a caller asks to manage — read under the rule of the catalogues — when the caller holds the
     * capability {@see mediaManageCapability()} of its catalogue.
     *
     * @param Request|null        $request The request.
     * @param array<string,mixed> $args    The arguments of the route : `id`, the key of the folder.
     * @param int|null            $denial  Set to `403` when the folder exists but the capability is missing.
     *
     * @return object|null The folder, with the fields of {@see MediaFolders::FIELDS} ; null when it is not found or not
     *                     managed.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    private function managed( ?Request $request , array $args , ?int &$denial = null ) :?object
    {
        $init =
        [
            Arango::KEY          => Schema::_KEY ,
            Arango::OPERATION    => ModelOperation::GET ,
            Arango::QUERY_FIELDS => MediaFolders::FIELDS ,
            Arango::VALUE        => $this->keyOf( $args ) ,
        ] ;

        return $this->readManaged( $request , $init , $denial ) ;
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
     * Reads the body of a request : only the properties given, each a text or null — an empty text is null —, and a
     * name never empty.
     *
     * @param Request|null $request The request.
     * @param list<string> $allowed The properties the body may hold.
     * @param string|null  $error   Set to the reason of the refusal.
     *
     * @return array<string,string|null>|null The properties, trimmed ; null when the body is refused.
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

            $fields[ (string) $field ] = $value ;
        }

        return $fields ;
    }

    /**
     * Reads a folder, as the caller reads it.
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

        return $this->model->get( $init ) ;
    }
}
