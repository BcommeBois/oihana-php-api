<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\MediaArchiver ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaShareLinks ;
use oihana\arango\enums\Arango ;
use oihana\enums\Char ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\files\enums\FileMimeType ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaFolderCondition ;
use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaIsShown ;
use function oihana\api\medias\helpers\mediaLargestSize ;
use function oihana\api\medias\helpers\mediaThumbnail ;
use function oihana\masking\maskEmailPartially ;

/**
 * What a share link shows : {@see get()}, `GET /links/{token}` — the link, and the folder or the media it opens — and
 * {@see list()}, `GET /links/{token}/medias?folder=` — what a folder holds, by pages. Only what the page of the visitor
 * shows is served.
 *
 * The class that uses it uses {@see MediaShareTreeTrait}, whose folders and media it reads, and
 * {@see MediaShareContentTrait}, whose route the addresses of the files name ; it calls {@see initializeBrowse()} from
 * its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaShareBrowseTrait
{
    /**
     * The media of a page when none is asked for.
     */
    public const int LIMIT = 50 ;

    /**
     * The most media of a page.
     */
    public const int MAX_LIMIT = 100 ;

    /**
     * The option of the absolute address of these routes, before the token.
     */
    public const string URL = 'url' ;

    /**
     * The absolute address of these routes, before the token.
     */
    protected string $url ;

    /**
     * Reads what a link opens : `GET /links/{token}`. Counts an opening, unless a password or a code is asked for.
     *
     * ```json
     * { "passwordRequired" : true }
     * ```
     * ```json
     * { "codeRequired" : true , "email" : "j•••@example.org" }
     * ```
     * ```json
     * {
     *     "passwordRequired" : false ,
     *     "codeRequired"     : false ,
     *     "expires"          : "2027-01-20T09:12:00Z" ,
     *     "canDownload"      : true ,
     *     "downloadsLeft"    : null ,
     *     "type"             : "folder" ,
     *     "folder"           : { "_key" : "200" , "name" : "Decks" }
     * }
     * ```
     *
     * A link to a file gives `media` instead of `folder`. A link read with its pass says `passwordRequired` and
     * `codeRequired` false : nothing more is asked for.
     *
     * A personal link says to which address the code goes, partly hidden. Reading it sends no code : a mailbox that checks
     * the links it receives would ask for one each time ({@see code()}).
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`.
     *
     * @return mixed The response, or the record without a response.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        $response = $response === null ? null : self::guarded( $response ) ;
        $token    = self::argument( $args , MediaShareLinkField::TOKEN ) ;
        $visit    = $this->links->visit( $token ) ;

        if ( $visit === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        [ $link , $object ] = $visit ;

        if ( !$this->passes( $request , $link ) )
        {
            $email = MediaShareLinks::recipientOf( $link ) ;

            return $this->success
            (
                $request ,
                $response ,
                $email === null
                    ? [ MediaShareLinkField::PASSWORD_REQUIRED => true ]
                    : [ MediaShareLinkField::CODE_REQUIRED => true , MediaShareLinkField::EMAIL => maskEmailPartially( $email ) ]
            ) ;
        }

        if ( !MediaShareLinks::isLocked( $link ) )
        {
            $this->links->opened( $link ) ;
            $this->journal( $request , MediaShareEventType::LINK_OPENED , $link , $object ) ;
        }

        return $this->success( $request , $response , $this->record( $link , $object , $token ) ) ;
    }

    /**
     * Reads what the folder of a link holds, or one of the folders under it : `GET /links/{token}/medias?folder=`.
     *
     * The media come by pages, by name : `limit` ({@see self::LIMIT} by default, {@see self::MAX_LIMIT} at most) and
     * `offset`. The answer gives the folders the folder holds too, `folders`, and `folder` : its key, its name and
     * `path`, the folders from the one shared down to it. A link to a file has no such page : `404`.
     *
     * `archive` says what {@see archive()} would give of this folder ({@see MediaArchiver::measure()}) ; null for a link that
     * lets see only.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`.
     *
     * @return mixed The response, or the media without a response.
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        $response = $response === null ? null : self::guarded( $response ) ;
        $token    = self::argument( $args , MediaShareLinkField::TOKEN ) ;
        $visit    = $this->links->visit( $token ) ;

        if ( $visit === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        [ $link , $object ] = $visit ;

        if ( !$this->passes( $request , $link ) )
        {
            return $this->locked( $request , $response , $link ) ;
        }

        $folder = $this->folderAsked( $request , $link , $object ) ;

        if ( $folder === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $query  = $request?->getQueryParams() ?? [] ;
        $limit  = min( self::MAX_LIMIT , self::whole( $query[ Output::LIMIT ] ?? null , self::LIMIT , 1 ) ) ;
        $offset = self::whole( $query[ Output::OFFSET ] ?? null , 0 , 0 ) ;
        $key    = self::text( $folder , Schema::_KEY ) ;
        $binds  = [] ;
        $init   =
        [
            Arango::CONDITIONS =>
            [
                mediaFolderCondition( $key , $binds , self::BIND_FOLDER ) ,
                ...self::readable( $folder , $binds ) ,
            ] ,
            Arango::BINDS => $binds ,
        ] ;

        $medias = [] ;

        foreach ( $this->medias->list( [ ...$init , Arango::LIMIT => $limit , Arango::OFFSET => $offset , Arango::QUERY_FIELDS => self::MEDIA_FIELDS , Arango::SORT => self::SORT ] ) as $media )
        {
            if ( is_object( $media ) )
            {
                $medias[] = $this->mediaOf( $link , $media , $token ) ;
            }
        }

        return $this->success
        (
            $request ,
            $response ,
            $medias ,
            [
                Output::COUNT   => count( $medias ) ,
                Output::LIMIT   => $limit ,
                Output::OFFSET  => $offset ,
                Output::TOTAL   => $this->medias->count( $init ) ,
                Output::OPTIONS =>
                [
                    MediaShareLinkField::ARCHIVE => $this->links->canDownload( $link ) ? $this->archiver->measure( ...$this->mediasUnder( $folder ) ) : null ,
                    MediaShareLinkField::FOLDER  => [ ...self::folderOf( $folder ) , MediaShareLinkField::PATH => $this->pathOf( self::text( $object , Schema::_KEY ) , $folder ) ] ,
                    MediaShareLinkField::FOLDERS => $this->foldersOf( $folder ) ,
                ] ,
            ]
        ) ;
    }

    /**
     * Reads the address of the routes of a visitor from the options of the controller : {@see self::URL}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException Without the address of the routes.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeBrowse( Container $container , array $init ) :static
    {
        $url = $init[ self::URL ] ?? null ;

        if ( !is_string( $url ) || $url === Char::EMPTY )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the address of its routes.' ) ;
        }

        $this->url = rtrim( $url , Char::SLASH ) ;

        return $this ;
    }

    /**
     * Returns the folder a request names, the one shared when it names none.
     *
     * @param Request|null $request The request.
     * @param object       $link    The link.
     * @param object       $object  Its object.
     *
     * @return object|null Null for a link to a file, and for a folder that is not there.
     */
    private function folderAsked( ?Request $request , object $link , object $object ) :?object
    {
        $shared = self::text( $object , Schema::_KEY ) ;
        $asked  = $request?->getQueryParams()[ MediaShareLinkField::FOLDER ] ?? $shared ;

        return is_string( $asked ) && self::text( $link , MediaShareLinkField::TYPE ) === MediaShareObject::FOLDER ? $this->folderIn( $object , $asked ) : null ;
    }

    /**
     * Returns what is served of a folder.
     *
     * @param object $folder The folder.
     *
     * @return array<string,mixed>
     */
    private static function folderOf( object $folder ) :array
    {
        return [ Schema::_KEY => $folder->{ Schema::_KEY } ?? null , Schema::NAME => $folder->{ Schema::NAME } ?? null ] ;
    }

    /**
     * Whether the page of a visitor shows a type of file. A drawing (SVG) is always saved.
     *
     * @param string $mimeType The MIME type.
     *
     * @return bool
     */
    private static function isViewable( string $mimeType ) :bool
    {
        return $mimeType !== FileMimeType::SVG && mediaIsShown( $mimeType ) ;
    }

    /**
     * Returns what is served of a media. `viewable` says whether the page shows the file by its `contentUrl` ; the copies are
     * those the link lets see. `contentSize` is the size of what {@see content()} sends : for an image that goes as its
     * largest copy, the bytes of this copy in the first format of its catalogue once it is made, null before
     * ({@see MediaCopier::bytesOf()}) ; never the size of an original that is not sent.
     *
     * @param object $link  The link.
     * @param object $media The media, with the fields of {@see self::MEDIA_FIELDS}.
     * @param string $token The token of the link, for the addresses.
     *
     * @return array<string,mixed>
     */
    private function mediaOf( object $link , object $media , string $token ) :array
    {
        $contentUrl = implode( Char::SLASH , [ $this->url , $token , self::MEDIAS , rawurlencode( self::text( $media , Schema::_KEY ) ) , self::CONTENT ] ) ;
        $mimeType   = self::text( $media , Schema::ENCODING_FORMAT ) ;
        $rules      = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $width      = $media->{ Schema::WIDTH  } ?? null ;
        $height     = $media->{ Schema::HEIGHT } ?? null ;
        $pictured   = $rules !== null && mediaHasPixels( $mimeType ) && is_int( $width ) && is_int( $height ) && $width > 0 && $height > 0 ;
        $thumbnail  = $pictured ? mediaThumbnail( $rules , $contentUrl , $width , $height , self::text( $media , Schema::SHA256 ) ) : [] ;
        $largest    = $rules !== null && $rules->hasCopies() && mediaHasPixels( $mimeType ) ? mediaLargestSize( $rules , $media ) : null ;
        $size       = $rules === null || $largest === null
                    ? $media->{ Schema::CONTENT_SIZE } ?? null
                    : $this->copier?->bytesOf( $rules , self::text( $media , MediaProp::STORAGE ) , self::text( $media , Schema::SHA256 ) , $mimeType , $largest->name ) ;

        return
        [
            Schema::_KEY                  => $media->{ Schema::_KEY         } ?? null ,
            Schema::NAME                  => $media->{ Schema::NAME         } ?? null ,
            Schema::ENCODING_FORMAT       => $mimeType ,
            Schema::CONTENT_SIZE          => $size ,
            Schema::WIDTH                 => $width ,
            Schema::HEIGHT                => $height ,
            Schema::CONTENT_URL           => $contentUrl ,
            Schema::THUMBNAIL             => array_values( array_filter( $thumbnail , fn( array $copy ) :bool => $this->refusalOf( $link , $media , $rules , false , $copy[ Schema::NAME ] ) === null ) ) ,
            MediaShareLinkField::VIEWABLE => self::isViewable( $mimeType ) && $this->refusalOf( $link , $media , $rules , false , null ) === null ,
        ] ;
    }

    /**
     * Returns what is served of a link : its end, what it lets, and the folder or the media it opens.
     *
     * @param object $link   The link.
     * @param object $object Its object.
     * @param string $token  Its token.
     *
     * @return array<string,mixed>
     */
    private function record( object $link , object $object , string $token ) :array
    {
        $type  = self::text( $link , MediaShareLinkField::TYPE ) ;
        $media = $type === MediaShareObject::MEDIA ? $this->mediaIn( $link , $object , self::text( $link , MediaShareLinkField::OBJECT ) ) : null ;

        return
        [
            MediaShareLinkField::PASSWORD_REQUIRED => false ,
            MediaShareLinkField::CODE_REQUIRED     => false ,
            MediaShareLinkField::EXPIRES           => $link->{ MediaShareLinkField::EXPIRES } ?? null ,
            MediaShareLinkField::CAN_DOWNLOAD      => $this->links->canDownload( $link ) ,
            MediaShareLinkField::DOWNLOADS_LEFT    => $this->links->canDownload( $link ) ? MediaShareLinks::downloadsLeft( $link ) : null ,
            MediaShareLinkField::TYPE              => $type ,
            $type                                  => $type === MediaShareObject::FOLDER ? self::folderOf( $object ) : ( $media === null ? null : $this->mediaOf( $link , $media , $token ) ) ,
        ] ;
    }

    /**
     * Returns why a link does not give a file that way.
     *
     * @param object         $link     The link.
     * @param object         $media    The media.
     * @param Catalogue|null $rules    Its catalogue.
     * @param bool           $download Whether the file is asked for as a download.
     * @param mixed          $size     The copy asked for ; null for the file itself.
     *
     * @return string|null One of {@see MediaShareRefusal} ; null when it gives it.
     */
    private function refusalOf( object $link , object $media , ?Catalogue $rules , bool $download , mixed $size ) :?string
    {
        $mimeType = self::text( $media , Schema::ENCODING_FORMAT ) ;

        if ( !$this->links->canDownload( $link ) )
        {
            return $download || !self::isViewable( $mimeType ) ? MediaShareRefusal::VIEW_ONLY : null ;
        }

        if ( $download || MediaShareLinks::maxDownloads( $link ) === null )
        {
            return null ;
        }

        $small = $rules !== null
            && $size !== null
            && $rules->hasCopies()
            && mediaHasPixels( $mimeType )
            && ( count( $rules->sizes ) === 1 || $size !== mediaLargestSize( $rules , $media )?->name ) ;

        return $small ? null : MediaShareRefusal::DOWNLOAD_ONLY ;
    }

    /**
     * Reads a whole number of an address.
     *
     * @param mixed $value   The value.
     * @param int   $default What is returned when it is not one, or is under the least.
     * @param int   $least   The least it may be.
     *
     * @return int
     */
    private static function whole( mixed $value , int $default , int $least ) :int
    {
        return is_string( $value ) && ctype_digit( $value ) && (int) $value >= $least ? (int) $value : $default ;
    }
}
