<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\traits\CatalogueRuleTrait ;
use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRecipient ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\api\medias\MediaShareEvents ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShareRights ;
use oihana\api\medias\MediaShares ;
use oihana\arango\controllers\DocumentsController ;
use oihana\enums\Char ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaManageCapability ;
use function oihana\core\container\resolveDependency ;

/**
 * Reads the journal of the shares ({@see MediaShareEvents}), the most recent lines first, by pages :
 *
 * - {@see link()} — the lines of a link : `GET /medias/shares/links/{id}/events` ;
 * - {@see folder()} — the lines of a folder, and of the folders and the media it holds : `GET /medias/folders/{id}/events` ;
 * - {@see share()} — the lines of the recipient of a share under what it shares : `GET /medias/shares/{id}/events`.
 *
 * All take `type` — kinds of {@see MediaShareEventType}, separated by commas —, `since` and `until` — a date or a moment,
 * `until` excluded —, `limit` ({@see self::LIMIT} by default, {@see self::MAX_LIMIT} at most) and `offset`. A filter
 * that cannot be read answers `422`, its name under `reason`.
 *
 * ```json
 * {
 *   "_key"  : "7300" ,
 *   "type"  : "fileDownloaded" ,
 *   "time"  : "2027-01-04T09:13:10Z" ,
 *   "user"  : null ,
 *   "link"  : { "_key" : "4100" , "name" : "Notary" } ,
 *   "folder": { "_key" : "200"  , "name" : "Leases 2027" } ,
 *   "media" : { "_key" : "100042" , "name" : "lease.pdf" } ,
 *   "bytes" : 482113
 * }
 * ```
 *
 * Who reads what :
 *
 * | Caller                                                               | A link | A folder | The address |
 * |:---------------------------------------------------------------------|:-------|:---------|:------------|
 * | its author                                                           | yes    | —        | no          |
 * | manages the folder by a share — or the closed folder                 | yes    | yes      | no          |
 * | holds the capability {@see mediaManageCapability()} of the catalogue | yes    | yes      | yes         |
 * | administers the closed folders, on a closed folder ¹                 | yes    | yes      | no          |
 *
 * ¹ Without the names of the media, of the folders the closed folder holds, and of the links made on them : `media`, such
 * a `folder` and such a `link` hold their key alone ; the closed folder and its own links keep their names. Any other
 * caller who reads the object, `403` ; who does not, `404`. The address of the visitor, `ip`, is served while the journal
 * keeps it.
 *
 * A line written by a user — a file read through a share, or in a closed folder (`fileRead`), a signed link asked
 * (`linkSigned`) — names them under `user` : `_key`, `givenName`, `familyName` ; a line of a link has `user` null. Who
 * reads a journal never reads their own lines.
 *
 * The journal of a share is read as the journal of a link, by who may change the share : its author, who manages its
 * object, who holds the capability of the catalogue, who owns a media shared to be seen, and who administers the closed
 * folders on a closed folder shared. Its recipient never reads it : `403`. A share to a role answers `422`, `reason` =
 * `role` : a line names a user, not the role they held, and the journal of the folder tells every reading.
 *
 * ```php
 * new MediaShareEventsController
 * (
 *     $container ,
 *     [
 *         MediaShareEventsController::CATALOGUES => Catalogues::class ,
 *         MediaShareEventsController::EVENTS     => MediaShareEvents::class ,
 *         MediaShareEventsController::LINKS      => MediaShareLinks::class ,
 *         MediaShareEventsController::SHARES     => MediaShares::class ,
 *         ControllerParam::CAPABILITIES          => [ Capability::OBJECT => '/medias' ] ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaShareEventsController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::CATALOGUES},
     *                                       {@see self::EVENTS}, {@see self::LINKS} and {@see self::SHARES}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the journal, the links or the shares are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccounts( $container , $init ) ;
        $this->initializeCatalogues( $container , $init , self::CATALOGUES ) ;
        $this->initializeReadShares( $container , $init , self::SHARES ) ;

        $events = resolveDependency( $init[ self::EVENTS ] ?? null , $container ) ;
        $links  = resolveDependency( $init[ self::LINKS  ] ?? null , $container ) ;
        $shares = resolveDependency( $init[ self::SHARES ] ?? null , $container ) ;

        if ( !$events instanceof MediaShareEvents || !$links instanceof MediaShareLinks || !$shares instanceof MediaShares )
        {
            throw new InvalidArgumentException( 'The journal of the shares is read with the journal, the links and the shares, as instances or services of the container.' ) ;
        }

        $this->events = $events ;
        $this->links  = $links ;
        $this->shares = $shares ;
    }

    use CatalogueRuleTrait ,
        MediaAccountTrait ;

    /**
     * The option of the register of the catalogues : a {@see Catalogues} instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The option of the journal : a {@see MediaShareEvents} instance, or its service in the container.
     */
    public const string EVENTS = 'events' ;

    /**
     * The method that reads the journal of a folder, for a route.
     */
    public const string FOLDER = 'folder' ;

    /**
     * The lines of a page when none is asked for.
     */
    public const int LIMIT = 50 ;

    /**
     * The method that reads the journal of a link, for a route.
     */
    public const string LINK = 'link' ;

    /**
     * The option of the links : a {@see MediaShareLinks} instance, or its service in the container.
     */
    public const string LINKS = 'links' ;

    /**
     * The most lines of a page.
     */
    public const int MAX_LIMIT = 200 ;

    /**
     * The method that reads the journal of a share, {@see share()}.
     */
    public const string SHARE = 'share' ;

    /**
     * The option of the shares : a {@see MediaShares} instance, or its service in the container.
     */
    public const string SHARES = 'shares' ;

    /**
     * The journal.
     */
    protected MediaShareEvents $events ;

    /**
     * The links.
     */
    protected MediaShareLinks $links ;

    /**
     * The shares.
     */
    protected MediaShares $shares ;

    /**
     * Reads the journal of a folder, and of the folders and the media it holds : `GET /medias/folders/{id}/events`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the folder.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the lines without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When a capability cannot be checked.
     */
    public function folder( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $key    = $this->keyOf( $args ) ;
        $folder = $key === Char::EMPTY ? null : $this->shares->object( MediaShareObject::FOLDER , $key ) ;
        $reader = $folder === null ? null : $this->readerOf( $request , $folder , MediaShareObject::FOLDER , false ) ;

        if ( !is_array( $reader ) )
        {
            return $this->fail( $request , $response , $reader ?? HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->serve( $request , $response , $reader , fn( array $types , ?string $since , ?string $until , int $limit , int $offset ) :array => $this->events->ofFolder( $key , $types , $since , $until , $limit , $offset , $this->account( $request ) ) ) ;
    }

    /**
     * Reads the journal of a link : `GET /medias/shares/links/{id}/events`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the link.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the lines without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When a capability cannot be checked.
     */
    public function link( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $key    = $this->keyOf( $args ) ;
        $link   = $key === Char::EMPTY ? null : $this->links->get( $key ) ;
        $object = $link === null ? null : $this->links->objectOf( $link ) ;
        $type   = $link === null ? null : ( $link->{ MediaShareLinkField::TYPE } ?? null ) ;
        $reader = $object === null || !is_string( $type ) ? null : $this->readerOf( $request , $object , $type , MediaShareLinks::authorOf( $link ) === $this->account( $request ) ) ;

        if ( !is_array( $reader ) )
        {
            return $this->fail( $request , $response , $reader ?? HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->serve( $request , $response , $reader , fn( array $types , ?string $since , ?string $until , int $limit , int $offset ) :array => $this->events->ofLink( $key , $types , $since , $until , $limit , $offset ) ) ;
    }

    /**
     * Reads the journal of a share : `GET /medias/shares/{id}/events` — the files its recipient read, and the signed links
     * they asked, under the folder or the media shared.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the share.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the lines without a response.
     *
     * @throws BindException   If a bind variable is already bound to another value.
     * @throws CasbinException When a capability cannot be checked.
     */
    public function share( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $key       = $this->keyOf( $args ) ;
        $share     = $key === Char::EMPTY ? null : $this->shares->get( $key ) ;
        $end       = $share === null ? null : $this->shares->objectOf( $share ) ;
        $object    = $end === null ? null : $this->shares->object( $end[ 0 ] , $end[ 1 ] ) ;
        $recipient = $share === null ? null : $this->shares->recipientOf( $share ) ;

        if ( $share === null || $end === null || $object === null || $recipient === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $account = $this->account( $request ) ;
        $author  = MediaShareRights::keyOf( $share->{ Schema::AUTHOR } ?? null ) ;
        $owner   = ( $share->{ MediaShareField::ROLE } ?? null ) === MediaShareRole::VIEW && $this->accessOf( $request , $object , $end[ 0 ] , false )->possesses() ;
        $reader  = $this->readerOf( $request , $object , $end[ 0 ] , ( $author !== Char::EMPTY && $author === $account ) || $owner ) ;

        if ( !is_array( $reader ) )
        {
            return $this->fail( $request , $response , $reader ) ;
        }

        [ $type , $user ] = $recipient ;

        if ( $type === MediaShareRecipient::USER && $user === $account )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'The recipient of a share does not read their own lines.' ) ;
        }

        if ( $type !== MediaShareRecipient::USER )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::UNPROCESSABLE_ENTITY ,
                'A share to a role has no journal of its own : read the journal of its folder.' ,
                [ Output::REASON => MediaShareRecipient::ROLE ]
            ) ;
        }

        return $this->serve( $request , $response , $reader , fn( array $types , ?string $since , ?string $until , int $limit , int $offset ) :array => $this->events->ofShare( $user , $end[ 1 ] , $types , $since , $until , $limit , $offset ) ) ;
    }

    /**
     * Reads the folder a link is made on, once by request.
     *
     * @param mixed                  $key     The key of the link.
     * @param array<string, ?string> $objects The folders already read.
     *
     * @return string|null The key of the folder ; null for a link on a media, or a link that is no longer.
     */
    private function folderOfLink( mixed $key , array &$objects ) :?string
    {
        if ( !is_string( $key ) || $key === Char::EMPTY )
        {
            return null ;
        }

        if ( !array_key_exists( $key , $objects ) )
        {
            $link = $this->links->get( $key ) ;

            $objects[ $key ] = $link !== null && ( $link->{ MediaShareLinkField::TYPE } ?? null ) === MediaShareObject::FOLDER
                             ? MediaShareRights::keyOf( $link->{ MediaShareLinkField::OBJECT } ?? null )
                             : null ;
        }

        return $objects[ $key ] ;
    }

    /**
     * Reads a moment of a filter : a date, or a moment with its offset ; UTC when it has none.
     *
     * @return string|false|null The moment in UTC ; null when none is given ; false when it cannot be read.
     */
    private static function momentOf( mixed $value ) :string|false|null
    {
        if ( $value === null || $value === Char::EMPTY )
        {
            return null ;
        }

        $time = is_string( $value ) ? strtotime( $value . ( preg_match( '/^\d{4}-\d{2}-\d{2}$/' , $value ) === 1 ? ' UTC' : Char::EMPTY ) ) : false ;

        return $time === false ? false : gmdate( Iso8601Format::DATE_TIME_ZULU , $time ) ;
    }

    /**
     * Reads the name of a record, once by request.
     *
     * @param array<string, ?string> $names The names already read.
     */
    private function nameOf( string $type , string $key , array &$names ) :?string
    {
        $id = $type . Char::COLON . $key ;

        if ( !array_key_exists( $id , $names ) )
        {
            $record = $type === MediaShareEventField::LINK ? $this->links->get( $key ) : $this->shares->object( $type , $key ) ;
            $name   = $record === null ? null : ( get_object_vars( $record )[ Schema::NAME ] ?? null ) ;

            $names[ $id ] = is_string( $name ) ? $name : null ;
        }

        return $names[ $id ] ;
    }

    /**
     * Reads who a line names, once by request : the key and the names of the user.
     *
     * @param string                                $key    The key of the user.
     * @param array<string, array<string, ?string>> $people The users already read.
     *
     * @return array<string, ?string>
     */
    private function personOf( string $key , array &$people ) :array
    {
        if ( !array_key_exists( $key , $people ) )
        {
            $user   = $this->shares->user( $key ) ;
            $fields = $user === null ? [] : get_object_vars( $user ) ;
            $person = [ Schema::_KEY => $key ] ;

            foreach ( [ Schema::GIVEN_NAME , Schema::FAMILY_NAME ] as $field )
            {
                $person[ $field ] = is_string( $fields[ $field ] ?? null ) ? $fields[ $field ] : null ;
            }

            $people[ $key ] = $person ;
        }

        return $people[ $key ] ;
    }

    /**
     * Tells what the caller may read of the journal of an object.
     *
     * @param Request|null $request The request.
     * @param object       $object  The folder or the media.
     * @param string       $type    Its type, one of {@see MediaShareObject}.
     * @param bool         $author  Whether the caller made the link read.
     *
     * @return array{0: bool, 1: bool, 2: ?string}|int What he reads : the names, the addresses, and the closed folder he
     *                                               administers without reading it ; else the status of the refusal.
     *
     * @throws BindException
     * @throws CasbinException
     */
    private function readerOf( ?Request $request , object $object , string $type , bool $author ) :array|int
    {
        $catalogue = $object->{ MediaProp::CATALOGUE } ?? null ;
        $capable   = is_string( $catalogue ) && $this->granted( $request , mediaManageCapability( $catalogue ) ) ;
        $reads     = $this->reads( $request , $object , $type ) ;

        if ( $author || ( $reads && $this->accessOf( $request , $object , $type , $capable )->transfers() ) )
        {
            return [ true , $capable , null ] ;
        }

        $closed = $type === MediaShareObject::FOLDER
               && MediaShareRights::keyOf( $object->{ MediaProp::CLOSED_IN } ?? null ) === MediaShareRights::keyOf( $object )
               && $this->administersClosed( $request ) ;

        if ( $closed )
        {
            return [ false , false , MediaShareRights::keyOf( $object ) ] ;
        }

        return $reads ? HttpStatusCode::FORBIDDEN : HttpStatusCode::NOT_FOUND ;
    }

    /**
     * Reads the filters, the page, and serves the lines.
     *
     * @param Request|null                                    $request The request.
     * @param Response|null                                   $response The response.
     * @param array{0: bool, 1: bool, 2: ?string}             $reader  What the caller reads.
     * @param callable(list<string>, ?string, ?string, int, int):array{0: list<object>, 1: int} $read The reading : the
     *                                                                                          kinds, the moments, the
     *                                                                                          page.
     *
     * @return mixed
     */
    private function serve( ?Request $request , ?Response $response , array $reader , callable $read ) :mixed
    {
        $query = $request?->getQueryParams() ?? [] ;
        $types = $query[ MediaShareEventField::TYPE ] ?? null ;
        $types = is_string( $types ) && $types !== Char::EMPTY ? array_values( array_unique( array_map( trim( ... ) , explode( Char::COMMA , $types ) ) ) ) : [] ;
        $since = self::momentOf( $query[ MediaShareEventField::SINCE ] ?? null ) ;
        $until = self::momentOf( $query[ MediaShareEventField::UNTIL ] ?? null ) ;

        $known = MediaShareEventType::enums() ;

        foreach ( [ MediaShareEventField::TYPE => array_all( $types , static fn( string $type ) :bool => in_array( $type , $known , true ) ) , MediaShareEventField::SINCE => $since !== false , MediaShareEventField::UNTIL => $until !== false ] as $filter => $valid )
        {
            if ( !$valid )
            {
                return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The filter "%s" of the journal cannot be read.' , $filter ) , [ Output::REASON => $filter ] ) ;
            }
        }

        $limit  = min( self::MAX_LIMIT , self::whole( $query[ Output::LIMIT ] ?? null , self::LIMIT , 1 ) ) ;
        $offset = self::whole( $query[ Output::OFFSET ] ?? null , 0 , 0 ) ;

        [ $lines , $total ] = $read( $types , $since ?: null , $until ?: null , $limit , $offset ) ;

        $names   = [] ;
        $objects = [] ;
        $people  = [] ;
        $served  = array_map( fn( object $line ) :array => $this->served( $line , $reader , $names , $objects , $people ) , $lines ) ;

        return $this->success
        (
            $request ,
            $response ,
            $served ,
            [
                Output::COUNT  => count( $served ) ,
                Output::LIMIT  => $limit ,
                Output::OFFSET => $offset ,
                Output::TOTAL  => $total ,
            ]
        ) ;
    }

    /**
     * Serves a line : its kind, its moment, the link, the folder and the media named, what it tells more.
     *
     * Who administers a closed folder without reading it reads the names of the folder itself and of its own links only.
     *
     * @param object                                $line    The line.
     * @param array{0: bool, 1: bool, 2: ?string}   $reader  What the caller reads : the names, the addresses, the
     *                                                       closed folder he administers without reading it.
     * @param array<string, ?string>                $names   The names already read.
     * @param array<string, ?string>                $objects The folders the links read are made on.
     * @param array<string, array<string, ?string>> $people  The users already read.
     *
     * @return array<string, mixed>
     */
    private function served( object $line , array $reader , array &$names , array &$objects , array &$people ) :array
    {
        [ $showsNames , $ip , $closed ] = $reader ;

        $fields = get_object_vars( $line ) ;
        $user   = $fields[ MediaShareEventField::USER ] ?? null ;
        $named  = function( string $field , string $type , bool $shown = true ) use ( $fields , &$names ) :?array
        {
            $key = $fields[ $field ] ?? null ;

            if ( !is_string( $key ) || $key === Char::EMPTY )
            {
                return null ;
            }

            return $shown ? [ Schema::_KEY => $key , Schema::NAME => $this->nameOf( $type , $key , $names ) ] : [ Schema::_KEY => $key ] ;
        } ;

        $served =
        [
            Schema::_KEY                 => $fields[ Schema::_KEY ] ?? null ,
            MediaShareEventField::TYPE   => $fields[ Schema::ADDITIONAL_TYPE ] ?? null ,
            MediaShareEventField::TIME   => $fields[ Schema::START_TIME ] ?? null ,
            MediaShareEventField::USER   => is_string( $user ) && $user !== Char::EMPTY ? $this->personOf( $user , $people ) : null ,
            MediaShareEventField::LINK   => $named( MediaShareEventField::LINK   , MediaShareEventField::LINK , $showsNames || $this->folderOfLink( $fields[ MediaShareEventField::LINK ] ?? null , $objects ) === $closed ) ,
            MediaShareEventField::FOLDER => $named( MediaShareEventField::FOLDER , MediaShareObject::FOLDER   , $showsNames || ( $fields[ MediaShareEventField::FOLDER ] ?? null ) === $closed ) ,
            MediaShareEventField::MEDIA  => $named( MediaShareEventField::MEDIA  , MediaShareObject::MEDIA    , $showsNames ) ,
        ] ;

        foreach ( [ MediaShareEventField::BYTES , MediaShareEventField::FILES , MediaShareEventField::ATTEMPTS ] as $field )
        {
            if ( array_key_exists( $field , $fields ) )
            {
                $served[ $field ] = $fields[ $field ] ;
            }
        }

        if ( $ip )
        {
            $served[ MediaShareEventField::IP ] = $fields[ MediaShareEventField::IP ] ?? null ;
        }

        return $served ;
    }

    /**
     * Reads a whole number of the query.
     */
    private static function whole( mixed $value , int $default , int $min ) :int
    {
        return is_numeric( $value ) && (int) $value >= $min ? (int) $value : $default ;
    }
}
