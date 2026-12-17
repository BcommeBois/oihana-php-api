<?php

namespace oihana\api\medias\controllers ;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use InvalidArgumentException ;
use ReflectionException ;
use stdClass ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaPresentationTrait ;
use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Char ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\ExistModel ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaPurgeDate ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * The controller of the media of a type of resource : the routes `/{type}/{id}/medias` of the administration, one
 * service of this controller for each type ({@see self::RESOURCE}). Its model is the one of the records of the media.
 *
 * - {@see list()} reads the media of a resource — of one of its properties, when the route names it ;
 * - {@see post()} links a media to a property, {@see put()} replaces the media of a property of one media ;
 * - {@see patch()} moves a link, {@see delete()} removes it — the media stays in the media library.
 *
 * Each element of a list is a link and its media, by property then by position :
 *
 * ```json
 * { "_key" : "7001" , "property" : "photos" , "position" : 0 , "origin" : "manual" , "media" : { "_key" : "1048576" , … } }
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
     *                                       {@see self::CATALOGUES}, {@see self::RESOURCE} and {@see self::RESOURCES}.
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

        $this->initializeCatalogues( $container , $init , self::CATALOGUES ) ;

        $attacher  = $init[ self::ATTACHER  ] ?? null ;
        $resources = $init[ self::RESOURCES ] ?? null ;
        $resource  = $init[ self::RESOURCE  ] ?? null ;

        if ( is_string( $attacher ) && $container->has( $attacher ) )
        {
            $attacher = $container->get( $attacher ) ;
        }

        if ( is_string( $resources ) && $container->has( $resources ) )
        {
            $resources = $container->get( $resources ) ;
        }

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
        $this->resource = $resource ;
    }

    use CatalogueRuleTrait ,
        MediaPresentationTrait ;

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
     * The argument of a route that names the key of a link.
     */
    public const string LINK = 'link' ;

    /**
     * The argument of a route that names a property.
     */
    public const string PROPERTY = 'property' ;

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
        MediaRejection::PROPERTY_FULL     => HttpStatusCode::CONFLICT             ,
        MediaRejection::UNKNOWN_MEDIA     => HttpStatusCode::NOT_FOUND            ,
        MediaRejection::UNKNOWN_PROPERTY  => HttpStatusCode::NOT_FOUND            ,
    ] ;

    /**
     * The option of the type of resource : a {@see MediaResource}, or its key in the register {@see self::RESOURCES}.
     */
    public const string RESOURCE = 'resource' ;

    /**
     * The option of the register of the types of resource : an instance, or its service in the container.
     */
    public const string RESOURCES = 'resources' ;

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
     * The type of resource.
     */
    protected MediaResource $resource ;

    /**
     * Removes a link : `DELETE /{type}/{id}/medias/{property}/{link}`. The media stays in the media library.
     *
     * `204` ; `404` when the resource, or the link in the property, is not there ; `409` when a source set the link.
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

        try
        {
            $removed = $this->attacher->detach( $this->resource , $id , self::argument( $args , self::PROPERTY ) , self::argument( $args , self::LINK ) ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->rejected( $request , $response , $rejection ) ;
        }

        if ( !$removed )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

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
     * Links a media to a property : `POST /{type}/{id}/medias/{property}`, a JSON body
     * `{ "media" : "1048576" , "position" : 0 }` — `position` may be left out : at the end.
     *
     * The caller reads the media, else `404`. The answer is the link and its media : `201`.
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
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $id       = $this->keyOf( $args ) ;
        $body     = $this->bodyOf( $request ) ;
        $media    = $this->mediaOf( $body ) ;
        $position = $body[ MediaLinkField::POSITION ] ?? null ;

        if ( !$this->exists( $id ) || $media === null || !$this->readable( $request , $media ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( $position !== null && ( !is_int( $position ) || $position < 0 ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The position is a whole number, from 0.' ) ;
        }

        try
        {
            $link = $this->attacher->attach( $this->resource , $id , self::argument( $args , self::PROPERTY ) , $media , $position , author : $this->authorOf( $request ) ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->rejected( $request , $response , $rejection ) ;
        }

        return $this->success( $request , $response , $this->items( $request , [ $link ] )[ 0 ] ?? $link , [ Output::STATUS => HttpStatusCode::CREATED ] ) ;
    }

    /**
     * Replaces the media of a property of one media : `PUT /{type}/{id}/medias/{property}`, a JSON body
     * `{ "media" : "1048576" }`. A property that holds a list answers `422`.
     *
     * The caller reads the media, else `404`. The answer is the link and its media.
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
        $id    = $this->keyOf( $args ) ;
        $media = $this->mediaOf( $this->bodyOf( $request ) ) ;

        if ( !$this->exists( $id ) || $media === null || !$this->readable( $request , $media ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        try
        {
            $link = $this->attacher->replace( $this->resource , $id , self::argument( $args , self::PROPERTY ) , $media , author : $this->authorOf( $request ) ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->rejected( $request , $response , $rejection ) ;
        }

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
     * Returns the account of a request, or null.
     */
    private function authorOf( ?Request $request ) :?string
    {
        $author = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        return is_string( $author ) && $author !== '' ? $author : null ;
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
     * Reads the records of keys, under the rule of the catalogues : those out of the trash, or those in it.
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
            [ Output::REASON => $rejection->reason ]
        ) ;
    }

    /**
     * Returns a media of the trash, reduced, when the caller manages its catalogue ; else null.
     *
     * @param Request|null $request
     * @param object|null $media
     * @return stdClass|null
     *
     * @throws CasbinException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     */
    private function trashedOf( ?Request $request , ?object $media ) :?stdClass
    {
        if ( !$media instanceof stdClass )
        {
            return null ;
        }

        $catalogue = $media->{ MediaProp::CATALOGUE } ?? null ;

        if ( !is_string( $catalogue ) || !$this->granted( $request , mediaManageCapability( $catalogue ) ) )
        {
            return null ;
        }

        $trashed = $media->{ MediaProp::TRASHED } ?? null ;
        $rules   = $this->catalogues->get( $catalogue ) ;

        return (object)
        [
            Schema::_KEY          => $media->{ Schema::_KEY } ?? null ,
            Schema::NAME          => $media->{ Schema::NAME } ?? null ,
            MediaProp::TRASHED    => $trashed ,
            MediaProp::PURGE_DATE => is_string( $trashed ) && $rules !== null ? mediaPurgeDate( $trashed , $rules->trashDays ) : null ,
        ] ;
    }
}
