<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;
use LogicException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaAccess ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaSubtitler ;
use oihana\enums\Char ;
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

use function oihana\core\container\resolveDependency ;

/**
 * The subtitles kept with a video, one file for each language : {@see postSubtitle()}, `POST /medias/{id}/subtitles`, and
 * {@see deleteSubtitle()}, `DELETE /medias/{id}/subtitles/{inLanguage}` ({@see MediaSubtitler}).
 *
 * The class that uses it uses {@see CatalogueRuleTrait}, {@see MediaCompanionTrait} and {@see MediaReceiveTrait}, and calls
 * {@see initializeSubtitle()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaSubtitleTrait
{
    /**
     * The method that takes away the subtitles of a video in a language, {@see deleteSubtitle()} : the method of its route.
     */
    public const string DELETE_SUBTITLE = 'deleteSubtitle' ;

    /**
     * The method that gives a video its subtitles in a language, {@see postSubtitle()} : the method of its route.
     */
    public const string POST_SUBTITLE = 'postSubtitle' ;

    /**
     * The option of the keeper of the subtitles : a {@see MediaSubtitler} instance, or its service in the container —
     * needed by {@see postSubtitle()}.
     */
    public const string SUBTITLER = 'subtitler' ;

    /**
     * The keeper of the subtitles, needed by {@see postSubtitle()}.
     */
    protected ?MediaSubtitler $subtitler = null ;

    /**
     * Takes away the subtitles of a video in a language : `DELETE /medias/{id}/subtitles/{inLanguage}`. The video, and its
     * subtitles in the other languages, are untouched.
     *
     * A media that does not exist, is in the trash, or that the caller cannot read answers `404` ; one he may not change
     * ({@see MediaAccess::updates()}), `403`. A language the video does not have answers `204` too : there is nothing left
     * to take away.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media, and `inLanguage`, the
     *                                      code of the language.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or the record without a response.
     *
     * @throws BindException    If the bind variable of the rule is already bound to another value.
     * @throws CasbinException  When the capability cannot be checked.
     * @throws StorageException When the file cannot be erased.
     */
    public function deleteSubtitle( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $media = $this->managed( $request , $args , false , $denial , static fn( MediaAccess $access ) :bool => $access->updates() ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        $key      = $this->keyOf( $args ) ;
        $language = $args[ Schema::IN_LANGUAGE ] ?? null ;
        $language = is_string( $language ) ? MediaSubtitler::languageOf( $language ) : null ;

        if ( $language !== null && self::hasSubtitle( $media , $language ) )
        {
            $this->writeCompanion( $media , $key , MediaCompanionRole::SUBTITLE , null , self::text( $media , MediaProp::STORAGE ) , $language ) ;
        }

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? $this->readMedia( $request , $key ) ;
    }

    /**
     * Gives a video its subtitles in a language, in place of those it has in it : `POST /medias/{id}/subtitles`, a
     * `multipart/form-data` form with the file under {@see MediaUploadField::FILE}, its language under `inLanguage`, and
     * the name a reader is shown under `name`, optional — that of the language without it.
     *
     * 1. The record : one that does not exist, is in the trash, or that the caller cannot read answers `404` ; one he may
     *    not change ({@see MediaAccess::updates()}), `403`.
     * 2. Only a video whose file is kept here takes subtitles : the player of another site has its own. Any other media
     *    answers `422`, `reason` = `subtitle` ; so does a video that has {@see MediaSubtitler::MAX_LANGUAGES} languages, for
     *    one more.
     * 3. The file : none answers `422` ; one larger than what PHP takes, `413` ; one that cannot be used, or a language that
     *    cannot be read, `422`, `reason` = `subtitle` ({@see MediaSubtitler}). The video then keeps the subtitles it had.
     *
     * The answer is the record. The former file is erased, once no other record holds it.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws BindException            If the bind variable of the rule is already bound to another value.
     * @throws CasbinException          When the capability cannot be checked.
     * @throws FileException            When the file sent cannot be read.
     * @throws InvalidArgumentException When the hash of the file is not a SHA-256 hash.
     * @throws LogicException           When the controller has no keeper of the subtitles, or no temporary file can be made.
     * @throws StorageException         When the file cannot be stored, or the former one erased.
     */
    public function postSubtitle( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $subtitler = $this->subtitler ?? throw new LogicException( 'The media controller needs the keeper of the subtitles to give a video its subtitles.' ) ;

        $media = $this->managed( $request , $args , false , $denial , static fn( MediaAccess $access ) :bool => $access->updates() ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        if ( self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED || !str_starts_with( self::text( $media , Schema::ENCODING_FORMAT ) , Catalogue::VIDEO_FAMILY ) )
        {
            return $this->refuseSubtitle( $request , $response , MediaRejection::SUBTITLE , 'Only a video whose file is kept here takes subtitles.' ) ;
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

        $form     = (array) ( $request?->getParsedBody() ?? [] ) ;
        $language = $form[ Schema::IN_LANGUAGE ] ?? null ;
        $language = is_string( $language ) ? $language : Char::EMPTY ;
        $name     = $form[ Schema::NAME ] ?? null ;

        if ( !self::hasSubtitle( $media , MediaSubtitler::languageOf( $language ) ?? $language ) && count( MediaCompanion::of( $media , MediaCompanionRole::SUBTITLE ) ) >= MediaSubtitler::MAX_LANGUAGES )
        {
            return $this->refuseSubtitle( $request , $response , MediaRejection::SUBTITLE , sprintf( 'A video has subtitles in %d languages at most.' , MediaSubtitler::MAX_LANGUAGES ) ) ;
        }

        $storage   = self::text( $media , MediaProp::STORAGE ) ;
        $temporary = self::temporaryFile() ;

        try
        {
            $file->moveTo( $temporary ) ;

            $companion = $subtitler->keep( self::text( $media , MediaProp::CATALOGUE ) , $storage , $temporary , $language , is_string( $name ) ? $name : null ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $this->refuseSubtitle( $request , $response , $rejection->reason , $rejection->getMessage() ) ;
        }
        finally
        {
            if ( is_file( $temporary ) )
            {
                unlink( $temporary ) ;
            }
        }

        $key = $this->keyOf( $args ) ;

        return $this->writeCompanion( $media , $key , MediaCompanionRole::SUBTITLE , $companion , $storage , $companion->inLanguage )
             ? $this->success( $request , $response , $this->readMedia( $request , $key ) )
             : $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
    }

    /**
     * Reads the keeper of the subtitles from the options of the controller : {@see self::SUBTITLER}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeSubtitle( Container $container , array $init ) :static
    {
        $subtitler = resolveDependency( $init[ self::SUBTITLER ] ?? null , $container ) ;

        $this->subtitler = $subtitler instanceof MediaSubtitler ? $subtitler : null ;

        return $this ;
    }

    /**
     * Whether a video has subtitles in a language.
     *
     * @param object $media    The record, with its `companions`.
     * @param string $language The code of the language.
     *
     * @return bool
     */
    private static function hasSubtitle( object $media , string $language ) :bool
    {
        return array_any( MediaCompanion::of( $media , MediaCompanionRole::SUBTITLE ) , static fn( MediaCompanion $companion ) :bool => $companion->inLanguage === $language ) ;
    }

    /**
     * Answers the refusal of subtitles, with its reason.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $reason   The reason, one of {@see MediaRejection}.
     * @param string        $message  What is wrong.
     *
     * @return mixed The response ; null without one.
     */
    private function refuseSubtitle( ?Request $request , ?Response $response , string $reason , string $message ) :mixed
    {
        return $this->fail( $request , $response , self::REJECTION_STATUS[ $reason ] ?? HttpStatusCode::UNPROCESSABLE_ENTITY , $message , [ Output::REASON => $reason ] ) ;
    }
}
