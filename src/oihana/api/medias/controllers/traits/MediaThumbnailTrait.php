<?php

namespace oihana\api\medias\controllers\traits ;

use ImagickException ;
use LogicException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;

use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaThumbnailer ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\enums\Arango ;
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

use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\core\container\resolveDependency ;

/**
 * The picture kept with a media that is not an image, to show it : {@see postThumbnail()}, `POST /medias/{id}/thumbnail`,
 * and {@see deleteThumbnail()}, `DELETE /medias/{id}/thumbnail` ({@see MediaThumbnailer}).
 *
 * The picture has no address of its own : the record gives its copies under `thumbnail`, at the sizes of its catalogue.
 *
 * The class that uses it uses {@see CatalogueRuleTrait}, {@see MediaTrashTrait} — whose way out erases a picture no record
 * holds any more — and {@see MediaUploadTrait}, and calls {@see initializeThumbnail()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaThumbnailTrait
{
    /**
     * The method that takes away the picture of a media, {@see deleteThumbnail()} : the method of its route.
     */
    public const string DELETE_THUMBNAIL = 'deleteThumbnail' ;

    /**
     * The method that gives a media its picture, {@see postThumbnail()} : the method of its route.
     */
    public const string POST_THUMBNAIL = 'postThumbnail' ;

    /**
     * The option of the keeper of the pictures : a {@see MediaThumbnailer} instance, or its service in the container —
     * needed by {@see postThumbnail()}.
     */
    public const string THUMBNAILER = 'thumbnailer' ;

    /**
     * The keeper of the pictures, needed by {@see postThumbnail()}.
     */
    protected ?MediaThumbnailer $thumbnailer = null ;

    /**
     * Takes away the picture of a media : `DELETE /medias/{id}/thumbnail`. Its file is untouched.
     *
     * A media that does not exist, is in the trash, or that the caller cannot read answers `404` ; one he may not change
     * ({@see MediaAccess::updates()}), `403`. A media without a picture answers `204` too : there is nothing left to take
     * away.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or the record without a response.
     *
     * @throws BindException    If the bind variable of the rule is already bound to another value.
     * @throws CasbinException  When the capability cannot be checked.
     * @throws StorageException When the picture cannot be erased.
     */
    public function deleteThumbnail( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $media = $this->managed( $request , $args , false , $denial , static fn( MediaAccess $access ) :bool => $access->updates() ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( MediaCompanion::of( $media , MediaCompanionRole::THUMBNAIL ) !== [] )
        {
            $this->writeThumbnail( $media , $this->keyOf( $args ) , null ) ;
        }

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? $this->readMedia( $request , $this->keyOf( $args ) ) ;
    }

    /**
     * Gives a media its picture, in place of the one it has : `POST /medias/{id}/thumbnail`, a `multipart/form-data` form
     * with the picture under {@see MediaUploadField::THUMBNAIL}.
     *
     * 1. The record : one that does not exist, is in the trash, or that the caller cannot read answers `404` ; one he may
     *    not change ({@see MediaAccess::updates()}), `403`.
     * 2. An image made of pixels shows itself, and a file the API does not keep has no copies : `422`, `reason` =
     *    `thumbnail`.
     * 3. The picture : none answers `422` ; one larger than what PHP takes, `413` ; one that cannot be used, `422`, `reason`
     *    = `thumbnail` ({@see MediaThumbnailer}). The media then keeps the one it had.
     *
     * The answer is the record, with its copies when its catalogue names sizes. The former picture is erased, once no other
     * record holds it.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws BindException    If the bind variable of the rule is already bound to another value.
     * @throws CasbinException  When the capability cannot be checked.
     * @throws FileException    When the picture sent cannot be read.
     * @throws ImagickException When the picture cannot be written again.
     * @throws LogicException   When the controller has no keeper of the pictures, or no temporary file can be made.
     * @throws StorageException When the picture cannot be stored, or the former one erased.
     */
    public function postThumbnail( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $thumbnailer = $this->thumbnailer ?? throw new LogicException( 'The media controller needs the keeper of the pictures to give a media its thumbnail.' ) ;

        $media = $this->managed( $request , $args , false , $denial , static fn( MediaAccess $access ) :bool => $access->updates() ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED || mediaHasPixels( self::text( $media , Schema::ENCODING_FORMAT ) ) )
        {
            return $this->refuseThumbnail( $request , $response , MediaRejection::THUMBNAIL , 'An image shows itself, and a file kept elsewhere has no copies : neither takes a thumbnail.' ) ;
        }

        $picture = self::uploadedFile( $request , MediaUploadField::THUMBNAIL ) ;

        if ( $picture === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The form must hold one file under "%s".' , MediaUploadField::THUMBNAIL ) ) ;
        }

        if ( $picture->getError() !== UPLOAD_ERR_OK )
        {
            return $this->refuseUpload( $request , $response , $picture->getError() ) ;
        }

        $temporary = self::temporaryFile() ;

        try
        {
            $picture->moveTo( $temporary ) ;

            $companion = $thumbnailer->keep( self::text( $media , MediaProp::CATALOGUE ) , self::text( $media , MediaProp::STORAGE ) , $temporary ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->refuseThumbnail( $request , $response , $rejection->reason , $rejection->getMessage() ) ;
        }
        finally
        {
            if ( is_file( $temporary ) )
            {
                unlink( $temporary ) ;
            }
        }

        $key = $this->keyOf( $args ) ;

        $this->writeThumbnail( $media , $key , $companion ) ;

        return $this->success( $request , $response , $this->readMedia( $request , $key ) ) ;
    }

    /**
     * Reads the keeper of the pictures from the options of the controller : {@see self::THUMBNAILER}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeThumbnail( Container $container , array $init ) :static
    {
        $thumbnailer = resolveDependency( $init[ self::THUMBNAILER ] ?? null , $container ) ;

        $this->thumbnailer = $thumbnailer instanceof MediaThumbnailer ? $thumbnailer : null ;

        return $this ;
    }

    /**
     * Answers the refusal of a picture, with its reason.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $reason   The reason, one of {@see MediaRejection}.
     * @param string        $message  What is wrong.
     *
     * @return mixed The response ; null without one.
     */
    private function refuseThumbnail( ?Request $request , ?Response $response , string $reason , string $message ) :mixed
    {
        return $this->fail( $request , $response , self::REJECTION_STATUS[ $reason ] ?? HttpStatusCode::UNPROCESSABLE_ENTITY , $message , [ Output::REASON => $reason ] ) ;
    }

    /**
     * Writes the picture of a media in its record, then erases the former ones no record holds any more. The other files
     * kept with the media stay as they are.
     *
     * @param object              $media     The record, read with {@see self::MANAGED_FIELDS}.
     * @param string              $key       Its key.
     * @param MediaCompanion|null $companion The picture ; null for none.
     *
     * @return void
     *
     * @throws BindException
     * @throws StorageException When a former picture cannot be erased.
     */
    private function writeThumbnail( object $media , string $key , ?MediaCompanion $companion ) :void
    {
        $companions = MediaCompanion::without( $media , MediaCompanionRole::THUMBNAIL ) ;

        if ( $companion !== null )
        {
            $companions[] = $companion->toArray() ;
        }

        $this->model->update( [ Arango::DOC => [ MediaProp::COMPANIONS => $companions ] , Arango::VALUE => $key ] ) ;

        foreach ( MediaCompanion::of( $media , MediaCompanionRole::THUMBNAIL ) as $former )
        {
            $this->purger?->release( self::text( $media , MediaProp::STORAGE ) , $former->sha256 ) ;
        }
    }
}
