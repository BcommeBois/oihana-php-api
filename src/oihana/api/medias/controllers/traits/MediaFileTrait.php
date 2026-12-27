<?php

namespace oihana\api\medias\controllers\traits ;

use ImagickException ;
use InvalidArgumentException ;
use LogicException ;

use Casbin\Exceptions\CasbinException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaSubtitler ;
use oihana\api\medias\Storages ;
use oihana\arango\enums\Filter ;
use oihana\controllers\enums\FileResponseOption ;
use oihana\controllers\traits\RangeTrait ;
use oihana\enums\Char ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;
use oihana\middleware\enums\CacheDirective ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaContentDisposition ;
use function oihana\api\medias\helpers\mediaCopyName ;
use function oihana\api\medias\helpers\mediaCopyVersion ;
use function oihana\api\medias\helpers\mediaPicture ;
use function oihana\api\medias\helpers\mediaSubtitleVersion ;
use function oihana\middleware\helpers\cache\buildCacheControl ;
use function oihana\middleware\helpers\cache\isNotModified ;
use function oihana\middleware\helpers\cache\respondNotModified ;

/**
 * Returns the file of a media, its original or one of its copies, once the controller that uses it has decided that the
 * caller reads it.
 *
 * The class that uses it is a controller (`fail()`), and sets the storages and the copier.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaFileTrait
{
    use RangeTrait ;

    /**
     * The `Cache-Control` of an answer its reader keeps, privately, and checks again before each use.
     */
    protected const string CACHE_CONTROL_READ = 'private, no-cache' ;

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
        MediaProp::COMPANIONS   => Filter::DEFAULT ,
        MediaProp::NATURE       => Filter::DEFAULT ,
        MediaProp::STORAGE      => Filter::DEFAULT ,
    ] ;

    /**
     * How long a reader keeps a copy whose address carries its version, in seconds : a year — the copy never changes
     * under its version.
     */
    public const int COPY_MAX_AGE = 31536000 ;

    /**
     * The status of each reason a file is refused for.
     */
    public const array REJECTION_STATUS =
    [
        MediaRejection::ARCHIVED_CATALOGUE => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::CATALOGUE_FULL     => HttpStatusCode::INSUFFICIENT_STORAGE   ,
        MediaRejection::CLOSED             => HttpStatusCode::CONFLICT               ,
        MediaRejection::DUPLICATE          => HttpStatusCode::CONFLICT               ,
        MediaRejection::EMBED_NOT_ALLOWED  => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::EMBED_NOT_FOUND    => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::LINK_FULL          => HttpStatusCode::CONFLICT               ,
        MediaRejection::NOT_ADMITTED       => HttpStatusCode::CONFLICT               ,
        MediaRejection::NOT_HOSTED         => HttpStatusCode::CONFLICT               ,
        MediaRejection::NOT_PUBLIC         => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::EMPTY              => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::REQUIRED_PROPERTY  => HttpStatusCode::CONFLICT               ,
        MediaRejection::RIGHTS_ENDED       => HttpStatusCode::CONFLICT               ,
        MediaRejection::SAME_CATALOGUE     => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::STORAGE_FULL       => HttpStatusCode::INSUFFICIENT_STORAGE   ,
        MediaRejection::SUBTITLE           => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::THUMBNAIL          => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::TOO_LARGE          => HttpStatusCode::PAYLOAD_TOO_LARGE      ,
        MediaRejection::TOO_LONG           => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::TOO_MANY_PIXELS    => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::TYPE_NOT_ALLOWED   => HttpStatusCode::UNSUPPORTED_MEDIA_TYPE ,
        MediaRejection::UNKNOWN_CATALOGUE  => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::UNKNOWN_SIZE       => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::UNREADABLE_EMBED   => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::UNREADABLE_IMAGE   => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::UNSAFE_SVG         => HttpStatusCode::UNPROCESSABLE_ENTITY   ,
        MediaRejection::USED               => HttpStatusCode::CONFLICT               ,
    ] ;

    /**
     * The copies, needed by {@see content()} to read a copy.
     */
    protected ?MediaCopier $copier = null ;

    /**
     * The storages, needed by {@see content()}.
     */
    protected ?Storages $storages = null ;

    /**
     * Returns a copy of a media : the part of {@see content()} and {@see file()} that reads `?size=`. It is made from the
     * file of an image, from the picture kept with any other media ({@see mediaPicture()}) ; a media without one has no copy.
     *
     * @param Request|null   $request      The request.
     * @param Response       $response     The response.
     * @param Catalogue|null $rules        The catalogue of the media.
     * @param object         $media        The record, read with {@see self::CONTENT_FIELDS}.
     * @param mixed          $size         The size asked for.
     * @param string|null    $cacheControl The `Cache-Control` of the copy ; null for that of a reading with a token
     *                                     ({@see copyCacheControl()}).
     * @param bool           $attachment   True to have the browser save the file, whatever its type.
     *
     * @return Response|null
     *
     * @throws CasbinException
     * @throws FileException    When the copy cannot be read.
     * @throws LogicException   When the controller has no copier.
     */
    protected function copy
    (
        ?Request   $request ,
        Response   $response ,
        ?Catalogue $rules ,
        object     $media ,
        mixed      $size ,
        ?string    $cacheControl = null ,
        bool       $attachment   = false
    )
    :?Response
    {
        $copier = $this->copier ?? throw new LogicException( 'The media controller needs the copier to return a copy.' ) ;

        $key        = self::text( $media , Schema::_KEY            ) ;
        $mimeType   = self::text( $media , Schema::ENCODING_FORMAT ) ;
        $name       = self::text( $media , Schema::NAME            ) ;
        $storageKey = self::text( $media , MediaProp::STORAGE      ) ;
        $picture    = mediaPicture( $media ) ;
        $sha256     = $picture->sha256 ?? self::text( $media , Schema::SHA256 ) ;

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
            $copy = $copier->copy( $rules , $storageKey , $sha256 , $picture->encodingFormat ?? $mimeType , $size , $request?->getHeaderLine( HttpHeader::ACCEPT ) ?? '' ) ;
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
                FileResponseOption::CONTENT_DISPOSITION     => mediaContentDisposition( $copy->mimeType , mediaCopyName( $name , $mimeType ) , $key , $attachment ) ,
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
    protected function copyCacheControl( ?Request $request , Catalogue $rules , string $sha256 , string $size ) :string
    {
        $version = $request?->getQueryParams()[ MediaQuery::VERSION ] ?? null ;
        $named   = $rules->size( $size ) ;

        if ( !is_string( $version ) || $named === null || $sha256 === Char::EMPTY || !hash_equals( mediaCopyVersion( $sha256 , $rules , $named ) , $version ) )
        {
            return self::CACHE_CONTROL_READ ;
        }

        return self::keptForGood() ;
    }

    /**
     * The `Cache-Control` of a file whose address carries its version : its reader keeps it for good, privately.
     *
     * @return string
     */
    private static function keptForGood() :string
    {
        return buildCacheControl
        ([
            CacheDirective::PRIVATE   => true ,
            CacheDirective::MAX_AGE   => self::COPY_MAX_AGE ,
            CacheDirective::IMMUTABLE => true ,
        ]) ;
    }

    /**
     * Returns the file of a media itself : the part of {@see content()} and {@see file()} that sends the original
     * ({@see stored()}).
     *
     * @param Request|null $request      The request.
     * @param Response     $response     The response.
     * @param Storages     $storages     The storages.
     * @param object       $media        The record, read with {@see self::CONTENT_FIELDS}.
     * @param string       $cacheControl The `Cache-Control` of the file.
     * @param bool         $attachment   True to have the browser save the file, whatever its type.
     *
     * @return Response|null
     *
     * @throws FileException            When the file of the media cannot be read.
     * @throws InvalidArgumentException When the hash of the record is not a SHA-256 hash.
     */
    protected function original
    (
        ?Request $request ,
        Response $response ,
        Storages $storages ,
        object   $media ,
        string   $cacheControl ,
        bool     $attachment = false
    )
    :?Response
    {
        return $this->stored
        (
            $request ,
            $response ,
            $storages ,
            $media ,
            self::text( $media , Schema::SHA256          ) ,
            self::text( $media , Schema::ENCODING_FORMAT ) ,
            self::text( $media , Schema::NAME            ) ,
            $cacheControl ,
            $attachment
        ) ;
    }

    /**
     * Returns a file the storage of a media holds, its own or one kept with it : its `ETag` (its SHA-256 hash), `304`, the
     * partial reading, its name ; `503` while the document of its storage cannot be read
     * ({@see Storages::isUnreadable()}), `500` when the file is missing.
     *
     * @param Request|null $request      The request.
     * @param Response     $response     The response.
     * @param Storages     $storages     The storages.
     * @param object       $media        The record, read with {@see self::CONTENT_FIELDS}.
     * @param string       $sha256       The SHA-256 hash of the file.
     * @param string       $mimeType     Its type.
     * @param string       $name         Its name, with or without its extension.
     * @param string       $cacheControl Its `Cache-Control`.
     * @param bool         $attachment   True to have the browser save the file, whatever its type.
     *
     * @return Response|null
     *
     * @throws FileException            When the file cannot be read.
     * @throws InvalidArgumentException When the hash is not a SHA-256 hash.
     */
    private function stored
    (
        ?Request $request ,
        Response $response ,
        Storages $storages ,
        object   $media ,
        string   $sha256 ,
        string   $mimeType ,
        string   $name ,
        string   $cacheControl ,
        bool     $attachment = false
    )
    :?Response
    {
        $key        = self::text( $media , Schema::_KEY       ) ;
        $storageKey = self::text( $media , MediaProp::STORAGE ) ;
        $etag       = '"' . $sha256 . '"' ;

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
                sprintf( 'A file of the media "%s" is missing in the storage "%s".' , $key , $storageKey )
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
                FileResponseOption::CONTENT_DISPOSITION     => mediaContentDisposition( $mimeType , $name , $key , $attachment ) ,
            ]
        ) ;
    }

    /**
     * Returns the subtitles of a video in a language : the part of {@see content()} and {@see file()} that reads
     * `?subtitle=`. A language the video does not have, and what is not a language, answer `404`.
     *
     * The address the record gives carries the version of the file ({@see mediaSubtitleVersion()}) : the reader keeps it for
     * good. Without it, or with another one, the file is still sent, and checked again on every reading.
     *
     * @param Request|null $request      The request.
     * @param Response     $response     The response.
     * @param Storages     $storages     The storages.
     * @param object       $media        The record, read with {@see self::CONTENT_FIELDS}.
     * @param mixed        $language     The language asked for.
     * @param string|null  $cacheControl The `Cache-Control` of the file ; null for that of a reading with a token, by the
     *                                   version its address carries.
     *
     * @return Response|null
     *
     * @throws FileException            When the file cannot be read.
     * @throws InvalidArgumentException When the hash of the file is not a SHA-256 hash.
     */
    protected function subtitle
    (
        ?Request $request ,
        Response $response ,
        Storages $storages ,
        object   $media ,
        mixed    $language ,
        ?string  $cacheControl = null
    )
    :?Response
    {
        $code      = is_string( $language ) ? MediaSubtitler::languageOf( $language ) : null ;
        $companion = $code === null ? null : array_find
        (
            MediaCompanion::of( $media , MediaCompanionRole::SUBTITLE ) ,
            static fn( MediaCompanion $companion ) :bool => $companion->inLanguage === $code
        ) ;

        if ( $companion === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $version = $request?->getQueryParams()[ MediaQuery::VERSION ] ?? null ;
        $current = is_string( $version ) && hash_equals( mediaSubtitleVersion( $companion->sha256 ) , $version ) ;
        $video   = mediaCopyName( self::text( $media , Schema::NAME ) , self::text( $media , Schema::ENCODING_FORMAT ) ) ;

        return $this->stored
        (
            $request ,
            $response ,
            $storages ,
            $media ,
            $companion->sha256 ,
            $companion->encodingFormat ,
            ( $video === Char::EMPTY ? self::text( $media , Schema::_KEY ) : $video ) . Char::DOT . $code ,
            $cacheControl ?? ( $current ? self::keptForGood() : self::CACHE_CONTROL_READ )
        ) ;
    }

    /**
     * A text of a record : an empty text when it holds none.
     */
    protected static function text( object $media , string $property ) :string
    {
        $value = $media->{ $property } ?? null ;

        return is_string( $value ) ? $value : Char::EMPTY ;
    }
}
