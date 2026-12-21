<?php

namespace oihana\api\medias\controllers ;

use Closure ;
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
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\enums\MediaUsageField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaLinks ;
use oihana\api\medias\MediaMover ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\MediaShares ;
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
use oihana\core\date\DateFormat ;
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
use oihana\http\enums\SignedUrlField ;
use oihana\middleware\enums\CacheDirective ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaAdmissionCondition ;
use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaContentDisposition ;
use function oihana\api\medias\helpers\mediaCopyVersion ;
use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaInCatalogue ;
use function oihana\api\medias\helpers\mediaIsPublic ;
use function oihana\api\medias\helpers\mediaKeptPhotoData ;
use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaPublishCapability ;
use function oihana\api\medias\helpers\mediaPurgeDate ;
use function oihana\api\medias\helpers\mediaPurgeDateOf ;
use function oihana\api\medias\helpers\mediaThumbnail ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\api\medias\helpers\mediaUnadmittedFormats ;
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\date\formatDateTime ;
use function oihana\core\date\now ;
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
 * A media whose type its catalogue no longer takes ({@see Catalogue::admits()}) stays in it, read and linked as before ;
 * a list or a count finds them with `?admitted=false` — the others with `?admitted=true` ({@see self::ADMITTED}). It
 * is not published for the first time, nor linked again.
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
 *   {@see mediaUploadCapability()} of the catalogue, or a share that lets the caller send into the folder, then the way in ({@see MediaRecorder}), which keeps what the photo
 *   tells of itself as the catalogue and the form say (`photoData`) ;
 * - {@see content()} returns the file of a media, under the rule of reading, with its recorded type, the partial
 *   reading (`Range`) and its `ETag` — its SHA-256 hash —, or one of its copies ({@see MediaCopier}) ;
 * - {@see patch()} changes the properties of a record — by the capability {@see mediaManageCapability()} of its
 *   catalogue, a share that covers it or its accounts ({@see MediaAccess}), and `FIELDS:`
 *   {@see MediaCapability::RIGHTS_UPDATE} for its rights of use ;
 * - {@see delete()} puts a media in the trash ; {@see trash()} lists the trash, {@see restore()} takes a media out
 *   of it, {@see purge()} removes it for good ({@see MediaPurger}) ;
 * - {@see file()} returns a file without a token — a published media of a public catalogue, or any media through a
 *   signed link — and {@see link()} makes a signed link ({@see MediaLinks}).
 *
 * A media of a public catalogue is published by {@see patch()} (`published`, the capability
 * {@see mediaPublishCapability()}). Its record then gives the public addresses ({@see self::PUBLIC_URL}) : its copies,
 * and its file when it has no copies — for every reader.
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
 *         MediasController::LINKS       => MediaLinks::class ,
 *         MediasController::MOVER       => MediaMover::class ,
 *         MediasController::PUBLIC_URL  => 'https://api.example.org/files' ,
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
     *                                       {@see self::FOLDERS}, {@see self::COPIER}, {@see self::ATTACHER} and
     *                                       {@see self::MOVER} for the sending, the content, the purge, the folders,
     *                                       the copies, the usages and the move ;
     *                                       {@see self::PUBLIC_URL}, {@see self::PUBLIC_MAX_AGE} and {@see self::LINKS}
     *                                       for the reading without a token.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the register of the catalogues is missing, or the public address or the
     *                                  duration of the public cache is not of its type.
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
        $this->initializeUpload( $container , $init , self::RECORDER , self::FOLDERS ) ;

        $attacher  = resolveDependency( $init[ self::ATTACHER  ] ?? null , $container ) ;
        $copier    = resolveDependency( $init[ self::COPIER    ] ?? null , $container ) ;
        $mover     = resolveDependency( $init[ self::MOVER     ] ?? null , $container ) ;
        $purger    = resolveDependency( $init[ self::PURGER    ] ?? null , $container ) ;
        $links     = resolveDependency( $init[ self::LINKS     ] ?? null , $container ) ;
        $resources = resolveDependency( $init[ self::RESOURCES ] ?? null , $container ) ;
        $storages  = resolveDependency( $init[ self::STORAGES  ] ?? null , $container ) ;
        $publicUrl = $init[ self::PUBLIC_URL     ] ?? null ;
        $maxAge    = $init[ self::PUBLIC_MAX_AGE ] ?? self::PUBLIC_MAX_AGE_SECONDS ;

        if ( $publicUrl !== null && ( !is_string( $publicUrl ) || $publicUrl === Char::EMPTY ) )
        {
            throw new InvalidArgumentException( 'The address of the public route of the media must be a text.' ) ;
        }

        if ( !is_int( $maxAge ) || $maxAge < 0 )
        {
            throw new InvalidArgumentException( 'How long a published file is kept must be a number of seconds.' ) ;
        }

        $this->attacher  = $attacher  instanceof MediaAttacher  ? $attacher  : null ;
        $this->copier    = $copier    instanceof MediaCopier    ? $copier    : null ;
        $this->links     = $links     instanceof MediaLinks     ? $links     : null ;
        $this->mover     = $mover     instanceof MediaMover     ? $mover     : null ;
        $this->purger    = $purger    instanceof MediaPurger    ? $purger    : null ;
        $this->resources = $resources instanceof MediaResources ? $resources : null ;
        $this->storages  = $storages  instanceof Storages       ? $storages  : null ;

        $this->publicMaxAge = $maxAge ;
        $this->publicUrl    = $publicUrl === null ? null : rtrim( $publicUrl , Char::SLASH ) ;
    }

    use CatalogueRuleTrait ,
        MediaPresentationTrait ,
        MediaUploadTrait ,
        RangeTrait ;

    /**
     * The accounts a change may name (`PATCH /medias/{id}`) : `owner` and `author`, the `_key` of a user or null ;
     * `contributor`, a list of `_key` of users.
     */
    public const array ACCOUNT_FIELDS = [ Schema::OWNER , Schema::AUTHOR , Schema::CONTRIBUTOR ] ;

    /**
     * The parameter of a list or a count that keeps the media their catalogue no longer takes (`?admitted=false`), or
     * only those it takes (`?admitted=true`) — {@see Catalogue::admits()}.
     */
    public const string ADMITTED = 'admitted' ;

    /**
     * The values {@see self::ADMITTED} takes : the media their catalogue takes, then the others.
     */
    public const array ADMITTED_VALUES = [ 'true' , 'false' ] ;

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
     * The name of the bind variable that holds the pairs of a catalogue and a type it no longer takes, for
     * {@see self::ADMITTED}.
     */
    public const string BIND_ADMISSION = 'mediasAdmission' ;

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
     * What a folder that is not one of the catalogue answers, when a media is filed. A closed folder the caller does not
     * enter answers the same.
     */
    private const string FOREIGN_PLACE = 'The folder must be a folder of the catalogue of the media.' ;

    /**
     * The method that returns a file without a token, {@see file()} : the method of its route.
     *
     * ```php
     * new GetRoute( $container ,
     * [
     *     Route::CONTROLLER_ID => 'medias' ,
     *     Route::METHOD        => MediasController::FILE ,
     *     Route::ROUTE         => '/files/{id:[0-9]+}' ,
     * ]) ;
     * ```
     */
    public const string FILE = 'file' ;

    /**
     * The fields the reading without a token reads : those of the content, and what decides if the media is public.
     */
    public const array FILE_FIELDS =
    [
        ...self::CONTENT_FIELDS ,
        Schema::DATE_PUBLISHED => Filter::DEFAULT ,
        MediaProp::CLOSED_IN   => Filter::DEFAULT ,
        MediaProp::TRASHED     => Filter::DEFAULT ,
    ] ;

    /**
     * The option of the tree of the folders : a {@see MediaFolders} instance, or its service in the container.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * The method that makes a signed link to a file, {@see link()} : the method of its route (`POST`).
     */
    public const string LINK = 'link' ;

    /**
     * The fields of the body of {@see link()} : the size of a copy, and when the link expires.
     */
    public const array LINK_FIELDS = [ MediaQuery::SIZE , Schema::EXPIRES ] ;

    /**
     * The option of the signed links : a {@see MediaLinks} instance, or its service in the container. Without it, or
     * without a secret, no link is made ({@see link()} answers `503`) and none opens.
     */
    public const string LINKS = 'links' ;

    /**
     * The fields of a media read to make a link : those of its file, and those that say whether the caller reads it
     * through a share only — its path and its accounts ({@see CatalogueRuleTrait::shareEnd()}).
     */
    public const array LINK_MEDIA_FIELDS =
    [
        ...self::CONTENT_FIELDS ,
        Schema::AUTHOR        => Filter::DEFAULT ,
        Schema::CONTRIBUTOR   => Filter::DEFAULT ,
        Schema::OWNER         => Filter::DEFAULT ,
        MediaProp::ANCESTORS  => Filter::DEFAULT ,
        MediaProp::CLOSED_IN  => Filter::DEFAULT ,
    ] ;

    /**
     * The fields of a record read before it is managed : those of the purge, its folder, the date it was
     * published, and what tells who may change it : its path and its accounts.
     */
    public const array MANAGED_FIELDS =
    [
        ...MediaPurger::FIELDS ,
        Schema::AUTHOR          => Filter::DEFAULT ,
        Schema::CONTRIBUTOR     => Filter::DEFAULT ,
        Schema::DATE_PUBLISHED  => Filter::DEFAULT ,
        Schema::ENCODING_FORMAT => Filter::DEFAULT ,
        Schema::IS_PART_OF      => Filter::DEFAULT ,
        Schema::OWNER           => Filter::DEFAULT ,
        MediaProp::ANCESTORS    => Filter::DEFAULT ,
        MediaProp::CLOSED_IN    => Filter::DEFAULT ,
    ] ;

    /**
     * The method that moves a media to another catalogue, {@see move()} : the method of its route.
     */
    public const string MOVE = 'move' ;

    /**
     * The option of the move of a media to another catalogue : a {@see MediaMover} instance, or its service in the
     * container — needed by {@see move()}.
     */
    public const string MOVER = 'mover' ;

    /**
     * The method that removes a media of the trash for good, {@see purge()} : the method of its route.
     */
    public const string PURGE = 'purge' ;

    /**
     * The option of how long a browser or a proxy keeps a file read without a token by its publication, in seconds —
     * the time a media unpublished may still be seen ; {@see self::PUBLIC_MAX_AGE_SECONDS} by default.
     */
    public const string PUBLIC_MAX_AGE = 'publicMaxAge' ;

    /**
     * How long a browser or a proxy keeps a file read without a token by its publication, by default : an hour.
     */
    public const int PUBLIC_MAX_AGE_SECONDS = 3600 ;

    /**
     * The option of the absolute address of the route that reads a file without a token — `https://api.example.org/files`.
     * Without it, every address of a record keeps its token, no link is made and none opens.
     */
    public const string PUBLIC_URL = 'publicUrl' ;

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
        MediaRejection::ARCHIVED_CATALOGUE => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::CATALOGUE_FULL     => HttpStatusCode::INSUFFICIENT_STORAGE   ,
        MediaRejection::CLOSED             => HttpStatusCode::CONFLICT               ,
        MediaRejection::DUPLICATE          => HttpStatusCode::CONFLICT               ,
        MediaRejection::NOT_ADMITTED       => HttpStatusCode::CONFLICT               ,
        MediaRejection::NOT_PUBLIC         => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::EMPTY              => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::SAME_CATALOGUE     => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::STORAGE_FULL       => HttpStatusCode::INSUFFICIENT_STORAGE   ,
        MediaRejection::TOO_LARGE          => HttpStatusCode::PAYLOAD_TOO_LARGE      ,
        MediaRejection::TOO_LONG           => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::TOO_MANY_PIXELS    => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::TYPE_NOT_ALLOWED   => HttpStatusCode::UNSUPPORTED_MEDIA_TYPE ,
        MediaRejection::UNKNOWN_CATALOGUE  => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::UNKNOWN_SIZE       => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::UNREADABLE_IMAGE   => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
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
     * The option of the shares : a {@see MediaShares} instance, or its service in the container. With them, a caller
     * reads too what is shared with him ({@see CatalogueRuleTrait}) ; without them, the catalogues only.
     */
    public const string SHARES = 'shares' ;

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
     * The signed links, needed by {@see link()} and by {@see file()} to open one.
     */
    protected ?MediaLinks $links = null ;

    /**
     * The move of a media to another catalogue, needed by {@see move()}.
     */
    protected ?MediaMover $mover = null ;

    /**
     * How long a browser or a proxy keeps a file read without a token by its publication, in seconds.
     */
    protected int $publicMaxAge = self::PUBLIC_MAX_AGE_SECONDS ;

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

        $rules = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $size  = $request?->getQueryParams()[ MediaQuery::SIZE ] ?? null ;

        if ( $size !== null )
        {
            return $this->copy( $request , $response , $rules , $media , $size ) ;
        }

        if ( $rules?->hasCopies() === true && mediaHasPixels( self::text( $media , Schema::ENCODING_FORMAT ) ) && !$this->granted( $request , MediaCapability::CONTENT_ORIGINAL , CapabilityAction::FIELDS ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN ) ;
        }

        return $this->original( $request , $response , $storages , $media , ConditionalRequest::CACHE_CONTROL_READ ) ;
    }

    /**
     * Puts a media in the trash : `DELETE /medias/{id}`.
     *
     * The record keeps everything, plus the date it went to the trash (`trashed`), who put it there (`trashedBy`) and
     * the day it will be purged (`purgeDate`), written once with the days its catalogue keeps it now : a later change
     * of the catalogue never moves it ; its file stays where it is. From then on, it is out of every reading but the
     * trash. A media that does not exist, that is already in the trash, or that the caller cannot read answers `404` ;
     * one he may not take from its place ({@see MediaAccess::leaves()}), `403`.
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
        $media = $this->managed( $request , $args , false , $denial , static fn( MediaAccess $access ) :bool => $access->leaves() ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $now       = now() ;
        $catalogue = $media->{ MediaProp::CATALOGUE } ?? null ;
        $rules     = is_string( $catalogue ) ? $this->catalogues->get( $catalogue ) : null ;

        $trashed = $this->model->update
        ([
            Arango::DOC   =>
            [
                MediaProp::TRASHED    => $now ,
                MediaProp::TRASHED_BY => $this->account( $request ) ,
                MediaProp::PURGE_DATE => $rules === null ? null : mediaPurgeDate( $now , $rules->trashDays ) ,
            ] ,
            Arango::VALUE => $this->keyOf( $args ) ,
        ]) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? $trashed ;
    }

    /**
     * Returns a file without a token : `GET /files/{id}`, with `?size=<name>` for a copy. The route reads no token : it
     * opens with one of two keys, and answers `404` — without a reason — to anything else, so that an address read
     * without a token tells nothing of a media it does not open.
     *
     * 1. **The signed key** : the address carries `exp` and `sig`, the signature of its path and its query by the secret
     *    of the links ({@see MediaLinks::verify()}), not expired. It opens any media out of the trash whose catalogue is
     *    still declared, in the size the link names — or its original, when the link names none ({@see link()} makes
     *    that link only for a caller who reads the original). The file is kept privately until the link expires :
     *    `private, max-age=<seconds left>`. The link of a media of a closed folder is bound to that folder : one made
     *    before the folder was closed, or once it is opened again, no longer opens.
     * 2. **The public key** : the media is read without a token by its publication ({@see mediaIsPublic()}). Its copies
     *    are read, and its original only when its catalogue makes no copies of it — as for a caller without
     *    `content.original`. The file is kept by a browser or a proxy : `public, max-age=<publicMaxAge>` — never
     *    `immutable`, so that a media unpublished stops being seen.
     *
     * The answer is that of {@see content()} : the same file, `ETag`, `304`, `Range`, name and format of a copy.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return Response|null Null without a response.
     *
     * @throws CasbinException          When the capability cannot be checked.
     * @throws FileException            When the file of the media cannot be read.
     * @throws InvalidArgumentException When the hash of the record is not a SHA-256 hash.
     * @throws LogicException           When the controller has no storages, or no copier to read a copy.
     */
    public function file( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :?Response
    {
        if ( $response === null )
        {
            return null ;
        }

        $storages = $this->storages ?? throw new LogicException( 'The media controller needs the storages to return a file.' ) ;

        $media = $this->model->get
        ([
            Arango::CONDITIONS   => [ mediaTrashCondition( false ) ] ,
            Arango::KEY          => Schema::_KEY ,
            Arango::OPERATION    => ModelOperation::GET ,
            Arango::QUERY_FIELDS => self::FILE_FIELDS ,
            Arango::VALUE        => $args[ Arango::ID ] ?? null ,
        ]) ;

        if ( !is_object( $media ) || self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $rules = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $query = $request?->getQueryParams() ?? [] ;
        $size  = $query[ MediaQuery::SIZE ] ?? null ;

        if ( array_key_exists( SignedUrlField::SIGNATURE , $query ) )
        {
            $path   = $this->publicPath( self::text( $media , Schema::_KEY ) ) ;
            $signed = $path === null ? null : $path . Char::QUESTION_MARK . $request->getUri()->getQuery() ;
            $expiry = $rules === null || $signed === null || $this->links?->verify( $signed , self::text( $media , MediaProp::CLOSED_IN ) ) !== true ? null : $this->links->expiry( $signed ) ;

            if ( $expiry === null )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
            }

            $cacheControl = buildCacheControl
            ([
                CacheDirective::PRIVATE => true ,
                CacheDirective::MAX_AGE => max( 0 , $expiry - time() ) ,
            ]) ;
        }
        else
        {
            if ( !mediaIsPublic( $rules , $media ) || ( $size === null && $rules?->hasCopies() === true && mediaHasPixels( self::text( $media , Schema::ENCODING_FORMAT ) ) ) )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
            }

            $cacheControl = buildCacheControl
            ([
                CacheDirective::PUBLIC  => true ,
                CacheDirective::MAX_AGE => $this->publicMaxAge ,
            ]) ;
        }

        return $size === null
             ? $this->original( $request , $response , $storages , $media , $cacheControl )
             : $this->copy( $request , $response , $rules , $media , $size , $cacheControl ) ;
    }

    /**
     * Makes a signed link to a file : `POST /medias/{id}/links`, a JSON body — an address that opens the file without a
     * token ({@see file()}), until it expires. Nothing is stored : changing the secret revokes every link.
     *
     * 1. The body, optional, holds only `size` — a size of the catalogue, for a copy ; else the original — and
     *    `expires` — a date ; else the link lives {@see MediaLinks::$ttl}. Anything else answers `422`.
     * 2. The record : one that does not exist, is in the trash, is of a catalogue the caller cannot read, or whose file
     *    the API does not keep answers `404` — as `GET /medias/{id}`.
     * 3. The size : one the catalogue does not declare, or a media that has no copies, answers `422`, `reason` =
     *    `unknownSize`. A link to the original of a media that has copies asks for `FIELDS:`
     *    {@see MediaCapability::CONTENT_ORIGINAL} — without it, `403` : a link opens nothing its maker cannot read.
     * 4. The expiry : not a date, or not in the future, answers `422` ; later than {@see MediaLinks::$maxTtl} from now,
     *    `422`, `reason` = `tooLong`. A media the caller reads through a share only ({@see CatalogueRuleTrait}) bounds
     *    its link too : the link expires at the latest end of the shares that cover it — later answers `422`,
     *    `reason` = `tooLong` ; without `expires`, the link lives until then at most. In a closed folder, a link lives
     *    {@see MediaLinks::$ttl} at most.
     * 5. Without a secret, `503` : no link is made.
     *
     * ```json
     * { "url" : "https://api.example.org/files/42?exp=1767225600&sig=…&size=medium" , "expires" : "2026-01-01T00:00:00Z" }
     * ```
     *
     * The answer is `201`, with the absolute address of the link and when it expires.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the link without a response.
     *
     * @throws BindException                If the bind variable of the rule is already bound to another value.
     * @throws CasbinException              When the capability cannot be checked.
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws LogicException               When the controller has no address of the public route.
     */
    public function link( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $body = $request?->getParsedBody() ;
        $body = is_array( $body ) ? $body : [] ;

        $unknown = array_diff( array_map( strval( ... ) , array_keys( $body ) ) , self::LINK_FIELDS ) ;

        if ( $unknown !== [] )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The body holds properties a link does not take : %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        $size    = $body[ MediaQuery::SIZE ] ?? null ;
        $expires = $body[ Schema::EXPIRES  ] ?? null ;

        if ( ( $size !== null && !is_string( $size ) ) || ( $expires !== null && !is_string( $expires ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The size and the expiry of a link must be texts.' ) ;
        }

        $modelInit =
        [
            Arango::KEY          => Schema::_KEY ,
            Arango::OPERATION    => ModelOperation::GET ,
            Arango::QUERY_FIELDS => self::LINK_MEDIA_FIELDS ,
            Arango::VALUE        => $args[ Arango::ID ] ?? null ,
        ] ;

        $this->beforeModelCall( $request , $modelInit ) ;

        $media = $this->model->get( $modelInit ) ;

        if ( !is_object( $media ) || self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $rules  = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $copies = $rules?->hasCopies() === true && mediaHasPixels( self::text( $media , Schema::ENCODING_FORMAT ) ) ;

        if ( $size !== null && ( !$copies || $rules->size( $size ) === null ) )
        {
            return $this->fail
            (
                $request ,
                $response ,
                self::REJECTION_STATUS[ MediaRejection::UNKNOWN_SIZE ] ,
                sprintf( 'The media has no copy of the size "%s".' , $size ) ,
                [ Output::REASON => MediaRejection::UNKNOWN_SIZE ]
            ) ;
        }

        if ( $size === null && $copies && !$this->granted( $request , MediaCapability::CONTENT_ORIGINAL , CapabilityAction::FIELDS ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'A link to the original of this media is not allowed.' ) ;
        }

        if ( $this->links?->enabled() !== true )
        {
            return $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'No link is made : the media library has no secret to sign them.' ) ;
        }

        $closedIn = self::text( $media , MediaProp::CLOSED_IN ) ;
        $maxTtl   = $closedIn === Char::EMPTY ? $this->links->maxTtl : $this->links->ttl ;
        $ttl      = $this->links->ttl ;
        $shareEnd = $this->shareEnd( $request , $media ) ;

        if ( $expires === null && $shareEnd !== null )
        {
            $ttl = min( $ttl , $shareEnd - time() ) ;
        }

        if ( $expires !== null )
        {
            $timestamp = strtotime( $expires ) ;

            if ( $timestamp === false || $timestamp <= time() )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The property "%s" must be a date to come.' , Schema::EXPIRES ) ) ;
            }

            $ttl = $timestamp - time() ;

            if ( $ttl > $maxTtl || ( $shareEnd !== null && $timestamp > $shareEnd ) )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    self::REJECTION_STATUS[ MediaRejection::TOO_LONG ] ,
                    $shareEnd !== null && $timestamp > $shareEnd
                        ? sprintf( 'A link to a media read through a share expires at %s at the latest.' , formatDateTime( '@' . $shareEnd , format : DateFormat::ZULU ) )
                        : sprintf( 'A link lives %d seconds at most.' , $maxTtl ) ,
                    [ Output::REASON => MediaRejection::TOO_LONG ]
                ) ;
            }
        }

        $key  = self::text( $media , Schema::_KEY ) ;
        $path = $this->publicPath( $key ) ?? throw new LogicException( 'The media controller needs the address of the public route to make a link.' ) ;

        if ( $size !== null )
        {
            $path .= Char::QUESTION_MARK . http_build_query( [ MediaQuery::SIZE => $size ] ) ;
        }

        $signed = $this->links->sign( $path , $ttl , $closedIn ) ;
        $expiry = $this->links->expiry( $signed ) ?? time() + $ttl ;

        $link =
        [
            Schema::URL     => $this->publicUrl . substr( $signed , strlen( (string) $this->publicBase() ) ) ,
            Schema::EXPIRES => formatDateTime( '@' . $expiry , format : DateFormat::ZULU ) ,
        ] ;

        return $this->success( $request , $response , $link , [ Output::STATUS => HttpStatusCode::CREATED ] ) ;
    }

    /**
     * Moves a media to another catalogue : `POST /medias/{id}/move`, the body `{ "catalogue" : … , "isPartOf" : … }`.
     *
     * The same record, the same key, the same file — which stays on its storage. The media must be out of the trash
     * and of a catalogue the caller manages ({@see mediaManageCapability()}) — else `404`, or `403` without the
     * capability ; the caller must send into the target ({@see mediaUploadCapability()}) — else `403`. The target is
     * checked by {@see MediaMover} as a sending would check the file, and refuses with the status and the `reason` of
     * a sending ({@see self::REJECTION_STATUS}) : `sameCatalogue`, `typeNotAllowed`, `tooLarge`, `tooManyPixels`,
     * `duplicate` (the record that holds the file in `media`), `catalogueFull`, `archivedCatalogue`, `unknownCatalogue`
     * — and `409 notAdmitted` when a property the media is linked to does not take the target, its links in `usages`.
     * A folder that is not one of the target : `422`, as for a sending.
     *
     * The record lies in the folder given, or at the root of the target ; it loses the data of the photo the target
     * drops, and its publication when the target is not public.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The record moved, or the response.
     *
     * @throws BindException    If the bind variable of the rule is already bound to another value.
     * @throws CasbinException  When a capability cannot be checked.
     * @throws LogicException   When the controller has no move.
     */
    public function move( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $mover = $this->mover ?? throw new LogicException( 'The media controller needs the move to move a media.' ) ;

        $body      = $request?->getParsedBody() ;
        $catalogue = is_array( $body ) ? ( $body[ MediaProp::CATALOGUE ] ?? null ) : null ;
        $folder    = is_array( $body ) ? ( $body[ Schema::IS_PART_OF ] ?? null ) : null ;

        if ( !is_string( $catalogue ) || $catalogue === Char::EMPTY || ( $folder !== null && !is_string( $folder ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The move needs the key of the catalogue, and the key of a folder or nothing.' ) ;
        }

        $media = $this->managed( $request , $args , false , $denial ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !$this->granted( $request , mediaUploadCapability( $catalogue ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Sending into the target catalogue is not allowed.' ) ;
        }

        $folder = $folder === Char::EMPTY ? null : $folder ;
        $denial = $folder === null || $this->folders === null ? null : $this->folderDenial( $request , $this->folders , $folder , true ) ;

        if ( $denial !== null )
        {
            return $this->fail( $request , $response , $denial , $denial === HttpStatusCode::UNPROCESSABLE_ENTITY ? self::FOREIGN_FOLDER : 'Sending into the target folder is not allowed.' ) ;
        }

        $key = $this->keyOf( $args ) ;

        try
        {
            $mover->move( $key , $catalogue , $folder ) ;
        }
        catch ( MediaRejectedException $rejection )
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
        catch ( InvalidArgumentException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
        }

        return $this->success( $request , $response , $this->readMedia( $request , $key ) ) ;
    }

    /**
     * Changes the properties of a record : `PATCH /medias/{id}`, a JSON body.
     *
     * 1. The body holds only the properties of {@see MediaUploadField::RECORD_FIELDS} and {@see self::RIGHTS_FIELDS},
     *    `isPartOf`, and `published` (5.), each a text or null — null, or an empty text, clears it. Anything else answers `422` : what
     *    the way in read from the file (`catalogue`, `encodingFormat`, `sha256`…) is never written by hand. `expires`
     *    must be a date. It may name accounts too ({@see self::ACCOUNT_FIELDS}) : `owner` and `author`, the `_key` of
     *    a user or null ; `contributor`, a list of `_key` of users — `[]` or null clears it. A key no user holds
     *    answers `422`. `service` never changes : `422`.
     * 2. The record : one that does not exist, is in the trash, or that the caller cannot read answers `404`.
     * 3. The rights : what the caller may do with the media ({@see MediaAccess}) — `updates()` for its texts,
     *    `credits()` for `author` and `contributor`, `transfers()` for `owner`, `leaves()` for its folder. The rights of
     *    use and the publication ask for the capability {@see mediaManageCapability()} of its catalogue, and the first
     *    for `FIELDS:` {@see MediaCapability::RIGHTS_UPDATE} too. Without them, `403`.
     * 4. The folder, `isPartOf` : the key of a folder of the same catalogue, or null for its root — else `422`. Who
     *    manages the catalogue, or sends into it, files a media anywhere in it ; any other, only in a folder a share
     *    lets him send into : `404` for a folder he does not read, `403` for the others and for the root. Its path,
     *    `ancestors`, is written with it ({@see pathOf()}), and the closed folder it lies in, `closedIn` ; never by hand.
     *    A closed folder asks for a share that lets the caller send into it, whatever his capabilities. The folder it is
     *    already in changes nothing.
     * 5. The publication, `published` : `true` or `false` — anything else answers `422`. It asks for the capability
     *    {@see mediaPublishCapability()} of the catalogue — without it, `403` —, and to publish, a public catalogue —
     *    else `422`, `reason` = `notPublic`. To unpublish in a catalogue that is not public, the capability that
     *    manages it is enough : such a catalogue holds no capability that publishes
     *    ({@see \oihana\api\medias\MediaCatalogueRights::withdraw()}), and its media published stay so until then.
     *    A media of a closed folder is not published : `409`, `reason` = `closed`.
     *    A media whose type its catalogue no longer takes ({@see Catalogue::admits()}) is not published for the first
     *    time — `409`, `reason` = `notAdmitted` — ; one already published stays so. Publishing writes `datePublished`
     *    and `publishedBy` — a media already published keeps them —, unpublishing removes them. Neither is ever
     *    written by hand ; the trash does not unpublish.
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
     * @throws BindException                If the bind variable of the rule is already bound to another value.
     * @throws CasbinException              When a capability cannot be checked.
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws LogicException               When the body names a folder and the controller has no tree of the folders,
     *                                      or names a user and the controller has no users model.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $body = $request?->getParsedBody() ;
        $body = is_array( $body ) ? $body : [] ;

        if ( $body === [] )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The body changes nothing.' ) ;
        }

        $published = array_key_exists( MediaProp::PUBLISHED , $body ) ? $body[ MediaProp::PUBLISHED ] : null ;

        if ( array_key_exists( MediaProp::PUBLISHED , $body ) && !is_bool( $published ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The property "%s" must be true or false.' , MediaProp::PUBLISHED ) ) ;
        }

        unset( $body[ MediaProp::PUBLISHED ] ) ;

        $accounts = $this->accounts( $body , $error ) ;

        if ( $accounts === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $error ) ;
        }

        $body = array_diff_key( $body , array_flip( self::ACCOUNT_FIELDS ) ) ;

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

        $media = $this->managed( $request , $args , false , $denial , static fn( MediaAccess $access ) :bool => $access->updates() , $access ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $filed = array_key_exists( Schema::IS_PART_OF , $fields ) && $fields[ Schema::IS_PART_OF ] !== self::text( $media , Schema::IS_PART_OF ) ;
        $ruled = $published !== null || array_intersect( $names , self::RIGHTS_FIELDS ) !== [] ;

        if
        (
               $access === null
            || ( $ruled && !$access->manages )
            || ( $filed && !$access->leaves() )
            || ( array_key_exists( Schema::OWNER , $accounts ) && !$access->transfers() )
            || ( array_diff( array_keys( $accounts ) , [ Schema::OWNER ] ) !== [] && !$access->credits() )
        )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Changing these properties of the media is not allowed.' ) ;
        }

        if ( array_intersect( $names , self::RIGHTS_FIELDS ) !== [] && !$this->granted( $request , MediaCapability::RIGHTS_UPDATE , CapabilityAction::FIELDS ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Changing the rights of use of a media is not allowed.' ) ;
        }

        $missing = $this->missingAccounts( $accounts ) ;

        if ( $missing !== [] )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'No user has these keys : %s.' , implode( ', ' , $missing ) ) ) ;
        }

        $catalogue = $media->{ MediaProp::CATALOGUE } ?? null ;
        $catalogue = is_string( $catalogue ) ? $catalogue : Char::EMPTY ;

        if ( $published !== null )
        {
            $current = $this->catalogues->get( $catalogue ) ;
            $public  = $current?->public === true ;

            if ( ( $published || $public ) && !$this->granted( $request , mediaPublishCapability( $catalogue ) ) )
            {
                return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Publishing the media of this catalogue is not allowed.' ) ;
            }

            if ( $published && !$public )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    self::REJECTION_STATUS[ MediaRejection::NOT_PUBLIC ] ,
                    'The media of a catalogue that is not public cannot be published.' ,
                    [ Output::REASON => MediaRejection::NOT_PUBLIC ]
                ) ;
            }

            if ( $published && self::text( $media , MediaProp::CLOSED_IN ) !== Char::EMPTY )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    self::REJECTION_STATUS[ MediaRejection::CLOSED ] ,
                    'A media of a closed folder is not published.' ,
                    [ Output::REASON => MediaRejection::CLOSED ]
                ) ;
            }

            if ( $published && ( $media->{ Schema::DATE_PUBLISHED } ?? null ) === null && $current->admits( self::text( $media , Schema::ENCODING_FORMAT ) ) !== true )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    self::REJECTION_STATUS[ MediaRejection::NOT_ADMITTED ] ,
                    'A media whose type its catalogue no longer takes is not published for the first time.' ,
                    [ Output::REASON => MediaRejection::NOT_ADMITTED ]
                ) ;
            }

            $fields = [ ...$fields , ...$this->publication( $request , $media , $published ) ] ;
        }

        $folder = $fields[ Schema::IS_PART_OF ] ?? null ;

        if ( $filed )
        {
            $capable = $access->manages || $this->granted( $request , mediaManageCapability( $catalogue ) ) || $this->granted( $request , mediaUploadCapability( $catalogue ) ) ;
            $denial  = $folder === null && $capable ? null : $this->folderDenial( $request , $this->tree() , $folder , $capable ) ;

            if ( $denial !== null )
            {
                return $this->fail( $request , $response , $denial , $denial === HttpStatusCode::UNPROCESSABLE_ENTITY ? self::FOREIGN_PLACE : 'Filing the media there is not allowed.' ) ;
            }
        }

        if ( !$this->inFolderOf( $fields , $catalogue ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , self::FOREIGN_PLACE ) ;
        }

        $closedIn = $filed && $folder !== null ? $this->tree()->closedInOf( $folder ) : null ;

        if ( array_key_exists( Schema::IS_PART_OF , $fields ) )
        {
            $fields[ MediaProp::ANCESTORS ] = $this->pathOf( $fields ) ;
        }

        if ( $filed && $closedIn !== ( $media->{ MediaProp::CLOSED_IN } ?? null ) )
        {
            $fields[ MediaProp::CLOSED_IN ] = $closedIn ;
        }

        $key    = $this->keyOf( $args ) ;
        $fields = [ ...$fields , ...$accounts ] ;

        if ( $fields !== [] )
        {
            $this->model->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;
        }

        if ( $filed && $folder !== null )
        {
            $this->tree()->settle( MediaShareObject::MEDIA , $key , $folder , $closedIn ) ;
        }

        return $this->success( $request , $response , $this->readMedia( $request , $key ) ) ;
    }

    /**
     * Sends a file into a catalogue : `POST /medias`, a `multipart/form-data` form.
     *
     * 1. The form : the key of the catalogue under `catalogue`, and only the properties of
     *    {@see MediaUploadField::RECORD_FIELDS} and `isPartOf`, as text, and the choices on the data of the photo,
     *    `photoData[<data>]` = `keep` or `drop` ({@see mediaKeptPhotoData()}). Anything else answers `422`.
     * 2. The right : the capability {@see mediaUploadCapability()} of the catalogue — or a share that lets the caller
     *    send into the folder. Without them, `403` — whether the catalogue exists or not —, or `404` for a folder he
     *    does not read.
     * 3. The folder, `isPartOf` : the key of a folder of the catalogue — else `422`. Absent or empty, the root of the
     *    catalogue. A record the rule `reuse` returns keeps its folder ; sent through a share, a file already held by a
     *    record the caller does not read gets a new one. A choice on the data of the photo that names a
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
        $media  = $this->receive
        (
            $request ,
            $response ,
            $failure ,
            $reused ,
            readable : fn( string $key ) :bool => $this->readMedia( $request , $key ) !== null
        ) ;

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

        $this->serve( $request , $record ) ;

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
     * trash, or that the caller cannot read, answers `404` ; one he may not erase ({@see MediaAccess::purges()}), `403`.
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

        $media = $this->managed( $request , $args , true , $denial , static fn( MediaAccess $access ) :bool => $access->purges() ) ;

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
     * root of its catalogue (`isPartOf` null, `ancestors` empty) — or, in a closed folder, to that folder : a media thrown
     * away there never comes back out of it. A media that is not in the trash, or that the caller cannot
     * read, answers `404` ; one he may not take from its place ({@see MediaAccess::leaves()}), `403`.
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
        $media = $this->managed( $request , $args , true , $denial , static fn( MediaAccess $access ) :bool => $access->leaves() ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $key       = $this->keyOf( $args ) ;
        $fields    = [ MediaProp::TRASHED => null , MediaProp::TRASHED_BY => null , MediaProp::PURGE_DATE => null ] ;
        $folder    = $media->{ Schema::IS_PART_OF } ?? null ;
        $catalogue = $media->{ MediaProp::CATALOGUE  } ?? null ;

        if ( is_string( $folder ) && $folder !== '' && $this->folders?->belongsTo( $folder , is_string( $catalogue ) ? $catalogue : '' ) !== true )
        {
            $closedIn = self::text( $media , MediaProp::CLOSED_IN ) ;
            $closedIn = $closedIn === Char::EMPTY ? null : $closedIn ;

            $fields[ Schema::IS_PART_OF   ] = $closedIn ;
            $fields[ MediaProp::ANCESTORS ] = $closedIn === null ? [] : ( $this->folders?->ancestorsOf( $closedIn ) ?? [ $closedIn ] ) ;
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
     * Gives each media of a list of the trash the day it will be purged, `purgeDate` : the day written when it went to
     * the trash, or for a media thrown away before it was written, the day it went there plus the days its catalogue
     * keeps it ({@see mediaPurgeDateOf()}).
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

        $this->serve( $request , $result ) ;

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

            $catalogue = $media->{ MediaProp::CATALOGUE } ?? null ;

            $media->{ MediaProp::PURGE_DATE } = mediaPurgeDateOf( $media , is_string( $catalogue ) ? $this->catalogues->get( $catalogue ) : null ) ;
        }
    }

    /**
     * Adds the rule of the catalogues to every query of the model, after the authorizer of the projection, and keeps
     * the media of the trash out — unless the query asks for the trash ({@see trash()}).
     *
     * A list or a count that asks {@see self::ADMITTED} keeps only the media their catalogue no longer takes
     * (`false`), or only those it takes (`true`) : the types are judged by the rules of each catalogue
     * ({@see mediaUnadmittedFormats()}), the trash included. Any other value answers `400`.
     *
     * @param Request|null        $request The current request.
     * @param array<string,mixed> $init    The init array forwarded to the model (by reference).
     *
     * @return void
     *
     * @throws BindException            If the bind variable of the rule is already bound to another value.
     * @throws InvalidArgumentException When {@see self::ADMITTED} is neither `true` nor `false` — a `400`.
     */
    protected function beforeModelCall( ?Request $request , array &$init ) : void
    {
        parent::beforeModelCall( $request , $init ) ;

        $this->addMediaRule( $request , $init , self::BIND ) ;

        $operation = $init[ Arango::OPERATION ] ?? null ;
        $admitted  = $request?->getQueryParams()[ self::ADMITTED ] ?? null ;

        if ( $admitted === null || !in_array( $operation , [ ModelOperation::LIST , ModelOperation::COUNT ] , true ) )
        {
            return ;
        }

        if ( !in_array( $admitted , self::ADMITTED_VALUES , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'The parameter "%s" must be true or false.' , self::ADMITTED ) , HttpStatusCode::BAD_REQUEST ) ;
        }

        $binds      = $init[ Arango::BINDS      ] ?? [] ;
        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;

        $binds      = is_array( $binds ) ? $binds : [] ;
        $conditions = is_array( $conditions ) ? $conditions : [ $conditions ] ;

        $conditions[] = mediaAdmissionCondition
        (
            mediaUnadmittedFormats( $this->model , $this->catalogues , true ) ,
            $binds ,
            $admitted === self::ADMITTED_VALUES[ 0 ] ,
            self::BIND_ADMISSION
        ) ;

        $init[ Arango::BINDS      ] = $binds ;
        $init[ Arango::CONDITIONS ] = $conditions ;
    }

    /**
     * Reads the accounts a change names ({@see self::ACCOUNT_FIELDS}) : `owner` and `author` a text or null, trimmed,
     * an empty text being null ; `contributor` a list of texts or null, each trimmed, the empty ones and the repeated
     * ones left out — null is an empty list.
     *
     * @param array<mixed, mixed> $body  The body of the change.
     * @param string|null         $error Set to why the accounts cannot be read.
     *
     * @return array<string, string|list<string>|null>|null The accounts named, by field ; null when one cannot be read.
     */
    private function accounts( array $body , ?string &$error = null ) :?array
    {
        $error    = null ;
        $accounts = [] ;

        foreach ( [ Schema::OWNER , Schema::AUTHOR ] as $field )
        {
            if ( !array_key_exists( $field , $body ) )
            {
                continue ;
            }

            $value = $body[ $field ] ;

            if ( $value !== null && !is_string( $value ) )
            {
                $error = sprintf( 'The property "%s" must be the key of a user, or null.' , $field ) ;
                return null ;
            }

            $value = $value === null ? Char::EMPTY : trim( $value ) ;

            $accounts[ $field ] = $value === Char::EMPTY ? null : $value ;
        }

        if ( array_key_exists( Schema::CONTRIBUTOR , $body ) )
        {
            $list = $body[ Schema::CONTRIBUTOR ] ?? [] ;

            if ( !is_array( $list ) || !array_is_list( $list ) )
            {
                $error = sprintf( 'The property "%s" must be a list of keys of users.' , Schema::CONTRIBUTOR ) ;
                return null ;
            }

            $keys = [] ;

            foreach ( $list as $key )
            {
                if ( !is_string( $key ) )
                {
                    $error = sprintf( 'The property "%s" must be a list of keys of users.' , Schema::CONTRIBUTOR ) ;
                    return null ;
                }

                $key = trim( $key ) ;

                if ( $key !== Char::EMPTY && !in_array( $key , $keys , true ) )
                {
                    $keys[] = $key ;
                }
            }

            $accounts[ Schema::CONTRIBUTOR ] = $keys ;
        }

        return $accounts ;
    }

    /**
     * Returns a copy of a media : the part of {@see content()} and {@see file()} that reads `?size=`.
     *
     * @param Request|null   $request      The request.
     * @param Response       $response     The response.
     * @param Catalogue|null $rules        The catalogue of the media.
     * @param object         $media        The record, read with {@see self::CONTENT_FIELDS}.
     * @param mixed          $size         The size asked for.
     * @param string|null    $cacheControl The `Cache-Control` of the copy ; null for that of a reading with a token
     *                                     ({@see copyCacheControl()}).
     *
     * @return Response|null
     *
     * @throws CasbinException
     * @throws FileException    When the copy cannot be read.
     * @throws LogicException   When the controller has no copier.
     */
    private function copy( ?Request $request , Response $response , ?Catalogue $rules , object $media , mixed $size , ?string $cacheControl = null ) :?Response
    {
        $copier = $this->copier ?? throw new LogicException( 'The media controller needs the copier to return a copy.' ) ;

        $key        = self::text( $media , Schema::_KEY            ) ;
        $mimeType   = self::text( $media , Schema::ENCODING_FORMAT ) ;
        $name       = self::text( $media , Schema::NAME            ) ;
        $sha256     = self::text( $media , Schema::SHA256          ) ;
        $storageKey = self::text( $media , MediaProp::STORAGE      ) ;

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
        $cacheControl ??= $this->copyCacheControl( $request , $rules , $sha256 , $size ) ;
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
     * Returns the record a caller asks to change — read under the rule of reading, in the trash or out of it — when he
     * may do what he asks with it.
     *
     * @param Request|null                   $request The request.
     * @param array<string,mixed>            $args    The arguments of the route : `id`, the key of the media.
     * @param bool                           $trashed True for a media of the trash, false for one out of it.
     * @param int|null                       $denial  Set to `403` when he reads the record but may not do it.
     * @param Closure(MediaAccess):bool|null $allowed Whether what he may do covers what he asks ; null asks for the
     *                                                capability {@see mediaManageCapability()} of its catalogue.
     * @param MediaAccess|null               $access  Set to what he may do with the media.
     *
     * @return object|null The record, with the fields of {@see self::MANAGED_FIELDS} ; null when it is not found or
     *                     not his to change.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     */
    private function managed
    (
        ?Request      $request ,
        array         $args ,
        bool          $trashed ,
        ?int         &$denial  = null ,
        ?Closure      $allowed = null ,
        ?MediaAccess &$access  = null
    )
    :?object
    {
        $init =
        [
            Arango::CONDITIONS   => [ mediaTrashCondition( $trashed ) ] ,
            Arango::KEY          => Schema::_KEY ,
            Arango::OPERATION    => ModelOperation::GET ,
            Arango::QUERY_FIELDS => self::MANAGED_FIELDS ,
            Arango::VALUE        => $args[ Arango::ID ] ?? null ,
        ] ;

        $allowed ??= static fn( MediaAccess $access ) :bool => $access->manages ;

        return $this->readManaged( $request , $init , MediaShareObject::MEDIA , $allowed , $denial , $access ) ;
    }

    /**
     * The keys of users the accounts of a change name that no user holds.
     *
     * @param array<string, string|list<string>|null> $accounts The accounts of the change, read by {@see accounts()}.
     *
     * @return list<string>
     *
     * @throws LogicException When the accounts name a user and the controller has no users model.
     */
    private function missingAccounts( array $accounts ) :array
    {
        $keys = [] ;

        foreach ( $accounts as $value )
        {
            foreach ( (array) $value as $key )
            {
                if ( !in_array( $key , $keys , true ) )
                {
                    $keys[] = $key ;
                }
            }
        }

        if ( $keys === [] )
        {
            return [] ;
        }

        $users = $this->usersModel ?? throw new LogicException( 'The media controller needs the users model to name an account.' ) ;

        return array_values( array_filter( $keys , fn( string $key ) :bool => !$users->existByKey( $key ) ) ) ;
    }

    /**
     * Returns the file of a media itself : the part of {@see content()} and {@see file()} that sends the original —
     * its `ETag` (its SHA-256 hash), `304`, the partial reading, its name ; `503` while the document of its storage
     * cannot be read ({@see Storages::isUnreadable()}).
     *
     * @param Request|null $request      The request.
     * @param Response     $response     The response.
     * @param Storages     $storages     The storages.
     * @param object       $media        The record, read with {@see self::CONTENT_FIELDS}.
     * @param string       $cacheControl The `Cache-Control` of the file.
     *
     * @return Response|null
     *
     * @throws FileException            When the file of the media cannot be read.
     * @throws InvalidArgumentException When the hash of the record is not a SHA-256 hash.
     */
    private function original( ?Request $request , Response $response , Storages $storages , object $media , string $cacheControl ) :?Response
    {
        $key        = self::text( $media , Schema::_KEY            ) ;
        $mimeType   = self::text( $media , Schema::ENCODING_FORMAT ) ;
        $name       = self::text( $media , Schema::NAME            ) ;
        $sha256     = self::text( $media , Schema::SHA256          ) ;
        $storageKey = self::text( $media , MediaProp::STORAGE      ) ;

        $etag = '"' . $sha256 . '"' ;

        if ( $request !== null && isNotModified( $request , $etag ) )
        {
            return respondNotModified( $response , $etag )->withHeader( HttpHeader::CACHE_CONTROL , $cacheControl ) ;
        }

        if ( $storages->isUnreadable( $storageKey ) )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::SERVICE_UNAVAILABLE ,
                sprintf( 'The storage "%s" of the media "%s" cannot be read for now.' , $storageKey , $key )
            ) ;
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
                     ->withHeader( HttpHeader::CACHE_CONTROL , $cacheControl ) ,
            $path ,
            [
                FileResponseOption::CONTENT_TYPE            => $mimeType ,
                FileResponseOption::USE_CONTENT_DISPOSITION => true ,
                FileResponseOption::CONTENT_DISPOSITION     => mediaContentDisposition( $mimeType , $name , $key ) ,
            ]
        ) ;
    }


    /**
     * The fields a change of publication writes : the date and the account of the first publication — kept when the
     * media is already published —, or nothing of them.
     *
     * @param Request|null $request   The request.
     * @param object       $media     The record, read with {@see self::MANAGED_FIELDS}.
     * @param bool         $published True to publish, false to unpublish.
     *
     * @return array<string,string|null>
     *
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     */
    private function publication( ?Request $request , object $media , bool $published ) :array
    {
        if ( !$published )
        {
            return [ Schema::DATE_PUBLISHED => null , MediaProp::PUBLISHED_BY => null ] ;
        }

        $date = $media->{ Schema::DATE_PUBLISHED } ?? null ;

        if ( is_string( $date ) && $date !== Char::EMPTY )
        {
            return [] ;
        }

        return [ Schema::DATE_PUBLISHED => now() , MediaProp::PUBLISHED_BY => $this->account( $request ) ] ;
    }

    /**
     * The path of the public route, without the host : `/files`. Null without the address of the public route.
     */
    private function publicBase() :?string
    {
        $path = $this->publicUrl === null ? null : parse_url( $this->publicUrl , PHP_URL_PATH ) ;

        return is_string( $path ) ? $path : null ;
    }

    /**
     * The path of the public route of a media, without the host — what a link signs : `/files/42`. Null without the
     * address of the public route.
     */
    private function publicPath( string $key ) :?string
    {
        $base = $this->publicBase() ;

        return $base === null ? null : $base . Char::SLASH . rawurlencode( $key ) ;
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

        $this->serve( $request , $media ) ;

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
     * Prepares the records served : their position out, their copies in ({@see present()}), their path cut
     * ({@see cutAncestors()}), their catalogue named ({@see mediaInCatalogue()}), and what the caller may do with each
     * ({@see addCan()}).
     *
     * @param Request|null $request The request.
     * @param mixed        $result  A record, a list of records, or anything else, left as it is.
     *
     * @return void
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function serve( ?Request $request , mixed $result ) :void
    {
        $this->present( $request , $result ) ;
        $this->cutAncestors( $request , $result ) ;
        mediaInCatalogue( $this->catalogues , $result ) ;
        $this->addCan( $request , $result , MediaShareObject::MEDIA ) ;
    }

    /**
     * A text of a record : an empty text when it holds none.
     */
    private static function text( object $media , string $property ) :string
    {
        $value = $media->{ $property } ?? null ;

        return is_string( $value ) ? $value : Char::EMPTY ;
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
