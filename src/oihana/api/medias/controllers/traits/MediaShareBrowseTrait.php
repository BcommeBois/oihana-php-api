<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\api\medias\enums\MediaSort ;
use oihana\api\medias\MediaArchiver ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaFacts ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaTypes ;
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
use function oihana\api\medias\helpers\mediaPicture ;
use function oihana\api\medias\helpers\mediaSubtitles ;
use function oihana\api\medias\helpers\mediaThumbnail ;
use function oihana\masking\maskEmailPartially ;

/**
 * What a share link shows : {@see get()}, `GET /links/{token}` — the link, and the folder or the media it opens — and
 * {@see list()}, `GET /links/{token}/medias?folder=` — what a folder holds, by pages, or what a search finds under it.
 * Only what the page of the visitor shows is served.
 *
 * The class that uses it uses {@see MediaSearchTrait}, {@see MediaShareTreeTrait}, whose folders and media it reads, and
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
     *     "role"             : "view" ,
     *     "canDownload"      : true ,
     *     "downloadsLeft"    : null ,
     *     "additionalType"   : "folder" ,
     *     "folder"           : { "_key" : "200" , "name" : "Decks" }
     * }
     * ```
     *
     * A link to a file gives `media` instead of `folder`. A link read with its pass says `passwordRequired` and
     * `codeRequired` false : nothing more is asked for.
     *
     * A link that takes files shows none, and says what may be sent :
     *
     * ```json
     * {
     *     "passwordRequired" : false ,
     *     "codeRequired"     : false ,
     *     "expires"          : "2027-01-20T09:12:00Z" ,
     *     "role"             : "deposit" ,
     *     "additionalType"   : "folder" ,
     *     "folder"           : { "_key" : "200" , "name" : "Decks" } ,
     *     "mimeTypes"        : [ "image/*" , "application/pdf" ] ,
     *     "maxBytes"         : 20971520 ,
     *     "filesLeft"        : 188 ,
     *     "bytesLeft"        : 2097152000
     * }
     * ```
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
        $visit    = $this->visited( $request , $response , $args , $refusal ) ;

        if ( $visit === null )
        {
            return $refusal ;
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
     * The media come by pages : `limit` ({@see self::LIMIT} by default, {@see self::MAX_LIMIT} at most) and `offset`. They
     * come by name, or in the order `sort` asks, one of {@see MediaSort}, reversed after a `-`. The answer gives the folders
     * the folder holds too, `folders`, and `folder` : its key, its name and `path`, the folders from the one shared down to
     * it. A link to a file has no such page : `404`.
     *
     * `search` finds the media by their **name**, in the folder and in those under it, and ranks them by relevance ; each one
     * says then the `folder` it lies in, its key and its name. `folders` and `archive` stay those of the folder. The other
     * texts of a record are not searched : a visitor holds no right, and the model is told so.
     *
     * A `search` too long ({@see self::SEARCH_MAX_LENGTH}), or an unknown `sort`, answers `422`, with its name as `reason`.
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
        $visit    = $this->entered( $request , $response , $args , $refusal ) ;

        if ( $visit === null )
        {
            return $refusal ;
        }

        [ $link , $object ] = $visit ;

        $folder = $this->folderAsked( $request , $link , $object ) ;

        if ( $folder === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $query  = $request?->getQueryParams() ?? [] ;
        $search = self::asked( $query , MediaQuery::SEARCH ) ;
        $sort   = self::asked( $query , MediaQuery::SORT   ) ;

        if ( $search !== null && !self::isSearch( $search ) )
        {
            return $this->refuseSearch( $request , $response ) ;
        }

        if ( $sort !== null && !self::isSort( $sort ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The media are not sorted that way.' , [ Output::REASON => MediaQuery::SORT ] ) ;
        }

        $limit  = min( self::MAX_LIMIT , self::whole( $query[ Output::LIMIT ] ?? null , self::LIMIT , 1 ) ) ;
        $offset = self::whole( $query[ Output::OFFSET ] ?? null , 0 , 0 ) ;
        $key    = self::text( $folder , Schema::_KEY ) ;
        $binds  = [] ;
        $init   =
        [
            // 🚨 Without it the model searches the fields that ask for a right, as if the visitor held it.
            Arango::AUTHORIZER => static fn() :bool => false ,
            Arango::CONDITIONS =>
            [
                $search === null ? mediaFolderCondition( $key , $binds , self::BIND_FOLDER ) : self::under( $key , $binds ) ,
                ...self::readable( $folder , $binds ) ,
            ] ,
            Arango::BINDS  => $binds ,
            Arango::SEARCH => $search ,
        ] ;

        $found = $this->medias->list
        ([
            ...$init ,
            Arango::LIMIT        => $limit ,
            Arango::OFFSET       => $offset ,
            Arango::QUERY_FIELDS => self::SHOWN_FIELDS ,
            Arango::SORT         => self::orderOf( $search , $sort ) ,
        ]) ;

        $found   = array_filter( $found , is_object( ... ) ) ;
        $folders = $search === null ? [] : $this->foldersNamed( array_map( static fn( object $media ) :string => self::text( $media , Schema::IS_PART_OF ) , $found ) ) ;
        $medias  = [] ;

        foreach ( $found as $media )
        {
            $medias[] =
            [
                ...$this->mediaOf( $link , $media , $token ) ,
                ...( $search === null ? [] : [ MediaShareLinkField::FOLDER => $folders[ self::text( $media , Schema::IS_PART_OF ) ] ?? null ] ) ,
            ] ;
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
     * Returns what a query asks under a name.
     *
     * @param array<array-key,mixed> $query The query of the request.
     * @param string                 $name  The name of the parameter.
     *
     * @return mixed Null when it is missing, or an empty text.
     */
    private static function asked( array $query , string $name ) :mixed
    {
        $value = $query[ $name ] ?? null ;

        return is_string( $value ) && trim( $value ) === Char::EMPTY ? null : $value ;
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

        return is_string( $asked ) && self::text( $link , Schema::ADDITIONAL_TYPE ) === MediaShareObject::FOLDER ? $this->folderIn( $object , $asked ) : null ;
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
     * Whether a visitor may sort the media that way : one of {@see MediaSort}, after a `-` or not.
     *
     * @param mixed $sort The sort.
     *
     * @return bool
     */
    private static function isSort( mixed $sort ) :bool
    {
        return is_string( $sort ) && MediaSort::includes( str_starts_with( $sort , Char::HYPHEN ) ? substr( $sort , 1 ) : $sort , true ) ;
    }

    /**
     * Whether the page of a visitor shows a type of file. A text is : the page reads it and shows it itself, though a
     * browser saves it. A drawing (SVG) is always saved.
     *
     * @param string $mimeType The MIME type.
     *
     * @return bool
     */
    private static function isViewable( string $mimeType ) :bool
    {
        return in_array( $mimeType , MediaTypes::TEXTS , true ) || ( $mimeType !== FileMimeType::SVG && mediaIsShown( $mimeType ) ) ;
    }

    /**
     * Returns what is served of a media. `viewable` says whether the page shows the file by its `contentUrl` ; the copies are
     * those the link lets see. `contentSize` is the size of what {@see content()} sends : for an image that goes as its
     * largest copy, the bytes of this copy in the first format of its catalogue once it is made, null before
     * ({@see MediaCopier::bytesOf()}) ; never the size of an original that is not sent.
     *
     * `duration`, `numberOfPages` and `peaks` are what the sender told of the file ({@see MediaFacts}), null when nothing is
     * known. The waveform is only served with a file the page plays ; so are the `subtitles` of a video
     * ({@see mediaSubtitles()}), an empty list without any.
     *
     * @param object $link  The link.
     * @param object $media The media, with the fields of {@see self::SHOWN_FIELDS}.
     * @param string $token The token of the link, for the addresses.
     *
     * @return array<string,mixed>
     */
    private function mediaOf( object $link , object $media , string $token ) :array
    {
        $contentUrl = implode( Char::SLASH , [ $this->url , $token , self::MEDIAS , rawurlencode( self::text( $media , Schema::_KEY ) ) , self::CONTENT ] ) ;
        $mimeType   = self::text( $media , Schema::ENCODING_FORMAT ) ;
        $rules      = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $picture    = mediaPicture( $media ) ;
        $thumbnail  = $rules !== null && $picture?->width > 0 && $picture->height > 0 ? mediaThumbnail( $rules , $contentUrl , $picture->width , $picture->height , $picture->sha256 ) : [] ;
        $largest    = $rules !== null && $rules->hasCopies() && mediaHasPixels( $mimeType ) ? mediaLargestSize( $rules , $media ) : null ;
        $size       = $rules === null || $largest === null
                    ? $media->{ Schema::CONTENT_SIZE } ?? null
                    : $this->copier?->bytesOf( $rules , self::text( $media , MediaProp::STORAGE ) , self::text( $media , Schema::SHA256 ) , $mimeType , $largest->name ) ;
        $viewable   = self::isViewable( $mimeType ) && $this->refusalOf( $link , $media , $rules , false , null ) === null ;

        return
        [
            Schema::_KEY                  => $media->{ Schema::_KEY            } ?? null ,
            Schema::NAME                  => $media->{ Schema::NAME            } ?? null ,
            Schema::ADDITIONAL_TYPE       => $media->{ Schema::ADDITIONAL_TYPE } ?? null ,
            Schema::ENCODING_FORMAT       => $mimeType ,
            Schema::CONTENT_SIZE          => $size ,
            Schema::WIDTH                 => $media->{ Schema::WIDTH           } ?? null ,
            Schema::HEIGHT                => $media->{ Schema::HEIGHT          } ?? null ,
            Schema::DURATION              => $media->{ Schema::DURATION        } ?? null ,
            Schema::NUMBER_OF_PAGES       => $media->{ Schema::NUMBER_OF_PAGES } ?? null ,
            MediaProp::PEAKS              => $viewable ? $media->{ MediaProp::PEAKS } ?? null : null ,
            Schema::CONTENT_URL           => $contentUrl ,
            MediaProp::SUBTITLES          => $viewable ? mediaSubtitles( $media , $contentUrl ) : [] ,
            Schema::THUMBNAIL             => array_values( array_filter( $thumbnail , fn( array $copy ) :bool => $this->refusalOf( $link , $media , $rules , false , $copy[ Schema::NAME ] ) === null ) ) ,
            MediaShareLinkField::VIEWABLE => $viewable ,
        ] ;
    }

    /**
     * Returns the order of the media : the one asked, the key next so that no page repeats a media ; the relevance for a
     * search that asks none ; else the name.
     *
     * @param mixed $search What is searched ; null for nothing.
     * @param mixed $sort   The sort asked ; null for none.
     *
     * @return string|null Null for the relevance, which the model gives a search without a sort.
     */
    private static function orderOf( mixed $search , mixed $sort ) :?string
    {
        return match ( true )
        {
            is_string( $sort ) => $sort . Char::COMMA . Schema::_KEY ,
            $search !== null   => null ,
            default            => self::SORT ,
        } ;
    }

    /**
     * Returns what is served of a link : its end, what it lets, and the folder or the media it opens — or, for one that takes
     * files, what may be sent.
     *
     * @param object $link   The link.
     * @param object $object Its object.
     * @param string $token  Its token.
     *
     * @return array<string,mixed>
     */
    private function record( object $link , object $object , string $token ) :array
    {
        $type  = self::text( $link , Schema::ADDITIONAL_TYPE ) ;

        if ( MediaShareLinks::isDeposit( $link ) )
        {
            return
            [
                MediaShareLinkField::PASSWORD_REQUIRED => false ,
                MediaShareLinkField::CODE_REQUIRED     => false ,
                MediaShareLinkField::EXPIRES           => $link->{ MediaShareLinkField::EXPIRES } ?? null ,
                MediaShareLinkField::ROLE              => MediaShareRole::DEPOSIT ,
                Schema::ADDITIONAL_TYPE                => $type ,
                MediaShareLinkField::FOLDER            => self::folderOf( $object ) ,
                MediaShareLinkField::MIME_TYPES        => $this->catalogues->get( self::text( $link , MediaProp::CATALOGUE ) )->mimeTypes ?? [] ,
                MediaShareLinkField::MAX_BYTES         => $this->links->depositMaxBytes( $link ) ,
                MediaShareLinkField::FILES_LEFT        => MediaShareLinks::filesLeft( $link ) ,
                MediaShareLinkField::BYTES_LEFT        => MediaShareLinks::bytesLeft( $link ) ,
            ] ;
        }

        $media = $type === MediaShareObject::MEDIA ? $this->mediaIn( $link , $object , self::text( $link , MediaShareLinkField::OBJECT ) , self::SHOWN_FIELDS ) : null ;

        return
        [
            MediaShareLinkField::PASSWORD_REQUIRED => false ,
            MediaShareLinkField::CODE_REQUIRED     => false ,
            MediaShareLinkField::EXPIRES           => $link->{ MediaShareLinkField::EXPIRES } ?? null ,
            MediaShareLinkField::ROLE              => MediaShareRole::VIEW ,
            MediaShareLinkField::CAN_DOWNLOAD      => $this->links->canDownload( $link ) ,
            MediaShareLinkField::DOWNLOADS_LEFT    => $this->links->canDownload( $link ) ? MediaShareLinks::downloadsLeft( $link ) : null ,
            Schema::ADDITIONAL_TYPE                => $type ,
            $type                                  => $type === MediaShareObject::FOLDER ? self::folderOf( $object ) : ( $media === null ? null : $this->mediaOf( $link , $media , $token ) ) ,
        ] ;
    }

    /**
     * Returns why a link does not give a file that way.
     *
     * The copies made from the picture kept with a media ({@see mediaPicture()}) follow the rule of those of an image : a
     * link that lets see only gives them, even for a file its page does not show ; one that caps its downloads gives those
     * smaller than the largest.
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
        $picture = $rules?->hasCopies() === true && $size !== null ? mediaPicture( $media ) : null ;

        if ( !$this->links->canDownload( $link ) )
        {
            return $download || ( $picture === null && !self::isViewable( self::text( $media , Schema::ENCODING_FORMAT ) ) ) ? MediaShareRefusal::VIEW_ONLY : null ;
        }

        if ( $download || MediaShareLinks::maxDownloads( $link ) === null )
        {
            return null ;
        }

        $small = $rules !== null
            && $picture !== null
            && ( count( $rules->sizes ) === 1 || $size !== mediaLargestSize( $rules , $picture )?->name ) ;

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
