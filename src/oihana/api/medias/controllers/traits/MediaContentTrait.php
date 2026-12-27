<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;
use LogicException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaCapability ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaRefusal ;
use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaShareEvents ;
use oihana\api\middlewares\ClientIp ;
use oihana\api\middlewares\ConditionalRequest ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\enums\Arango ;
use oihana\auth\enums\CapabilityAction ;
use oihana\controllers\traits\RangeTrait ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\FileException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaContentDisposition ;
use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaReadSize ;
use function oihana\api\medias\helpers\mediaResponseBytes ;
use function oihana\core\container\resolveDependency ;

/**
 * The file of a media, read with a token : {@see content()}, `GET /medias/{id}/content` — its original, or one of
 * its copies — and the journal of the files a user reads through a share ({@see MediaShareEvents}).
 *
 * The class that uses it uses {@see CatalogueRuleTrait}, {@see MediaFileTrait} and {@see MediaLinkTrait}, whose
 * {@see MediaLinkTrait::LINK_MEDIA_FIELDS} it reads, and calls {@see initializeContent()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaContentTrait
{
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
     * The option of the journal of the shares : a {@see MediaShareEvents} instance, or its service in the container.
     * Without it, nothing is written of the files read through a share, nor of the signed links asked to them.
     */
    public const string EVENTS = 'events' ;

    /**
     * The first bytes of the `Content-Range` of a piece that starts the file.
     */
    private const string FIRST_BYTES = 'bytes 0-' ;

    /**
     * The journal of the shares, written by {@see content()} and {@see link()}.
     */
    protected ?MediaShareEvents $events = null ;

    /**
     * Returns the file of a media : `GET /medias/{id}/content`.
     *
     * 1. The record is read under the rule of reading : a media that does not exist, of a catalogue the caller cannot
     *    read, or whose file the API does not keep (`nature` other than `hosted`) answers `404` — the same answer. A media
     *    of another site gives the copies of the picture kept with it, by `?size=`, and nothing else.
     * 2. Its `ETag` is its SHA-256 hash : an `If-None-Match` that holds it answers `304`.
     * 3. The file is sent by {@see RangeTrait::rangeFileResponse()} — `200`, `206` for a `Range`, `416` — with the
     *    recorded type, `Cache-Control: private, no-cache` (so {@see ConditionalRequest} does not read the file to
     *    hash it) and a `Content-Disposition` named after the record ({@see mediaContentDisposition()}).
     *
     * The original of a media that has copies — an image of pixels ({@see mediaHasPixels()}) of a catalogue that makes
     * copies — asks in addition for `FIELDS:` {@see MediaCapability::CONTENT_ORIGINAL} : without it, `403`. Any other
     * media keeps its original open : it has nothing else to be read in. The picture kept with a PDF or a video
     * ({@see mediaPicture()}) only shows it.
     *
     * With `?size=<name>`, a copy is returned instead ({@see MediaCopier::copy()}) — in the first format of the
     * catalogue the reader accepts (`Accept`), made when it is missing —, its key as `ETag`, with `Vary: Accept`. A size
     * the catalogue does not declare, or a media that has no copies, answers `422`, `reason` = `unknownSize`.
     *
     * With `?subtitle=<language>`, the subtitles of a video in this language are returned instead ({@see subtitle()}), and
     * the size is left aside ; a language it does not have answers `404`. Who may read the video reads them.
     *
     * A record whose file is missing in its storage answers `500`, logged : it is a failure, not an absence ; so does a
     * copy that cannot be made.
     *
     * **The journal of the shares**, with the option {@see self::EVENTS}, keeps a line `fileRead` of the file a user
     * opens in a closed folder, or reads through the shares alone ({@see CatalogueRuleTrait::readJournaled()}) : its
     * original, or the copy of an image that is a reading of it ({@see mediaReadSize()}), sent whole or from its first
     * byte : the largest one, the largest size declared when several are as large ; none in a catalogue of one size. The
     * other copies — the thumbnails of a grid, those of the picture of a PDF —, the subtitles, a `304` and a piece further in
     * the file write nothing. The line holds the user, the media, its folder, the address the call came from and the bytes of
     * the whole file ; a journal that cannot be written stops nothing.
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
            Arango::QUERY_FIELDS => self::LINK_MEDIA_FIELDS ,
            Arango::VALUE        => $args[ Arango::ID ] ?? null ,
        ] ;

        $this->beforeModelCall( $request , $modelInit ) ;

        $media = $this->model->get( $modelInit ) ;

        $query    = $request?->getQueryParams() ?? [] ;
        $size     = $query[ MediaQuery::SIZE     ] ?? null ;
        $subtitle = $query[ MediaQuery::SUBTITLE ] ?? null ;
        $nature   = is_object( $media ) ? self::text( $media , MediaProp::NATURE ) : null ;

        if ( !is_object( $media ) || !( $nature === MediaNature::HOSTED || ( $nature === MediaNature::EMBEDDED && $size !== null ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( $subtitle !== null )
        {
            return $this->subtitle( $request , $response , $storages , $media , $subtitle ) ;
        }

        $rules = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;

        if ( $size !== null )
        {
            return $this->journalRead( $request , $rules , $media , $size , $this->copy( $request , $response , $rules , $media , $size ) ) ;
        }

        if ( $rules?->hasCopies() === true && mediaHasPixels( self::text( $media , Schema::ENCODING_FORMAT ) ) && !$this->granted( $request , MediaCapability::CONTENT_ORIGINAL , CapabilityAction::FIELDS ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , options : [ Output::REASON => MediaRefusal::ORIGINAL ] ) ;
        }

        return $this->journalRead( $request , $rules , $media , null , $this->original( $request , $response , $storages , $media , ConditionalRequest::CACHE_CONTROL_READ ) ) ;
    }

    /**
     * Reads the journal of the shares from the options of the controller : {@see self::EVENTS}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeContent( Container $container , array $init ) :static
    {
        $events = resolveDependency( $init[ self::EVENTS ] ?? null , $container ) ;

        $this->events = $events instanceof MediaShareEvents ? $events : null ;

        return $this ;
    }

    /**
     * Writes in the journal of the shares the file a user opened, when it keeps it : see {@see content()}.
     *
     * @param Request|null   $request The request.
     * @param Catalogue|null $rules   The catalogue of the media.
     * @param object         $media   The media, read with {@see self::LINK_MEDIA_FIELDS}.
     * @param mixed          $size    The size of the copy sent ; null for the original.
     * @param Response|null  $file    The answer.
     *
     * @return Response|null The answer, unchanged.
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function journalRead( ?Request $request , ?Catalogue $rules , object $media , mixed $size , ?Response $file ) :?Response
    {
        $user = $this->account( $request ) ;

        if ( $this->events === null || $user === null || $file === null )
        {
            return $file ;
        }

        $status = $file->getStatusCode() ;
        $whole  = $status === HttpStatusCode::OK
               || ( $status === HttpStatusCode::PARTIAL_CONTENT && str_starts_with( $file->getHeaderLine( HttpHeader::CONTENT_RANGE ) , self::FIRST_BYTES ) ) ;

        $read = $size === null
             || ( $rules !== null && mediaHasPixels( self::text( $media , Schema::ENCODING_FORMAT ) ) && $size === mediaReadSize( $rules , $media )?->name ) ;

        if ( $whole && $read && $this->readJournaled( $request , $media ) )
        {
            $this->events->writeOf( MediaShareEventType::FILE_READ , $user , $media , ClientIp::from( $request ) , [ MediaShareEventField::BYTES => mediaResponseBytes( $file ) ] ) ;
        }

        return $file ;
    }
}
