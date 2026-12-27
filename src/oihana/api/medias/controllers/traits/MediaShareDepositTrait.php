<?php

namespace oihana\api\medias\controllers\traits ;

use Throwable ;

use DI\Container ;

use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\interfaces\MediaDeferrer ;
use oihana\api\medias\MediaDepositExaminer ;
use oihana\api\medias\MediaDeposits ;
use oihana\api\medias\MediaShareLinks ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * The files a visitor sends by a share link that takes some : {@see deposit()}, `POST /links/{token}/files`. A file waits in
 * {@see MediaDeposits} until {@see MediaDepositExaminer} looks into it.
 *
 * The class that uses it calls {@see initializeDeposit()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaShareDepositTrait
{
    use MediaReceiveTrait ;

    /**
     * The option of the tasks left for after the response : an {@see MediaDeferrer} instance, or its service in the
     * container. Without it a file is examined by the scheduled task only.
     */
    public const string AFTER_RESPONSE = 'afterResponse' ;

    /**
     * The method that receives a file ({@see deposit()}), for a route.
     */
    public const string DEPOSIT = 'deposit' ;

    /**
     * The option of the waiting room : a {@see MediaDeposits} instance, or its service in the container ; none receives no
     * file.
     */
    public const string DEPOSITS = 'deposits' ;

    /**
     * The option of what examines the files : a {@see MediaDepositExaminer} instance, or its service in the container.
     * Without it a file is examined by the scheduled task only.
     */
    public const string EXAMINER = 'examiner' ;

    /**
     * The tasks left for after the response.
     */
    protected ?MediaDeferrer $afterResponse = null ;

    /**
     * The waiting room ; null receives no file.
     */
    protected ?MediaDeposits $deposits = null ;

    /**
     * What examines the files.
     */
    protected ?MediaDepositExaminer $examiner = null ;

    /**
     * Receives a file of a visitor : `POST /links/{token}/files`, a `multipart/form-data` form with one file under `file`. The
     * pass of the link goes in {@see self::PASS_HEADER}.
     *
     * ```json
     * { "name" : "plan.pdf" , "encodingFormat" : "application/pdf" , "contentSize" : 482133 , "filesLeft" : 187 , "bytesLeft" : 2016542721 }
     * ```
     *
     * The answer is `202` : the file is received, and nobody reads it before it is examined. Nothing tells the visitor what is
     * found in it. The same file sent again by the same link answers the same, and is not counted twice.
     *
     * | Answer | When                                                                                     |
     * | :--    | :--                                                                                      |
     * | `401`  | The code of the link was not given, or its pass does not hold any longer.                |
     * | `404`  | The link opens nothing, or takes no file.                                                |
     * | `409`  | The link has taken all it takes, `linkFull`.                                             |
     * | `413`  | The file is larger than what the link takes.                                             |
     * | `415`  | Its type is not one the link takes.                                                      |
     * | `422`  | The form holds no file, or several, or an empty one.                                     |
     * | `503`  | The library takes no file for now.                                                       |
     * | `507`  | The disk is full.                                                                        |
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws Throwable When the file cannot be kept.
     */
    public function deposit( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        $response = $response === null ? null : self::guarded( $response ) ;
        $visit    = $this->visited( $request , $response , $args , $refusal ) ;

        if ( $visit === null )
        {
            return $refusal ;
        }

        [ $link , $folder ] = $visit ;

        if ( !MediaShareLinks::isDeposit( $link ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( !$this->passes( $request , $link ) )
        {
            return $this->locked( $request , $response , $link ) ;
        }

        if ( $this->deposits === null )
        {
            $this->logger?->error( 'No file is received by the share links : the controller of a visitor has no waiting room.' ) ;

            return $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'No file is taken for now.' , [ Output::REASON => MediaShareRefusal::UNAVAILABLE ] ) ;
        }

        $file = self::uploadedFile( $request , MediaUploadField::FILE ) ;

        if ( $file === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The form must hold one file under "%s".' , MediaUploadField::FILE ) ) ;
        }

        if ( $file->getError() !== UPLOAD_ERR_OK )
        {
            return $this->refuseUpload( $request , $response , $file->getError() ) ;
        }

        $temporary = self::temporaryFile() ;

        try
        {
            $file->moveTo( $temporary ) ;

            [ $deposit , $fresh ] = $this->deposits->receive( $link , $temporary , $file->getClientFilename() ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            if ( $rejection->reason === MediaRejection::STORAGE_FULL )
            {
                $this->logger?->error( 'A file sent by a share link is refused : the disk of the waiting room is full.' ) ;
            }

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

        if ( $fresh )
        {
            $this->journal
            (
                $request ,
                MediaShareEventType::FILE_DEPOSITED ,
                $link ,
                $folder ,
                null ,
                [
                    MediaShareEventField::BYTES   => $deposit->{ Schema::CONTENT_SIZE } ?? null ,
                    MediaShareEventField::DEPOSIT => self::text( $deposit , Schema::_KEY ) ,
                ]
            ) ;

            $this->examineLater( $deposit ) ;
        }

        $link = $this->links->get( self::text( $link , Schema::_KEY ) ) ?? $link ;

        return $this->success
        (
            $request ,
            $response?->withStatus( HttpStatusCode::ACCEPTED ) ,
            [
                Schema::NAME                    => $deposit->{ Schema::NAME            } ?? null ,
                Schema::ENCODING_FORMAT         => $deposit->{ Schema::ENCODING_FORMAT } ?? null ,
                Schema::CONTENT_SIZE            => $deposit->{ Schema::CONTENT_SIZE    } ?? null ,
                MediaShareLinkField::FILES_LEFT => MediaShareLinks::filesLeft( $link ) ,
                MediaShareLinkField::BYTES_LEFT => MediaShareLinks::bytesLeft( $link ) ,
            ] ,
            [ Output::STATUS => HttpStatusCode::ACCEPTED ]
        ) ;
    }

    /**
     * Reads the waiting room, what examines its files and the tasks left for after the response from the options of the
     * controller : {@see self::DEPOSITS}, {@see self::EXAMINER} and {@see self::AFTER_RESPONSE}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeDeposit( Container $container , array $init ) :static
    {
        $afterResponse = resolveDependency( $init[ self::AFTER_RESPONSE ] ?? null , $container ) ;
        $deposits      = resolveDependency( $init[ self::DEPOSITS       ] ?? null , $container ) ;
        $examiner      = resolveDependency( $init[ self::EXAMINER       ] ?? null , $container ) ;

        $this->afterResponse = $afterResponse instanceof MediaDeferrer        ? $afterResponse : null ;
        $this->deposits      = $deposits      instanceof MediaDeposits        ? $deposits      : null ;
        $this->examiner      = $examiner      instanceof MediaDepositExaminer ? $examiner      : null ;

        return $this ;
    }

    /**
     * Examines a file once the answer is sent. Where nothing can wait for it, the scheduled task does it : the visitor never
     * waits for the examiner.
     *
     * @param object $deposit The deposit.
     *
     * @return void
     */
    private function examineLater( object $deposit ) :void
    {
        $examiner = $this->examiner ;

        if ( $examiner !== null && $this->afterResponse?->isAvailable() === true )
        {
            $this->afterResponse->defer( static fn() => $examiner->examine( $deposit ) ) ;
        }
    }
}
