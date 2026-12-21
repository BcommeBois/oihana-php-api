<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use LogicException ;
use ReflectionException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\traits\MediaFileTrait ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaShareLinkAttempts ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShareRights ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\Storages ;
use oihana\api\middlewares\ConditionalRequest ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\controllers\Controller ;
use oihana\enums\Char ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;
use oihana\files\enums\FileMimeType ;
use oihana\files\exceptions\FileException ;
use oihana\middleware\enums\ReferrerPolicy ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaFolderCondition ;
use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaThumbnail ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\strings\key ;

/**
 * What a visitor without an account reads with a share link ({@see MediaShareLinks}). No route here asks for a token of
 * identity : the token of the link, in the address, is the only key — and its password, when it has one.
 *
 * - {@see get()} reads what the link opens — `GET /links/{token}` —, or says that a password is asked for ;
 * - {@see open()} takes the password — `POST /links/{token}/open` — and gives a pass ;
 * - {@see list()} reads what the folder holds, by pages — `GET /links/{token}/medias?folder=` ;
 * - {@see content()} reads a file — `GET /links/{token}/medias/{id}/content?size=&download=1`.
 *
 * The pass goes in the header {@see self::PASS_HEADER} of the calls that follow. Without it, a link with a password
 * answers `401` on {@see list()} and {@see content()}.
 *
 * **One refusal**, `404`, for a link unknown, removed, ended or paused : nothing tells which, nor that it ever was. The
 * link is read again on every call : what is removed opens nothing at once, and the files ask to be checked again
 * (`private, no-cache`).
 *
 * **What is served** holds what the page of the visitor shows, and nothing more : a name, a type, a size, dimensions, the
 * copies of an image, the end of the link. Never the catalogue, the author, an account, the keywords, the place of a
 * photo, nor the path above the folder shared.
 *
 * **An image is read through its copies**, whose original may tell the place and the camera of the shot : without a size,
 * the largest one. A catalogue that makes no copies gives its original, as it does for a document.
 *
 * What lies in a closed folder, in the trash, or outside the folder shared is not there : `404`.
 *
 * ```php
 * new MediaSharePublicController
 * (
 *     $container ,
 *     [
 *         MediaSharePublicController::ATTEMPTS   => MediaShareLinkAttempts::class ,
 *         MediaSharePublicController::CATALOGUES => Catalogues::class ,
 *         MediaSharePublicController::COPIER     => MediaCopier::class ,
 *         MediaSharePublicController::FOLDERS    => 'medias:folders' ,
 *         MediaSharePublicController::LINKS      => MediaShareLinks::class ,
 *         MediaSharePublicController::MEDIAS     => 'medias' ,
 *         MediaSharePublicController::STORAGES   => Storages::class ,
 *         MediaSharePublicController::URL        => 'https://api.example.org/links' ,
 *     ]
 * ) ;
 * ```
 *
 * The models of the media and of the folders must let their `name` and their `_key` be sorted.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaSharePublicController extends Controller
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a controller, and those of this class.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If an option is missing : without the counter of the attempts, a password could
     *                                  be tried without end.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $attempts   = resolveDependency( $init[ self::ATTEMPTS   ] ?? null , $container ) ;
        $catalogues = resolveDependency( $init[ self::CATALOGUES ] ?? null , $container ) ;
        $copier     = resolveDependency( $init[ self::COPIER     ] ?? null , $container ) ;
        $folders    = resolveDependency( $init[ self::FOLDERS    ] ?? null , $container ) ;
        $links      = resolveDependency( $init[ self::LINKS      ] ?? null , $container ) ;
        $medias     = resolveDependency( $init[ self::MEDIAS     ] ?? null , $container ) ;
        $storages   = resolveDependency( $init[ self::STORAGES   ] ?? null , $container ) ;
        $url        = $init[ self::URL ] ?? null ;

        if ( !$attempts instanceof MediaShareLinkAttempts || !$catalogues instanceof Catalogues || !$links instanceof MediaShareLinks )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the links, the counter of the attempts and the register of the catalogues.' ) ;
        }

        if ( !$copier instanceof MediaCopier || !$storages instanceof Storages )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the storages and the copier.' ) ;
        }

        if ( !$medias instanceof CountModel || !$medias instanceof GetModel || !$medias instanceof ListModel || !$folders instanceof GetModel || !$folders instanceof ListModel )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the models of the media and of the folders.' ) ;
        }

        if ( !is_string( $url ) || $url === Char::EMPTY )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the address of its routes.' ) ;
        }

        $this->attempts   = $attempts ;
        $this->catalogues = $catalogues ;
        $this->copier     = $copier ;
        $this->folders    = $folders ;
        $this->links      = $links ;
        $this->medias     = $medias ;
        $this->storages   = $storages ;
        $this->url        = rtrim( $url , Char::SLASH ) ;
    }

    use MediaFileTrait ;

    /**
     * The option of the counter of the attempts : a {@see MediaShareLinkAttempts} instance, or its service in the container.
     */
    public const string ATTEMPTS = 'attempts' ;

    /**
     * The bind variable of the folder read.
     */
    public const string BIND_FOLDER = 'mediaSharePublicFolder' ;

    /**
     * The bind variable of the nature of the media read.
     */
    public const string BIND_NATURE = 'mediaSharePublicNature' ;

    /**
     * The bind variable of the folders of a path.
     */
    public const string BIND_PATH = 'mediaSharePublicPath' ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The method that reads a file ({@see content()}), for a route.
     */
    public const string CONTENT = 'content' ;

    /**
     * The option of the copier : a {@see MediaCopier} instance, or its service in the container.
     */
    public const string COPIER = 'copier' ;

    /**
     * The parameter of the address that has the browser save a file.
     */
    public const string DOWNLOAD = 'download' ;

    /**
     * The fields read of a folder ; `ancestors` and `closedIn` are never served.
     */
    public const array FOLDER_FIELDS =
    [
        Schema::_KEY         => Filter::DEFAULT ,
        Schema::NAME         => Filter::DEFAULT ,
        MediaProp::ANCESTORS => Filter::DEFAULT ,
        MediaProp::CLOSED_IN => Filter::DEFAULT ,
    ] ;

    /**
     * The option of the model of the folders : a {@see GetModel} that is a {@see ListModel} too, or its service.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * The option of the links : a {@see MediaShareLinks} instance, or its service in the container.
     */
    public const string LINKS = 'links' ;

    /**
     * The media of a page when none is asked for.
     */
    public const int LIMIT = 50 ;

    /**
     * The most media of a page.
     */
    public const int MAX_LIMIT = 100 ;

    /**
     * The fields read of a media ; {@see mediaOf()} says which are served.
     */
    public const array MEDIA_FIELDS =
    [
        Schema::_KEY            => Filter::DEFAULT  ,
        Schema::CONTENT_SIZE    => Filter::DEFAULT  ,
        Schema::ENCODING_FORMAT => Filter::DEFAULT  ,
        Schema::HEIGHT          => Filter::DEFAULT  ,
        Schema::NAME            => Filter::DEFAULT  ,
        Schema::SHA256          => Filter::DEFAULT  ,
        Schema::WIDTH           => Filter::DEFAULT  ,
        MediaProp::ANCESTORS    => Filter::DEFAULT  ,
        MediaProp::CATALOGUE    => Filter::DEFAULT  ,
        MediaProp::CLOSED_IN    => Filter::DEFAULT  ,
        MediaProp::NATURE       => Filter::DEFAULT  ,
        MediaProp::STORAGE      => Filter::DEFAULT  ,
        MediaProp::TRASHED      => Filter::DATETIME ,
    ] ;

    /**
     * The option of the model of the media : a {@see CountModel}, {@see GetModel} and {@see ListModel}, or its service.
     */
    public const string MEDIAS = 'medias' ;

    /**
     * The value of `X-Robots-Tag` : no answer to a link is kept by a search engine.
     */
    public const string NO_INDEX = 'noindex, nofollow' ;

    /**
     * The method that takes a password ({@see open()}), for a route.
     */
    public const string OPEN = 'open' ;

    /**
     * The header of the pass a password gave.
     */
    public const string PASS_HEADER = 'X-Share-Pass' ;

    /**
     * The header that keeps the search engines away.
     */
    public const string ROBOTS_HEADER = 'X-Robots-Tag' ;

    /**
     * The order of what a folder holds : by name, the key next so that no page repeats a media.
     */
    public const string SORT = Schema::NAME . Char::COMMA . Schema::_KEY ;

    /**
     * The option of the storages : a {@see Storages} instance, or its service in the container.
     */
    public const string STORAGES = 'storages' ;

    /**
     * The option of the absolute address of these routes, before the token.
     */
    public const string URL = 'url' ;

    /**
     * The counter of the attempts.
     */
    protected MediaShareLinkAttempts $attempts ;

    /**
     * The register of the catalogues.
     */
    protected Catalogues $catalogues ;

    /**
     * The model of the folders.
     */
    protected GetModel&ListModel $folders ;

    /**
     * The links.
     */
    protected MediaShareLinks $links ;

    /**
     * The model of the media.
     */
    protected CountModel&GetModel&ListModel $medias ;

    /**
     * The absolute address of these routes, before the token.
     */
    protected string $url ;

    /**
     * Reads a file : `GET /links/{token}/medias/{id}/content`.
     *
     * - `size` names a copy of an image ; without it, the largest one, or the original of a catalogue that makes none ;
     * - `download=1` has the browser save the file, and counts a download. A drawing (SVG) is always saved : opened, it
     *   could run what it holds.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`, and `id`, the key of the media.
     *
     * @return mixed The file, or the answer of a refusal ; null without a response.
     *
     * @throws FileException  When the file cannot be read.
     * @throws LogicException When the controller has no storages or no copier.
     */
    public function content( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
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

        [ $link ] = $visit ;

        if ( !$this->passes( $request , $link ) )
        {
            return $this->locked( $request , $response ) ;
        }

        $media = $this->mediaIn( $link , self::argument( $args , Arango::ID ) ) ;

        if ( $media === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $query      = $request?->getQueryParams() ?? [] ;
        $rules      = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $mimeType   = self::text( $media , Schema::ENCODING_FORMAT ) ;
        $download   = ( $query[ self::DOWNLOAD ] ?? null ) === '1' ;
        $attachment = $download || $mimeType === FileMimeType::SVG ;
        $size       = $query[ MediaQuery::SIZE ] ?? null ;

        if ( $size === null && $rules !== null && $rules->hasCopies() && mediaHasPixels( $mimeType ) )
        {
            $size = self::largest( $rules , $media )?->name ;
        }

        $storages = $this->storages ?? throw new LogicException( 'A file is read with the storages.' ) ;

        $file = $size === null
              ? $this->original( $request , $response , $storages , $media , ConditionalRequest::CACHE_CONTROL_READ , $attachment )
              : $this->copy( $request , $response , $rules , $media , $size , ConditionalRequest::CACHE_CONTROL_READ , $attachment ) ;

        if ( $download && $file instanceof Response && self::starts( $file ) )
        {
            $this->links->downloaded( $link ) ;
        }

        return $file ;
    }

    /**
     * Reads what a link opens : `GET /links/{token}`. Counts an opening, unless a password is asked for.
     *
     * ```json
     * { "passwordRequired" : true }
     * ```
     * ```json
     * { "passwordRequired" : false , "expires" : "2027-01-20T09:12:00Z" , "type" : "folder" , "folder" : { "_key" : "200" , "name" : "Decks" } }
     * ```
     *
     * A link to a file gives `media` instead of `folder`. A link with a password, read with its pass, says
     * `passwordRequired` false : nothing more is asked for.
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
            return $this->success( $request , $response , [ MediaShareLinkField::PASSWORD_REQUIRED => true ] ) ;
        }

        if ( !MediaShareLinks::isLocked( $link ) )
        {
            $this->links->opened( $link ) ;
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
            return $this->locked( $request , $response ) ;
        }

        $query  = $request?->getQueryParams() ?? [] ;
        $shared = self::text( $object , Schema::_KEY ) ;
        $asked  = $query[ MediaShareLinkField::FOLDER ] ?? $shared ;
        $folder = is_string( $asked ) && self::text( $link , MediaShareLinkField::TYPE ) === MediaShareObject::FOLDER ? $this->folderIn( $shared , $asked ) : null ;

        if ( $folder === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $limit  = min( self::MAX_LIMIT , self::whole( $query[ Output::LIMIT ] ?? null , self::LIMIT , 1 ) ) ;
        $offset = self::whole( $query[ Output::OFFSET ] ?? null , 0 , 0 ) ;
        $key    = self::text( $folder , Schema::_KEY ) ;
        $binds  = [] ;
        $init   =
        [
            Arango::CONDITIONS =>
            [
                mediaFolderCondition( $key , $binds , self::BIND_FOLDER ) ,
                mediaTrashCondition() ,
                equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , AQL::NULL ) ,
                equal( key( MediaProp::NATURE    , AQL::DOC ) , aqlBind( MediaNature::HOSTED , $binds , self::BIND_NATURE ) ) ,
            ] ,
            Arango::BINDS => $binds ,
        ] ;

        $medias = [] ;

        foreach ( $this->medias->list( [ ...$init , Arango::LIMIT => $limit , Arango::OFFSET => $offset , Arango::QUERY_FIELDS => self::MEDIA_FIELDS , Arango::SORT => self::SORT ] ) as $media )
        {
            if ( is_object( $media ) )
            {
                $medias[] = $this->mediaOf( $media , $token ) ;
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
                    MediaShareLinkField::FOLDER  => [ ...self::folderOf( $folder ) , MediaShareLinkField::PATH => $this->pathOf( $shared , $folder ) ] ,
                    MediaShareLinkField::FOLDERS => $this->foldersOf( $key ) ,
                ] ,
            ]
        ) ;
    }

    /**
     * Takes the password of a link : `POST /links/{token}/open`, a JSON body. Counts an opening.
     *
     * ```json
     * { "password" : "oak-and-pine" }
     * ```
     *
     * The answer is what {@see get()} serves, with `pass` : the proof to send in {@see self::PASS_HEADER}, good until
     * the password, the address or the link changes — a few hours at most ({@see MediaShareLinkSigner}).
     *
     * A wrong password answers `401`, one that is no text `422`. After too many wrong ones on the same link, wherever they
     * come from, `429` with `Retry-After` — the password is not even read ({@see MediaShareLinkAttempts}). A link without
     * a password is opened by any.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`.
     *
     * @return mixed The response, or the record without a response.
     */
    public function open( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        $response = $response === null ? null : self::guarded( $response ) ;
        $token    = self::argument( $args , MediaShareLinkField::TOKEN ) ;
        $visit    = $this->links->visit( $token ) ;

        if ( $visit === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        [ $link , $object ] = $visit ;

        if ( MediaShareLinks::isLocked( $link ) )
        {
            $body     = $request?->getParsedBody() ;
            $password = is_array( $body ) ? ( $body[ MediaShareLinkField::PASSWORD ] ?? null ) : null ;
            $key      = self::text( $link , Schema::_KEY ) ;

            if ( !is_string( $password ) || $password === Char::EMPTY )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'The link is opened with its password.' ) ;
            }

            if ( !$this->attempts->take( $key ) )
            {
                return $this->fail
                (
                    $request ,
                    $response?->withHeader( HttpHeader::RETRY_AFTER , (string) $this->attempts->retryAfter() ) ,
                    HttpStatusCode::TOO_MANY_REQUESTS ,
                    'Too many wrong passwords on this link : try again later.'
                ) ;
            }

            if ( !$this->links->unlocks( $link , $password ) )
            {
                return $this->locked( $request , $response ) ;
            }

            $this->attempts->giveBack( $key ) ;
        }

        $this->links->opened( $link ) ;

        return $this->success
        (
            $request ,
            $response ,
            [ ...$this->record( $link , $object , $token ) , MediaShareLinkField::PASS => $this->links->pass( $link ) ]
        ) ;
    }

    /**
     * Reads an argument of a route.
     *
     * @param array<string,mixed> $args The arguments.
     * @param string              $name The name of the argument.
     *
     * @return string Empty when it is missing.
     */
    private static function argument( array $args , string $name ) :string
    {
        $value = $args[ $name ] ?? null ;

        return is_string( $value ) ? $value : Char::EMPTY ;
    }

    /**
     * Returns a folder a link opens : the folder shared, or one under it, out of any closed folder.
     *
     * @param string $shared The key of the folder shared.
     * @param string $key    The key of the folder asked for.
     *
     * @return object|null Null when it is not there.
     */
    private function folderIn( string $shared , string $key ) :?object
    {
        $folder = $key === Char::EMPTY ? null : $this->folders->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::FOLDER_FIELDS ,
            Arango::VALUE        => $key ,
        ]) ;

        return is_object( $folder ) && self::isOpen( $folder ) && ( $key === $shared || self::isUnder( $folder , $shared ) ) ? $folder : null ;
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
     * Returns the folders a folder holds, by name, the closed ones left out.
     *
     * @param string $key The key of the folder.
     *
     * @return list<array<string,mixed>>
     *
     * @throws BindException
     */
    private function foldersOf( string $key ) :array
    {
        $binds      = [] ;
        $conditions =
        [
            mediaFolderCondition( $key , $binds , self::BIND_FOLDER ) ,
            equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , AQL::NULL ) ,
        ] ;

        $folders = $this->folders->list
        ([
            Arango::BINDS        => $binds ,
            Arango::CONDITIONS   => $conditions ,
            Arango::QUERY_FIELDS => self::FOLDER_FIELDS ,
            Arango::SORT         => self::SORT ,
        ]) ;

        return array_map( self::folderOf( ... ) , array_values( array_filter( $folders , is_object( ... ) ) ) ) ;
    }

    /**
     * Sets the headers of every answer to a visitor : no search engine keeps it, no other site is told its address.
     *
     * @param Response $response The response.
     *
     * @return Response
     */
    private static function guarded( Response $response ) :Response
    {
        return $response->withHeader( self::ROBOTS_HEADER         , self::NO_INDEX )
                        ->withHeader( HttpHeader::REFERRER_POLICY , ReferrerPolicy::NO_REFERRER )
                        ->withHeader( HttpHeader::CACHE_CONTROL   , ConditionalRequest::CACHE_CONTROL_READ ) ;
    }

    /**
     * Whether a document lies in no closed folder.
     *
     * @param object $document The document.
     *
     * @return bool
     */
    private static function isOpen( object $document ) :bool
    {
        return MediaShareRights::keyOf( $document->{ MediaProp::CLOSED_IN } ?? null ) === Char::EMPTY ;
    }

    /**
     * Whether a document lies in a folder, at any depth.
     *
     * @param object $document The document.
     * @param string $folder   The key of the folder.
     *
     * @return bool
     */
    private static function isUnder( object $document , string $folder ) :bool
    {
        $ancestors = $document->{ MediaProp::ANCESTORS } ?? null ;

        return is_array( $ancestors ) && in_array( $folder , $ancestors , true ) ;
    }

    /**
     * Returns the largest copy of an image : by the dimensions it has, or by the width of the size without them.
     *
     * @param Catalogue $rules The catalogue of the image.
     * @param object    $media The image.
     *
     * @return MediaSize|null Null for a catalogue without sizes.
     */
    private static function largest( Catalogue $rules , object $media ) :?MediaSize
    {
        $width   = $media->{ Schema::WIDTH  } ?? null ;
        $height  = $media->{ Schema::HEIGHT } ?? null ;
        $known   = is_int( $width ) && is_int( $height ) && $width > 0 && $height > 0 ;
        $largest = null ;
        $most    = 0 ;

        foreach ( $rules->sizes as $size )
        {
            $area = $known ? array_product( $size->dimensions( $width , $height ) ) : $size->width ;

            if ( $area > $most )
            {
                $largest = $size ;
                $most    = $area ;
            }
        }

        return $largest ;
    }

    /**
     * Answers that the password is asked for : none was given, it was wrong, or its pass does not hold any longer.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     *
     * @return mixed
     */
    private function locked( ?Request $request , ?Response $response ) :mixed
    {
        return $this->fail
        (
            $request ,
            $response ,
            HttpStatusCode::UNAUTHORIZED ,
            'The link is opened with its password.' ,
            [ Output::REASON => MediaShareLinkField::PASSWORD ]
        ) ;
    }

    /**
     * Returns a media a link opens : the one shared, or one that lies in the folder shared, at any depth ; hosted here,
     * out of the trash and of any closed folder.
     *
     * @param object $link The link.
     * @param string $key  The key of the media.
     *
     * @return object|null Null when it is not there.
     */
    private function mediaIn( object $link , string $key ) :?object
    {
        $media = $key === Char::EMPTY ? null : $this->medias->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::MEDIA_FIELDS ,
            Arango::VALUE        => $key ,
        ]) ;

        if ( !is_object( $media ) || !self::isOpen( $media ) || ( $media->{ MediaProp::TRASHED } ?? null ) !== null || self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED )
        {
            return null ;
        }

        $object = self::text( $link , MediaShareLinkField::OBJECT ) ;
        $covers = self::text( $link , MediaShareLinkField::TYPE ) === MediaShareObject::MEDIA ? $key === $object : self::isUnder( $media , $object ) ;

        return $covers ? $media : null ;
    }

    /**
     * Returns what is served of a media.
     *
     * @param object $media The media, with the fields of {@see self::MEDIA_FIELDS}.
     * @param string $token The token of the link, for the addresses.
     *
     * @return array<string,mixed>
     */
    private function mediaOf( object $media , string $token ) :array
    {
        $contentUrl = implode( Char::SLASH , [ $this->url , $token , self::MEDIAS , rawurlencode( self::text( $media , Schema::_KEY ) ) , self::CONTENT ] ) ;
        $mimeType   = self::text( $media , Schema::ENCODING_FORMAT ) ;
        $rules      = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $width      = $media->{ Schema::WIDTH  } ?? null ;
        $height     = $media->{ Schema::HEIGHT } ?? null ;
        $pictured   = $rules !== null && mediaHasPixels( $mimeType ) && is_int( $width ) && is_int( $height ) && $width > 0 && $height > 0 ;

        return
        [
            Schema::_KEY            => $media->{ Schema::_KEY         } ?? null ,
            Schema::NAME            => $media->{ Schema::NAME         } ?? null ,
            Schema::ENCODING_FORMAT => $mimeType ,
            Schema::CONTENT_SIZE    => $media->{ Schema::CONTENT_SIZE } ?? null ,
            Schema::WIDTH           => $width ,
            Schema::HEIGHT          => $height ,
            Schema::CONTENT_URL     => $contentUrl ,
            Schema::THUMBNAIL       => $pictured ? mediaThumbnail( $rules , $contentUrl , $width , $height , self::text( $media , Schema::SHA256 ) ) : [] ,
        ] ;
    }

    /**
     * Whether a request reads a link : it asks for no password, or the header holds its pass.
     *
     * @param Request|null $request The request.
     * @param object       $link    The link.
     *
     * @return bool
     */
    private function passes( ?Request $request , object $link ) :bool
    {
        return $this->links->passes( $link , $request?->getHeaderLine( self::PASS_HEADER ) ) ;
    }

    /**
     * Returns the folders from the one shared down to a folder, both in it.
     *
     * @param string $shared The key of the folder shared.
     * @param object $folder The folder.
     *
     * @return list<array<string,mixed>>
     *
     * @throws BindException
     */
    private function pathOf( string $shared , object $folder ) :array
    {
        $ancestors = $folder->{ MediaProp::ANCESTORS } ?? null ;
        $ancestors = is_array( $ancestors ) ? array_values( $ancestors ) : [] ;
        $start     = array_search( $shared , $ancestors , true ) ;

        if ( $start === false )
        {
            return [ self::folderOf( $folder ) ] ;
        }

        $keys  = array_slice( $ancestors , $start ) ;
        $binds = [] ;
        $names = [] ;
        $found = $this->folders->list
        ([
            Arango::CONDITIONS   => [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND_PATH ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FOLDER_FIELDS ,
        ]) ;

        foreach ( $found as $ancestor )
        {
            if ( is_object( $ancestor ) )
            {
                $names[ self::text( $ancestor , Schema::_KEY ) ] = self::folderOf( $ancestor ) ;
            }
        }

        $path = [] ;

        foreach ( $keys as $key )
        {
            if ( is_string( $key ) && isset( $names[ $key ] ) )
            {
                $path[] = $names[ $key ] ;
            }
        }

        return [ ...$path , self::folderOf( $folder ) ] ;
    }

    /**
     * Returns what is served of a link : its end, and the folder or the media it opens.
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
        $media = $type === MediaShareObject::MEDIA ? $this->mediaIn( $link , self::text( $link , MediaShareLinkField::OBJECT ) ) : null ;

        return
        [
            MediaShareLinkField::PASSWORD_REQUIRED => false ,
            MediaShareLinkField::EXPIRES           => $link->{ MediaShareLinkField::EXPIRES } ?? null ,
            MediaShareLinkField::TYPE              => $type ,
            $type                                  => $type === MediaShareObject::FOLDER ? self::folderOf( $object ) : ( $media === null ? null : $this->mediaOf( $media , $token ) ) ,
        ] ;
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
