<?php

namespace oihana\api\medias\controllers\traits ;

use Generator ;
use InvalidArgumentException ;
use Throwable ;

use DI\Container ;

use oihana\api\http\GeneratorStream ;
use oihana\api\medias\enums\MediaArchiveField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\MediaArchiver ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\files\enums\FileMimeType ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaContentDisposition ;
use function oihana\core\container\resolveDependency ;

/**
 * The archive of a share link : {@see archive()}, `GET /links/{token}/archive?folder=` — the folder shared, or one under
 * it, in a zip archive ({@see MediaArchiver}), sent as it is made.
 *
 * The class that uses it uses {@see MediaFileTrait} and {@see MediaShareTreeTrait}, whose folders and media it reads ;
 * it calls {@see initializeArchive()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaShareArchiveTrait
{
    /**
     * The method that downloads a folder ({@see archive()}), for a route.
     */
    public const string ARCHIVE = 'archive' ;

    /**
     * The option of the archiver : a {@see MediaArchiver} instance, or its service in the container.
     */
    public const string ARCHIVER = 'archiver' ;

    /**
     * The archiver.
     */
    protected MediaArchiver $archiver ;

    /**
     * Downloads the folder of a link, or one of the folders under it, in a zip archive : `GET /links/{token}/archive?folder=`.
     *
     * It holds what the visitor sees, at any depth, in the same folders ({@see MediaArchiver}), and is sent while it is made :
     * nothing is written on the disk. It counts for one download, whatever it holds.
     *
     * A link to a file, a folder that is not there and one without a file answer `404` ; a link that lets see only, `403` ;
     * a folder that holds more than the archiver lets, `413` — {@see list()} says so beforehand, under `archive`. A file
     * missing on the disk answers `500` before anything is sent, a storage that cannot be read `503`. A file that fails later
     * cuts the archive, which then does not open : the error is in the log.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`.
     *
     * @return mixed The archive, or the answer of a refusal ; null without a response.
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    public function archive( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        if ( $response === null )
        {
            return null ;
        }

        $response = self::guarded( $response ) ;
        $visit    = $this->links->visit( self::argument( $args , MediaShareLinkField::TOKEN ) ) ;

        if ( $visit === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        [ $link , $object ] = $visit ;

        if ( !$this->passes( $request , $link ) )
        {
            return $this->locked( $request , $response , $link ) ;
        }

        if ( !$this->links->canDownload( $link ) )
        {
            return $this->kept( $request , $response , MediaShareRefusal::VIEW_ONLY ) ;
        }

        $folder = $this->folderAsked( $request , $link , $object ) ;

        if ( $folder === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $key = self::text( $folder , Schema::_KEY ) ;

        [ $medias , $files ] = $this->mediasUnder( $folder ) ;

        if ( $files === 0 )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !$this->archiver->measure( $medias , $files )[ MediaArchiveField::ALLOWED ] )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::PAYLOAD_TOO_LARGE ,
                sprintf( 'The folder holds too much to be downloaded at once : %d files and %d bytes at most.' , $this->archiver->maxFiles , $this->archiver->maxBytes ) ,
                [ Output::REASON => MediaShareRefusal::ARCHIVE_TOO_LARGE ]
            ) ;
        }

        $missing = $this->archiver->missing( $medias ) ;

        if ( $missing !== null )
        {
            return $this->unsent
            (
                $request ,
                $response ,
                sprintf( 'the file of the media "%s" is not in its storage.' , self::text( $missing , Schema::_KEY ) ) ,
                $this->storages?->isUnreadable( self::text( $missing , MediaProp::STORAGE ) ) === true ? HttpStatusCode::SERVICE_UNAVAILABLE : HttpStatusCode::INTERNAL_SERVER_ERROR
            ) ;
        }

        if ( !$this->links->takeDownload( $link ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        try
        {
            $zip    = $this->archiver->zip( $key , $this->foldersUnder( $folder ) , $medias ) ;
            $chunks = $zip->chunks() ;

            $chunks->valid() ; // reads the first file : what fails here is still an answer
        }
        catch ( Throwable $exception )
        {
            $this->links->giveBackDownload( $link ) ;

            return $this->unsent( $request , $response , $exception->getMessage() ) ;
        }

        $size     = $zip->size() ;
        $name     = self::text( $folder , Schema::NAME ) ;

        $this->journal( $request , MediaShareEventType::ARCHIVE_DOWNLOADED , $link , $folder , null , [ MediaShareEventField::FILES => $files , MediaShareEventField::BYTES => $size ] ) ;
        $response = $size === null ? $response : $response->withHeader( HttpHeader::CONTENT_LENGTH , (string) $size ) ;

        return $response->withHeader( HttpHeader::CONTENT_TYPE        , FileMimeType::ZIP )
                        ->withHeader( HttpHeader::CONTENT_DISPOSITION , mediaContentDisposition( FileMimeType::ZIP , $name , $key , true ) )
                        ->withBody( new GeneratorStream( $this->watched( $chunks , $key ) ) ) ;
    }

    /**
     * Reads the archiver from the options of the controller : {@see self::ARCHIVER}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException Without the archiver.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeArchive( Container $container , array $init ) :static
    {
        $archiver = resolveDependency( $init[ self::ARCHIVER ] ?? null , $container ) ;

        if ( !$archiver instanceof MediaArchiver )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the archiver.' ) ;
        }

        $this->archiver = $archiver ;

        return $this ;
    }

    /**
     * Answers that the archive could not be made, before anything is sent.
     *
     * @param Request|null $request  The request.
     * @param Response     $response The response.
     * @param string       $error    What failed, for the log : the visitor is not told.
     * @param int          $status   The status of the answer.
     *
     * @return mixed
     */
    private function unsent( ?Request $request , Response $response , string $error , int $status = HttpStatusCode::INTERNAL_SERVER_ERROR ) :mixed
    {
        $this->logger?->error( 'The archive of a share link cannot be made : ' . $error ) ;

        return $this->fail( $request , $response , $status ) ;
    }

    /**
     * Gives the pieces of an archive, and stops at the first error : the answer has left, only the log can tell it. The
     * archive is then cut before its table of contents, and does not open.
     *
     * @param Generator<int,string> $chunks The pieces.
     * @param string                $key    The key of the folder.
     *
     * @return Generator<int,string>
     */
    private function watched( Generator $chunks , string $key ) :Generator
    {
        try
        {
            yield from $chunks ;
        }
        catch ( Throwable $exception )
        {
            $this->logger?->error( sprintf( 'The archive of the folder "%s", asked for by a share link, is cut : %s' , $key , $exception->getMessage() ) ) ;
        }
    }
}
