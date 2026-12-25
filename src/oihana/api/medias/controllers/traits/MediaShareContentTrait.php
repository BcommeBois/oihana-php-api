<?php

namespace oihana\api\medias\controllers\traits ;

use Casbin\Exceptions\CasbinException;
use LogicException ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\middlewares\ConditionalRequest ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\files\enums\FileMimeType ;
use oihana\files\exceptions\FileException ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaLargestSize ;
use function oihana\api\medias\helpers\mediaResponseBytes ;

/**
 * The file a share link gives : {@see content()}, `GET /links/{token}/medias/{id}/content?size=&download=1` — the
 * original, or a copy of an image, whole or by pieces, as the link lets it —, and with `?subtitle=` the subtitles of a video.
 *
 * The class that uses it uses {@see MediaFileTrait}, {@see MediaShareTreeTrait}, whose media it reads, and
 * {@see MediaShareBrowseTrait}, which tells why a file is not given that way.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaShareContentTrait
{
    /**
     * The headers that ask for no file when the visitor already holds it : a download is sent and counted each time. A
     * download asked with one of them goes without its `ETag` : a middleware that compares it with the request, as the
     * HTTP cache of Slim does after the controller, would answer `304` anyway.
     */
    public const array CONDITIONAL_HEADERS =
    [
        HttpHeader::IF_MODIFIED_SINCE ,
        HttpHeader::IF_NONE_MATCH     ,
    ] ;

    /**
     * The method that reads a file ({@see content()}), for a route.
     */
    public const string CONTENT = 'content' ;

    /**
     * The parameter of the address that has the browser save a file.
     */
    public const string DOWNLOAD = 'download' ;

    /**
     * The value of `Accept-Ranges` for a file sent whole only.
     */
    public const string NO_RANGES = 'none' ;

    /**
     * The headers that ask for a part of a file, or for none when it is known : a download counted is sent whole.
     */
    public const array PARTIAL_HEADERS =
    [
        ...self::CONDITIONAL_HEADERS ,
        HttpHeader::IF_RANGE ,
        HttpHeader::RANGE    ,
    ] ;

    /**
     * Reads a file : `GET /links/{token}/medias/{id}/content`.
     *
     * - `size` names a copy of an image, or of the picture kept with another media ({@see mediaPicture()}) ; without it, the
     *   largest copy of an image, the file itself of any other media and of a catalogue that makes no copies ;
     * - `download=1` has the browser save the file, and counts a download. A drawing (SVG) is always saved : opened, it
     *   could run what it holds. The file is sent again to who already holds it : a download is never answered `304`, and
     *   goes without its `ETag` when it is asked with `If-None-Match` or `If-Modified-Since`. A piece from the first byte
     *   counts, and the journal tells the bytes of the whole file ;
     * - `subtitle` names the language of the subtitles of a video ({@see subtitle()}), which go with the video the page plays :
     *   a link that does not let see it does not give them. They are read, never downloaded : nothing is counted, nothing is
     *   written in the journal, and `size` and `download` are left aside.
     *
     * A link that lets see only answers `403` to `download=1`, and to a file its page does not show. A text is shown by
     * the page, which reads it ; a browser that opens its address saves it. A link that caps its downloads answers `403`
     * without `download=1`, but for the copies smaller than the largest ; the download is taken before the file
     * is sent, whole : one cut on the way counts.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`, and `id`, the key of the media.
     *
     * @return mixed The file, or the answer of a refusal ; null without a response.
     *
     * @throws FileException   When the file cannot be read.
     * @throws CasbinException
     */
    public function content( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        if ( $response === null )
        {
            return null ;
        }

        $response = self::guarded( $response ) ;
        $visit    = $this->entered( $request , $response , $args , $refusal ) ;

        if ( $visit === null )
        {
            return $refusal ;
        }

        [ $link , $object ] = $visit ;

        $media = $this->mediaIn( $link , $object , self::argument( $args , Arango::ID ) ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $storages = $this->storages ?? throw new LogicException( 'A file is read with the storages.' ) ;
        $query    = $request?->getQueryParams() ?? [] ;
        $rules    = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $subtitle = $query[ MediaQuery::SUBTITLE ] ?? null ;

        if ( $subtitle !== null )
        {
            $refusal = $this->refusalOf( $link , $media , $rules , false , null ) ;

            return $refusal === null
                 ? $this->subtitle( $request , $response , $storages , $media , $subtitle , ConditionalRequest::CACHE_CONTROL_READ )
                 : $this->kept( $request , $response , $refusal ) ;
        }

        $mimeType   = self::text( $media , Schema::ENCODING_FORMAT ) ;
        $download   = ( $query[ self::DOWNLOAD ] ?? null ) === '1' ;
        $size       = $query[ MediaQuery::SIZE ] ?? null ;
        $attachment = $download || ( $size === null && $mimeType === FileMimeType::SVG ) ;

        $refusal = $this->refusalOf( $link , $media , $rules , $download , $size ) ;

        if ( $refusal !== null )
        {
            return $this->kept( $request , $response , $refusal ) ;
        }

        if ( $size === null && $rules !== null && $rules->hasCopies() && mediaHasPixels( $mimeType ) )
        {
            $size = mediaLargestSize( $rules , $media )?->name ;
        }

        $capped = $download && MediaShareLinks::maxDownloads( $link ) !== null ;

        if ( $capped )
        {
            if ( !$this->links->takeDownload( $link ) )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
            }
        }

        $validated = $download && array_any( self::CONDITIONAL_HEADERS , static fn( string $header ) :bool => $request?->hasHeader( $header ) === true ) ;

        foreach ( $capped ? self::PARTIAL_HEADERS : ( $download ? self::CONDITIONAL_HEADERS : [] ) as $header )
        {
            $request = $request?->withoutHeader( $header ) ;
        }

        $sent = false ;

        try
        {
            $file = $size === null
                  ? $this->original( $request , $response , $storages , $media , ConditionalRequest::CACHE_CONTROL_READ , $attachment )
                  : $this->copy( $request , $response , $rules , $media , $size , ConditionalRequest::CACHE_CONTROL_READ , $attachment ) ;

            $sent = $file instanceof Response && self::starts( $file ) ;
        }
        finally
        {
            if ( $capped && !$sent )
            {
                $this->links->giveBackDownload( $link ) ;
            }
        }

        if ( $download && $sent )
        {
            if ( !$capped )
            {
                $this->links->takeDownload( $link ) ;
            }

            $this->journal( $request , MediaShareEventType::FILE_DOWNLOADED , $link , $object , $media , [ MediaShareEventField::BYTES => mediaResponseBytes( $file ) ] ) ;
        }

        if ( $validated )
        {
            $file = $file?->withoutHeader( HttpHeader::ETAG ) ; // the HTTP cache compares it with the request as it came, and would answer 304
        }

        return $capped ? $file?->withHeader( HttpHeader::ACCEPT_RANGES , self::NO_RANGES ) : $file ;
    }

    /**
     * Whether a response gives a file from its first byte : a file read by pieces counts once.
     *
     * @param Response $response The response.
     *
     * @return bool
     */
    private static function starts( Response $response ) :bool
    {
        return match ( $response->getStatusCode() )
        {
            HttpStatusCode::OK              => true ,
            HttpStatusCode::PARTIAL_CONTENT => str_starts_with( $response->getHeaderLine( HttpHeader::CONTENT_RANGE ) , 'bytes 0-' ) ,
            default                         => false ,
        } ;
    }
}
