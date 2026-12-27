<?php

namespace oihana\api\medias\controllers ;

use Closure ;
use DateInvalidTimeZoneException ;
use DateMalformedStringException ;

use ImagickException ;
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
use oihana\api\medias\controllers\traits\MediaCompanionTrait ;
use oihana\api\medias\controllers\traits\MediaContentTrait ;
use oihana\api\medias\controllers\traits\MediaFileTrait ;
use oihana\api\medias\controllers\traits\MediaLinkTrait ;
use oihana\api\medias\controllers\traits\MediaMoveTrait ;
use oihana\api\medias\controllers\traits\MediaPeopleTrait ;
use oihana\api\medias\controllers\traits\MediaPresentationTrait ;
use oihana\api\medias\controllers\traits\MediaSearchTrait ;
use oihana\api\medias\controllers\traits\MediaSubtitleTrait ;
use oihana\api\medias\controllers\traits\MediaThumbnailTrait ;
use oihana\api\medias\controllers\traits\MediaTrashTrait ;
use oihana\api\medias\controllers\traits\MediaUploadTrait ;
use oihana\api\medias\controllers\traits\MediaUsagesTrait ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaRefusal ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaFacts ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaLinks ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\Storages ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\auth\enums\CapabilityAction ;
use oihana\core\date\DateFormat ;
use oihana\enums\Char ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\exceptions\ValidationException;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaAdmissionCondition ;
use function oihana\api\medias\helpers\mediaAssertSafeRecord ;
use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaFormat ;
use function oihana\api\medias\helpers\mediaInCatalogue ;
use function oihana\api\medias\helpers\mediaKeptPhotoData ;
use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\api\medias\helpers\mediaPublishCapability ;
use function oihana\api\medias\helpers\mediaPurgeDateOf ;
use function oihana\api\medias\helpers\mediaRightsLeft ;
use function oihana\api\medias\helpers\mediaThumbnail ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\api\medias\helpers\mediaUnadmittedFormats ;
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\date\formatDate ;
use function oihana\core\date\now ;
use function oihana\core\date\parseDateTime ;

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
 * A media its catalogue no longer takes ({@see Catalogue::takes()}) stays in it, read and linked as before ;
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
 * a catalogue that is no image made of pixels — an SVG, a PDF — keeps its original open to every reader. Its copies are
 * those of the picture kept with it, when it has one ({@see \oihana\api\medias\helpers\mediaPicture()}).
 *
 * Its routes of its own :
 *
 * - {@see post()} sends a file into a catalogue — a `multipart/form-data` form, the capability
 *   {@see mediaUploadCapability()} of the catalogue, or a share that lets the caller send into the folder, then the way in ({@see MediaRecorder}), which keeps what the photo
 *   tells of itself as the catalogue and the form say (`photoData`) ; or, in place of the file, the address of a video or of
 *   a sound of another site, `embedUrl` ({@see \oihana\api\medias\embeds\MediaEmbedRecorder}) ;
 * - {@see content()} returns the file of a media, under the rule of reading, with its recorded type, the partial
 *   reading (`Range`) and its `ETag` — its SHA-256 hash —, or one of its copies ({@see MediaCopier}) ;
 * - {@see patch()} changes the properties of a record — by the capability {@see mediaManageCapability()} of its
 *   catalogue, a share that covers it or its accounts ({@see MediaAccess}), and `FIELDS:`
 *   {@see MediaCapability::RIGHTS_UPDATE} for its rights of use ;
 * - {@see delete()} puts a media in the trash ; {@see trash()} lists the trash, {@see restore()} takes a media out
 *   of it, {@see purge()} removes it for good ({@see MediaPurger}) ;
 * - {@see file()} returns a file without a token — a published media of a public catalogue, or any media through a
 *   signed link — and {@see link()} makes a signed link ({@see MediaLinks}) ;
 * - {@see postThumbnail()} gives a media that is not an image the picture that shows it, and {@see deleteThumbnail()}
 *   takes it away ({@see \oihana\api\medias\MediaThumbnailer}) ;
 * - {@see postSubtitle()} gives a video its subtitles in a language, and {@see deleteSubtitle()} takes them away
 *   ({@see \oihana\api\medias\MediaSubtitler}) ;
 * - {@see move()} moves a media to another catalogue, and {@see usages()} tells where it is used.
 *
 * Each family of routes lives in its trait, with its options, its constants and its own helpers :
 * {@see MediaContentTrait} (the file read with a token, and the journal of the shares), {@see MediaLinkTrait} (the
 * files read without a token), {@see MediaSubtitleTrait}, {@see MediaThumbnailTrait}, {@see MediaTrashTrait},
 * {@see MediaMoveTrait} and {@see MediaUsagesTrait}. The class keeps the reading, the sending and the change of a record,
 * and the rule they share.
 *
 * A list that counts its media by `author` or `owner` gives the names of these people ({@see MediaPeopleTrait}).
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
 *         MediasController::EMBEDS      => MediaEmbedRecorder::class ,
 *         MediasController::FOLDERS     => MediaFolders::class ,
 *         MediasController::LINKS       => MediaLinks::class ,
 *         MediasController::MOVER       => MediaMover::class ,
 *         MediasController::PUBLIC_URL  => 'https://api.example.org/files' ,
 *         MediasController::PURGER      => MediaPurger::class ,
 *         MediasController::RECORDER    => MediaRecorder::class ,
 *         MediasController::RESOURCES   => MediaResources::class ,
 *         MediasController::STORAGES    => Storages::class ,
 *         MediasController::SUBTITLER   => MediaSubtitler::class ,
 *         MediasController::THUMBNAILER => MediaThumbnailer::class ,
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
     *                                       the copies, the usages and the move ; {@see self::THUMBNAILER} for the
     *                                       picture of a media that is not an image, {@see self::SUBTITLER} for the
     *                                       subtitles of a video ;
     *                                       {@see self::PUBLIC_URL}, {@see self::PUBLIC_MAX_AGE} and {@see self::LINKS}
     *                                       for the reading without a token ; {@see self::EVENTS} for the journal of
     *                                       the shares.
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
        $this->initializeContent( $container , $init ) ;
        $this->initializeLinks( $container , $init ) ;
        $this->initializeMove( $container , $init ) ;
        $this->initializeReadShares( $container , $init , self::SHARES ) ;
        $this->initializeSubtitle( $container , $init ) ;
        $this->initializeThumbnail( $container , $init ) ;
        $this->initializeTrash( $container , $init ) ;
        $this->initializeUpload( $container , $init , self::RECORDER , self::FOLDERS , self::EMBEDS ) ;
        $this->initializeUsages( $container , $init ) ;

        $copier   = resolveDependency( $init[ self::COPIER   ] ?? null , $container ) ;
        $storages = resolveDependency( $init[ self::STORAGES ] ?? null , $container ) ;

        $this->copier   = $copier   instanceof MediaCopier ? $copier   : null ;
        $this->storages = $storages instanceof Storages    ? $storages : null ;
    }

    use CatalogueRuleTrait ,
        MediaCompanionTrait ,
        MediaContentTrait ,
        MediaFileTrait ,
        MediaLinkTrait ,
        MediaMoveTrait ,
        MediaPeopleTrait ,
        MediaPresentationTrait ,
        MediaSearchTrait ,
        MediaSubtitleTrait ,
        MediaThumbnailTrait ,
        MediaTrashTrait ,
        MediaUploadTrait ,
        MediaUsagesTrait ;

    /**
     * The accounts a change may name (`PATCH /medias/{id}`) : `owner` and `author`, the `_key` of a user or null ;
     * `contributor`, a list of `_key` of users.
     */
    public const array ACCOUNT_FIELDS = [ Schema::OWNER , Schema::AUTHOR , Schema::CONTRIBUTOR ] ;

    /**
     * The parameter of a list or a count that keeps the media their catalogue no longer takes (`?admitted=false`), or
     * only those it takes (`?admitted=true`) — {@see Catalogue::takes()}.
     */
    public const string ADMITTED = 'admitted' ;

    /**
     * The values {@see self::ADMITTED} takes : the media their catalogue takes, then the others.
     */
    public const array ADMITTED_VALUES = [ 'true' , 'false' ] ;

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
     * The option of the way in of a media of another site : a {@see \oihana\api\medias\embeds\MediaEmbedRecorder} instance,
     * or its service in the container ; without it, a sending takes no address.
     */
    public const string EMBEDS = 'embeds' ;

    /**
     * What a folder that is not one of the catalogue answers, when a media is filed. A closed folder the caller does not
     * enter answers the same.
     */
    private const string FOREIGN_PLACE = 'The folder must be a folder of the catalogue of the media.' ;

    /**
     * The option of the tree of the folders : a {@see MediaFolders} instance, or its service in the container.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * The fields of a record read before it is managed : those of the purge, its folder, the date it was
     * published, the end of its rights, and what tells who may change it : its path and its accounts.
     */
    public const array MANAGED_FIELDS =
    [
        ...MediaPurger::FIELDS ,
        Schema::ADDITIONAL_TYPE => Filter::DEFAULT ,
        Schema::AUTHOR          => Filter::DEFAULT ,
        Schema::CONTRIBUTOR     => Filter::DEFAULT ,
        Schema::DATE_PUBLISHED  => Filter::DEFAULT ,
        Schema::ENCODING_FORMAT => Filter::DEFAULT ,
        Schema::EXPIRES         => Filter::DEFAULT ,
        Schema::IS_PART_OF      => Filter::DEFAULT ,
        Schema::OWNER           => Filter::DEFAULT ,
        MediaProp::ANCESTORS    => Filter::DEFAULT ,
        MediaProp::CLOSED_IN    => Filter::DEFAULT ,
    ] ;

    /**
     * The option of the way in : a {@see MediaRecorder} instance, or its service in the container.
     */
    public const string RECORDER = 'recorder' ;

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
     * Counts the media the caller reads : `GET /medias/count`. A `search` that cannot be read answers `422`, as
     * {@see list()} does.
     *
     * @param Request|null $request The request.
     * @param Response|null $response The response.
     * @param array<string,mixed> $args The arguments of the route.
     * @param array<string,mixed> $init The options of the call.
     *
     * @return mixed The response, or the number without a response.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function count( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return self::hasBadSearch( $request ) ? $this->refuseSearch( $request , $response ) : parent::count( $request , $response , $args , $init ) ;
    }

    /**
     * Lists the media the caller reads : `GET /medias`, and `GET /medias/trash` through {@see trash()}.
     *
     * A `search` of more than {@see self::SEARCH_MAX_LENGTH} characters answers `422`, with the reason `search`.
     *
     * @param Request|null $request The request.
     * @param Response|null $response The response.
     * @param array<string,mixed> $args The arguments of the route.
     * @param array<string,mixed> $init The options of the call.
     *
     * @return mixed The response, or the media without a response.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return self::hasBadSearch( $request ) ? $this->refuseSearch( $request , $response ) : parent::list( $request , $response , $args , $init ) ;
    }

    /**
     * Changes the properties of a record : `PATCH /medias/{id}`, a JSON body.
     *
     * 1. The body holds only the properties of {@see MediaUploadField::RECORD_FIELDS} and {@see self::RIGHTS_FIELDS},
     *    `isPartOf`, and `published` (5.), each a text or null — null, or an empty text, clears it. Anything else answers `422` : what
     *    the way in read from the file (`catalogue`, `encodingFormat`, `sha256`…) is never written by hand. `expires`
     *    must be a date, stored as a moment in UTC : without an offset, it is read in UTC. It may name accounts too ({@see self::ACCOUNT_FIELDS}) : `owner` and `author`, the `_key` of
     *    a user or null ; `contributor`, a list of `_key` of users — `[]` or null clears it. A key no user holds
     *    answers `422`. `service` never changes : `422`. It may give what is told of the file
     *    ({@see MediaUploadField::FACT_FIELDS}, {@see MediaFacts}) : a number, a list, or null to clear it — a value that
     *    cannot be read, or that tells nothing of the type of the file, answers `422`. The size of an image is measured,
     *    and never changes.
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
     *    A media of another site has no file to publish : `409`, `reason` = `notHosted`.
     *    A media of a closed folder is not published : `409`, `reason` = `closed`. Neither is one whose rights of use
     *    have ended : `409`, `reason` = `rightsEnded` — the end the same body gives counts, not the former one.
     *    A media its catalogue no longer takes ({@see Catalogue::takes()}) is not published for the first
     *    time — `409`, `reason` = `notAdmitted` — ; one already published stays so. Neither is a SVG that does more than
     *    draw ({@see mediaAssertSafeRecord()}) : `422`, `reason` = `unsafeSvg`, and what was found under `threats`.
     *    Publishing writes `datePublished` and `publishedBy` — a media already published keeps them —, unpublishing
     *    removes them. Neither is ever written by hand ; the trash does not unpublish.
     * 6. The resources that use the media : to unpublish it, or to file it in a closed folder, takes it away from them :
     *    `409`, `reason` = `used`, and `count`, how many times — `?force=true` confirms it. When a property needs the
     *    media, `409`, `reason` = `requiredProperty`, confirmed or not ({@see MediaUsagesTrait::useRefusal()}). The end of
     *    the rights of use is written without asking.
     *
     * The answer is the record, changed.
     *
     * @param Request|null $request The request.
     * @param Response|null $response The response.
     * @param array<string,mixed> $args The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws ArangoException
     * @throws BindException If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When a capability cannot be checked.
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws StorageException When the storage of a SVG cannot be read.
     * @throws ValidationException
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
        $told = array_flip( MediaUploadField::FACT_FIELDS ) ;

        try
        {
            $facts = new MediaFacts( array_intersect_key( $body , $told ) ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
        }

        $body = array_diff_key( $body , $told ) ;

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

            if ( $field === Schema::EXPIRES && $value !== null )
            {
                $end = parseDateTime( $value ) ;

                if ( $end === null )
                {
                    return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The property "%s" must be a date.' , Schema::EXPIRES ) ) ;
                }

                $value = formatDate( $end , DateFormat::ZULU ) ;
            }

            $fields[ (string) $field ] = $value ;
        }

        $media = $this->managed( $request , $args , false , $denial , static fn( MediaAccess $access ) :bool => $access->updates() , $access ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $filed   = array_key_exists( Schema::IS_PART_OF , $fields ) && $fields[ Schema::IS_PART_OF ] !== self::text( $media , Schema::IS_PART_OF ) ;
        $manages = $access?->manages === true ;

        $refused = match ( true )
        {
            $published !== null && !$manages                                                                 => MediaRefusal::PUBLISH ,
            array_intersect( $names , self::RIGHTS_FIELDS ) !== [] && !$manages                              => MediaRefusal::RIGHTS_OF_USE ,
            $filed && $access?->leaves() !== true                                                            => MediaRefusal::PLACE ,
            array_key_exists( Schema::OWNER , $accounts ) && $access?->transfers() !== true ,
            array_diff( array_keys( $accounts ) , [ Schema::OWNER ] ) !== [] && $access?->credits() !== true => MediaRefusal::ACCOUNTS ,
            default                                                                                          => null ,
        } ;

        if ( $refused !== null )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Changing these properties of the media is not allowed.' , [ Output::REASON => $refused ] ) ;
        }

        if ( array_intersect( $names , self::RIGHTS_FIELDS ) !== [] && !$this->granted( $request , MediaCapability::RIGHTS_UPDATE , CapabilityAction::FIELDS ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Changing the rights of use of a media is not allowed.' , [ Output::REASON => MediaRefusal::RIGHTS_OF_USE ] ) ;
        }

        $foreign = $facts->foreignTo( mediaFormat( $media ) ) ;

        if ( $foreign !== [] )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'These properties tell nothing of this type of file : %s.' , implode( ', ' , $foreign ) ) ) ;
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
                return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Publishing the media of this catalogue is not allowed.' , [ Output::REASON => MediaRefusal::PUBLISH ] ) ;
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

            if ( $published && self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    self::REJECTION_STATUS[ MediaRejection::NOT_HOSTED ] ,
                    'A media that lives on another site has no file to publish here.' ,
                    [ Output::REASON => MediaRejection::NOT_HOSTED ]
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

            $expires = array_key_exists( Schema::EXPIRES , $fields ) ? $fields[ Schema::EXPIRES ] : $media->{ Schema::EXPIRES } ?? null ;

            if ( $published && mediaRightsLeft( $expires ) === 0 )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    self::REJECTION_STATUS[ MediaRejection::RIGHTS_ENDED ] ,
                    'A media whose rights of use have ended is not published.' ,
                    [ Output::REASON => MediaRejection::RIGHTS_ENDED ]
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

            if ( $published && ( $media->{ Schema::DATE_PUBLISHED } ?? null ) === null && $this->storages !== null )
            {
                try
                {
                    mediaAssertSafeRecord( $catalogue , $media , $this->storages ) ;
                }
                catch ( MediaRejectedException $rejection )
                {
                    return $this->fail
                    (
                        $request ,
                        $response ,
                        self::REJECTION_STATUS[ $rejection->reason ] ,
                        $rejection->getMessage() ,
                        [ Output::REASON => $rejection->reason , ...$rejection->details ]
                    ) ;
                }
            }

            $fields = [ ...$fields , ...$this->publication( $request , $media , $published ) ] ;
        }

        $folder = $fields[ Schema::IS_PART_OF ] ?? null ;

        if ( $filed )
        {
            $capable = $manages || $this->granted( $request , mediaManageCapability( $catalogue ) ) || $this->granted( $request , mediaUploadCapability( $catalogue ) ) ;
            $denial  = $folder === null && $capable ? null : $this->folderDenial( $request , $this->tree() , $folder , $capable ) ;

            if ( $denial !== null )
            {
                $foreign = $denial === HttpStatusCode::UNPROCESSABLE_ENTITY ;

                return $this->fail
                (
                    $request ,
                    $response ,
                    $denial ,
                    $foreign ? self::FOREIGN_PLACE : 'Filing the media there is not allowed.' ,
                    [ Output::REASON => $foreign ? MediaRefusal::FOREIGN_FOLDER : MediaRefusal::PLACE ]
                ) ;
            }
        }

        if ( !$this->inFolderOf( $fields , $catalogue ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , self::FOREIGN_PLACE , [ Output::REASON => MediaRefusal::FOREIGN_FOLDER ] ) ;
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
        $fields = [ ...$fields , ...$accounts , ...$facts->values ] ;

        $unpublished = $published === false && ( $media->{ Schema::DATE_PUBLISHED } ?? null ) !== null ;
        $hidden      = $closedIn !== null && ( $media->{ MediaProp::CLOSED_IN } ?? null ) === null ;
        $refusal     = $unpublished || $hidden ? $this->useRefusal( $request , $key ) : null ;

        if ( $refusal !== null )
        {
            return $this->fail( $request , $response , self::REJECTION_STATUS[ $refusal->reason ] , $refusal->getMessage() , [ Output::REASON => $refusal->reason , ...$refusal->details ] ) ;
        }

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
     *    {@see MediaUploadField::RECORD_FIELDS} and `isPartOf`, as text, the choices on the data of the photo,
     *    `photoData[<data>]` = `keep` or `drop` ({@see mediaKeptPhotoData()}), and what the sender tells of the file
     *    ({@see MediaUploadField::FACT_FIELDS}, {@see MediaFacts}). Anything else answers `422`.
     * 2. The right : the capability {@see mediaUploadCapability()} of the catalogue — or a share that lets the caller
     *    send into the folder. Without them, `403` — whether the catalogue exists or not —, or `404` for a folder he
     *    does not read.
     * 3. The folder, `isPartOf` : the key of a folder of the catalogue — else `422`. Absent or empty, the root of the
     *    catalogue. A record the rule `reuse` returns keeps its folder ; sent through a share, a file already held by a
     *    record the caller does not read gets a new one. A choice on the data of the photo that names a
     *    data the media library does not know, or is neither `keep` nor `drop`, answers `422` too.
     * 4. The file, one only, under `file` : none answers `422` ; one larger than what PHP takes answers `413`. With it, for
     *    a file that is not an image, the picture that shows it, optional, under `thumbnail` ({@see MediaThumbnailTrait}).
     *    In place of the file, the address of a video or of a sound of another site, under `embedUrl` : its record tells
     *    what the site tells of it, and it never changes. Both answer `422`.
     * 5. The file is moved to a temporary file, given to the way in ({@see MediaRecorder}) as `uploaded`, then
     *    removed, whatever happens.
     * 6. A refusal of the way in answers with the status of {@see self::REJECTION_STATUS}, and its reason under
     *    `reason`.
     *
     * The answer is the record : `201` — or `200` with the rule `reuse`, the record that already held the file.
     *
     * @param Request|null $request The request.
     * @param Response|null $response The response.
     * @param array<string,mixed> $args Unused, kept for the signature of a route.
     * @param array<string,mixed> $init Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws FileException When the file sent cannot be read.
     * @throws ImagickException When the picture that shows the file cannot be written again.
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws StorageException When the file cannot be stored.
     * @throws ValidationException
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
     * Gives each media of a list of the trash the day it will be purged, `purgeDate` : the day written when it went to
     * the trash, or for a media thrown away before it was written, the day it went there plus the days its catalogue
     * keeps it ({@see mediaPurgeDateOf()}).
     *
     * @param Request|null $request The current request.
     * @param array<mixed> $init The init array given to the model (by reference).
     * @param mixed $result The result of the model (by reference) : the records, plain objects.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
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
            if ( !is_object( $media ) )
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
     * @param Request|null $request The current request.
     * @param array<string,mixed> $init The init array forwarded to the model (by reference).
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException If the bind variable of the rule is already bound to another value.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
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
     * Whether a request searches what cannot be read ({@see isSearch()}). A list in place of a text is left to the parent,
     * which answers `400` as for any parameter.
     *
     * @param Request|null $request The request.
     *
     * @return bool
     */
    private static function hasBadSearch( ?Request $request ) :bool
    {
        $search = $request?->getQueryParams()[ MediaQuery::SEARCH ] ?? null ;

        return is_string( $search ) && !self::isSearch( $search ) ;
    }

    /**
     * Returns the record a caller asks to change — read under the rule of reading, in the trash or out of it — when he
     * may do what he asks with it.
     *
     * @param Request|null $request The request.
     * @param array<string,mixed> $args The arguments of the route : `id`, the key of the media.
     * @param bool $trashed True for a media of the trash, false for one out of it.
     * @param int|null $denial Set to `403` when he reads the record but may not do it.
     * @param Closure(MediaAccess):bool|null $allowed Whether what he may do covers what he asks ; null asks for the
     *                                                capability {@see mediaManageCapability()} of its catalogue.
     * @param MediaAccess|null $access Set to what he may do with the media.
     *
     * @return object|null The record, with the fields of {@see self::MANAGED_FIELDS} ; null when it is not found or
     *                     not his to change.
     *
     * @throws ArangoException
     * @throws BindException If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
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
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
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
     * The fields a change of publication writes : the date and the account of the first publication — kept when the
     * media is already published —, or nothing of them.
     *
     * @param Request|null $request The request.
     * @param object $media The record, read with {@see self::MANAGED_FIELDS}.
     * @param bool $published True to publish, false to unpublish.
     *
     * @return array<string,string|null>
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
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
     * Reads a record, as the caller reads it.
     *
     * @param Request|null $request The request.
     * @param string $key The key of the media.
     *
     * @return mixed The record.
     *
     * @throws ArangoException
     * @throws BindException If the bind variable of the rule is already bound to another value.
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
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
     * Prepares the records served : their position out, their copies in ({@see present()}), their path cut
     * ({@see cutAncestors()}), their catalogue named ({@see mediaInCatalogue()}), and what the caller may do with each
     * ({@see addCan()}).
     *
     * @param Request|null $request The request.
     * @param mixed $result A record, a list of records, or anything else, left as it is.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function serve( ?Request $request , mixed $result ) :void
    {
        $this->present( $request , $result ) ;
        $this->cutAncestors( $request , $result ) ;
        mediaInCatalogue( $this->catalogues , $result ) ;
        $this->addCan( $request , $result , MediaShareObject::MEDIA ) ;
    }
}
