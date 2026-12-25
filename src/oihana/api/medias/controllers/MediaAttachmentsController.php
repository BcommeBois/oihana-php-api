<?php

namespace oihana\api\medias\controllers ;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use InvalidArgumentException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaReleaser ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaPresentationTrait ;
use oihana\api\medias\controllers\traits\MediaUploadTrait ;
use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\controllers\enums\Skin ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Char ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;
use oihana\models\interfaces\ExistModel ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaPurgeDateOf ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\strings\key ;

/**
 * The controller of the media of a type of resource : the routes `/{type}/{id}/medias` of the administration, one
 * service of this controller for each type ({@see self::RESOURCE}). Its model is the one of the records of the media.
 *
 * - {@see list()} reads the media of a resource — of one of its properties, when the route names it ;
 * - {@see post()} links a media to a property — one of the media library, or a file sent through the property —,
 *   {@see put()} replaces the media of a property of one media ;
 * - {@see patch()} moves a link, {@see delete()} removes it — what becomes of the media is a rule of its property
 *   ({@see MediaReleaser}) : by default, it stays in the media library.
 *
 * Each element of a list is a link and its media, by property then by position :
 *
 * ```json
 * { "_key" : "7001" , "property" : "photos" , "position" : 0 , "origin" : "manual" , "own" : false , "media" : { "_key" : "1048576" , … } }
 * ```
 *
 * The media is read the way `/medias` reads it : under the rule of the catalogues, the position of a photo out of it
 * without the capability, its copies in it. A link whose media the caller cannot read is left out. A media in the
 * trash keeps its links : they are left out too, but shown to whoever manages its catalogue — who may remove them —,
 * with its media reduced to `_key`, `name`, `trashed` and `purgeDate`.
 *
 * The resource of the route exists, else `404`. A refusal of the links answers with the status of
 * {@see self::REJECTION_STATUS}, and its reason under `reason`.
 *
 * ```php
 * new MediaAttachmentsController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                            => 'medias' ,
 *         MediaAttachmentsController::ATTACHER     => MediaAttacher::class ,
 *         MediaAttachmentsController::CATALOGUES   => Catalogues::class ,
 *         MediaAttachmentsController::RESOURCE     => 'shops' ,
 *         MediaAttachmentsController::RESOURCES    => MediaResources::class ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaAttachmentsController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::ATTACHER},
     *                                       {@see self::CATALOGUES}, {@see self::RESOURCE} and {@see self::RESOURCES} ;
     *                                       {@see self::RECORDER}, {@see self::FOLDERS} and {@see self::PURGER} to send
     *                                       a file through a property, and {@see self::EMBEDS} the address of a media of
     *                                       another site ; {@see self::RELEASER} to let go the media its property does not
     *                                       keep.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the links, the catalogues or the type of resource are missing.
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
        $this->initializeUpload( $container , $init , self::RECORDER , self::FOLDERS , self::EMBEDS ) ;

        $attacher  = resolveDependency( $init[ self::ATTACHER  ] ?? null , $container ) ;
        $purger    = resolveDependency( $init[ self::PURGER    ] ?? null , $container ) ;
        $releaser  = resolveDependency( $init[ self::RELEASER  ] ?? null , $container ) ;
        $resources = resolveDependency( $init[ self::RESOURCES ] ?? null , $container ) ;
        $resource  = $init[ self::RESOURCE  ] ?? null ;

        if ( !$attacher instanceof MediaAttacher )
        {
            throw new InvalidArgumentException( 'The controller of the media of a resource needs the links, as an instance or a service of the container.' ) ;
        }

        if ( !$resource instanceof MediaResource )
        {
            $resource = $resources instanceof MediaResources && is_string( $resource ) ? $resources->get( $resource ) : null ;
        }

        if ( !$resource instanceof MediaResource )
        {
            throw new InvalidArgumentException( 'The controller of the media of a resource needs a type of resource declared in the register.' ) ;
        }

        $this->attacher = $attacher ;
        $this->purger   = $purger instanceof MediaPurger ? $purger : null ;
        $this->releaser = $releaser instanceof MediaReleaser ? $releaser : null ;
        $this->resource = $resource ;
    }

    use CatalogueRuleTrait ,
        MediaPresentationTrait ,
        MediaUploadTrait ;

    /**
     * The option of the links : a {@see MediaAttacher} instance, or its service in the container.
     */
    public const string ATTACHER = 'attacher' ;

    /**
     * The name of the bind variable that holds the catalogues the caller may read.
     */
    public const string BIND = 'mediaAttachmentsCatalogues' ;

    /**
     * The name of the bind variable that holds the keys of the media of a list.
     */
    public const string BIND_KEYS = 'mediaAttachmentsKeys' ;

    /**
     * The option of the register of the catalogues : an instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the way in of a media of another site : a {@see \oihana\api\medias\embeds\MediaEmbedRecorder} instance,
     * or its service in the container — to receive an address in place of a file.
     */
    public const string EMBEDS = 'embeds' ;

    /**
     * The option of the tree of the folders : a {@see MediaFolders} instance, or its service in the container — to put
     * a file sent in a folder.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * The argument of a route that names the key of a link.
     */
    public const string LINK = 'link' ;

    /**
     * What a body that says something else of `own` is told.
     */
    private const string OWN_RULE = 'The "own" of a link is true or false.' ;

    /**
     * The argument of a route that names a property.
     */
    public const string PROPERTY = 'property' ;

    /**
     * The option of the way out : a {@see MediaPurger} instance, or its service in the container — to remove a file
     * sent that its property refuses.
     */
    public const string PURGER = 'purger' ;

    /**
     * The option of the way in : a {@see MediaRecorder} instance, or its service in the container — to receive a file.
     */
    public const string RECORDER = 'recorder' ;

    /**
     * The status of each reason a link is refused for — those of a file sent too, {@see MediasController::REJECTION_STATUS}.
     */
    public const array REJECTION_STATUS =
    [
        ...MediasController::REJECTION_STATUS ,
        MediaRejection::ALREADY_ATTACHED  => HttpStatusCode::CONFLICT             ,
        MediaRejection::INACTIVE_PROPERTY => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaRejection::MANAGED_BY_SOURCE => HttpStatusCode::CONFLICT             ,
        MediaRejection::NOT_ADMITTED      => HttpStatusCode::UNPROCESSABLE_ENTITY ,
        MediaRejection::NOT_OWN           => HttpStatusCode::CONFLICT             ,
        MediaRejection::PROPERTY_FULL     => HttpStatusCode::CONFLICT             ,
        MediaRejection::UNKNOWN_MEDIA     => HttpStatusCode::NOT_FOUND            ,
        MediaRejection::UNKNOWN_PROPERTY  => HttpStatusCode::NOT_FOUND            ,
    ] ;

    /**
     * The option of what becomes of a media taken out or replaced : a {@see MediaReleaser} instance, or its service in the
     * container. Without it, every media stays in the media library, whatever its property says.
     */
    public const string RELEASER = 'releaser' ;

    /**
     * The option of the type of resource : a {@see MediaResource}, or its key in the register {@see self::RESOURCES}.
     */
    public const string RESOURCE = 'resource' ;

    /**
     * The option of the register of the types of resource : an instance, or its service in the container.
     */
    public const string RESOURCES = 'resources' ;

    /**
     * The option of the shares : a {@see MediaShares} instance, or its service in the container. With them, a caller
     * reads too what is shared with him ({@see CatalogueRuleTrait}) ; without them, the catalogues only.
     */
    public const string SHARES = 'shares' ;

    /**
     * The fields of a media in the trash, as a link shows it.
     */
    public const array TRASHED_FIELDS =
    [
        Schema::_KEY ,
        Schema::NAME ,
        MediaProp::TRASHED ,
        MediaProp::PURGE_DATE ,
    ] ;

    /**
     * The links.
     */
    protected MediaAttacher $attacher ;

    /**
     * The way out, which removes a file sent that its property refuses.
     */
    protected ?MediaPurger $purger = null ;

    /**
     * What becomes of a media taken out or replaced ; null keeps them all.
     */
    protected ?MediaReleaser $releaser = null ;

    /**
     * The type of resource.
     */
    protected MediaResource $resource ;

    /**
     * Removes a link : `DELETE /{type}/{id}/medias/{property}/{link}`. The media stays in the media library, unless its
     * property says otherwise ({@see MediaReleaser}).
     *
     * `204` ; `404` when the resource, or the link in the property, is not there ; `409` when a source set the link, or
     * `requiredProperty` when it is the last one of a property that needs its media : it is replaced ({@see put()}).
     *
     * @param Request|null $request The request.
     * @param Response|null $response The response.
     * @param array<string,mixed> $args The arguments of the route : `id`, `property`, `link`.
     * @param array<string,mixed> $init Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or true without a response.
     *
     * @throws BindException
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $id = $this->keyOf( $args ) ;

        if ( !$this->exists( $id ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $links = [] ;

        try
        {
            $removed = $this->attacher->detach( $this->resource , $id , self::argument( $args , self::PROPERTY ) , self::argument( $args , self::LINK ) , removed : $links ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->rejected( $request , $response , $rejection ) ;
        }

        if ( !$removed )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $this->releaser?->release( $links , $this->account( $request ) ) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? true ;
    }

    /**
     * Reads the media of a resource : `GET /{type}/{id}/medias`, or `GET /{type}/{id}/medias/{property}`.
     *
     * @param Request|null $request The request.
     * @param Response|null $response The response.
     * @param array<string,mixed> $args The arguments of the route : `id`, and `property` when it names one.
     * @param array<string,mixed> $init Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the links without a response.
     *
     * @throws BindException
     * @throws CasbinException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $id = $this->keyOf( $args ) ;

        if ( !$this->exists( $id ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $property = $args[ self::PROPERTY ] ?? null ;

        return $this->success( $request , $response , $this->items( $request , $this->attacher->links( $this->resource , $id , is_string( $property ) ? $property : null ) ) ) ;
    }

    /**
     * Moves a link : `PATCH /{type}/{id}/medias/{property}/{link}`, a JSON body `{ "position" : 0 }`.
     *
     * The answer is the link and its media. `404` when the resource, or the link in the property, is not there ; `409`
     * when a source set the link ; `422` without a position.
     *
     * @param Request|null $request The request.
     * @param Response|null $response The response.
     * @param array<string,mixed> $args The arguments of the route : `id`, `property`, `link`.
     * @param array<string,mixed> $init Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the link without a response.
     *
     * @throws BindException
     * @throws CasbinException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $id       = $this->keyOf( $args ) ;
        $position = $this->bodyOf( $request )[ MediaLinkField::POSITION ] ?? null ;

        if ( !$this->exists( $id ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !is_int( $position ) || $position < 0 )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The position is a whole number, from 0.' ) ;
        }

        try
        {
            $moved = $this->attacher->move( $this->resource , $id , self::argument( $args , self::PROPERTY ) , self::argument( $args , self::LINK ) , $position ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->rejected( $request , $response , $rejection ) ;
        }

        if ( $moved === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->success( $request , $response , $this->items( $request , [ $moved ] )[ 0 ] ?? $moved ) ;
    }

    /**
     * Links a media to a property : `POST /{type}/{id}/medias/{property}`.
     *
     * - A JSON body `{ "media" : "1048576" , "position" : 0 }` links a media of the media library — `position` may be
     *   left out : at the end. The caller reads the media, else `404`. With `"own" : true`, the media is said to be sent for
     *   the resource, and may leave the media library with it : only one the caller sent, which nothing else uses, else
     *   `409`, `reason` = `notOwn` ({@see MediaAttacher::assertOwnable()}).
     * - A `multipart/form-data` form with a file under `file` sends the file into the media library, then links it : the
     *   form of `POST /medias` ({@see MediaUploadTrait::receive()}), and `position`. The catalogue may be left out when
     *   the property has one only, and must be one of the property ; the rules of the property on the data of the photo
     *   narrow those of the catalogue. A file the property then refuses — its type, its weight, its dimensions — is
     *   removed from the media library, unless the rule `reuse` returned a record that was already there. Otherwise, the
     *   file is one sent for the resource.
     * - The same form with the address of a video or of a sound of another site, under `embedUrl`, in place of the file. A
     *   property that takes `video/*` takes a video of another site, `audio/*` a sound
     *   ({@see \oihana\api\medias\helpers\mediaFormat()}).
     *
     * The answer is the link and its media : `201`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, `property`.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the link without a response.
     *
     * @throws BindException
     * @throws CasbinException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws FileException
     * @throws NotFoundException
     * @throws StorageException
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $id = $this->keyOf( $args ) ;

        if ( !$this->exists( $id ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $body     = $this->bodyOf( $request ) ;
        $position = $body[ MediaLinkField::POSITION ] ?? null ;

        if ( is_string( $position ) && ctype_digit( $position ) )
        {
            $position = (int) $position ;
        }

        if ( $position !== null && ( !is_int( $position ) || $position < 0 ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The position is a whole number, from 0.' ) ;
        }

        $property = self::argument( $args , self::PROPERTY ) ;

        $sent = $this->embedRecorder !== null && isset( $body[ MediaUploadField::EMBED_URL ] ) ;

        if ( $sent || isset( $request?->getUploadedFiles()[ MediaUploadField::FILE ] ) )
        {
            return $this->send( $request , $response , $id , $property , $position ) ;
        }

        $media = $this->mediaOf( $body ) ;
        $own   = $body[ MediaLinkField::OWN ] ?? false ;

        if ( $media === null || !$this->readable( $request , $media ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !is_bool( $own ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , self::OWN_RULE ) ;
        }

        try
        {
            $account = $this->account( $request ) ;

            if ( $own )
            {
                $this->attacher->assertOwnable( $this->resource , $id , $property , $media , $account ) ;
            }

            $link = $this->attacher->attach( $this->resource , $id , $property , $media , $position , author : $account , own : $own ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->rejected( $request , $response , $rejection ) ;
        }

        return $this->success( $request , $response , $this->items( $request , [ $link ] )[ 0 ] ?? $link , [ Output::STATUS => HttpStatusCode::CREATED ] ) ;
    }

    /**
     * Replaces the media of a property of one media : `PUT /{type}/{id}/medias/{property}`, a JSON body
     * `{ "media" : "1048576" }`, and `own` as {@see post()} reads it. A property that holds a list answers `422`.
     *
     * The caller reads the media, else `404`. What becomes of the media replaced is a rule of the property
     * ({@see MediaReleaser}). The answer is the link and its media.
     *
     * @param Request|null $request The request.
     * @param Response|null $response The response.
     * @param array<string,mixed> $args The arguments of the route : `id`, `property`.
     * @param array<string,mixed> $init Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the link without a response.
     *
     * @throws BindException
     * @throws CasbinException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function put( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $id       = $this->keyOf( $args ) ;
        $body     = $this->bodyOf( $request ) ;
        $media    = $this->mediaOf( $body ) ;
        $own      = $body[ MediaLinkField::OWN ] ?? false ;
        $property = self::argument( $args , self::PROPERTY ) ;
        $removed  = [] ;

        if ( !$this->exists( $id ) || $media === null || !$this->readable( $request , $media ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !is_bool( $own ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , self::OWN_RULE ) ;
        }

        try
        {
            $account = $this->account( $request ) ;

            if ( $own )
            {
                $this->attacher->assertOwnable( $this->resource , $id , $property , $media , $account ) ;
            }

            $link = $this->attacher->replace( $this->resource , $id , $property , $media , author : $account , own : $own , removed : $removed ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->rejected( $request , $response , $rejection ) ;
        }

        $this->releaser?->release( $removed , $account ) ;

        return $this->success( $request , $response , $this->items( $request , [ $link ] )[ 0 ] ?? $link ) ;
    }

    /**
     * Prepares the records the model reads : their position out, their copies in.
     *
     * @param Request|null $request The current request.
     * @param array<mixed> $init    The init array given to the model (by reference).
     * @param mixed        $result  The result of the model (by reference).
     *
     * @return void
     *
     * @throws CasbinException
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) : void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        $this->present( $request , $result ) ;
        $this->cutAncestors( $request , $result ) ;
        $this->addCan( $request , $result , MediaShareObject::MEDIA ) ;
    }

    /**
     * Adds the rule of the catalogues to every query of the model, and keeps the media of the trash out — unless the
     * query asks for the trash.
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

        $this->addMediaRule( $request , $init , self::BIND ) ;
    }

    /**
     * Returns an argument of a route, as a text.
     *
     * @param array<string,mixed> $args The arguments of the route.
     * @param string              $name The name of the argument.
     */
    private static function argument( array $args , string $name ) :string
    {
        $value = $args[ $name ] ?? null ;

        return is_string( $value ) || is_int( $value ) ? (string) $value : '' ;
    }

    /**
     * Returns the body of a request, as a table.
     *
     * @return array<mixed, mixed>
     */
    private function bodyOf( ?Request $request ) :array
    {
        $body = $request?->getParsedBody() ;

        return is_array( $body ) ? $body : ( is_object( $body ) ? (array) $body : [] ) ;
    }

    /**
     * Whether the resource of a key exists, read by the model of its type.
     *
     * @param string $id The key of the resource.
     *
     * @return bool False when the key cannot be read, or the model of the type is not an {@see ExistModel}.
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    private function exists( string $id ) :bool
    {
        if ( $id === '' || !$this->container->has( $this->resource->model ) )
        {
            return false ;
        }

        $model = $this->container->get( $this->resource->model ) ;

        return $model instanceof ExistModel && $model->exist( [ Arango::VALUE => $id ] ) ;
    }

    /**
     * Returns each link and its media, as the caller reads them : a media the caller cannot read is left out, a media
     * in the trash is shown, reduced, to whoever manages its catalogue.
     *
     * @param Request|null $request
     * @param list<object> $links The links.
     *
     * @return list<object>
     *
     * @throws BindException
     * @throws CasbinException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     */
    private function items( ?Request $request , array $links ) :array
    {
        $keys = array_values( array_unique( array_filter( array_map( static fn( object $link ) :?string => self::mediaKey( $link ) , $links ) ) ) ) ;

        if ( $keys === [] )
        {
            return [] ;
        }

        $readable = $this->readMedias( $request , $keys , false ) ;
        $trashed  = array_diff_key( $this->readMedias( $request , $keys , true ) , $readable ) ;
        $items    = [] ;

        foreach ( $links as $link )
        {
            $key   = self::mediaKey( $link ) ;
            $media = $key === null ? null : ( $readable[ $key ] ?? $this->trashedOf( $request , $trashed[ $key ] ?? null ) ) ;

            if ( $media === null )
            {
                continue ;
            }

            $items[] = (object)
            [
                Schema::_KEY             => $link->{ Schema::_KEY } ?? null ,
                MediaLinkField::PROPERTY => $link->{ MediaLinkField::PROPERTY } ?? null ,
                MediaLinkField::POSITION => $link->{ MediaLinkField::POSITION } ?? null ,
                MediaLinkField::ORIGIN   => $link->{ MediaLinkField::ORIGIN } ?? null ,
                MediaLinkField::OWN      => ( $link->{ MediaLinkField::OWN } ?? null ) === true ,
                MediaLinkField::MEDIA    => $media ,
            ] ;
        }

        return $items ;
    }

    /**
     * Returns the key of the media of a link, or null.
     */
    private static function mediaKey( object $link ) :?string
    {
        $to = $link->{ Schema::_TO } ?? null ;

        $slash = is_string( $to ) ? strrpos( $to , Char::SLASH ) : false ;

        return is_string( $to ) && $slash !== false ? substr( $to , $slash + 1 ) : null ;
    }

    /**
     * Returns the key of the media a body names, or null.
     *
     * @param array<mixed, mixed> $body The body.
     */
    private function mediaOf( array $body ) :?string
    {
        $media = $body[ MediaLinkField::MEDIA ] ?? null ;

        return ( is_string( $media ) && $media !== '' ) || is_int( $media ) ? (string) $media : null ;
    }

    /**
     * Whether the caller reads a media — of a catalogue the caller reads, out of the trash.
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function readable( ?Request $request , string $media ) :bool
    {
        return $this->readMedias( $request , [ $media ] , false ) !== [] ;
    }

    /**
     * Reads the records of keys, under the rule of the catalogues : those out of the trash, or those in it. They are read
     * as a list is, in the skin `default` : without one, the model serves every field, a waveform included.
     *
     * @param list<string> $keys    The keys.
     * @param bool         $trashed Whether to read the media of the trash.
     *
     * @return array<string, object> The records, by key.
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function readMedias( ?Request $request , array $keys , bool $trashed ) :array
    {
        $binds      = [] ;
        $conditions = [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND_KEYS ) ) ] ;

        if ( $trashed )
        {
            $conditions[] = mediaTrashCondition( true ) ;
        }

        $init =
        [
            Arango::BINDS      => $binds ,
            Arango::CONDITIONS => $conditions ,
            Arango::LIMIT      => count( $keys ) ,
            Arango::OPERATION  => ModelOperation::LIST ,
            Arango::SKIN       => Skin::DEFAULT ,
        ] ;

        $this->beforeModelCall( $request , $init ) ;

        $records = $this->model->list( $init ) ;

        if ( !$trashed )
        {
            $this->afterModelCall( $request , $init , $records ) ;
        }

        $byKey = [] ;

        foreach ( is_array( $records ) ? $records : [] as $record )
        {
            $key = is_object( $record ) ? ( $record->{ Schema::_KEY } ?? null ) : null ;

            if ( is_object( $record ) && is_string( $key ) )
            {
                $byKey[ $key ] = $record ;
            }
        }

        return $byKey ;
    }

    /**
     * Answers a refusal of the links.
     */
    private function rejected( ?Request $request , ?Response $response , MediaRejectedException $rejection ) :mixed
    {
        return $this->fail
        (
            $request ,
            $response ,
            self::REJECTION_STATUS[ $rejection->reason ] ?? HttpStatusCode::UNPROCESSABLE_ENTITY ,
            $rejection->getMessage() ,
            [ Output::REASON => $rejection->reason , ...$rejection->details ]
        ) ;
    }

    /**
     * Sends a file through a property : it enters the media library, then is linked — {@see post()}.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $id       The key of the resource.
     * @param string        $property The name of the property.
     * @param int|null      $position The place of the link ; null at the end.
     *
     * @return mixed The response, or the link without a response.
     *
     * @throws BindException
     * @throws CasbinException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws FileException
     * @throws StorageException
     */
    private function send( ?Request $request , ?Response $response , string $id , string $property , ?int $position ) :mixed
    {
        try
        {
            $rules = $this->attacher->property( $this->resource , $property ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->rejected( $request , $response , $rejection ) ;
        }

        $form = $this->bodyOf( $request ) ;

        unset( $form[ MediaLinkField::POSITION ] ) ;

        $reused = false ;
        $media  = $this->receive( $request?->withParsedBody( $form ) , $response , $failure , $reused , $rules->catalogues , $rules->photoData , mimeTypes : $rules->mimeTypes ) ;

        if ( $media === null )
        {
            return $failure ;
        }

        $key = $media->{ Schema::_KEY } ?? null ;

        try
        {
            $link = $this->attacher->attach( $this->resource , $id , $property , is_string( $key ) ? $key : '' , $position , author : $this->account( $request ) , own : !$reused ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            if ( !$reused )
            {
                $this->purger?->purge( $media ) ;
            }

            return $this->rejected( $request , $response , $rejection ) ;
        }

        return $this->success( $request , $response , $this->items( $request , [ $link ] )[ 0 ] ?? $link , [ Output::STATUS => HttpStatusCode::CREATED ] ) ;
    }

    /**
     * Returns a media of the trash, reduced, when the caller manages its catalogue ; else null.
     *
     * @param Request|null $request
     * @param object|null $media
     * @return object|null
     *
     * @throws CasbinException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     */
    private function trashedOf( ?Request $request , ?object $media ) :?object
    {
        if ( $media === null )
        {
            return null ;
        }

        $catalogue = $media->{ MediaProp::CATALOGUE } ?? null ;

        if ( !is_string( $catalogue ) || !$this->granted( $request , mediaManageCapability( $catalogue ) ) )
        {
            return null ;
        }

        $trashed = $media->{ MediaProp::TRASHED } ?? null ;

        return (object)
        [
            Schema::_KEY          => $media->{ Schema::_KEY } ?? null ,
            Schema::NAME          => $media->{ Schema::NAME } ?? null ,
            MediaProp::TRASHED    => $trashed ,
            MediaProp::PURGE_DATE => mediaPurgeDateOf( $media , $this->catalogues->get( $catalogue ) ) ,
        ] ;
    }
}
