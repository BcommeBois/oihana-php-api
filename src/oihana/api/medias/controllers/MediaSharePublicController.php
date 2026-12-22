<?php

namespace oihana\api\medias\controllers ;

use Generator ;
use InvalidArgumentException ;
use LogicException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\http\GeneratorStream ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\traits\MediaFileTrait ;
use oihana\api\medias\enums\MediaArchiveField ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\exceptions\MediaShareCodesUnavailableException ;
use oihana\api\medias\MediaArchiver ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaShareEvents ;
use oihana\api\medias\MediaShareLinkAttempts ;
use oihana\api\medias\MediaShareLinkCodes ;
use oihana\api\medias\MediaShareLinkNotifier ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShareRights ;
use oihana\api\medias\Storages ;
use oihana\api\middlewares\ClientIp ;
use oihana\api\middlewares\ConditionalRequest ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Operator ;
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

use Random\RandomException ;

use function oihana\api\medias\helpers\mediaContentDisposition ;
use function oihana\api\medias\helpers\mediaFolderCondition ;
use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaIsShown ;
use function oihana\api\medias\helpers\mediaLargestSize ;
use function oihana\api\medias\helpers\mediaThumbnail ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\strings\key ;
use function oihana\masking\maskEmailPartially ;

/**
 * What a visitor without an account reads with a share link ({@see MediaShareLinks}). No route here asks for a token of
 * identity : the token of the link, in the address, is the only key — and its password, when it has one, or
 * the code sent to the recipient of a personal link.
 *
 * - {@see get()} reads what the link opens — `GET /links/{token}` —, or says that a password or a code is asked for ;
 * - {@see code()} sends a code to the recipient of a personal link — `POST /links/{token}/code` ;
 * - {@see open()} takes the password, or the code — `POST /links/{token}/open` — and gives a pass ;
 * - {@see list()} reads what the folder holds, by pages — `GET /links/{token}/medias?folder=` ;
 * - {@see content()} reads a file — `GET /links/{token}/medias/{id}/content?size=&download=1` ;
 * - {@see archive()} downloads the folder, or one under it, in a zip archive — `GET /links/{token}/archive?folder=`.
 *
 * The pass goes in the header {@see self::PASS_HEADER} of the calls that follow. Without it, a link with a password,
 * and a personal one, answer `401` on {@see list()}, {@see content()} and {@see archive()}.
 *
 * **One refusal**, `404`, for a link unknown, removed, ended, exhausted or paused : nothing tells which, nor that it ever
 * was. The link is read again on every call : what is removed opens nothing at once, and the files ask to be checked again
 * (`private, no-cache`).
 *
 * **What is served** holds what the page of the visitor shows, and nothing more : a name, a type, a size, dimensions, the
 * copies of an image, the end of the link. Never the catalogue, the author, an account, the keywords, the place of a
 * photo, nor the path above the folder shared.
 *
 * **An image is read through its copies**, whose original may tell the place and the camera of the shot : without a size,
 * the largest one. Its `contentSize` is the size of this copy once it is made, null before. A catalogue that makes no copies
 * gives its original, as it does for a document.
 *
 * **A link that lets see only** shows an image, a sound, a video or a PDF, and gives no file to save : `403`. Nothing keeps
 * a visitor from saving what the browser shows : it is a sign, not a lock.
 *
 * **A link that caps its downloads** gives a file as a download only, whole and counted before it is sent : `403` without
 * `download=1`, but for the smaller copies of an image.
 *
 * **A personal link** ({@see MediaShareLinks::recipientOf()}) asks for the options {@see self::CODES} and
 * {@see self::NOTIFIER} : without them, or when the cache does not answer, no code is sent nor checked, `503`.
 *
 * What lies in another closed folder than the one shared, in the trash, or outside the folder shared is not there : `404`.
 *
 * **The journal of the shares**, with the option {@see self::EVENTS} ({@see MediaShareEvents}), keeps a line for each
 * opening, download, archive, wrong password or code, code sent, and entry closed after too many tries — with the
 * address of the visitor ({@see ClientIp}). A journal that cannot be written stops nothing.
 *
 * ```php
 * new MediaSharePublicController
 * (
 *     $container ,
 *     [
 *         MediaSharePublicController::ARCHIVER   => MediaArchiver::class ,
 *         MediaSharePublicController::ATTEMPTS   => MediaShareLinkAttempts::class ,
 *         MediaSharePublicController::CATALOGUES => Catalogues::class ,
 *         MediaSharePublicController::CODES      => MediaShareLinkCodes::class ,
 *         MediaSharePublicController::COPIER     => MediaCopier::class ,
 *         MediaSharePublicController::EVENTS     => MediaShareEvents::class ,
 *         MediaSharePublicController::FOLDERS    => 'medias:folders' ,
 *         MediaSharePublicController::LINKS      => MediaShareLinks::class ,
 *         MediaSharePublicController::MEDIAS     => 'medias' ,
 *         MediaSharePublicController::NOTIFIER   => MediaShareLinkNotifier::class ,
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

        $archiver   = resolveDependency( $init[ self::ARCHIVER   ] ?? null , $container ) ;
        $attempts   = resolveDependency( $init[ self::ATTEMPTS   ] ?? null , $container ) ;
        $catalogues = resolveDependency( $init[ self::CATALOGUES ] ?? null , $container ) ;
        $codes      = resolveDependency( $init[ self::CODES      ] ?? null , $container ) ;
        $copier     = resolveDependency( $init[ self::COPIER     ] ?? null , $container ) ;
        $events     = resolveDependency( $init[ self::EVENTS     ] ?? null , $container ) ;
        $folders    = resolveDependency( $init[ self::FOLDERS    ] ?? null , $container ) ;
        $links      = resolveDependency( $init[ self::LINKS      ] ?? null , $container ) ;
        $medias     = resolveDependency( $init[ self::MEDIAS     ] ?? null , $container ) ;
        $notifier   = resolveDependency( $init[ self::NOTIFIER   ] ?? null , $container ) ;
        $storages   = resolveDependency( $init[ self::STORAGES   ] ?? null , $container ) ;
        $url        = $init[ self::URL ] ?? null ;

        if ( !$attempts instanceof MediaShareLinkAttempts || !$catalogues instanceof Catalogues || !$links instanceof MediaShareLinks )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the links, the counter of the attempts and the register of the catalogues.' ) ;
        }

        if ( !$archiver instanceof MediaArchiver || !$copier instanceof MediaCopier || !$storages instanceof Storages )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the storages, the copier and the archiver.' ) ;
        }

        if ( !$medias instanceof CountModel || !$medias instanceof GetModel || !$medias instanceof ListModel || !$folders instanceof GetModel || !$folders instanceof ListModel )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the models of the media and of the folders.' ) ;
        }

        if ( !is_string( $url ) || $url === Char::EMPTY )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the address of its routes.' ) ;
        }

        $this->archiver   = $archiver ;
        $this->attempts   = $attempts ;
        $this->catalogues = $catalogues ;
        $this->codes      = $codes instanceof MediaShareLinkCodes ? $codes : null ;
        $this->copier     = $copier ;
        $this->events     = $events instanceof MediaShareEvents ? $events : null ;
        $this->folders    = $folders ;
        $this->links      = $links ;
        $this->medias     = $medias ;
        $this->notifier   = $notifier instanceof MediaShareLinkNotifier ? $notifier : null ;
        $this->storages   = $storages ;
        $this->url        = rtrim( $url , Char::SLASH ) ;
    }

    use MediaFileTrait ;

    /**
     * The method that downloads a folder ({@see archive()}), for a route.
     */
    public const string ARCHIVE = 'archive' ;

    /**
     * The option of the archiver : a {@see MediaArchiver} instance, or its service in the container.
     */
    public const string ARCHIVER = 'archiver' ;

    /**
     * The option of the counter of the attempts : a {@see MediaShareLinkAttempts} instance, or its service in the container.
     */
    public const string ATTEMPTS = 'attempts' ;

    /**
     * The bind variable of the closed folder shared.
     */
    public const string BIND_CLOSED_IN = 'mediaSharePublicClosedIn' ;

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
     * The bind variable of the folder what is read lies under, at any depth.
     */
    public const string BIND_UNDER = 'mediaSharePublicUnder' ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The method that sends a code ({@see code()}), for a route.
     */
    public const string CODE = 'code' ;

    /**
     * The option of the codes of the personal links : a {@see MediaShareLinkCodes} instance, or its service in the
     * container.
     */
    public const string CODES = 'codes' ;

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
     * The option of the copier : a {@see MediaCopier} instance, or its service in the container.
     */
    public const string COPIER = 'copier' ;

    /**
     * The parameter of the address that has the browser save a file.
     */
    public const string DOWNLOAD = 'download' ;

    /**
     * The option of the journal of the shares : a {@see MediaShareEvents} instance, or its service in the container ;
     * none keeps no line.
     */
    public const string EVENTS = 'events' ;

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
     * The value of `Accept-Ranges` for a file sent whole only.
     */
    public const string NO_RANGES = 'none' ;

    /**
     * The value of `X-Robots-Tag` : no answer to a link is kept by a search engine.
     */
    public const string NO_INDEX = 'noindex, nofollow' ;

    /**
     * The option of what writes to the recipient of a personal link : a {@see MediaShareLinkNotifier} instance, or its
     * service in the container.
     */
    public const string NOTIFIER = 'notifier' ;

    /**
     * The method that takes a password, or a code ({@see open()}), for a route.
     */
    public const string OPEN = 'open' ;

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
     * The header of the pass a password, or a code, gave.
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
     * The archiver.
     */
    protected MediaArchiver $archiver ;

    /**
     * The counter of the attempts.
     */
    protected MediaShareLinkAttempts $attempts ;

    /**
     * The register of the catalogues.
     */
    protected Catalogues $catalogues ;

    /**
     * The codes of the personal links ; null opens none.
     */
    protected ?MediaShareLinkCodes $codes = null ;

    /**
     * The journal of the shares ; null keeps no line.
     */
    protected ?MediaShareEvents $events = null ;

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
     * What writes to the recipient of a personal link ; null sends no code.
     */
    protected ?MediaShareLinkNotifier $notifier = null ;

    /**
     * The absolute address of these routes, before the token.
     */
    protected string $url ;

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
     * Sends a code to the recipient of a personal link : `POST /links/{token}/code`, without a body. The page of the visitor
     * asks for it when he clicks, never by itself.
     *
     * ```json
     * { "email" : "j•••@example.org" , "ttl" : 900 , "retryAfter" : 60 }
     * ```
     *
     * `ttl` is the life of the code, `retryAfter` the wait before another one, in seconds. A new code replaces the former
     * one. The mail is sent before the answer, which tells the truth : `502` when it did not leave, and another code may be
     * asked for at once.
     *
     * A code a minute at most, and {@see MediaShareLinkCodes::SENDS} an hour : `429` with `Retry-After`. A link that is not
     * personal has no code : `404`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`.
     *
     * @return mixed The response, or the record without a response.
     *
     * @throws RandomException When no code can be drawn.
     */
    public function code( ?Request $request = null , ?Response $response = null , array $args = [] ) :mixed
    {
        $response = $response === null ? null : self::guarded( $response ) ;
        $visit    = $this->links->visit( self::argument( $args , MediaShareLinkField::TOKEN ) ) ;
        $link     = $visit[ 0 ] ?? null ;
        $email    = $link === null ? null : MediaShareLinks::recipientOf( $link ) ;

        if ( $link === null || $email === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( $this->codes === null || $this->notifier === null )
        {
            return $this->unavailable( $request , $response ) ;
        }

        $key  = self::text( $link , Schema::_KEY ) ;
        $code = MediaShareLinkCodes::draw() ;

        try
        {
            $wait = $this->codes->ask( $key ) ;

            if ( $wait > 0 )
            {
                return $this->fail
                (
                    $request ,
                    $response?->withHeader( HttpHeader::RETRY_AFTER , (string) $wait ) ,
                    HttpStatusCode::TOO_MANY_REQUESTS ,
                    'Too many codes sent for this link : try again later.'
                ) ;
            }

            $this->codes->keep( $key , $this->links->sealOf( $link , $code ) ?? throw new MediaShareCodesUnavailableException( 'No secret seals the codes of the share links.' ) ) ;
        }
        catch ( MediaShareCodesUnavailableException $error )
        {
            return $this->unavailable( $request , $response , $error ) ;
        }

        if ( !$this->notifier->sendCode( $link , $code , $this->codes->ttl ) )
        {
            $this->codes->forget( $key ) ;

            return $this->fail( $request , $response , HttpStatusCode::BAD_GATEWAY , 'The mail of the code did not leave.' ) ;
        }

        $ttl = $this->codes->ttl ;

        $this->journal( $request , MediaShareEventType::CODE_SENT , $link , $visit[ 1 ] ?? null ) ;

        return $this->success
        (
            $request ,
            $response ,
            [
                MediaShareLinkField::EMAIL       => maskEmailPartially( $email ) ,
                MediaShareLinkField::TTL         => $ttl ,
                MediaShareLinkField::RETRY_AFTER => MediaShareLinkCodes::PAUSE ,
            ]
        ) ;
    }

    /**
     * Reads a file : `GET /links/{token}/medias/{id}/content`.
     *
     * - `size` names a copy of an image ; without it, the largest one, or the original of a catalogue that makes none ;
     * - `download=1` has the browser save the file, and counts a download. A drawing (SVG) is always saved : opened, it
     *   could run what it holds. The file is sent again to who already holds it : a download is never answered `304`, and
     *   goes without its `ETag` when it is asked with `If-None-Match` or `If-Modified-Since`. A piece from the first byte
     *   counts, and the journal tells the bytes of the whole file.
     *
     * A link that lets see only answers `403` to `download=1`, and to a file a browser does not show. One that caps its
     * downloads answers `403` without `download=1`, but for the copies of an image smaller than the largest ; the download is
     * taken before the file is sent, whole : one cut on the way counts.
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

        [ $link , $object ] = $visit ;

        if ( !$this->passes( $request , $link ) )
        {
            return $this->locked( $request , $response , $link ) ;
        }

        $media = $this->mediaIn( $link , $object , self::argument( $args , Arango::ID ) ) ;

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

        $refusal = $this->refusalOf( $link , $media , $rules , $download , $size ) ;

        if ( $refusal !== null )
        {
            return $this->kept( $request , $response , $refusal ) ;
        }

        if ( $size === null && $rules !== null && $rules->hasCopies() && mediaHasPixels( $mimeType ) )
        {
            $size = mediaLargestSize( $rules , $media )?->name ;
        }

        $storages = $this->storages ?? throw new LogicException( 'A file is read with the storages.' ) ;
        $capped   = $download && MediaShareLinks::maxDownloads( $link ) !== null ;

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

            $this->journal( $request , MediaShareEventType::FILE_DOWNLOADED , $link , $object , $media , [ MediaShareEventField::BYTES => self::bytesOf( $file ) ] ) ;
        }

        if ( $validated )
        {
            $file = $file?->withoutHeader( HttpHeader::ETAG ) ; // the HTTP cache compares it with the request as it came, and would answer 304
        }

        return $capped ? $file?->withHeader( HttpHeader::ACCEPT_RANGES , self::NO_RANGES ) : $file ;
    }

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
     * Takes the password of a link, or the code of a personal one : `POST /links/{token}/open`, a JSON body. Counts an opening.
     *
     * ```json
     * { "password" : "oak-and-pine" }
     * ```
     * ```json
     * { "code" : "482913" }
     * ```
     *
     * The answer is what {@see get()} serves, with `pass` : the proof to send in {@see self::PASS_HEADER}, good until
     * the password, the address or the link changes — a few hours at most ({@see MediaShareLinkSigner}).
     *
     * A wrong password answers `401`, one that is no text `422`. After too many wrong ones on the same link, wherever they
     * come from, `429` with `Retry-After` — the password is not even read ({@see MediaShareLinkAttempts}). A link without
     * either is opened by any.
     *
     * A wrong code is answered as a wrong password. It falls after {@see MediaShareLinkCodes::TRIES} wrong tries, once used,
     * and at its end : the answer, `401`, does not tell which. Without the cache that keeps the codes, `503`.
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
            $body     = is_array( $body ) ? $body : [] ;
            $key      = self::text( $link , Schema::_KEY ) ;
            $personal = MediaShareLinks::recipientOf( $link ) !== null ;
            $secret   = $personal ? MediaShareLinkCodes::read( $body[ MediaShareLinkField::CODE ] ?? null ) : ( $body[ MediaShareLinkField::PASSWORD ] ?? null ) ;

            if ( !is_string( $secret ) || $secret === Char::EMPTY )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , self::askedFor( $link ) ) ;
            }

            $tries = $this->attempts->attempt( $key ) ;

            if ( $tries > $this->attempts->limit )
            {
                if ( $tries === $this->attempts->limit + 1 )
                {
                    $this->journal( $request , MediaShareEventType::VISITOR_BLOCKED , $link , $object , null , [ MediaShareEventField::ATTEMPTS => $this->attempts->limit ] ) ;
                }

                return $this->fail
                (
                    $request ,
                    $response?->withHeader( HttpHeader::RETRY_AFTER , (string) $this->attempts->retryAfter() ) ,
                    HttpStatusCode::TOO_MANY_REQUESTS ,
                    'Too many wrong tries on this link : try again later.'
                ) ;
            }

            try
            {
                $right = $personal ? $this->usesCode( $link , $secret ) : $this->links->unlocks( $link , $secret ) ;
            }
            catch ( MediaShareCodesUnavailableException $error )
            {
                return $this->unavailable( $request , $response , $error ) ;
            }

            if ( !$right )
            {
                $this->journal( $request , $personal ? MediaShareEventType::CODE_REFUSED : MediaShareEventType::PASSWORD_REFUSED , $link , $object ) ;

                return $this->locked( $request , $response , $link ) ;
            }

            $this->attempts->giveBack( $key ) ;
        }

        $this->links->opened( $link ) ;
        $this->journal( $request , MediaShareEventType::LINK_OPENED , $link , $object ) ;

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
     * Says what opens a link that asks for something.
     *
     * @param object $link The link.
     *
     * @return string
     */
    private static function askedFor( object $link ) :string
    {
        return MediaShareLinks::recipientOf( $link ) === null
             ? 'The link is opened with its password.'
             : 'The link is opened with the code sent to its recipient.' ;
    }

    /**
     * Returns the bytes of the file a response gives : its `Content-Length`, or for a piece the whole the `Content-Range`
     * tells after its slash (`bytes 0-4/51370`).
     *
     * @param Response $response The response.
     *
     * @return int|null Null when they are not known.
     */
    private static function bytesOf( Response $response ) :?int
    {
        $bytes = $response->getStatusCode() === HttpStatusCode::PARTIAL_CONTENT
               ? substr( strrchr( $response->getHeaderLine( HttpHeader::CONTENT_RANGE ) , Char::SLASH ) ?: Char::EMPTY , 1 )
               : $response->getHeaderLine( HttpHeader::CONTENT_LENGTH ) ;

        return ctype_digit( $bytes ) ? (int) $bytes : null ;
    }

    /**
     * Returns the condition of what lies in the same closed folder as a folder a visitor reads — in none, for one that is
     * not closed.
     *
     * @param object       $folder The folder.
     * @param array<mixed> $binds  The bind variables of the query, by reference.
     *
     * @return string
     *
     * @throws BindException
     */
    private static function beside( object $folder , array &$binds ) :string
    {
        $closedIn = MediaShareRights::keyOf( $folder->{ MediaProp::CLOSED_IN } ?? null ) ;

        return equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , $closedIn === Char::EMPTY ? AQL::NULL : aqlBind( $closedIn , $binds , self::BIND_CLOSED_IN ) ) ;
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
     * Returns a folder a link opens : the folder shared, or one under it, out of any other closed folder.
     *
     * @param object $shared The folder shared.
     * @param string $key    The key of the folder asked for.
     *
     * @return object|null Null when it is not there.
     */
    private function folderIn( object $shared , string $key ) :?object
    {
        $folder = $key === Char::EMPTY ? null : $this->folders->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::FOLDER_FIELDS ,
            Arango::VALUE        => $key ,
        ]) ;

        $root = self::text( $shared , Schema::_KEY ) ;

        return is_object( $folder ) && self::isBeside( $folder , $shared ) && ( $key === $root || self::isUnder( $folder , $root ) ) ? $folder : null ;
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
     * @param object $folder The folder, with the fields of {@see self::FOLDER_FIELDS}.
     *
     * @return list<array<string,mixed>>
     *
     * @throws BindException
     */
    private function foldersOf( object $folder ) :array
    {
        $binds      = [] ;
        $conditions =
        [
            mediaFolderCondition( self::text( $folder , Schema::_KEY ) , $binds , self::BIND_FOLDER ) ,
            self::beside( $folder , $binds ) ,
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
     * Returns the folders under a folder, at any depth, the closed ones left out, with what they hold.
     *
     * @param object $folder The folder, with the fields of {@see self::FOLDER_FIELDS}.
     *
     * @return list<object> The folders, with the fields of {@see self::FOLDER_FIELDS}.
     *
     * @throws BindException
     */
    private function foldersUnder( object $folder ) :array
    {
        $binds   = [] ;
        $folders = $this->folders->list
        ([
            Arango::CONDITIONS   => [ self::under( self::text( $folder , Schema::_KEY ) , $binds ) , self::beside( $folder , $binds ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FOLDER_FIELDS ,
            Arango::SORT         => self::SORT ,
        ]) ;

        return array_values( array_filter( $folders , is_object( ... ) ) ) ;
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
     * Whether a document lies in the same closed folder as another, or both in none.
     *
     * @param object $document The document.
     * @param object $other    The other.
     *
     * @return bool
     */
    private static function isBeside( object $document , object $other ) :bool
    {
        return MediaShareRights::keyOf( $document->{ MediaProp::CLOSED_IN } ?? null ) === MediaShareRights::keyOf( $other->{ MediaProp::CLOSED_IN } ?? null ) ;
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
     * Writes a line in the journal of the shares, with the address of the visitor ; nothing without a journal.
     *
     * @param Request|null         $request The request.
     * @param string               $type    The kind of the line, of {@see MediaShareEventType}.
     * @param object               $link    The link.
     * @param object|null          $object  What the line is about : the folder, or the media of a link to a media.
     * @param object|null          $media   The media, in the folder of a link.
     * @param array<string, mixed> $fields  What the line tells more.
     *
     * @return void
     */
    private function journal( ?Request $request , string $type , object $link , ?object $object , ?object $media = null , array $fields = [] ) :void
    {
        $this->events?->write( $type , $link , $object , $media , ClientIp::from( $request ) , $fields ) ;
    }

    /**
     * Answers that the file is not given that way.
     *
     * @param Request|null $request  The request.
     * @param Response     $response The response.
     * @param string       $reason   {@see MediaShareRefusal::VIEW_ONLY} or {@see MediaShareRefusal::DOWNLOAD_ONLY}.
     *
     * @return mixed
     */
    private function kept( ?Request $request , Response $response , string $reason ) :mixed
    {
        return $this->fail
        (
            $request ,
            $response ,
            HttpStatusCode::FORBIDDEN ,
            $reason === MediaShareRefusal::VIEW_ONLY ? 'The link lets see, not download.' : 'The link counts its downloads : the file is downloaded, not shown.' ,
            [ Output::REASON => $reason ]
        ) ;
    }

    /**
     * Answers that the password, or the code, is asked for : none was given, it was wrong, or its pass does not hold any
     * longer.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param object        $link     The link.
     *
     * @return mixed
     */
    private function locked( ?Request $request , ?Response $response , object $link ) :mixed
    {
        return $this->fail
        (
            $request ,
            $response ,
            HttpStatusCode::UNAUTHORIZED ,
            self::askedFor( $link ) ,
            [ Output::REASON => MediaShareLinks::recipientOf( $link ) === null ? MediaShareLinkField::PASSWORD : MediaShareLinkField::CODE ]
        ) ;
    }

    /**
     * Returns a media a link opens : the one shared, or one that lies in the folder shared, at any depth ; hosted here,
     * out of the trash and of any other closed folder.
     *
     * @param object $link   The link.
     * @param object $shared Its object.
     * @param string $key    The key of the media.
     *
     * @return object|null Null when it is not there.
     */
    private function mediaIn( object $link , object $shared , string $key ) :?object
    {
        $media = $key === Char::EMPTY ? null : $this->medias->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::MEDIA_FIELDS ,
            Arango::VALUE        => $key ,
        ]) ;

        if ( !is_object( $media ) || !self::isBeside( $media , $shared ) || ( $media->{ MediaProp::TRASHED } ?? null ) !== null || self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED )
        {
            return null ;
        }

        $object = self::text( $link , MediaShareLinkField::OBJECT ) ;
        $covers = self::text( $link , MediaShareLinkField::TYPE ) === MediaShareObject::MEDIA ? $key === $object : self::isUnder( $media , $object ) ;

        return $covers ? $media : null ;
    }

    /**
     * Returns the media a visitor reads under a folder, at any depth.
     *
     * @param object $folder The folder, with the fields of {@see self::FOLDER_FIELDS}.
     *
     * @return array{0: list<object>, 1: int} The media — no more than one beyond what an archive holds —, and how many there
     *                                        are in all.
     *
     * @throws BindException
     */
    private function mediasUnder( object $folder ) :array
    {
        $binds = [] ;
        $init  =
        [
            Arango::CONDITIONS => [ self::under( self::text( $folder , Schema::_KEY ) , $binds ) , ...self::readable( $folder , $binds ) ] ,
            Arango::BINDS      => $binds ,
        ] ;

        $medias = array_values( array_filter
        (
            $this->medias->list( [ ...$init , Arango::LIMIT => $this->archiver->maxFiles + 1 , Arango::QUERY_FIELDS => self::MEDIA_FIELDS , Arango::SORT => self::SORT ] ) ,
            is_object( ... )
        ) ) ;

        return [ $medias , count( $medias ) > $this->archiver->maxFiles ? $this->medias->count( $init ) : count( $medias ) ] ;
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
     * Whether a request reads a link : it asks for neither a password nor a code, or the header holds its pass.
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
     * Returns the conditions of the media a visitor reads in a folder : hosted here, out of the trash and of any other
     * closed folder.
     *
     * @param object       $folder The folder.
     * @param array<mixed> $binds  The bind variables of the query, by reference.
     *
     * @return list<string>
     *
     * @throws BindException
     */
    private static function readable( object $folder , array &$binds ) :array
    {
        return
        [
            mediaTrashCondition() ,
            self::beside( $folder , $binds ) ,
            equal( key( MediaProp::NATURE , AQL::DOC ) , aqlBind( MediaNature::HOSTED , $binds , self::BIND_NATURE ) ) ,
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
     * Answers that no code is sent nor checked for now ; the log says why.
     *
     * @param Request|null                             $request  The request.
     * @param Response|null                            $response The response.
     * @param MediaShareCodesUnavailableException|null $error    The error ; null when the controller has no codes.
     *
     * @return mixed
     */
    private function unavailable( ?Request $request , ?Response $response , ?MediaShareCodesUnavailableException $error = null ) :mixed
    {
        $this->logger?->error( $error?->getMessage() ?? 'The personal share links open nothing : the controller of a visitor has neither codes nor a notifier.' ) ;

        return $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'No code is sent nor checked for now.' ) ;
    }

    /**
     * Returns the condition of what lies under a folder, at any depth.
     *
     * @param string       $key   The key of the folder.
     * @param array<mixed> $binds The bind variables of the query, by reference.
     *
     * @return string
     *
     * @throws BindException
     */
    private static function under( string $key , array &$binds ) :string
    {
        return in( aqlBind( $key , $binds , self::BIND_UNDER ) , key( MediaProp::ANCESTORS . Operator::ARRAY_EXPANSION , AQL::DOC ) ) ;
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
     * Uses the code of a personal link.
     *
     * @param object $link The link.
     * @param string $code The code given.
     *
     * @return bool Whether it was the code.
     *
     * @throws MediaShareCodesUnavailableException When the codes cannot be checked.
     */
    private function usesCode( object $link , string $code ) :bool
    {
        $seal = $this->links->sealOf( $link , $code ) ;

        if ( $this->codes === null || $seal === null )
        {
            throw new MediaShareCodesUnavailableException( 'The controller of a visitor has no codes, or no secret seals them.' ) ;
        }

        return $this->codes->uses( self::text( $link , Schema::_KEY ) , $seal ) ;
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
