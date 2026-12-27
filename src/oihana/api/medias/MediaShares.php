<?php

namespace oihana\api\medias ;

use Closure ;
use DateMalformedStringException ;
use InvalidArgumentException ;

use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareMailStatus ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRecipient ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\api\medias\enums\MediaShareStatus ;
use oihana\api\medias\exceptions\MediaShareRefusedException ;
use oihana\api\medias\traits\MediaMomentTrait ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Logic ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\core\date\DateFormat ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\constants\UserStatus ;
use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\api\medias\helpers\mediaDocumentFields ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\lessThan ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\date\formatDate ;
use function oihana\core\date\parseDateTime ;
use function oihana\core\objects\toAssociativeArray ;
use function oihana\core\strings\key ;
use function oihana\core\strings\predicates ;

/**
 * The shares of the media library : a folder — and all it holds — or a media, opened to a user or to every user of a
 * role, with a role ({@see MediaShareRole}). A share is an edge, from the object to its recipient ; one object is shared
 * once with one recipient.
 *
 * - {@see create()} makes a share, {@see update()} changes its rights or its end, {@see remove()} removes it ;
 * - {@see of()} reads the shares of an object, {@see received()} those a user receives — himself or through his roles ;
 * - {@see expired()} reads those ended long enough to be purged, {@see removeOf()} those of an object ;
 * - {@see present()} serves shares with their ends named and their state ;
 * - {@see isFor()} tells whether a share is made to a user, {@see emailOf()} reads the address of its recipient and
 *   {@see markNotified()} keeps the date its mail left ({@see MediaShareNotifier}).
 *
 * ```php
 * $shares = new MediaShares
 * (
 *     $edges ,
 *     [ 'folder' => $folders , 'media' => $medias , 'user' => $users , 'role' => $roles ] ,
 *     [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
 *     $memberships
 * ) ;
 *
 * $folder = $shares->object( 'folder' , '200' ) ;
 * $shares->create( 'folder' , $folder , 'user' , '4711' , [ 'role' => 'view' ] , author : '1203' ) ;
 * ```
 *
 * A refusal throws a {@see MediaShareRefusedException}, whose reason says why ({@see MediaShareRefusal}). Whether the
 * caller may share the object, and up to which role, is asked before : the caller gives his ceiling.
 *
 * An end of a share is stored as an id, `<collection>/<key>`, the collection of its type.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaShares
{
    /**
     * Creates the shares.
     *
     * - `$shares` : the model of the edges of the shares ;
     * - `$ends` : the model of each type of end — the folders, the media, the users, the roles —, by type
     *   ({@see MediaShareObject}, {@see MediaShareRecipient}) ;
     * - `$collections` : the collection of each type of end, by type ;
     * - `$memberships` : the model of the edges from the users to their roles ;
     * - `$clock` : returns the current date, as `now()` writes it ; `now()` when null ;
     * - `$internalExpires` : the most days a share lasts, and its default ; null for no end ;
     * - `$expiredRetention` : the days an ended share is kept before the purge ;
     * - `$catalogues` : the catalogues, to name the catalogue of a share ({@see present()}) ; null serves its key only.
     *
     * @param CountModel&DeleteModel&GetModel&InsertModel&ListModel&UpdateModel $shares           The edges of the shares.
     * @param array<string, GetModel>                                            $ends             The model of each end.
     * @param array<string, string>                                              $collections      The collection of each end.
     * @param ListModel                                                          $memberships      The roles of the users.
     * @param Closure():string|null                                              $clock            The clock.
     * @param int|null                                                           $internalExpires  The longest a share lasts.
     * @param int                                                                $expiredRetention The days an ended share is kept.
     * @param MediaCatalogues|null                                               $catalogues       The catalogues.
     *
     * @throws InvalidArgumentException When a type of end has no model or no collection.
     */
    public function __construct
    (
        private CountModel&DeleteModel&GetModel&InsertModel&ListModel&UpdateModel $shares ,
        private array                                                             $ends ,
        private array                                                             $collections ,
        private ListModel                                                         $memberships ,
        private ?Closure                                                          $clock            = null ,
        private ?int                                                              $internalExpires  = null ,
        private int                                                               $expiredRetention = 30 ,
        private ?MediaCatalogues                                                  $catalogues       = null
    )
    {
        foreach ( self::TYPES as $type )
        {
            if ( !( $this->ends[ $type ] ?? null ) instanceof GetModel || !is_string( $this->collections[ $type ] ?? null ) || $this->collections[ $type ] === Char::EMPTY )
            {
                throw new InvalidArgumentException( sprintf( 'The shares need the model and the collection of the type "%s".' , $type ) ) ;
            }
        }
    }

    use MediaMomentTrait ;

    /**
     * The bind variable of the date before which an ended share is purged.
     */
    public const string BIND_BEFORE = 'mediaSharesBefore' ;

    /**
     * The bind variable of the start of the edges : the object.
     */
    public const string BIND_FROM = 'mediaSharesFrom' ;

    /**
     * The bind variable of the user whose roles are read.
     */
    public const string BIND_MEMBER = 'mediaSharesMember' ;

    /**
     * The bind variable of the current date, against which the end of a share is compared.
     */
    public const string BIND_NOW = 'mediaSharesNow' ;

    /**
     * The bind variable of the end of the edges : the recipient, or the recipients.
     */
    public const string BIND_TO = 'mediaSharesTo' ;

    /**
     * The fields of each type of end, read to check it, to name it, and to tell what a caller may do with it.
     */
    public const array END_FIELDS =
    [
        MediaShareObject::FOLDER =>
        [
            Schema::_KEY           => Filter::DEFAULT ,
            Schema::NAME           => Filter::DEFAULT ,
            Schema::AUTHOR         => Filter::DEFAULT ,
            MediaProp::ANCESTORS   => Filter::DEFAULT ,
            MediaProp::CATALOGUE   => Filter::DEFAULT ,
            MediaProp::CLOSED_DATE => Filter::DEFAULT ,
            MediaProp::CLOSED_IN   => Filter::DEFAULT ,
            MediaProp::COLOR       => Filter::DEFAULT ,
        ] ,
        MediaShareObject::MEDIA =>
        [
            Schema::_KEY         => Filter::DEFAULT  ,
            Schema::NAME         => Filter::DEFAULT  ,
            Schema::AUTHOR       => Filter::DEFAULT  ,
            Schema::CONTRIBUTOR  => Filter::DEFAULT  ,
            Schema::OWNER        => Filter::DEFAULT  ,
            MediaProp::ANCESTORS => Filter::DEFAULT  ,
            MediaProp::CATALOGUE => Filter::DEFAULT  ,
            MediaProp::CLOSED_IN => Filter::DEFAULT  ,
            MediaProp::NATURE    => Filter::DEFAULT  ,
            MediaProp::TRASHED   => Filter::DATETIME ,
        ] ,
        MediaShareRecipient::ROLE =>
        [
            Schema::_KEY           => Filter::DEFAULT ,
            Schema::NAME           => Filter::DEFAULT ,
            Schema::ALTERNATE_NAME => Filter::DEFAULT ,
            MediaProp::COLOR       => Filter::DEFAULT ,
        ] ,
        MediaShareRecipient::USER =>
        [
            Schema::_KEY        => Filter::DEFAULT ,
            Schema::EMAIL       => Filter::DEFAULT ,
            Schema::FAMILY_NAME => Filter::DEFAULT ,
            Schema::GIVEN_NAME  => Filter::DEFAULT ,
            Schema::STATUS      => Filter::DEFAULT ,
        ] ,
    ] ;

    /**
     * The fields of a share read. Its `author` is a join : the model of the shares spreads
     * {@see \oihana\api\medias\helpers\mediaAccountJoins()} in its `AQL::JOINS`.
     */
    public const array FIELDS =
    [
        Schema::_KEY                 => Filter::DEFAULT  ,
        Schema::_FROM                => Filter::DEFAULT  ,
        Schema::_TO                  => Filter::DEFAULT  ,
        MediaProp::CATALOGUE         => Filter::DEFAULT  ,
        MediaShareField::ROLE        => Filter::DEFAULT  ,
        MediaShareField::ALL_FILES   => Filter::BOOL     ,
        MediaShareField::CAN_SHARE   => Filter::BOOL     ,
        MediaShareField::EXPIRES     => Filter::DEFAULT  ,
        MediaShareField::MAIL_ASKED  => Filter::DEFAULT  ,
        MediaShareField::MAIL_STATUS => Filter::DEFAULT  ,
        MediaShareField::NOTIFIED    => Filter::DEFAULT  ,
        Schema::AUTHOR               => Filter::JOIN     ,
        Schema::CREATED              => Filter::DATETIME ,
        Schema::MODIFIED             => Filter::DATETIME ,
    ] ;

    /**
     * How long a mail waits for the response to be sent, in seconds, before it is said not to have left.
     */
    public const int MAIL_PENDING_SECONDS = 300 ;

    /**
     * The fields of an edge from a user to a role.
     */
    public const array MEMBERSHIP_FIELDS =
    [
        Schema::_TO => Filter::DEFAULT ,
    ] ;

    /**
     * The rights a body may give a share.
     */
    public const array RIGHTS =
    [
        MediaShareField::ALL_FILES ,
        MediaShareField::CAN_SHARE ,
        MediaShareField::EXPIRES   ,
        MediaShareField::ROLE      ,
    ] ;

    /**
     * The types of the ends of a share : those of an object, then those of a recipient.
     */
    public const array TYPES =
    [
        MediaShareObject::FOLDER    ,
        MediaShareObject::MEDIA     ,
        MediaShareRecipient::ROLE   ,
        MediaShareRecipient::USER   ,
    ] ;

    /**
     * Shares an object with a recipient.
     *
     * 1. A media of the trash is not shared : {@see MediaShareRefusal::TRASHED} ; nor is what a closed folder holds :
     *    {@see MediaShareRefusal::CLOSED}.
     * 2. The recipient is a user — known, not disabled, not the author — or a role : else
     *    {@see MediaShareRefusal::RECIPIENT}. A closed folder is shared with a user only.
     * 3. The rights ({@see self::RIGHTS}) : a role, `allFiles` and `canShare` with contribute only, an end to come
     *    within the longest a share lasts ; else {@see MediaShareRefusal::RIGHTS} or {@see MediaShareRefusal::EXPIRES}.
     *    No end given takes the default one. A role above the ceiling : {@see MediaShareRefusal::TOO_MUCH}.
     *    Nobody gives more than he holds : with offers, one of them holds the role, the options and the end — else
     *    {@see MediaShareRefusal::TOO_MUCH}, or {@see MediaShareRefusal::EXPIRES} for the end alone. No end given takes
     *    the end of the offer, when it comes before the default one.
     * 4. The object is not shared with the recipient yet : else {@see MediaShareRefusal::ALREADY_SHARED}, with the key
     *    of the share.
     *
     * @param string              $type          The type of the object, one of {@see MediaShareObject}.
     * @param object              $object        The object, as {@see object()} reads it.
     * @param string              $recipientType The type of the recipient, one of {@see MediaShareRecipient}.
     * @param string              $recipient     The key of the recipient.
     * @param array<string,mixed> $rights        The rights, by name ({@see self::RIGHTS}).
     * @param string|null         $author        The key of the user who shares.
     * @param string              $ceiling       The highest role the author may give, one of {@see MediaShareRole}.
     * @param list<MediaShareGrant> $offers      The most the author may give, when he shares without the capability of
     *                                           the catalogue ({@see MediaAccess::offers()}) ; empty bounds nothing more.
     *
     * @return object The share, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     * @throws MediaShareRefusedException When the share is refused.
     */
    public function create
    (
        string  $type ,
        object  $object ,
        string  $recipientType ,
        string  $recipient ,
        array   $rights ,
        ?string $author  = null ,
        string  $ceiling = MediaShareRole::MANAGE ,
        array   $offers  = []
    )
    :object
    {
        if ( $type === MediaShareObject::MEDIA && ( $object->{ MediaProp::TRASHED } ?? null ) !== null )
        {
            throw self::refuse( MediaShareRefusal::TRASHED , 'A media of the trash is not shared.' ) ;
        }

        $closedIn = MediaShareRights::keyOf( $object->{ MediaProp::CLOSED_IN } ?? null ) ;

        if ( $closedIn !== Char::EMPTY && ( $type !== MediaShareObject::FOLDER || $closedIn !== MediaShareRights::keyOf( $object ) ) )
        {
            throw self::refuse( MediaShareRefusal::CLOSED , 'What a closed folder holds is not shared apart : share the folder.' ) ;
        }

        if ( $closedIn !== Char::EMPTY && $recipientType !== MediaShareRecipient::USER )
        {
            throw self::refuse( MediaShareRefusal::RECIPIENT , 'A closed folder is shared with users only, one by one.' ) ;
        }

        $to     = $this->recipientId( $recipientType , $recipient , $author ) ;
        $fields = $this->bounded( $this->rights( $rights , [] , $ceiling ) , $offers , !array_key_exists( MediaShareField::EXPIRES , $rights ) ) ;
        $from   = $this->idOf( $type , self::text( $object , Schema::_KEY ) ?? Char::EMPTY ) ;
        $twin   = $this->between( $from , $to ) ;

        if ( $twin !== null )
        {
            throw self::refuse( MediaShareRefusal::ALREADY_SHARED , 'The object is already shared with the recipient : change the share.' , self::text( $twin , Schema::_KEY ) ) ;
        }

        $share = $this->shares->insert
        ([
            Arango::DOC =>
            [
                Schema::_FROM        => $from ,
                Schema::_TO          => $to ,
                MediaProp::CATALOGUE => self::text( $object , MediaProp::CATALOGUE ) ,
                ...$fields ,
                Schema::AUTHOR       => $author ,
            ] ,
        ]) ;

        $key = is_object( $share ) ? self::text( $share , Schema::_KEY ) : null ;

        return ( $key === null ? null : $this->get( $key ) ) ?? ( is_object( $share ) ? $share : (object) [] ) ;
    }

    /**
     * Refuses a change that leaves a closed folder without anyone to manage it : its last share that manages it — to a
     * user not disabled, without an end, unless the shares always have one — is neither removed, lowered nor bounded.
     *
     * @param object                   $share   The share to change, as {@see get()} reads it.
     * @param array<string,mixed>|null $changes The rights changed, by name ; null when the share is removed.
     *
     * @return void
     *
     * @throws BindException
     * @throws MediaShareRefusedException When it is the last one : {@see MediaShareRefusal::LAST_MANAGER}.
     */
    public function assertManaged( object $share , ?array $changes = null ) :void
    {
        $object = $this->objectOf( $share ) ;

        if ( $object === null || $object[ 0 ] !== MediaShareObject::FOLDER || !$this->keeps( $share ) )
        {
            return ;
        }

        if ( $changes !== null && $this->keeps( (object) [ ...get_object_vars( $share ) , ...$changes ] ) )
        {
            return ;
        }

        $folder = $this->end( MediaShareObject::FOLDER , $object[ 1 ] ) ;

        if ( $folder === null || MediaShareRights::keyOf( $folder->{ MediaProp::CLOSED_IN } ?? null ) !== $object[ 1 ] )
        {
            return ;
        }

        $key = self::text( $share , Schema::_KEY ) ;

        if ( !array_any( $this->of( ...$object ) , fn( object $other ) :bool => self::text( $other , Schema::_KEY ) !== $key && $this->keeps( $other ) && $this->isEnabled( $other ) ) )
        {
            throw self::refuse( MediaShareRefusal::LAST_MANAGER , 'A closed folder keeps someone who manages it, without an end : share it with another one first.' ) ;
        }
    }

    /**
     * Counts the shares closing a folder would pause : those of what it holds, and those made on it to a role.
     *
     * @param string       $folder  The key of the folder.
     * @param list<string> $folders The keys of the folders it holds.
     * @param list<string> $medias  The keys of the media it holds.
     *
     * @return int
     *
     * @throws BindException
     */
    public function countPaused( string $folder , array $folders , array $medias ) :int
    {
        $ids =
        [
            ...array_map( fn( string $key ) :string => $this->idOf( MediaShareObject::FOLDER , $key ) , $folders ) ,
            ...array_map( fn( string $key ) :string => $this->idOf( MediaShareObject::MEDIA  , $key ) , $medias  ) ,
        ] ;

        $binds  = [] ;
        $paused = $ids === [] ? [] : self::objects
        (
            $this->shares->list
            ([
                Arango::CONDITIONS   => [ in( key( Schema::_FROM , AQL::DOC ) , aqlBind( $ids , $binds , self::BIND_FROM ) ) ] ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => self::FIELDS ,
            ])
        ) ;

        $roles = array_filter
        (
            $this->of( MediaShareObject::FOLDER , $folder ) ,
            fn( object $share ) :bool => ( $this->recipientOf( $share )[ 0 ] ?? null ) !== MediaShareRecipient::USER
        ) ;

        return count( array_filter( [ ...$paused , ...$roles ] , fn( object $share ) :bool => $this->statusOf( $share ) === MediaShareStatus::ACTIVE ) ) ;
    }

    /**
     * Returns the address of the recipient of a share : a user, not disabled, with an address.
     *
     * @param object $share The share.
     *
     * @return string|null The address ; null for a role, a user gone or disabled, or a user without an address.
     */
    public function emailOf( object $share ) :?string
    {
        $recipient = $this->recipientOf( $share ) ;

        if ( $recipient === null || $recipient[ 0 ] !== MediaShareRecipient::USER )
        {
            return null ;
        }

        $user = $this->end( MediaShareRecipient::USER , $recipient[ 1 ] ) ;

        if ( $user === null || ( $user->{ Schema::STATUS } ?? null ) === UserStatus::DISABLED )
        {
            return null ;
        }

        return self::text( $user , Schema::EMAIL ) ;
    }

    /**
     * Returns the shares ended long enough to be purged : their end is older than the days they are kept.
     *
     * @param int|null $limit The most shares returned ; null for all of them.
     *
     * @return list<object> The shares, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     * @throws DateMalformedStringException
     */
    public function expired( ?int $limit = null ) :array
    {
        $binds  = [] ;
        $before = $this->moment()->modify( sprintf( '-%d days' , $this->expiredRetention ) ) ;

        $init =
        [
            Arango::CONDITIONS   =>
            [
                notEqual( key( MediaShareField::EXPIRES , AQL::DOC ) , AQL::NULL ) ,
                lessThan( key( MediaShareField::EXPIRES , AQL::DOC ) , aqlBind( formatDate( $before , DateFormat::ZULU ) , $binds , self::BIND_BEFORE ) ) ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ] ;

        if ( $limit !== null )
        {
            $init[ Arango::LIMIT ] = $limit ;
        }

        return self::objects( $this->shares->list( $init ) ) ;
    }

    /**
     * Returns a share.
     *
     * @param string $key The key of the share.
     *
     * @return object|null The share, with the fields of {@see self::FIELDS} ; null when no share has the key.
     */
    public function get( string $key ) :?object
    {
        $share = $this->shares->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::VALUE        => $key ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        return is_object( $share ) ? $share : null ;
    }

    /**
     * Returns what the shares a user receives open to him — to him and to each of his roles, those which still hold :
     * the folders and the media shared, each with what its shares give : the role, `allFiles`, `canShare` and the end.
     *
     * @param string $user The key of the user.
     *
     * @return MediaShareRights
     *
     * @throws BindException
     */
    public function grants( string $user ) :MediaShareRights
    {
        $folders  = [] ;
        $media    = [] ;
        $personal = [] ;
        $self     = $this->idOf( MediaShareRecipient::USER , $user ) ;

        foreach ( $this->received( $user ) as $share )
        {
            $object = $this->objectOf( $share ) ;

            if ( $object === null )
            {
                continue ;
            }

            $grant = new MediaShareGrant
            (
                self::text( $share , MediaShareField::ROLE ) ?? MediaShareRole::VIEW ,
                ( $share->{ MediaShareField::ALL_FILES } ?? false ) === true ,
                ( $share->{ MediaShareField::CAN_SHARE } ?? false ) === true ,
                self::text( $share , MediaShareField::EXPIRES )
            ) ;

            if ( $object[ 0 ] === MediaShareObject::FOLDER )
            {
                $folders[ $object[ 1 ] ][] = $grant ;

                if ( self::text( $share , Schema::_TO ) === $self )
                {
                    $personal[ $object[ 1 ] ][] = $grant ;
                }
            }
            else
            {
                $media[ $object[ 1 ] ][] = $grant ;
            }
        }

        return new MediaShareRights( $folders , $media , $personal ) ;
    }

    /**
     * Gives a user the share that manages a folder, without an end : the one who closes it. His share, if any, is raised
     * to it.
     *
     * @param object $folder The folder : its key and its catalogue.
     * @param string $user   The key of the user.
     *
     * @return void
     *
     * @throws BindException
     */
    public function hold( object $folder , string $user ) :void
    {
        $from   = $this->idOf( MediaShareObject::FOLDER , self::text( $folder , Schema::_KEY ) ?? Char::EMPTY ) ;
        $to     = $this->idOf( MediaShareRecipient::USER , $user ) ;
        $twin   = $this->between( $from , $to ) ;
        $rights =
        [
            MediaShareField::ROLE      => MediaShareRole::MANAGE ,
            MediaShareField::ALL_FILES => false ,
            MediaShareField::CAN_SHARE => false ,
            MediaShareField::EXPIRES   => null ,
        ] ;

        if ( $twin === null )
        {
            $this->shares->insert
            ([
                Arango::DOC =>
                [
                    Schema::_FROM        => $from ,
                    Schema::_TO          => $to ,
                    MediaProp::CATALOGUE => self::text( $folder , MediaProp::CATALOGUE ) ,
                    ...$rights ,
                    Schema::AUTHOR       => $user ,
                ] ,
            ]) ;

            return ;
        }

        if ( ( $twin->{ MediaShareField::ROLE } ?? null ) !== MediaShareRole::MANAGE || self::text( $twin , MediaShareField::EXPIRES ) !== null )
        {
            $this->shares->update( [ Arango::DOC => $rights , Arango::VALUE => self::text( $twin , Schema::_KEY ) ] ) ;
        }
    }

    /**
     * Returns whether a share is made to a user : to him, or to one of his roles — ended or not.
     *
     * @param object $share The share.
     * @param string $user  The key of the user.
     *
     * @return bool
     *
     * @throws BindException
     */
    public function isFor( object $share , string $user ) :bool
    {
        return in_array( self::text( $share , Schema::_TO ) , $this->recipientsOf( $user ) , true ) ;
    }

    /**
     * Returns whether a share is paused : its object lies in a closed folder, and it is not a share of that folder to a
     * user.
     *
     * @param object $share The share.
     *
     * @return bool
     */
    public function isPaused( object $share ) :bool
    {
        $object = $this->objectOf( $share ) ;
        $end    = $object === null ? null : $this->end( ...$object ) ;

        return $end !== null && $this->pauses( $share , $end ) ;
    }

    /**
     * Returns what became of the last mail asked for a share. A mail that waits for longer than
     * {@see self::MAIL_PENDING_SECONDS} did not leave : what was to send it was stopped. A share told before the state
     * was kept has a date only : its mail left.
     *
     * @param object $share The share, as {@see get()} reads it.
     *
     * @return string|null One of {@see MediaShareMailStatus} ; null when no mail was asked.
     */
    public function mailStatusOf( object $share ) :?string
    {
        $status = self::text( $share , MediaShareField::MAIL_STATUS ) ;

        if ( $status === null )
        {
            return self::text( $share , MediaShareField::NOTIFIED ) === null ? null : MediaShareMailStatus::SENT ;
        }

        if ( $status !== MediaShareMailStatus::PENDING )
        {
            return $status ;
        }

        $asked = parseDateTime( self::text( $share , MediaShareField::MAIL_ASKED ) ) ;

        return $asked !== null && $this->moment()->getTimestamp() - $asked->getTimestamp() < self::MAIL_PENDING_SECONDS
             ? MediaShareMailStatus::PENDING
             : MediaShareMailStatus::FAILED ;
    }

    /**
     * Returns the shares that let someone manage folders : made to a user known and not disabled, and which still hold.
     *
     * @param list<string> $folders The keys of the folders.
     *
     * @return array<list<object>> The shares, with the fields of {@see self::FIELDS}, by key of folder ; a folder nobody
     *                             manages is not named.
     *
     * @throws BindException
     */
    public function managers( array $folders ) :array
    {
        if ( $folders === [] )
        {
            return [] ;
        }

        $binds  = [] ;
        $ids    = array_map( fn( string $key ) :string => $this->idOf( MediaShareObject::FOLDER , $key ) , $folders ) ;
        $shares = self::objects
        (
            $this->shares->list
            ([
                Arango::CONDITIONS   => [ in( key( Schema::_FROM , AQL::DOC ) , aqlBind( $ids , $binds , self::BIND_FROM ) ) ] ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => self::FIELDS ,
            ])
        ) ;

        $managers = [] ;

        foreach ( $shares as $share )
        {
            $object = $this->objectOf( $share ) ;

            if
            (
                $object !== null
                && self::text( $share , MediaShareField::ROLE ) === MediaShareRole::MANAGE
                && $this->statusOf( $share ) === MediaShareStatus::ACTIVE
                && $this->isEnabled( $share )
            )
            {
                $managers[ $object[ 1 ] ][] = $share ;
            }
        }

        return $managers ;
    }

    /**
     * Keeps what became of the mail of a share : with `pending`, the date it was asked ; with `sent`, the date it left.
     * A mail that does not leave keeps the date of the last one that did.
     *
     * @param string $key    The key of the share.
     * @param string $status One of {@see MediaShareMailStatus}.
     *
     * @return object|null The share, read again ; null when no share has the key.
     */
    public function markMail( string $key , string $status ) :?object
    {
        $fields = [ MediaShareField::MAIL_STATUS => $status ] ;
        $dated  = match ( $status )
        {
            MediaShareMailStatus::PENDING => MediaShareField::MAIL_ASKED ,
            MediaShareMailStatus::SENT    => MediaShareField::NOTIFIED ,
            default                       => null ,
        } ;

        if ( $dated !== null )
        {
            $fields[ $dated ] = formatDate( $this->moment() , DateFormat::ZULU ) ;
        }

        $this->shares->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;

        return $this->get( $key ) ;
    }

    /**
     * Returns an object that may be shared.
     *
     * @param string $type The type of the object, one of {@see MediaShareObject}.
     * @param string $key  Its key.
     *
     * @return object|null The object, with the fields of {@see self::END_FIELDS} ; null when it does not exist.
     *
     * @throws InvalidArgumentException When the type is not one of an object.
     */
    public function object( string $type , string $key ) :?object
    {
        if ( !MediaShareObject::includes( $type , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'The type "%s" is not one of an object of a share.' , $type ) ) ;
        }

        return $this->end( $type , $key ) ;
    }

    /**
     * Returns the type and the key of the object of a share.
     *
     * @param object $share The share.
     *
     * @return array{0: string, 1: string}|null The type ({@see MediaShareObject}) and the key ; null when the start of
     *                                          the edge cannot be read.
     */
    public function objectOf( object $share ) :?array
    {
        $end = $this->endOf( self::text( $share , Schema::_FROM ) ) ;

        return $end !== null && MediaShareObject::includes( $end[ 0 ] , true ) ? $end : null ;
    }

    /**
     * Returns the shares of an object, the oldest first.
     *
     * @param string $type The type of the object, one of {@see MediaShareObject}.
     * @param string $key  Its key.
     *
     * @return list<object> The shares, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     */
    public function of( string $type , string $key ) :array
    {
        $binds = [] ;

        $shares = self::objects
        (
            $this->shares->list
            ([
                Arango::CONDITIONS   => [ equal( key( Schema::_FROM , AQL::DOC ) , aqlBind( $this->idOf( $type , $key ) , $binds , self::BIND_FROM ) ) ] ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => self::FIELDS ,
            ])
        ) ;

        usort( $shares , static fn( object $a , object $b ) :int => strcmp( self::text( $a , Schema::CREATED ) ?? Char::EMPTY , self::text( $b , Schema::CREATED ) ?? Char::EMPTY ) ) ;

        return $shares ;
    }

    /**
     * Returns a user, to name him or to write to him.
     *
     * @param string $key The key of the user.
     *
     * @return object|null The user, with the fields of {@see self::END_FIELDS} ; null when no user has the key.
     */
    public function user( string $key ) :?object
    {
        return $this->end( MediaShareRecipient::USER , $key ) ;
    }

    /**
     * Whether a user owns a media, in the trash or out of it.
     *
     * @param string $user The key of the user.
     *
     * @return bool
     */
    public function owns( string $user ) :bool
    {
        if ( $user === Char::EMPTY )
        {
            return false ;
        }

        return is_object
        (
            $this->ends[ MediaShareObject::MEDIA ]->get
            ([
                Arango::KEY          => Schema::OWNER ,
                Arango::VALUE        => $user ,
                Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
            ])
        ) ;
    }

    /**
     * Serves shares : the ends named — the object with its type, its key, its name, and its color when it is a folder ;
     * the recipient with its type, its key, and its name (a user, his given and his family names ; a role, its name, its
     * labels and its color) —, the catalogue named — its key, its name, its labels and its color, and what it takes
     * ({@see catalogueOf()}) —, the rights, the state ({@see MediaShareStatus}) and that of the last mail asked ({@see MediaShareMailStatus}). An end
     * that is gone is served with its key only ; a catalogue that is gone, or with no register of the catalogues, with
     * its key only.
     *
     * ```json
     * {
     *     "_key"      : "9001" ,
     *     "object"    : { "additionalType" : "folder" , "_key" : "200" , "name" : "Decks" , "color" : "#1565C0" } ,
     *     "recipient" : { "additionalType" : "role" , "_key" : "41" , "name" : "sellers" , "alternateName" : { "en" : "Sellers" } , "color" : "#F97316" } ,
     *     "catalogue" : { "_key" : "posters" , "name" : "posters" , "alternateName" : { "en" : "Posters" } , "color" : "#2E7D32" ,
     *                     "mimeTypes" : [ "image/*" ] , "maxBytes" : 20971520 , "photoData" : { "location" : "ask" } ,
     *                     "captures" : [ { "additionalType" : "voice" , "maxDuration" : 300 } ] , "embeds" : [ "youtube" ] ,
     *                     "autoPublish" : false } ,
     *     "role"      : "view" ,
     *     "allFiles"  : false ,
     *     "canShare"  : false ,
     *     "expires"   : null ,
     *     "status"    : "active" ,
     *     "mailStatus": "sent" ,
     *     "notified"  : "2026-12-21T09:12:00Z" ,
     *     "author"    : { "_key" : "1203" , "givenName" : "Lea" , "familyName" : "Dubois" } ,
     *     "created"   : "2026-12-21T09:12:00.000Z" ,
     *     "modified"  : "2026-12-21T09:12:00.000Z"
     * }
     * ```
     *
     * @param list<object> $shares The shares, with the fields of {@see self::FIELDS}.
     *
     * @return list<array<string, mixed>>
     */
    public function present( array $shares ) :array
    {
        $catalogues = [] ;
        $ends       = [] ;
        $names      = [] ;
        $served     = [] ;

        foreach ( $shares as $share )
        {
            $from   = self::text( $share , Schema::_FROM ) ;
            $object = $this->named( $from , $names , $ends ) ;
            $end    = $from === null ? null : ( $ends[ $from ] ?? null ) ;
            $status = $this->statusOf( $share ) ;

            $served[] =
            [
                Schema::_KEY                 => self::text( $share , Schema::_KEY ) ,
                MediaShareField::OBJECT      => $object ,
                MediaShareField::RECIPIENT   => $this->named( self::text( $share , Schema::_TO ) , $names , $ends ) ,
                MediaProp::CATALOGUE         => $this->catalogueOf( self::text( $share , MediaProp::CATALOGUE ) , $catalogues ) ,
                MediaShareField::ROLE        => self::text( $share , MediaShareField::ROLE ) ,
                MediaShareField::ALL_FILES   => ( $share->{ MediaShareField::ALL_FILES } ?? false ) === true ,
                MediaShareField::CAN_SHARE   => ( $share->{ MediaShareField::CAN_SHARE } ?? false ) === true ,
                MediaShareField::EXPIRES     => self::text( $share , MediaShareField::EXPIRES ) ,
                MediaShareField::STATUS      => $status === MediaShareStatus::ACTIVE && $end !== null && $this->pauses( $share , $end ) ? MediaShareStatus::PAUSED : $status ,
                MediaShareField::MAIL_STATUS => $this->mailStatusOf( $share ) ,
                MediaShareField::NOTIFIED    => self::text( $share , MediaShareField::NOTIFIED ) ,
                Schema::AUTHOR               => $share->{ Schema::AUTHOR } ?? null ,
                Schema::CREATED              => $share->{ Schema::CREATED } ?? null ,
                Schema::MODIFIED             => $share->{ Schema::MODIFIED } ?? null ,
            ] ;
        }

        return $served ;
    }

    /**
     * Returns the shares a user receives, which still hold : those made to him, and those made to one of his roles —
     * the most recent first.
     *
     * @param string      $user      The key of the user.
     * @param string|null $type      Only the shares of this type of object ({@see MediaShareObject}) ; null for both.
     * @param string|null $catalogue Only the shares of this catalogue ; null for all.
     *
     * @return list<object> The shares, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     */
    public function received( string $user , ?string $type = null , ?string $catalogue = null ) :array
    {
        $binds = [] ;
        $field = key( MediaShareField::EXPIRES , AQL::DOC ) ;

        $shares = self::objects
        (
            $this->shares->list
            ([
                Arango::CONDITIONS   =>
                [
                    in( key( Schema::_TO , AQL::DOC ) , aqlBind( $this->recipientsOf( $user ) , $binds , self::BIND_TO ) ) ,
                    predicates
                    (
                        [
                            equal( $field , AQL::NULL ) ,
                            greaterThan( $field , aqlBind( formatDate( $this->moment() , DateFormat::ZULU ) , $binds , self::BIND_NOW ) ) ,
                        ] ,
                        Logic::OR ,
                        true
                    ) ,
                ] ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => self::FIELDS ,
            ])
        ) ;

        $shares = array_values
        (
            array_filter
            (
                $shares ,
                fn( object $share ) :bool =>
                       ( $type      === null || ( $this->objectOf( $share )[ 0 ] ?? null ) === $type )
                    && ( $catalogue === null || self::text( $share , MediaProp::CATALOGUE ) === $catalogue )
            )
        ) ;

        usort( $shares , static fn( object $a , object $b ) :int => strcmp( self::text( $b , Schema::CREATED ) ?? Char::EMPTY , self::text( $a , Schema::CREATED ) ?? Char::EMPTY ) ) ;

        return $shares ;
    }

    /**
     * Returns the type and the key of the recipient of a share.
     *
     * @param object $share The share.
     *
     * @return array{0: string, 1: string}|null The type ({@see MediaShareRecipient}) and the key ; null when the end of
     *                                          the edge cannot be read.
     */
    public function recipientOf( object $share ) :?array
    {
        $end = $this->endOf( self::text( $share , Schema::_TO ) ) ;

        return $end !== null && MediaShareRecipient::includes( $end[ 0 ] , true ) ? $end : null ;
    }

    /**
     * Removes shares.
     *
     * @param list<string> $keys The keys of the shares.
     *
     * @return int How many are removed.
     */
    public function remove( array $keys ) :int
    {
        $keys = array_values( array_unique( $keys ) ) ;

        if ( $keys === [] )
        {
            return 0 ;
        }

        $removed = $this->shares->delete( [ Arango::VALUE => $keys ] ) ;

        return match ( true )
        {
            is_array( $removed )  => count( $removed ) ,
            is_object( $removed ) => 1 ,
            default               => 0 ,
        } ;
    }

    /**
     * Removes the shares of an object.
     *
     * @param string $type The type of the object, one of {@see MediaShareObject}.
     * @param string $key  Its key.
     *
     * @return int How many are removed.
     *
     * @throws BindException
     */
    public function removeOf( string $type , string $key ) :int
    {
        $keys = [] ;

        foreach ( $this->of( $type , $key ) as $share )
        {
            $shareKey = self::text( $share , Schema::_KEY ) ;

            if ( $shareKey !== null )
            {
                $keys[] = $shareKey ;
            }
        }

        return $this->remove( $keys ) ;
    }

    /**
     * Returns whether a share still holds, by its end alone ; {@see isPaused()} tells whether a closed folder pauses it.
     *
     * @param object $share The share.
     *
     * @return string One of {@see MediaShareStatus}.
     */
    public function statusOf( object $share ) :string
    {
        $expires = parseDateTime( self::text( $share , MediaShareField::EXPIRES ) ) ;

        return $expires === null || $expires > $this->moment() ? MediaShareStatus::ACTIVE : MediaShareStatus::EXPIRED ;
    }

    /**
     * Changes the rights or the end of a share. The rights given are read as {@see create()} reads them ; those not
     * given are kept — `allFiles` and `canShare` fall back to false with another role than contribute.
     *
     * @param object              $share   The share, as {@see get()} reads it.
     * @param array<string,mixed> $changes The rights changed, by name ({@see self::RIGHTS}).
     * @param string              $ceiling The highest role the caller may give, one of {@see MediaShareRole}.
     * @param list<MediaShareGrant> $offers The most the caller may give, as {@see create()} takes them : the share, once
     *                                     changed, stays within one of them.
     *
     * @return object The share changed.
     *
     * @throws BindException
     * @throws MediaShareRefusedException When the change is refused.
     */
    public function update( object $share , array $changes , string $ceiling = MediaShareRole::MANAGE , array $offers = [] ) :object
    {
        $key = self::text( $share , Schema::_KEY ) ?? Char::EMPTY ;

        $current =
        [
            MediaShareField::ROLE      => $share->{ MediaShareField::ROLE      } ?? null ,
            MediaShareField::ALL_FILES => $share->{ MediaShareField::ALL_FILES } ?? false ,
            MediaShareField::CAN_SHARE => $share->{ MediaShareField::CAN_SHARE } ?? false ,
            MediaShareField::EXPIRES   => $share->{ MediaShareField::EXPIRES   } ?? null ,
        ] ;

        $fields = $this->bounded( $this->rights( $changes , $current , $ceiling ) , $offers ) ;

        $this->assertManaged( $share , $fields ) ;

        $this->shares->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;

        return $this->get( $key ) ?? $share ;
    }

    /**
     * Returns the share of an object with a recipient.
     *
     * @param string $from The id of the object.
     * @param string $to   The id of the recipient.
     *
     * @return object|null
     *
     * @throws BindException
     */
    private function between( string $from , string $to ) :?object
    {
        $binds = [] ;

        $shares = self::objects
        (
            $this->shares->list
            ([
                Arango::CONDITIONS   =>
                [
                    equal( key( Schema::_FROM , AQL::DOC ) , aqlBind( $from , $binds , self::BIND_FROM ) ) ,
                    in( key( Schema::_TO , AQL::DOC ) , aqlBind( [ $to ] , $binds , self::BIND_TO ) ) ,
                ] ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => self::FIELDS ,
                Arango::LIMIT        => 1 ,
            ])
        ) ;

        return $shares[ 0 ] ?? null ;
    }

    /**
     * Keeps the rights of a share within what the caller may give : one offer must hold them all — the role, the
     * options and the end.
     *
     * @param array{role: string, allFiles: bool, canShare: bool, expires: string|null} $rights  The rights.
     * @param list<MediaShareGrant>                                                     $offers  The offers ; empty bounds nothing.
     * @param bool                                                                      $default Whether no end was given : the latest end of the offers is then taken, when it comes first.
     *
     * @return array{role: string, allFiles: bool, canShare: bool, expires: string|null}
     *
     * @throws MediaShareRefusedException When no offer holds them.
     */
    private function bounded( array $rights , array $offers , bool $default = false ) :array
    {
        if ( $offers === [] )
        {
            return $rights ;
        }

        $giving = array_filter
        (
            $offers ,
            static fn( MediaShareGrant $offer ) :bool => $offer->gives( $rights[ MediaShareField::ROLE ] , $rights[ MediaShareField::ALL_FILES ] , $rights[ MediaShareField::CAN_SHARE ] )
        ) ;

        if ( $giving === [] )
        {
            throw self::refuse( MediaShareRefusal::TOO_MUCH , 'The rights give more than the caller holds.' ) ;
        }

        $limit = null ;

        foreach ( $giving as $offer )
        {
            $end = parseDateTime( $offer->expires ) ;

            if ( $end === null )
            {
                return $rights ;
            }

            $limit = $limit === null || $end > $limit ? $end : $limit ;
        }

        $expires = parseDateTime( $rights[ MediaShareField::EXPIRES ] ) ;

        if ( $expires !== null && $expires <= $limit )
        {
            return $rights ;
        }

        if ( !$default )
        {
            throw self::refuse( MediaShareRefusal::EXPIRES , sprintf( 'The share ends with the one that allows it, %s at the latest.' , formatDate( $limit , DateFormat::ZULU ) ) ) ;
        }

        return [ ...$rights , MediaShareField::EXPIRES => formatDate( $limit , DateFormat::ZULU ) ] ;
    }

    /**
     * Names the catalogue of a share, once by catalogue : its key, its name, its labels and its color ; its key only
     * when it is gone, or without the register of the catalogues.
     *
     * Whoever sends a file through a share may not read the catalogue : what it takes goes with its name — the types of
     * file, the largest one, the sites whose media it takes, what is done with the position of a photo, a rule of
     * {@see \oihana\api\medias\enums\MediaPhotoRule}, and whether a file is published as soon as it enters.
     *
     * @param string|null                        $key        The key of the catalogue.
     * @param array<string, array<string,mixed>> $catalogues The catalogues already named, by key (by reference).
     *
     * @return array<string, mixed>|null Null without a key.
     */
    private function catalogueOf( ?string $key , array &$catalogues ) :?array
    {
        if ( $key === null )
        {
            return null ;
        }

        if ( !array_key_exists( $key , $catalogues ) )
        {
            $read   = $this->catalogues?->find( $key ) ;
            $served = [ Schema::_KEY => $key ] ;

            if ( $read !== null )
            {
                $served[ Schema::NAME           ] = self::text( $read , Schema::NAME ) ;
                $served[ Schema::ALTERNATE_NAME ] = $read->{ Schema::ALTERNATE_NAME } ?? null ;
                $served[ MediaCatalogue::COLOR  ] = self::text( $read , MediaCatalogue::COLOR ) ;

                $photoData = $read->{ MediaCatalogue::PHOTO_DATA } ?? null ;
                $photoData = is_array( $photoData ) || is_object( $photoData ) ? toAssociativeArray( $photoData ) : [] ;
                $location  = $photoData[ MediaPhotoData::LOCATION ] ?? Catalogue::PHOTO_DATA[ MediaPhotoData::LOCATION ] ;

                $captures = $read->{ MediaCatalogue::CAPTURES } ?? null ;
                $embeds   = $read->{ MediaCatalogue::EMBEDS   } ?? null ;

                $served[ MediaCatalogue::MIME_TYPES   ] = $read->{ MediaCatalogue::MIME_TYPES } ?? null ;
                $served[ MediaCatalogue::MAX_BYTES    ] = $read->{ MediaCatalogue::MAX_BYTES  } ?? null ;
                $served[ MediaCatalogue::PHOTO_DATA   ] = [ MediaPhotoData::LOCATION => $location ] ;
                $served[ MediaCatalogue::CAPTURES     ] = is_array( $captures ) ? mediaDocumentFields( $captures ) : [] ;
                $served[ MediaCatalogue::EMBEDS       ] = is_array( $embeds   ) ? $embeds : [] ;
                $served[ MediaCatalogue::AUTO_PUBLISH ] = ( $read->{ MediaCatalogue::AUTO_PUBLISH } ?? false ) === true ;
            }

            $catalogues[ $key ] = $served ;
        }

        return $catalogues[ $key ] ;
    }

    /**
     * Reads an end of a share.
     *
     * @param string $type The type of the end.
     * @param string $key  Its key.
     *
     * @return object|null
     */
    private function end( string $type , string $key ) :?object
    {
        if ( $key === Char::EMPTY )
        {
            return null ;
        }

        $end = $this->ends[ $type ]->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::VALUE        => $key ,
            Arango::QUERY_FIELDS => self::END_FIELDS[ $type ] ,
        ]) ;

        return is_object( $end ) ? $end : null ;
    }

    /**
     * Returns the type and the key of an end, from its id.
     *
     * @param string|null $id The id, `<collection>/<key>`.
     *
     * @return array{0: string, 1: string}|null
     */
    private function endOf( ?string $id ) :?array
    {
        if ( $id === null || !str_contains( $id , Char::SLASH ) )
        {
            return null ;
        }

        [ $collection , $key ] = explode( Char::SLASH , $id , 2 ) ;

        $type = array_search( $collection , $this->collections , true ) ;

        return is_string( $type ) && $key !== Char::EMPTY ? [ $type , $key ] : null ;
    }

    /**
     * Returns the id of an end.
     *
     * @param string $type The type of the end.
     * @param string $key  Its key.
     *
     * @return string `<collection>/<key>`.
     */
    private function idOf( string $type , string $key ) :string
    {
        return $this->collections[ $type ] . Char::SLASH . $key ;
    }

    /**
     * Whether the recipient of a share is a user known, and not disabled.
     *
     * @param object $share The share.
     *
     * @return bool
     */
    private function isEnabled( object $share ) :bool
    {
        $recipient = $this->recipientOf( $share ) ;
        $user      = $recipient === null || $recipient[ 0 ] !== MediaShareRecipient::USER ? null : $this->end( ...$recipient ) ;

        return $user !== null && ( $user->{ Schema::STATUS } ?? null ) !== UserStatus::DISABLED ;
    }

    /**
     * Whether a share lets a user manage its object for good : without an end, unless the shares always have one.
     *
     * @param object $share The share.
     *
     * @return bool
     */
    private function keeps( object $share ) :bool
    {
        return ( $this->recipientOf( $share )[ 0 ] ?? null ) === MediaShareRecipient::USER
            && ( $share->{ MediaShareField::ROLE } ?? null ) === MediaShareRole::MANAGE
            && ( self::text( $share , MediaShareField::EXPIRES ) === null || ( $this->internalExpires !== null && $this->statusOf( $share ) === MediaShareStatus::ACTIVE ) ) ;
    }

    /**
     * Returns the end kept by a share, written as the shares write it.
     *
     * @param mixed $expires The end stored.
     *
     * @return string|null
     */
    private static function kept( mixed $expires ) :?string
    {
        $moment = parseDateTime( is_string( $expires ) ? $expires : null ) ;

        return $moment === null ? null : formatDate( $moment , DateFormat::ZULU ) ;
    }

    /**
     * Names an end of a share, read once per serving.
     *
     * @param string|null                       $id    The id of the end.
     * @param array<string, array<string,mixed>> $names The ends already named, by id.
     * @param array<string, object|null>         $ends  The ends already read, by id.
     *
     * @return array<string, mixed>|null
     */
    private function named( ?string $id , array &$names , array &$ends ) :?array
    {
        $end = $this->endOf( $id ) ;

        if ( $id === null || $end === null )
        {
            return null ;
        }

        if ( !array_key_exists( $id , $names ) )
        {
            [ $type , $key ] = $end ;

            $read   = $this->end( $type , $key ) ;
            $served = [ Schema::ADDITIONAL_TYPE => $type , Schema::_KEY => $key ] ;

            $ends[ $id ] = $read ;

            $fields = $type === MediaShareRecipient::USER ? [ Schema::GIVEN_NAME , Schema::FAMILY_NAME ] : [ Schema::NAME ] ;

            foreach ( $fields as $field )
            {
                $served[ $field ] = $read === null ? null : self::text( $read , $field ) ;
            }

            if ( $type === MediaShareRecipient::ROLE )
            {
                $served[ Schema::ALTERNATE_NAME ] = $read === null ? null : ( $read->{ Schema::ALTERNATE_NAME } ?? null ) ;
            }

            if ( $type === MediaShareObject::FOLDER || $type === MediaShareRecipient::ROLE )
            {
                $served[ MediaProp::COLOR ] = $read === null ? null : self::text( $read , MediaProp::COLOR ) ;
            }

            $names[ $id ] = $served ;
        }

        return $names[ $id ] ;
    }

    /**
     * Keeps the objects of a list.
     *
     * @param mixed $list What a model returns.
     *
     * @return list<object>
     */
    private static function objects( mixed $list ) :array
    {
        return is_array( $list ) ? array_values( array_filter( $list , is_object( ... ) ) ) : [] ;
    }

    /**
     * Whether the closed folder an object lies in pauses a share made on it.
     *
     * @param object $share The share.
     * @param object $end   Its object, with the fields of {@see self::END_FIELDS}.
     *
     * @return bool
     */
    private function pauses( object $share , object $end ) :bool
    {
        $closedIn = MediaShareRights::keyOf( $end->{ MediaProp::CLOSED_IN } ?? null ) ;

        return $closedIn !== Char::EMPTY
            && ( $this->objectOf( $share ) !== [ MediaShareObject::FOLDER , $closedIn ] || ( $this->recipientOf( $share )[ 0 ] ?? null ) !== MediaShareRecipient::USER ) ;
    }

    /**
     * Returns the id of a recipient, once it is checked.
     *
     * @param string      $type   The type of the recipient, one of {@see MediaShareRecipient}.
     * @param string      $key    Its key.
     * @param string|null $author The key of the user who shares.
     *
     * @return string
     *
     * @throws MediaShareRefusedException When the recipient is unknown, disabled, or the author.
     */
    private function recipientId( string $type , string $key , ?string $author ) :string
    {
        if ( !MediaShareRecipient::includes( $type , true ) )
        {
            throw self::refuse( MediaShareRefusal::RECIPIENT , sprintf( 'A share is made to a user or a role, not to "%s".' , $type ) ) ;
        }

        if ( $type === MediaShareRecipient::USER && $key === $author )
        {
            throw self::refuse( MediaShareRefusal::RECIPIENT , 'Nobody shares with himself.' ) ;
        }

        $recipient = $this->end( $type , $key ) ;

        if ( $recipient === null )
        {
            throw self::refuse( MediaShareRefusal::RECIPIENT , sprintf( 'No %s has the key "%s".' , $type , $key ) ) ;
        }

        if ( $type === MediaShareRecipient::USER && ( $recipient->{ Schema::STATUS } ?? null ) === UserStatus::DISABLED )
        {
            throw self::refuse( MediaShareRefusal::RECIPIENT , 'The user is disabled.' ) ;
        }

        return $this->idOf( $type , $key ) ;
    }

    /**
     * Returns the ids a user receives shares through : his own, and those of his roles.
     *
     * @param string $user The key of the user.
     *
     * @return list<string>
     *
     * @throws BindException
     */
    private function recipientsOf( string $user ) :array
    {
        $binds = [] ;
        $id    = $this->idOf( MediaShareRecipient::USER , $user ) ;
        $ids   = [ $id ] ;

        $memberships = self::objects
        (
            $this->memberships->list
            ([
                Arango::CONDITIONS   => [ equal( key( Schema::_FROM , AQL::DOC ) , aqlBind( $id , $binds , self::BIND_MEMBER ) ) ] ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => self::MEMBERSHIP_FIELDS ,
            ])
        ) ;

        foreach ( $memberships as $membership )
        {
            $role = $this->endOf( self::text( $membership , Schema::_TO ) ) ;

            if ( $role !== null && $role[ 0 ] === MediaShareRecipient::ROLE )
            {
                $ids[] = $this->idOf( MediaShareRecipient::ROLE , $role[ 1 ] ) ;
            }
        }

        return array_values( array_unique( $ids ) ) ;
    }

    /**
     * Builds a refusal.
     *
     * @param string      $reason  One of {@see MediaShareRefusal}.
     * @param string      $message What it says.
     * @param string|null $share   The key of the share already there.
     *
     * @return MediaShareRefusedException
     */
    private static function refuse( string $reason , string $message , ?string $share = null ) :MediaShareRefusedException
    {
        return new MediaShareRefusedException( $reason , $message , $share ) ;
    }

    /**
     * Reads the rights of a share : those given over those kept.
     *
     * @param array<string,mixed> $given   The rights given.
     * @param array<string,mixed> $current The rights kept ; empty for a new share.
     * @param string              $ceiling The highest role the caller may give.
     *
     * @return array{role: string, allFiles: bool, canShare: bool, expires: string|null}
     *
     * @throws MediaShareRefusedException When the rights are refused.
     */
    private function rights( array $given , array $current , string $ceiling ) :array
    {
        $unknown = array_diff( array_map( strval( ... ) , array_keys( $given ) ) , self::RIGHTS ) ;

        if ( $unknown !== [] )
        {
            throw self::refuse( MediaShareRefusal::RIGHTS , sprintf( 'A share takes no %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        $role = array_key_exists( MediaShareField::ROLE , $given ) ? $given[ MediaShareField::ROLE ] : ( $current[ MediaShareField::ROLE ] ?? null ) ;

        if ( !is_string( $role ) || !array_key_exists( $role , MediaShareRole::RANKS ) )
        {
            throw self::refuse( MediaShareRefusal::RIGHTS , sprintf( 'The role of a share is one of %s.' , implode( ', ' , array_keys( MediaShareRole::RANKS ) ) ) ) ;
        }

        $flags = [] ;

        foreach ( [ MediaShareField::ALL_FILES , MediaShareField::CAN_SHARE ] as $flag )
        {
            $value = $given[ $flag ] ?? null ;

            if ( $value !== null && !is_bool( $value ) )
            {
                throw self::refuse( MediaShareRefusal::RIGHTS , sprintf( 'The right "%s" is true or false.' , $flag ) ) ;
            }

            if ( $value === true && $role !== MediaShareRole::CONTRIBUTE )
            {
                throw self::refuse( MediaShareRefusal::RIGHTS , sprintf( 'The right "%s" goes with the role contribute only.' , $flag ) ) ;
            }

            $kept           = $role === MediaShareRole::CONTRIBUTE && ( $current[ $flag ] ?? false ) === true ;
            $flags[ $flag ] = array_key_exists( $flag , $given ) ? $value === true : $kept ;
        }

        if ( MediaShareRole::RANKS[ $role ] > ( MediaShareRole::RANKS[ $ceiling ] ?? 0 ) )
        {
            throw self::refuse( MediaShareRefusal::TOO_MUCH , sprintf( 'The role "%s" gives more than the caller holds.' , $role ) ) ;
        }

        return
        [
            MediaShareField::ROLE      => $role ,
            MediaShareField::ALL_FILES => $flags[ MediaShareField::ALL_FILES ] ,
            MediaShareField::CAN_SHARE => $flags[ MediaShareField::CAN_SHARE ] ,
            MediaShareField::EXPIRES   => array_key_exists( MediaShareField::EXPIRES , $given )
                ? $this->until( $given[ MediaShareField::EXPIRES ] )
                : ( $current === [] ? $this->until( null , true ) : self::kept( $current[ MediaShareField::EXPIRES ] ?? null ) ) ,
        ] ;
    }

    /**
     * Reads a text property of an object.
     *
     * @param object $object   The object.
     * @param string $property The property.
     *
     * @return string|null Null when it is missing, empty, or not a text.
     */
    private static function text( object $object , string $property ) :?string
    {
        $value = $object->{ $property } ?? null ;

        return is_string( $value ) && $value !== Char::EMPTY ? $value : null ;
    }

    /**
     * Reads the end of a share.
     *
     * @param mixed $expires The end given : a date, or null for none.
     * @param bool  $default Whether nothing was given — the default end, if any, is then taken.
     *
     * @return string|null The end, written in UTC ; null for none.
     *
     * @throws MediaShareRefusedException When it cannot be read, is past, or lies beyond the longest a share lasts.
     */
    private function until( mixed $expires , bool $default = false ) :?string
    {
        $now   = $this->moment() ;
        $limit = $this->internalExpires === null ? null : $now->modify( sprintf( '+%d days' , $this->internalExpires ) ) ;

        if ( $expires === null )
        {
            if ( $limit === null )
            {
                return null ;
            }

            if ( $default )
            {
                return formatDate( $limit , DateFormat::ZULU ) ;
            }

            throw self::refuse( MediaShareRefusal::EXPIRES , sprintf( 'A share lasts %d days at most : it needs an end.' , $this->internalExpires ) ) ;
        }

        $moment = is_string( $expires ) ? parseDateTime( $expires ) : null ;

        if ( $moment === null )
        {
            throw self::refuse( MediaShareRefusal::EXPIRES , 'The end of a share is a date, or null.' ) ;
        }

        if ( $moment <= $now )
        {
            throw self::refuse( MediaShareRefusal::EXPIRES , 'The end of a share is to come.' ) ;
        }

        if ( $limit !== null && $moment > $limit )
        {
            throw self::refuse( MediaShareRefusal::EXPIRES , sprintf( 'A share lasts %d days at most.' , $this->internalExpires ) ) ;
        }

        return formatDate( $moment , DateFormat::ZULU ) ;
    }
}
