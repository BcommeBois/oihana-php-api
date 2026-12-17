<?php

namespace oihana\api\medias\controllers ;

use DateInvalidTimeZoneException ;
use DateMalformedStringException ;
use ImagickException ;
use InvalidArgumentException ;
use LogicException ;
use ReflectionException ;
use stdClass ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaPresentationTrait ;
use oihana\api\medias\controllers\traits\MediaUploadTrait ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaCatalogueField ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\enums\MediaUsageField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\Storages ;
use oihana\api\middlewares\ConditionalRequest ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\auth\enums\CapabilityAction ;
use oihana\controllers\enums\FileResponseOption ;
use oihana\controllers\traits\RangeTrait ;
use oihana\enums\Char ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\files\enums\FileMimeType ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;
use oihana\middleware\enums\CacheDirective ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaCatalogueFields ;
use function oihana\api\medias\helpers\mediaContentDisposition ;
use function oihana\api\medias\helpers\mediaCopyVersion ;
use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaKeptPhotoData ;
use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaPurgeDate ;
use function oihana\api\medias\helpers\mediaThumbnail ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\arango\db\functions\length ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\date\now ;
use function oihana\core\strings\key ;
use function oihana\middleware\helpers\cache\buildCacheControl ;
use function oihana\middleware\helpers\cache\isNotModified ;
use function oihana\middleware\helpers\cache\respondNotModified ;

/**
 * The controller of the media library.
 *
 * Every query it sends to its model — a list, a count, the reading of one media — keeps only the media of the
 * catalogues the caller may read :
 *
 * ```aql
 * FILTER doc.catalogue IN @mediasCatalogues
 * ```
 *
 * A catalogue is read with the capability {@see mediaCatalogueCapability()} on the object of the controller
 * (`ControllerParam::CAPABILITIES`), so the rule rests on the permissions the API already has. It is closed by
 * default, and it never opens without a decision :
 *
 * - a caller with no capability, or a request without an authenticated user, reads nothing — an empty list ;
 * - a media of a catalogue the caller cannot read answers exactly as a media that does not exist — the common
 *   `get` of a documents controller —, so its existence is not given away ;
 * - a media whose catalogue is no longer declared is read by nobody ;
 * - a filter of the client on the catalogue only narrows the list : it is added to the rule, never put in its place.
 *
 * A media in the trash is out of every reading but the trash : the rule adds `FILTER doc.trashed == null`.
 *
 * The position of a photo, `contentLocation`, is read only by a caller who holds `FIELDS:`
 * {@see MediaCapability::LOCATION_READ} : any other reads the record without it — every reading, the record a sending
 * or a change returns included. Without an authenticated user, never.
 *
 * An image of a catalogue that makes copies ({@see Catalogue::hasCopies()}) is read in its named sizes : its record
 * lists them under `thumbnail` ({@see mediaThumbnail()}), and {@see content()} returns them (`?size=thumb`). Its
 * original is then read only by a caller who holds `FIELDS:` {@see MediaCapability::CONTENT_ORIGINAL}. A media of such
 * a catalogue that has no copies — an SVG, a file that is no image — keeps its original open to every reader.
 *
 * Its routes of its own :
 *
 * - {@see post()} sends a file into a catalogue — a `multipart/form-data` form, the capability
 *   {@see mediaUploadCapability()} of the catalogue, then the way in ({@see MediaRecorder}), which keeps what the photo
 *   tells of itself as the catalogue and the form say (`photoData`) ;
 * - {@see content()} returns the file of a media, under the rule of reading, with its recorded type, the partial
 *   reading (`Range`) and its `ETag` — its SHA-256 hash —, or one of its copies ({@see MediaCopier}) ;
 * - {@see patch()} changes the properties of a record — the capability {@see mediaManageCapability()} of its
 *   catalogue, and `FIELDS:` {@see MediaCapability::RIGHTS_UPDATE} for its rights of use ;
 * - {@see delete()} puts a media in the trash ; {@see trash()} lists the trash, {@see restore()} takes a media out
 *   of it, {@see purge()} removes it for good ({@see MediaPurger}) ;
 * - {@see listCatalogues()} lists the catalogues the caller reads, their rules, what he may do in them and how many
 *   media they hold.
 *
 * A media lies in one folder of its catalogue, or at its root : `isPartOf` holds the key of the folder, null at the
 * root. {@see post()} and {@see patch()} take it, when it names a folder of the same catalogue ({@see MediaFolders}).
 *
 * ```php
 * new MediasController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                 => 'medias' ,
 *         MediasController::CATALOGUES  => Catalogues::class ,
 *         MediasController::COPIER      => MediaCopier::class ,
 *         MediasController::FOLDERS     => MediaFolders::class ,
 *         MediasController::PURGER      => MediaPurger::class ,
 *         MediasController::RECORDER    => MediaRecorder::class ,
 *         MediasController::RESOURCES   => MediaResources::class ,
 *         MediasController::STORAGES    => Storages::class ,
 *         ControllerParam::CAPABILITIES => [ Capability::OBJECT => '/medias' ] ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediasController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::CATALOGUES}, and
     *                                       {@see self::RECORDER}, {@see self::STORAGES}, {@see self::PURGER},
     *                                       {@see self::FOLDERS}, {@see self::COPIER} and {@see self::ATTACHER} for the
     *                                       sending, the content, the purge, the folders, the copies and the usages.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues is missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeCatalogues( $container , $init , self::CATALOGUES ) ;
        $this->initializeUpload( $container , $init , self::RECORDER , self::FOLDERS ) ;

        $attacher  = resolveDependency( $init[ self::ATTACHER  ] ?? null , $container ) ;
        $copier    = resolveDependency( $init[ self::COPIER    ] ?? null , $container ) ;
        $purger    = resolveDependency( $init[ self::PURGER    ] ?? null , $container ) ;
        $resources = resolveDependency( $init[ self::RESOURCES ] ?? null , $container ) ;
        $storages  = resolveDependency( $init[ self::STORAGES  ] ?? null , $container ) ;

        $this->attacher  = $attacher  instanceof MediaAttacher  ? $attacher  : null ;
        $this->copier    = $copier    instanceof MediaCopier    ? $copier    : null ;
        $this->purger    = $purger    instanceof MediaPurger    ? $purger    : null ;
        $this->resources = $resources instanceof MediaResources ? $resources : null ;
        $this->storages  = $storages  instanceof Storages       ? $storages  : null ;
    }

    use CatalogueRuleTrait ,
        MediaPresentationTrait ,
        MediaUploadTrait ,
        RangeTrait ;

    /**
     * The option of the links between the media and the resources : a {@see MediaAttacher} instance, or its service in
     * the container — needed by {@see usages()}.
     */
    public const string ATTACHER = 'attacher' ;

    /**
     * The name of the bind variable that holds the catalogues the caller may read.
     */
    public const string BIND = 'mediasCatalogues' ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the copies : a {@see MediaCopier} instance, or its service in the container.
     */
    public const string COPIER = 'copier' ;

    /**
     * How long a reader keeps a copy whose address carries its version, in seconds : a year — the copy never changes
     * under its version.
     */
    public const int COPY_MAX_AGE = 31536000 ;

    /**
     * The method that returns the file of a media, {@see content()} : the method of its route.
     *
     * ```php
     * new GetRoute( $container ,
     * [
     *     Route::CONTROLLER_ID => 'medias' ,
     *     Route::METHOD        => MediasController::CONTENT ,
     *     Route::ROUTE         => '/medias/{id:[0-9]+}/content' ,
     * ]) ;
     * ```
     */
    public const string CONTENT = 'content' ;

    /**
     * The fields the content of a media reads — its storage among them, which no other reading returns.
     */
    public const array CONTENT_FIELDS =
    [
        Schema::_KEY            => Filter::DEFAULT ,
        Schema::ENCODING_FORMAT => Filter::DEFAULT ,
        Schema::NAME            => Filter::DEFAULT ,
        Schema::SHA256          => Filter::DEFAULT ,
        MediaProp::CATALOGUE    => Filter::DEFAULT ,
        MediaProp::NATURE       => Filter::DEFAULT ,
        MediaProp::STORAGE      => Filter::DEFAULT ,
    ] ;

    /**
     * The option of the tree of the folders : a {@see MediaFolders} instance, or its service in the container.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * The method that lists the catalogues the caller reads, {@see listCatalogues()} : the method of its route.
     *
     * ```php
     * new GetRoute( $container ,
     * [
     *     Route::CONTROLLER_ID => 'medias' ,
     *     Route::METHOD        => MediasController::LIST_CATALOGUES ,
     *     Route::ROUTE         => '/medias/catalogues' ,
     * ]) ;
     * ```
     */
    public const string LIST_CATALOGUES = 'listCatalogues' ;

    /**
     * The fields of a record read before it is managed : those of the purge, and its folder.
     */
    public const array MANAGED_FIELDS =
    [
        ...MediaPurger::FIELDS ,
        Schema::IS_PART_OF => Filter::DEFAULT ,
    ] ;

    /**
     * The method that removes a media of the trash for good, {@see purge()} : the method of its route.
     */
    public const string PURGE = 'purge' ;

    /**
     * The option of the way out : a {@see MediaPurger} instance, or its service in the container.
     */
    public const string PURGER = 'purger' ;

    /**
     * The option of the way in : a {@see MediaRecorder} instance, or its service in the container.
     */
    public const string RECORDER = 'recorder' ;

    /**
     * The status of each reason a file is refused for.
     */
    public const array REJECTION_STATUS =
    [
        MediaRejection::CATALOGUE_FULL    => HttpStatusCode::INSUFFICIENT_STORAGE   ,
        MediaRejection::DUPLICATE         => HttpStatusCode::CONFLICT               ,
        MediaRejection::EMPTY             => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::STORAGE_FULL      => HttpStatusCode::INSUFFICIENT_STORAGE   ,
        MediaRejection::TOO_LARGE         => HttpStatusCode::PAYLOAD_TOO_LARGE      ,
        MediaRejection::TOO_MANY_PIXELS   => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::TYPE_NOT_ALLOWED  => HttpStatusCode::UNSUPPORTED_MEDIA_TYPE ,
        MediaRejection::UNKNOWN_CATALOGUE => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::UNKNOWN_SIZE      => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::UNREADABLE_IMAGE  => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
    ] ;

    /**
     * The option of the types of resource that hold media : a {@see MediaResources} instance, or its service in the
     * container — {@see usages()} reads with it the name of a resource.
     */
    public const string RESOURCES = 'resources' ;

    /**
     * The method that takes a media out of the trash, {@see restore()} : the method of its route.
     */
    public const string RESTORE = 'restore' ;

    /**
     * The rights of use of a media : written only with the capability `FIELDS:` {@see MediaCapability::RIGHTS_UPDATE}.
     */
    public const array RIGHTS_FIELDS =
    [
        Schema::COPYRIGHT_HOLDER ,
        Schema::CREDIT_TEXT      ,
        Schema::EXPIRES          ,
        Schema::LICENSE          ,
    ] ;

    /**
     * The option of the storages : a {@see Storages} instance, or its service in the container.
     */
    public const string STORAGES = 'storages' ;

    /**
     * The method that lists the trash, {@see trash()} : the method of its route.
     */
    public const string TRASH = 'trash' ;

    /**
     * The method that reads where a media is used, {@see usages()} : the method of its route.
     */
    public const string USAGES = 'usages' ;

    /**
     * The links between the media and the resources, needed by {@see usages()}.
     */
    protected ?MediaAttacher $attacher = null ;

    /**
     * The copies, needed by {@see content()} to read a copy.
     */
    protected ?MediaCopier $copier = null ;

    /**
     * The way out, needed by {@see purge()}.
     */
    protected ?MediaPurger $purger = null ;

    /**
     * The types of resource that hold media.
     */
    protected ?MediaResources $resources = null ;

    /**
     * The storages, needed by {@see content()}.
     */
    protected ?Storages $storages = null ;

    /**
     * Returns the file of a media : `GET /medias/{id}/content`.
     *
     * 1. The record is read under the rule of reading : a media that does not exist, of a catalogue the caller cannot
     *    read, or whose file the API does not keep (`nature` other than `hosted`) answers `404` — the same answer.
     * 2. Its `ETag` is its SHA-256 hash : an `If-None-Match` that holds it answers `304`.
     * 3. The file is sent by {@see RangeTrait::rangeFileResponse()} — `200`, `206` for a `Range`, `416` — with the
     *    recorded type, `Cache-Control: private, no-cache` (so {@see ConditionalRequest} does not read the file to
     *    hash it) and a `Content-Disposition` named after the record ({@see mediaContentDisposition()}).
     *
     * The original of a media that has copies — an image of pixels ({@see mediaHasPixels()}) of a catalogue that makes
     * copies — asks in addition for `FIELDS:` {@see MediaCapability::CONTENT_ORIGINAL} : without it, `403`. A media
     * without copies keeps its original open : it has nothing else to be read in.
     *
     * With `?size=<name>`, a copy is returned instead ({@see MediaCopier::copy()}) — in the first format of the
     * catalogue the reader accepts (`Accept`), made when it is missing —, its key as `ETag`, with `Vary: Accept`. A size
     * the catalogue does not declare, or a media that has no copies, answers `422`, `reason` = `unknownSize`.
     *
     * A record whose file is missing in its storage answers `500`, logged : it is a failure, not an absence ; so does a
     * copy that cannot be made.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return Response|null Null without a response.
     *
     * @throws BindException            If the bind variable of the rule is already bound to another value.
     * @throws CasbinException          When the capability cannot be checked.
     * @throws FileException            When the file of the media cannot be read.
     * @throws InvalidArgumentException When the hash of the record is not a SHA-256 hash.
     * @throws LogicException           When the controller has no storages, or no copier to read a copy.
     */
    public function content( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :?Response
    {
        if ( $response === null )
        {
            return null ;
        }

        $storages = $this->storages ?? throw new LogicException( 'The media controller needs the storages to return a content.' ) ;

        $modelInit =
        [
            Arango::KEY          => Schema::_KEY ,
            Arango::OPERATION    => ModelOperation::GET ,
            Arango::QUERY_FIELDS => self::CONTENT_FIELDS ,
            Arango::VALUE        => $args[ Arango::ID ] ?? null ,
        ] ;

        $this->beforeModelCall( $request , $modelInit ) ;

        $media = $this->model->get( $modelInit ) ;

        if ( !is_object( $media ) || ( $media->{ MediaProp::NATURE } ?? null ) !== MediaNature::HOSTED )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $text = static fn( string $property ) :string => is_string( $media->{ $property } ?? null ) ? $media->{ $property } : '' ;

        $key        = $text( Schema::_KEY            ) ;
        $mimeType   = $text( Schema::ENCODING_FORMAT ) ;
        $name       = $text( Schema::NAME            ) ;
        $sha256     = $text( Schema::SHA256          ) ;
        $storageKey = $text( MediaProp::STORAGE      ) ;

        $rules = $this->catalogues->get( $text( MediaProp::CATALOGUE ) ) ;
        $size  = $request?->getQueryParams()[ MediaQuery::SIZE ] ?? null ;

        if ( $size !== null )
        {
            return $this->copy( $request , $response , $rules , $key , $name , $mimeType , $sha256 , $storageKey , $size ) ;
        }

        if ( $rules?->hasCopies() === true && mediaHasPixels( $mimeType ) && !$this->granted( $request , MediaCapability::CONTENT_ORIGINAL , CapabilityAction::FIELDS ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN ) ;
        }

        $etag = '"' . $sha256 . '"' ;

        if ( $request !== null && isNotModified( $request , $etag ) )
        {
            return respondNotModified( $response , $etag )->withHeader( HttpHeader::CACHE_CONTROL , ConditionalRequest::CACHE_CONTROL_READ ) ;
        }

        $path = $storages->get( $storageKey )?->path( $sha256 ) ;

        if ( $path === null )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::INTERNAL_SERVER_ERROR ,
                sprintf( 'The file of the media "%s" is missing in the storage "%s".' , $key , $storageKey )
            ) ;
        }

        return $this->rangeFileResponse
        (
            $request ,
            $response->withHeader( HttpHeader::ETAG          , $etag )
                     ->withHeader( HttpHeader::CACHE_CONTROL , ConditionalRequest::CACHE_CONTROL_READ ) ,
            $path ,
            [
                FileResponseOption::CONTENT_TYPE            => $mimeType ,
                FileResponseOption::USE_CONTENT_DISPOSITION => true ,
                FileResponseOption::CONTENT_DISPOSITION     => mediaContentDisposition( $mimeType , $name , $key ) ,
            ]
        ) ;
    }

    /**
     * Puts a media in the trash : `DELETE /medias/{id}`.
     *
     * The record keeps everything, plus the date it went to the trash (`trashed`) and who put it there (`trashedBy`) ;
     * its file stays where it is. From then on, it is out of every reading but the trash. A media that does not exist,
     * that is already in the trash, or of a catalogue the caller cannot read answers `404` ; without the capability
     * {@see mediaManageCapability()} of its catalogue, `403`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or the record without a response.
     *
     * @throws BindException                If the bind variable of the rule is already bound to another value.
     * @throws CasbinException              When the capability cannot be checked.
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $media = $this->managed( $request , $args , false , $denial ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $trashed = $this->model->update
        ([
            Arango::DOC   =>
            [
                MediaProp::TRASHED    => now() ,
                MediaProp::TRASHED_BY => $request?->getAttribute( RequestAttribute::USER_ID ) ,
            ] ,
            Arango::VALUE => $this->keyOf( $args ) ,
        ]) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? $trashed ;
    }

    /**
     * Lists the catalogues the caller reads : `GET /medias/catalogues` — each with the rules a screen needs, what the
     * caller may do in it, and how many media it holds out of the trash ({@see mediaCatalogueFields()}), in the order of
     * the configuration.
     *
     * ```json
     * [ { "key" : "posters" , "name" : "Posters" , "mimeTypes" : [ "image/*" ] , … , "can" : { "upload" : true , "manage" : false } , "total" : 128 } ]
     * ```
     *
     * A catalogue the caller cannot read is left out, as in every reading ; a caller who reads none gets an empty list.
     * The numbers are counted in one query, under the rule of reading.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the catalogues without a response.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When a capability cannot be checked.
     */
    public function listCatalogues( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $readable = $this->readableCatalogues( $request ) ;

        if ( $readable === [] )
        {
            return $this->success( $request , $response , [] ) ;
        }

        $query = [ Arango::COLLECT =>
        [
            AQL::ASSIGN    => [ MediaProp::CATALOGUE => key( MediaProp::CATALOGUE , AQL::DOC ) ] ,
            AQL::AGGREGATE => [ MediaCatalogueField::TOTAL => length( 1 ) ] ,
        ]] ;

        $this->addMediaRule( $request , $query , self::BIND ) ;

        $totals = [] ;

        foreach ( $this->model->list( $query ) as $row )
        {
            $catalogue = is_object( $row ) ? ( $row->{ MediaProp::CATALOGUE } ?? null ) : null ;
            $total     = is_object( $row ) ? ( $row->{ MediaCatalogueField::TOTAL } ?? null ) : null ;

            if ( is_string( $catalogue ) && is_numeric( $total ) )
            {
                $totals[ $catalogue ] = (int) $total ;
            }
        }

        $catalogues = [] ;

        foreach ( $this->catalogues->values() as $catalogue )
        {
            if ( !in_array( $catalogue->key , $readable , true ) )
            {
                continue ;
            }

            $can =
            [
                MediaCapability::UPLOAD => $this->granted( $request , mediaUploadCapability( $catalogue->key ) ) ,
                MediaCapability::MANAGE => $this->granted( $request , mediaManageCapability( $catalogue->key ) ) ,
            ] ;

            $catalogues[] = mediaCatalogueFields( $catalogue , $can , $totals[ $catalogue->key ] ?? 0 ) ;
        }

        return $this->success( $request , $response , $catalogues ) ;
    }

    /**
     * Changes the properties of a record : `PATCH /medias/{id}`, a JSON body.
     *
     * 1. The body holds only the properties of {@see MediaUploadField::RECORD_FIELDS} and {@see self::RIGHTS_FIELDS},
     *    and `isPartOf`, each a text or null — null, or an empty text, clears it. Anything else answers `422` : what
     *    the way in read from the file (`catalogue`, `encodingFormat`, `sha256`…) is never written by hand. `expires`
     *    must be a date.
     * 2. The record : one that does not exist, is in the trash, or is of a catalogue the caller cannot read answers
     *    `404`.
     * 3. The rights : the capability {@see mediaManageCapability()} of its catalogue, and `FIELDS:`
     *    {@see MediaCapability::RIGHTS_UPDATE} when the body holds a right of use. Without them, `403`.
     * 4. The folder, `isPartOf` : the key of a folder of the same catalogue, or null for its root — else `422`.
     *
     * The answer is the record, changed.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When a capability cannot be checked.
     * @throws LogicException  When the body names a folder and the controller has no tree of the folders.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $body = $request?->getParsedBody() ;
        $body = is_array( $body ) ? $body : [] ;

        if ( $body === [] )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The body changes nothing.' ) ;
        }

        $names   = array_map( strval( ... ) , array_keys( $body ) ) ;
        $unknown = array_diff( $names , [ ...MediaUploadField::RECORD_FIELDS , ...self::RIGHTS_FIELDS , Schema::IS_PART_OF ] ) ;

        if ( $unknown !== [] )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The body holds properties a media does not take, or that cannot change : %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        $fields = [] ;

        foreach ( $body as $field => $value )
        {
            if ( $value !== null && !is_string( $value ) )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The property "%s" must be a text or null.' , $field ) ) ;
            }

            $value = $value === null ? null : trim( $value ) ;
            $value = $value === '' ? null : $value ;

            if ( $field === Schema::EXPIRES && $value !== null && strtotime( $value ) === false )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The property "%s" must be a date.' , Schema::EXPIRES ) ) ;
            }

            $fields[ (string) $field ] = $value ;
        }

        $media = $this->managed( $request , $args , false , $denial ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( array_intersect( $names , self::RIGHTS_FIELDS ) !== [] && !$this->granted( $request , MediaCapability::RIGHTS_UPDATE , CapabilityAction::FIELDS ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Changing the rights of use of a media is not allowed.' ) ;
        }

        $catalogue = $media->{ MediaProp::CATALOGUE } ?? null ;

        if ( !$this->inFolderOf( $fields , is_string( $catalogue ) ? $catalogue : '' ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The folder must be a folder of the catalogue of the media.' ) ;
        }

        $key = $this->keyOf( $args ) ;

        $this->model->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;

        return $this->success( $request , $response , $this->readMedia( $request , $key ) ) ;
    }

    /**
     * Sends a file into a catalogue : `POST /medias`, a `multipart/form-data` form.
     *
     * 1. The form : the key of the catalogue under `catalogue`, and only the properties of
     *    {@see MediaUploadField::RECORD_FIELDS} and `isPartOf`, as text, and the choices on the data of the photo,
     *    `photoData[<data>]` = `keep` or `drop` ({@see mediaKeptPhotoData()}). Anything else answers `422`.
     * 2. The right : the capability {@see mediaUploadCapability()} of the catalogue. Without it, `403` — whether the
     *    catalogue exists or not.
     * 3. The folder, `isPartOf` : the key of a folder of the catalogue — else `422`. Absent or empty, the root of the
     *    catalogue. A record the rule `reuse` returns keeps its folder. A choice on the data of the photo that names a
     *    data the media library does not know, or is neither `keep` nor `drop`, answers `422` too.
     * 4. The file, one only, under `file` : none answers `422` ; one larger than what PHP takes answers `413`.
     * 5. The file is moved to a temporary file, given to the way in ({@see MediaRecorder}) as `uploaded`, then
     *    removed, whatever happens.
     * 6. A refusal of the way in answers with the status of {@see self::REJECTION_STATUS}, and its reason under
     *    `reason`.
     *
     * The answer is the record : `201` — or `200` with the rule `reuse`, the record that already held the file.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws FileException    When the file sent cannot be read.
     * @throws LogicException   When the controller has no way in, or no temporary file can be made, or the form names
     *                          a folder and the controller has no tree of the folders.
     * @throws StorageException When the file cannot be stored.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $reused = false ;
        $media  = $this->receive( $request , $response , $failure , $reused ) ;

        if ( $media === null )
        {
            return $failure ;
        }

        $key = $media->{ Schema::_KEY } ?? null ;

        $record = $key === null ? $media : $this->model->get
        ([
            Arango::KEY       => Schema::_KEY ,
            Arango::OPERATION => ModelOperation::GET ,
            Arango::VALUE     => $key ,
        ]) ;

        $this->present( $request , $record ) ;

        return $this->success
        (
            $request ,
            $response ,
            $record ,
            [ Output::STATUS => $reused ? HttpStatusCode::OK : HttpStatusCode::CREATED ]
        ) ;
    }

    /**
     * Removes a media of the trash for good : `DELETE /medias/trash/{id}`.
     *
     * The record goes, then its file when no other record holds it ({@see MediaPurger}). A media that is not in the
     * trash, or of a catalogue the caller cannot read, answers `404` ; without the capability
     * {@see mediaManageCapability()} of its catalogue, `403`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or whether the file was erased without a response.
     *
     * @throws BindException    If the bind variable of the rule is already bound to another value.
     * @throws CasbinException  When the capability cannot be checked.
     * @throws LogicException   When the controller has no way out.
     * @throws StorageException When the file cannot be erased.
     */
    public function purge( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $purger = $this->purger ?? throw new LogicException( 'The media controller needs the way out to purge a media.' ) ;

        $media = $this->managed( $request , $args , true , $denial ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $erased = $purger->purge( $media ) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? $erased ;
    }

    /**
     * Takes a media out of the trash : `POST /medias/trash/{id}`.
     *
     * `trashed` and `trashedBy` are cleared, and the record is answered. A media whose folder is gone goes back to the
     * root of its catalogue (`isPartOf` null). A media that is not in the trash, or of a catalogue the caller cannot
     * read, answers `404` ; without the capability {@see mediaManageCapability()} of its catalogue, `403`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When a capability cannot be checked.
     */
    public function restore( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $media = $this->managed( $request , $args , true , $denial ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $key       = $this->keyOf( $args ) ;
        $fields    = [ MediaProp::TRASHED => null , MediaProp::TRASHED_BY => null ] ;
        $folder    = $media->{ Schema::IS_PART_OF } ?? null ;
        $catalogue = $media->{ MediaProp::CATALOGUE  } ?? null ;

        if ( is_string( $folder ) && $folder !== '' && $this->folders?->belongsTo( $folder , is_string( $catalogue ) ? $catalogue : '' ) !== true )
        {
            $fields[ Schema::IS_PART_OF ] = null ;
        }

        $this->model->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;

        return $this->success( $request , $response , $this->readMedia( $request , $key ) ) ;
    }

    /**
     * Lists the trash : `GET /medias/trash`, the media thrown away of the catalogues the caller may read, with the
     * options of a list (`limit`, `offset`, `filter`, `sort`…). Each gets the day it will be purged, `purgeDate`
     * ({@see afterModelCall()}) : null for a media of a catalogue no longer declared.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route.
     * @param array<string,mixed> $init     The options of a list.
     *
     * @return mixed The response, or the list without a response.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function trash( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;
        $conditions = is_array( $conditions ) ? $conditions : [ $conditions ] ;

        return $this->list( $request , $response , $args , [ ...$init , Arango::CONDITIONS => [ ...$conditions , mediaTrashCondition( true ) ] ] ) ;
    }

    /**
     * Reads where a media is used : `GET /medias/{id}/usages` — the links of the media to the resources, by type,
     * resource, property and position.
     *
     * ```json
     * [ { "_key" : "7001" , "_from" : "shops/12" , "additionalType" : "shops" , "property" : "photos" , "position" : 0 , "origin" : "manual" ,
     *     "resource" : { "type" : "shops" , "id" : "12" , "name" : "Harbour shop" } } ]
     * ```
     *
     * Each link names its resource ({@see MediaUsageField}) ; its name is read only for a caller who may read the
     * resource — the route `GET {path}/:id` of its type —, null for any other, for a type the controller does not know,
     * and for a resource gone.
     *
     * A media of a catalogue the caller cannot read answers `404`. A media of the trash keeps its links : they are read
     * by whoever manages its catalogue — the others get `404`, or `403` when they read the catalogue.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the links without a response.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     * @throws LogicException  When the controller has no links.
     */
    public function usages( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $attacher = $this->attacher ?? throw new LogicException( 'The media controller needs the links to read where a media is used.' ) ;

        $key    = $this->keyOf( $args ) ;
        $denial = null ;

        if ( !is_object( $this->readMedia( $request , $key ) ) && $this->managed( $request , $args , true , $denial ) === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->success( $request , $response , $this->usedBy( $request , $attacher->usages( $key ) ) ) ;
    }

    /**
     * Gives each media of a list of the trash the day it will be purged, `purgeDate` : the day it went to the trash,
     * plus the days its catalogue keeps it ({@see mediaPurgeDate()}).
     *
     * @param Request|null        $request The current request.
     * @param array<mixed>        $init    The init array given to the model (by reference).
     * @param mixed               $result  The result of the model (by reference) : the records, plain objects.
     *
     * @return void
     *
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) : void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        $this->present( $request , $result ) ;

        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;

        if ( !is_array( $result ) || !is_array( $conditions ) || !in_array( mediaTrashCondition( true ) , $conditions , true ) )
        {
            return ;
        }

        foreach ( $result as $media )
        {
            if ( !$media instanceof stdClass )
            {
                continue ;
            }

            $trashed   = $media->{ MediaProp::TRASHED   } ?? null ;
            $catalogue = $media->{ MediaProp::CATALOGUE } ?? null ;
            $rules     = is_string( $catalogue ) ? $this->catalogues->get( $catalogue ) : null ;

            $media->{ MediaProp::PURGE_DATE } = is_string( $trashed ) && $rules !== null ? mediaPurgeDate( $trashed , $rules->trashDays ) : null ;
        }
    }

    /**
     * Adds the rule of the catalogues to every query of the model, after the authorizer of the projection, and keeps
     * the media of the trash out — unless the query asks for the trash ({@see trash()}).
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
     * Returns a copy of a media : the part of {@see content()} that reads `?size=`.
     *
     * @throws CasbinException
     * @throws FileException    When the copy cannot be read.
     * @throws LogicException   When the controller has no copier.
     */
    private function copy
    (
        ?Request   $request ,
        Response   $response ,
        ?Catalogue $rules ,
        string     $key ,
        string     $name ,
        string     $mimeType ,
        string     $sha256 ,
        string     $storageKey ,
        mixed      $size
    )
    :?Response
    {
        $copier = $this->copier ?? throw new LogicException( 'The media controller needs the copier to return a copy.' ) ;

        if ( $rules === null || !is_string( $size ) )
        {
            return $this->fail
            (
                $request ,
                $response ,
                self::REJECTION_STATUS[ MediaRejection::UNKNOWN_SIZE ] ,
                'The size of a copy must be one name.' ,
                [ Output::REASON => MediaRejection::UNKNOWN_SIZE ]
            ) ;
        }

        try
        {
            $copy = $copier->copy( $rules , $storageKey , $sha256 , $mimeType , $size , $request?->getHeaderLine( HttpHeader::ACCEPT ) ?? '' ) ;
        }
        catch ( MediaRejectedException $rejection )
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
        catch ( ImagickException | StorageException | FileException $exception )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::INTERNAL_SERVER_ERROR ,
                sprintf( 'The copy "%s" of the media "%s" cannot be made : %s' , $size , $key , $exception->getMessage() )
            ) ;
        }

        $etag         = '"' . $copy->key . '"' ;
        $cacheControl = $this->copyCacheControl( $request , $rules , $sha256 , $size ) ;
        $response     = $response->withHeader( HttpHeader::VARY , HttpHeader::ACCEPT ) ;

        if ( $request !== null && isNotModified( $request , $etag ) )
        {
            return respondNotModified( $response , $etag )->withHeader( HttpHeader::CACHE_CONTROL , $cacheControl ) ;
        }

        if ( $copy->path === null )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::INTERNAL_SERVER_ERROR ,
                sprintf( 'The copy "%s" of the media "%s" is kept where it cannot be read.' , $size , $key )
            ) ;
        }

        return $this->rangeFileResponse
        (
            $request ,
            $response->withHeader( HttpHeader::ETAG          , $etag )
                     ->withHeader( HttpHeader::CACHE_CONTROL , $cacheControl ) ,
            $copy->path ,
            [
                FileResponseOption::CONTENT_TYPE            => $copy->mimeType ,
                FileResponseOption::USE_CONTENT_DISPOSITION => true ,
                FileResponseOption::CONTENT_DISPOSITION     => mediaContentDisposition( $copy->mimeType , $this->copyName( $name , $mimeType ) , $key ) ,
            ]
        ) ;
    }

    /**
     * The `Cache-Control` of a copy : kept for good by the reader — privately — when its address carries its version
     * ({@see MediaQuery::VERSION}, {@see mediaCopyVersion()}), checked again by the reader on every reading otherwise.
     *
     * A wrong or missing version never refuses the copy : a page kept from before a change of the configuration still
     * shows its images.
     */
    private function copyCacheControl( ?Request $request , Catalogue $rules , string $sha256 , string $size ) :string
    {
        $version = $request?->getQueryParams()[ MediaQuery::VERSION ] ?? null ;
        $named   = $rules->size( $size ) ;

        if ( !is_string( $version ) || $named === null || $sha256 === Char::EMPTY || !hash_equals( mediaCopyVersion( $sha256 , $rules , $named ) , $version ) )
        {
            return ConditionalRequest::CACHE_CONTROL_READ ;
        }

        return buildCacheControl
        ([
            CacheDirective::PRIVATE   => true ,
            CacheDirective::MAX_AGE   => self::COPY_MAX_AGE ,
            CacheDirective::IMMUTABLE => true ,
        ]) ;
    }

    /**
     * The name of the file of a copy : the name of the record, without the extension of its original — the extension
     * of the copy is added after it ({@see mediaContentDisposition()}).
     */
    private function copyName( string $name , string $mimeType ) :string
    {
        $lower = strtolower( $name ) ;

        foreach ( array_filter( (array) FileMimeType::getExtension( $mimeType ) , is_string( ... ) ) as $extension )
        {
            if ( str_ends_with( $lower , $extension ) )
            {
                return substr( $name , 0 , -strlen( $extension ) ) ;
            }
        }

        return $name ;
    }

    /**
     * Returns the record a caller asks to manage — read under the rule of reading, in the trash or out of it — when
     * the caller holds the capability {@see mediaManageCapability()} of its catalogue.
     *
     * @param Request|null        $request The request.
     * @param array<string,mixed> $args    The arguments of the route : `id`, the key of the media.
     * @param bool                $trashed True for a media of the trash, false for one out of it.
     * @param int|null            $denial  Set to `403` when the record exists but the capability is missing.
     *
     * @return object|null The record, with the fields of {@see self::MANAGED_FIELDS} ; null when it is not found or
     *                     not managed.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    private function managed( ?Request $request , array $args , bool $trashed , ?int &$denial = null ) :?object
    {
        $init =
        [
            Arango::CONDITIONS   => [ mediaTrashCondition( $trashed ) ] ,
            Arango::KEY          => Schema::_KEY ,
            Arango::OPERATION    => ModelOperation::GET ,
            Arango::QUERY_FIELDS => self::MANAGED_FIELDS ,
            Arango::VALUE        => $args[ Arango::ID ] ?? null ,
        ] ;

        return $this->readManaged( $request , $init , $denial ) ;
    }

    /**
     * Reads a record, as the caller reads it.
     *
     * @param Request|null $request The request.
     * @param string       $key     The key of the media.
     *
     * @return mixed The record.
     *
     * @throws BindException If the bind variable of the rule is already bound to another value.
     */
    private function readMedia( ?Request $request , string $key ) :mixed
    {
        $init =
        [
            Arango::KEY       => Schema::_KEY ,
            Arango::OPERATION => ModelOperation::GET ,
            Arango::VALUE     => $key ,
        ] ;

        $this->beforeModelCall( $request , $init ) ;

        $media = $this->model->get( $init ) ;

        $this->present( $request , $media ) ;

        return $media ;
    }

    /**
     * The name of a resource, read by the model of its type with the field its type names ; null when the model cannot
     * read one, or the resource is gone.
     *
     * @return string|array<mixed>|object|null A text, or the texts of its languages.
     */
    private function resourceName( MediaResource $resource , string $id ) :string|array|object|null
    {
        if ( $id === Char::EMPTY || !$this->container->has( $resource->model ) )
        {
            return null ;
        }

        $model = $this->container->get( $resource->model ) ;

        if ( !$model instanceof GetModel )
        {
            return null ;
        }

        $document = $model->get( [ Arango::VALUE => $id , Arango::QUERY_FIELDS => [ $resource->name => Filter::DEFAULT ] ] ) ;
        $name     = is_object( $document ) ? ( $document->{ $resource->name } ?? null ) : null ;

        return is_string( $name ) || is_array( $name ) || is_object( $name ) ? $name : null ;
    }

    /**
     * Adds to each link its resource — its type, its key, and its name when the caller may read it
     * ({@see MediaUsageField}). The right to read a type is asked once.
     *
     * @param list<object> $links The links of a media.
     *
     * @return list<object>
     *
     * @throws CasbinException When a right cannot be checked.
     */
    private function usedBy( ?Request $request , array $links ) :array
    {
        $userId   = $request?->getAttribute( RequestAttribute::USER_ID ) ;
        $readable = [] ;
        $named    = [] ;

        foreach ( $links as $link )
        {
            $type     = $link->{ Schema::ADDITIONAL_TYPE } ?? null ;
            $from     = $link->{ Schema::_FROM } ?? null ;
            $type     = is_string( $type ) ? $type : Char::EMPTY ;
            $id       = is_string( $from ) && str_contains( $from , Char::SLASH ) ? substr( $from , strpos( $from , Char::SLASH ) + 1 ) : Char::EMPTY ;
            $resource = $this->resources?->get( $type ) ;
            $name     = null ;

            if ( $resource !== null )
            {
                $readable[ $type ] ??= is_string( $userId ) && $userId !== Char::EMPTY
                    && ( $this->capabilityEnforcer?->enforceObjectAction( $userId , $resource->path . Char::SLASH . Char::COLON . Arango::ID , HttpMethod::GET ) ?? false ) ;

                $name = $readable[ $type ] ? $this->resourceName( $resource , $id ) : null ;
            }

            $usage = (object) get_object_vars( $link ) ;

            $usage->{ MediaUsageField::RESOURCE } =
            [
                MediaUsageField::TYPE => $type ,
                MediaUsageField::ID   => $id ,
                MediaUsageField::NAME => $name ,
            ] ;

            $named[] = $usage ;
        }

        return $named ;
    }
}
