<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use LogicException ;
use ReflectionException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\Storages ;
use oihana\api\middlewares\ConditionalRequest ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\controllers\enums\FileResponseOption ;
use oihana\controllers\traits\RangeTrait ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Message\UploadedFileInterface ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaContentDisposition ;
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;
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
 * Two routes of its own :
 *
 * - {@see post()} sends a file into a catalogue — a `multipart/form-data` form, the capability
 *   {@see mediaUploadCapability()} of the catalogue, then the way in ({@see MediaRecorder}) ;
 * - {@see content()} returns the file of a media, under the rule of reading, with its recorded type, the partial
 *   reading (`Range`) and its `ETag` — its SHA-256 hash.
 *
 * ```php
 * new MediasController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                 => 'medias' ,
 *         MediasController::CATALOGUES  => Catalogues::class ,
 *         MediasController::RECORDER    => MediaRecorder::class ,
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
     *                                       {@see self::RECORDER} and {@see self::STORAGES} for the sending and the content.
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

        $catalogues = $init[ self::CATALOGUES ] ?? null ;

        if ( is_string( $catalogues ) && $container->has( $catalogues ) )
        {
            $catalogues = $container->get( $catalogues ) ;
        }

        if ( !$catalogues instanceof Catalogues )
        {
            throw new InvalidArgumentException( 'The media controller needs the register of the catalogues, as an instance or a service of the container.' ) ;
        }

        $this->catalogues = $catalogues ;

        $recorder = $init[ self::RECORDER ] ?? null ;
        $storages = $init[ self::STORAGES ] ?? null ;

        if ( is_string( $recorder ) && $container->has( $recorder ) )
        {
            $recorder = $container->get( $recorder ) ;
        }

        if ( is_string( $storages ) && $container->has( $storages ) )
        {
            $storages = $container->get( $storages ) ;
        }

        $this->recorder = $recorder instanceof MediaRecorder ? $recorder : null ;
        $this->storages = $storages instanceof Storages      ? $storages : null ;
    }

    use RangeTrait ;

    /**
     * The name of the bind variable that holds the catalogues the caller may read.
     */
    public const string BIND = 'mediasCatalogues' ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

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
     * The option of the way in : a {@see MediaRecorder} instance, or its service in the container.
     */
    public const string RECORDER = 'recorder' ;

    /**
     * The status of each reason a file is refused for.
     */
    public const array REJECTION_STATUS =
    [
        MediaRejection::DUPLICATE         => HttpStatusCode::CONFLICT               ,
        MediaRejection::EMPTY             => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::TOO_LARGE         => HttpStatusCode::PAYLOAD_TOO_LARGE      ,
        MediaRejection::TOO_MANY_PIXELS   => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::TYPE_NOT_ALLOWED  => HttpStatusCode::UNSUPPORTED_MEDIA_TYPE ,
        MediaRejection::UNKNOWN_CATALOGUE => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::UNREADABLE_IMAGE  => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
    ] ;

    /**
     * The option of the storages : a {@see Storages} instance, or its service in the container.
     */
    public const string STORAGES = 'storages' ;

    /**
     * The register of the catalogues.
     */
    protected Catalogues $catalogues ;

    /**
     * The way in, needed by {@see post()}.
     */
    protected ?MediaRecorder $recorder = null ;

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
     * A record whose file is missing in its storage answers `500`, logged : it is a failure, not an absence.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return Response|null Null without a response.
     *
     * @throws BindException            If the bind variable of the rule is already bound to another value.
     * @throws FileException            When the file of the media cannot be read.
     * @throws InvalidArgumentException When the hash of the record is not a SHA-256 hash.
     * @throws LogicException           When the controller has no storages.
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
     * Sends a file into a catalogue : `POST /medias`, a `multipart/form-data` form.
     *
     * 1. The form : the key of the catalogue under `catalogue`, and only the properties of
     *    {@see MediaUploadField::RECORD_FIELDS}, as text. Anything else answers `422`.
     * 2. The right : the capability {@see mediaUploadCapability()} of the catalogue. Without it, `403` — whether the
     *    catalogue exists or not.
     * 3. The file, one only, under `file` : none answers `422` ; one larger than what PHP takes answers `413`.
     * 4. The file is moved to a temporary file, given to the way in ({@see MediaRecorder}) as `uploaded`, then
     *    removed, whatever happens.
     * 5. A refusal of the way in answers with the status of {@see self::REJECTION_STATUS}, and its reason under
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
     * @throws LogicException   When the controller has no way in, or no temporary file can be made.
     * @throws StorageException When the file cannot be stored.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $recorder = $this->recorder ?? throw new LogicException( 'The media controller needs the way in to receive a file.' ) ;

        $form = $request?->getParsedBody() ;
        $form = is_array( $form ) ? $form : [] ;

        $catalogue = $form[ MediaUploadField::CATALOGUE ] ?? null ;

        unset( $form[ MediaUploadField::CATALOGUE ] ) ;

        if ( !is_string( $catalogue ) || $catalogue === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The form must name the catalogue under "%s".' , MediaUploadField::CATALOGUE ) ) ;
        }

        $unknown = array_diff( array_map( strval( ... ) , array_keys( $form ) ) , MediaUploadField::RECORD_FIELDS ) ;

        if ( $unknown !== [] )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The form holds fields a media does not take : %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        $fields = [] ;

        foreach ( $form as $field => $value )
        {
            if ( !is_string( $value ) )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The field "%s" must be a text.' , $field ) ) ;
            }

            $value = trim( $value ) ;

            if ( $value !== '' )
            {
                $fields[ (string) $field ] = $value ;
            }
        }

        $authorizer = $this->buildAuthorizer( $request ) ;

        if ( $authorizer === null || $authorizer( mediaUploadCapability( $catalogue ) ) !== true )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , sprintf( 'Sending into the catalogue "%s" is not allowed.' , $catalogue ) ) ;
        }

        $file = $request?->getUploadedFiles()[ MediaUploadField::FILE ] ?? null ;

        if ( !$file instanceof UploadedFileInterface || $file->getError() === UPLOAD_ERR_NO_FILE )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The form must hold one file under "%s".' , MediaUploadField::FILE ) ) ;
        }

        $error = $file->getError() ;

        if ( $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE )
        {
            return $this->fail( $request , $response , HttpStatusCode::PAYLOAD_TOO_LARGE , 'The file is larger than what the server takes.' ) ;
        }

        if ( $error === UPLOAD_ERR_PARTIAL )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'The file was only partly received.' ) ;
        }

        if ( $error !== UPLOAD_ERR_OK )
        {
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , sprintf( 'The file could not be received (error %d).' , $error ) ) ;
        }

        $temporary = tempnam( sys_get_temp_dir() , MediaProvenance::UPLOADED ) ;

        if ( $temporary === false )
        {
            throw new LogicException( 'No temporary file can be made to receive a media.' ) ;
        }

        $reused = false ;

        try
        {
            $file->moveTo( $temporary ) ;

            $media = $recorder->record
            (
                catalogue  : $catalogue ,
                file       : $temporary ,
                provenance : MediaProvenance::UPLOADED ,
                fields     : $fields ,
                reused     : $reused
            ) ;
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
        finally
        {
            if ( is_file( $temporary ) )
            {
                unlink( $temporary ) ;
            }
        }

        $key = is_object( $media ) ? ( $media->{ Schema::_KEY } ?? null ) : null ;

        $record = $key === null ? $media : $this->model->get
        ([
            Arango::KEY       => Schema::_KEY ,
            Arango::OPERATION => ModelOperation::GET ,
            Arango::VALUE     => $key ,
        ]) ;

        return $this->success
        (
            $request ,
            $response ,
            $record ,
            [ Output::STATUS => $reused ? HttpStatusCode::OK : HttpStatusCode::CREATED ]
        ) ;
    }

    /**
     * Returns the keys of the catalogues the caller of a request may read.
     *
     * @param Request|null $request The current request.
     *
     * @return list<string> Empty without a request, an authenticated user or a capability enforcer.
     */
    public function readableCatalogues( ?Request $request ) :array
    {
        $authorizer = $this->buildAuthorizer( $request ) ;

        if ( $authorizer === null )
        {
            return [] ;
        }

        return array_values
        (
            array_filter
            (
                $this->catalogues->keys() ,
                fn( string $key ) :bool => $authorizer( mediaCatalogueCapability( $key ) ) === true
            )
        ) ;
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

        $binds      = $init[ Arango::BINDS      ] ?? [] ;
        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;

        $binds      = is_array( $binds ) ? $binds : [] ;
        $conditions = is_array( $conditions ) ? $conditions : [ $conditions ] ;

        if ( array_key_exists( self::BIND , $binds ) )
        {
            return ;
        }

        $conditions[] = in
        (
            key( MediaProp::CATALOGUE , AQL::DOC ) ,
            aqlBind( $this->readableCatalogues( $request ) , $binds , self::BIND )
        ) ;

        $init[ Arango::BINDS      ] = $binds ;
        $init[ Arango::CONDITIONS ] = $conditions ;
    }
}
