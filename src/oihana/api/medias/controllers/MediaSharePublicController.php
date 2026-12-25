<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\traits\MediaFileTrait ;
use oihana\api\medias\controllers\traits\MediaSearchTrait ;
use oihana\api\medias\controllers\traits\MediaShareArchiveTrait ;
use oihana\api\medias\controllers\traits\MediaShareBrowseTrait ;
use oihana\api\medias\controllers\traits\MediaShareContentTrait ;
use oihana\api\medias\controllers\traits\MediaShareDepositTrait ;
use oihana\api\medias\controllers\traits\MediaShareOpenTrait ;
use oihana\api\medias\controllers\traits\MediaShareTreeTrait ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\MediaArchiver ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaShareEvents ;
use oihana\api\medias\MediaShareLinkAttempts ;
use oihana\api\medias\MediaShareLinkCodes ;
use oihana\api\medias\MediaShareLinkNotifier ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\Storages ;
use oihana\api\middlewares\ClientIp ;
use oihana\api\middlewares\ConditionalRequest ;
use oihana\controllers\Controller ;
use oihana\enums\Char ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\middleware\enums\ReferrerPolicy ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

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
 * - {@see archive()} downloads the folder, or one under it, in a zip archive — `GET /links/{token}/archive?folder=` ;
 * - {@see deposit()} receives a file — `POST /links/{token}/files` —, for a link that takes some.
 *
 * The pass goes in the header {@see self::PASS_HEADER} of the calls that follow. Without it, a link with a password,
 * and a personal one, answer `401` on {@see list()}, {@see content()} and {@see archive()}.
 *
 * **One refusal**, `404`, for a link unknown, removed, ended, exhausted or paused : nothing tells which, nor that it ever
 * was. The link is read again on every call : what is removed opens nothing at once, and the files ask to be checked again
 * (`private, no-cache`).
 *
 * **What is served** holds what the page of the visitor shows, and nothing more : a name, a type, a size, dimensions, the
 * copies of an image, the subtitles of a video, the end of the link. Never the catalogue, the author, an account, the
 * keywords, the place of a photo, nor the path above the folder shared.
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
 * **A link that takes files** ({@see MediaShareLinks::isDeposit()}) shows nothing of its folder but its name : {@see list()},
 * {@see content()} and {@see archive()} answer `404`, with or without its pass. {@see get()} and {@see open()} say what may
 * be sent, {@see deposit()} receives it, with the options {@see self::DEPOSITS}, {@see self::EXAMINER} and
 * {@see self::AFTER_RESPONSE}. Where the library takes no file by a link, every call answers `503`, `unavailable`.
 *
 * **A personal link** ({@see MediaShareLinks::recipientOf()}) asks for the options {@see self::CODES} and
 * {@see self::NOTIFIER} : without them, or when the cache does not answer, no code is sent nor checked, `503`.
 *
 * What lies in another closed folder than the one shared, in the trash, or outside the folder shared is not there : `404`.
 *
 * **The journal of the shares**, with the option {@see self::EVENTS} ({@see MediaShareEvents}), keeps a line for each
 * opening, download, archive, file received, wrong password or code, code sent, and entry closed after too many tries — with the
 * address of the visitor ({@see ClientIp}). A journal that cannot be written stops nothing.
 *
 * ```php
 * new MediaSharePublicController
 * (
 *     $container ,
 *     [
 *         MediaSharePublicController::AFTER_RESPONSE => AfterResponse::class ,
 *         MediaSharePublicController::ARCHIVER       => MediaArchiver::class ,
 *         MediaSharePublicController::ATTEMPTS       => MediaShareLinkAttempts::class ,
 *         MediaSharePublicController::CATALOGUES     => Catalogues::class ,
 *         MediaSharePublicController::CODES          => MediaShareLinkCodes::class ,
 *         MediaSharePublicController::COPIER         => MediaCopier::class ,
 *         MediaSharePublicController::DEPOSITS       => MediaDeposits::class ,
 *         MediaSharePublicController::EVENTS         => MediaShareEvents::class ,
 *         MediaSharePublicController::EXAMINER       => MediaDepositExaminer::class ,
 *         MediaSharePublicController::FOLDERS        => 'medias:folders' ,
 *         MediaSharePublicController::LINKS          => MediaShareLinks::class ,
 *         MediaSharePublicController::MEDIAS         => 'medias' ,
 *         MediaSharePublicController::NOTIFIER       => MediaShareLinkNotifier::class ,
 *         MediaSharePublicController::STORAGES       => Storages::class ,
 *         MediaSharePublicController::URL            => 'https://api.example.org/links' ,
 *     ]
 * ) ;
 * ```
 *
 * The models of the media and of the folders must let their `name` and their `_key` be sorted ; the one of the media, the
 * sorts of {@see \oihana\api\medias\enums\MediaSort} too. A search asks its view, `AQL::VIEW`, where every field but the
 * name must ask for a right (`Search::REQUIRES`), else a visitor finds a file by a text they do not see. Its
 * `AQL::SORT_TIEBREAK` closes the order of a search.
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

        $catalogues = resolveDependency( $init[ self::CATALOGUES ] ?? null , $container ) ;
        $copier     = resolveDependency( $init[ self::COPIER     ] ?? null , $container ) ;
        $events     = resolveDependency( $init[ self::EVENTS     ] ?? null , $container ) ;
        $links      = resolveDependency( $init[ self::LINKS      ] ?? null , $container ) ;
        $storages   = resolveDependency( $init[ self::STORAGES   ] ?? null , $container ) ;

        if ( !$catalogues instanceof Catalogues || !$links instanceof MediaShareLinks )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the links and the register of the catalogues.' ) ;
        }

        if ( !$copier instanceof MediaCopier || !$storages instanceof Storages )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the storages and the copier.' ) ;
        }

        $this->catalogues = $catalogues ;
        $this->copier     = $copier ;
        $this->events     = $events instanceof MediaShareEvents ? $events : null ;
        $this->links      = $links ;
        $this->storages   = $storages ;

        $this->initializeArchive( $container , $init ) ;
        $this->initializeBrowse( $container , $init ) ;
        $this->initializeDeposit( $container , $init ) ;
        $this->initializeOpen( $container , $init ) ;
        $this->initializeTree( $container , $init ) ;
    }

    use MediaFileTrait ,
        MediaSearchTrait ,
        MediaShareArchiveTrait ,
        MediaShareBrowseTrait ,
        MediaShareContentTrait ,
        MediaShareDepositTrait ,
        MediaShareOpenTrait ,
        MediaShareTreeTrait ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the copier : a {@see MediaCopier} instance, or its service in the container.
     */
    public const string COPIER = 'copier' ;

    /**
     * The option of the journal of the shares : a {@see MediaShareEvents} instance, or its service in the container ;
     * none keeps no line.
     */
    public const string EVENTS = 'events' ;

    /**
     * The option of the links : a {@see MediaShareLinks} instance, or its service in the container.
     */
    public const string LINKS = 'links' ;

    /**
     * The value of `X-Robots-Tag` : no answer to a link is kept by a search engine.
     */
    public const string NO_INDEX = 'noindex, nofollow' ;

    /**
     * The header of the pass a password, or a code, gave.
     */
    public const string PASS_HEADER = 'X-Share-Pass' ;

    /**
     * The header that keeps the search engines away.
     */
    public const string ROBOTS_HEADER = 'X-Robots-Tag' ;

    /**
     * The option of the storages : a {@see Storages} instance, or its service in the container.
     */
    public const string STORAGES = 'storages' ;

    /**
     * The register of the catalogues.
     */
    protected Catalogues $catalogues ;

    /**
     * The journal of the shares ; null keeps no line.
     */
    protected ?MediaShareEvents $events = null ;

    /**
     * The links.
     */
    protected MediaShareLinks $links ;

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
     * Reads the link of a route that shows what it opens, as {@see visited()} does : without the pass, the answer of
     * {@see locked()}, `401`, goes in `$refusal`. A link that takes files shows nothing : `404`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`.
     * @param mixed               $refusal  The answer of the refusal, when the link is not entered.
     *
     * @return array{0: object, 1: object}|null The link and its object ; null when the link is not entered.
     */
    private function entered( ?Request $request , ?Response $response , array $args , mixed &$refusal = null ) :?array
    {
        $visit = $this->visited( $request , $response , $args , $refusal ) ;

        if ( $visit !== null && MediaShareLinks::isDeposit( $visit[ 0 ] ) )
        {
            $refusal = $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;

            return null ;
        }

        if ( $visit !== null && !$this->passes( $request , $visit[ 0 ] ) )
        {
            $refusal = $this->locked( $request , $response , $visit[ 0 ] ) ;

            return null ;
        }

        return $visit ;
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
     * Reads the link a route names by its token : the link and its object ; else the answer `404` goes in `$refusal`, for
     * a link unknown, removed, ended, exhausted or paused — or `503`, for one that takes files where the library takes none.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `token`.
     * @param mixed               $refusal  The answer of the refusal, when the link opens nothing.
     *
     * @return array{0: object, 1: object}|null The link and its object ; null when the link opens nothing.
     */
    private function visited( ?Request $request , ?Response $response , array $args , mixed &$refusal = null ) :?array
    {
        $visit = $this->links->visit( self::argument( $args , MediaShareLinkField::TOKEN ) ) ;

        if ( $visit === null )
        {
            $refusal = $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }
        else if ( MediaShareLinks::isDeposit( $visit[ 0 ] ) && !$this->links->takesDeposits() )
        {
            $refusal = $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'No file is taken for now.' , [ Output::REASON => MediaShareRefusal::UNAVAILABLE ] ) ;

            return null ;
        }

        return $visit ;
    }

}
