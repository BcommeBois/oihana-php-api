<?php

namespace oihana\api\medias ;

use Closure ;
use DateMalformedStringException ;
use DateTimeImmutable ;

use oihana\api\medias\enums\MediaExternal ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareMailStatus ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaSharePause ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\api\medias\enums\MediaShareStatus ;
use oihana\api\medias\exceptions\MediaShareRefusedException ;
use oihana\api\medias\traits\MediaMomentTrait ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\options\UpdateOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\core\date\DateFormat ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;
use oihana\signals\notices\Payload ;

use org\schema\constants\Schema ;

use Random\RandomException ;

use xyz\oihana\schema\constants\UserStatus ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\helpers\aqlDocument ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\greaterThanOrEqual ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\lessThan ;
use function oihana\arango\db\operators\lessThanOrEqual ;
use function oihana\arango\db\operators\logicalOr ;
use function oihana\core\date\formatDate ;
use function oihana\core\date\parseDateTime ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;

/**
 * The share links of the media library : a folder — and all it holds — or a media, opened to whoever holds the address
 * of the link, without an account. A link lets see and download, or send files — see below —, nothing more ; it always has
 * an end, and may have a password, let see only, or give a number of downloads and no more. An object has as many links as
 * its sharers make : one by reader, each removed without cutting the others.
 *
 * A **personal** link names the address of its recipient (`email`) : he alone opens it, with a code sent there
 * ({@see MediaShareLinkCodes}), in place of a password. The address never changes : another reader has another link.
 *
 * - {@see create()} makes a link, {@see update()} changes what its author chose, {@see renew()} gives it another address,
 *   {@see resume()} lets it into its folder closed since, {@see remove()} removes it ;
 * - {@see of()} reads the links of an object, {@see by()} those a user made, {@see present()} serves them ;
 * - {@see visit()} finds the link a token opens, and its object — only while the link holds ({@see statusOf()}, and
 *   {@see pauseOf()} for why it does not) —,
 *   {@see unlocks()} checks its password, {@see sealOf()} seals the code of a personal one ;
 * - {@see opened()} counts an opening ; {@see takeDownload()} counts a download, unless the link has none left, and
 *   {@see giveBackDownload()} gives it back when nothing was sent ; {@see takeFile()} and {@see giveBackFile()} do so for a
 *   file sent to a link that takes some ;
 * - {@see expired()} reads those ended long enough to be purged, {@see removeOf()} and {@see forget()} those of an
 *   object that goes, {@see orphans()} those whose object or author is gone.
 *
 * A link opens nothing, without being removed, while one of these is true — each has its reason, one of
 * {@see MediaSharePause} :
 *
 * - its object lies in a closed folder, or is one it was not let into (see below) ;
 * - its object is a media of the trash ;
 * - the catalogue of its object does not let it out by such a link, personal or not ({@see MediaSecurity}) ;
 * - it is not personal and has no password, while its catalogue asks one ({@see MediaSecurity::$passwordRequired}) ;
 * - the account of its author is disabled, or gone ;
 * - it gave all the downloads it may give.
 *
 * A **closed folder** is opened by a personal link only, when its catalogue lets it ({@see MediaExternal::CLOSED}) and
 * someone who manages the folder answers for the link : who made it there, or who resumed it. The account of its author
 * then no longer counts. The link is paused once the one who answers for it is disabled or manages the folder no longer,
 * and each time the folder is closed again : whoever manages it may {@see resume()} it. Such a link never opens another
 * closed folder, even one that lies in its own.
 *
 * A link that takes files ({@see MediaShareRole::DEPOSIT}) lets its recipient send some into a folder, and shows him nothing
 * of what it holds. It is personal, its role never changes, and {@see MediaDepositLimits} bounds the files it takes. Its
 * catalogue lets it apart from the ways out ({@see MediaSecurity::$deposit}) ; the link is paused when the catalogue does no
 * longer, or is archived. A link that has taken all it may stays open, with nothing left ({@see filesLeft()},
 * {@see bytesLeft()}) : its recipient reads why he sends no more. Without limits, the library takes no file by a link
 * ({@see takesDeposits()}).
 *
 * ```php
 * $links = new MediaShareLinks( $model , $shares , $catalogues , $signer ) ;
 *
 * $folder = $shares->object( 'folder' , '200' ) ;
 * $link   = $links->create( 'folder' , $folder , [ 'password' => 'oak-and-pine' ] , '1203' ) ;
 *
 * [ $link , $folder ] = $links->visit( $token ) ?? [ null , null ] ;
 * ```
 *
 * Whether the caller may share the object is asked before ({@see MediaAccess}) : the caller gives what bounds him.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaShareLinks
{
    /**
     * Creates the links.
     *
     * @param DeleteModel&GetModel&InsertModel&ListModel&UpdateModel $links            The model of the links.
     * @param MediaShares                                            $shares           The shares, to read an object and a user.
     * @param Catalogues                                             $catalogues       The register of the catalogues.
     * @param MediaShareLinkSigner                                   $signer           The addresses, and the durations.
     * @param Closure():string|null                                  $clock            Returns the current date, as `now()` writes it ; `now()` when null.
     * @param int                                                    $expiredRetention The days an ended link is kept before the purge.
     * @param MediaDepositLimits|null                                $deposits         The most a link takes, where something examines the files ;
     *                                                                                 null when no link takes any.
     */
    public function __construct
    (
        private DeleteModel&GetModel&InsertModel&ListModel&UpdateModel $links ,
        private MediaShares                                            $shares ,
        private Catalogues                                             $catalogues ,
        private MediaShareLinkSigner                                   $signer ,
        private ?Closure                                               $clock            = null ,
        private int                                                    $expiredRetention = 30 ,
        private ?MediaDepositLimits                                    $deposits         = null
    )
    {
    }

    use MediaMomentTrait ;

    /**
     * The bind variable of the author of the links.
     */
    public const string BIND_AUTHOR = 'mediaShareLinksAuthor' ;

    /**
     * The bind variable of the date before which an ended link is purged.
     */
    public const string BIND_BEFORE = 'mediaShareLinksBefore' ;

    /**
     * The bind variable of the object, or of the objects, of the links.
     */
    public const string BIND_OBJECT = 'mediaShareLinksObject' ;

    /**
     * The bind variable of the type of the object of the links.
     */
    public const string BIND_TYPE = 'mediaShareLinksType' ;

    /**
     * What a link without a password answers, in a catalogue that asks one ({@see MediaSecurity::$passwordRequired}).
     */
    public const string PASSWORD_ASKED = 'The catalogue asks a password of every link that is not personal.' ;

    /**
     * The seconds of a day.
     */
    private const int DAY_SECONDS = 86400 ;

    /**
     * The fields of a link read. Its `author` and its `vouchedBy` are joins, as the `author` of a share
     * ({@see MediaShares::FIELDS}).
     */
    public const array FIELDS =
    [
        Schema::_KEY                         => Filter::DEFAULT  ,
        Schema::ADDITIONAL_TYPE              => Filter::DEFAULT  ,
        MediaShareLinkField::OBJECT          => Filter::DEFAULT  ,
        MediaShareLinkField::ROLE            => Filter::DEFAULT  ,
        MediaProp::CATALOGUE                 => Filter::DEFAULT  ,
        Schema::NAME                         => Filter::DEFAULT  ,
        MediaShareLinkField::EXPIRES         => Filter::DEFAULT  ,
        MediaShareLinkField::PASSWORD        => Filter::DEFAULT  ,
        MediaShareLinkField::EMAIL           => Filter::DEFAULT  ,
        MediaShareLinkField::MAIL_ASKED      => Filter::DEFAULT  ,
        MediaShareLinkField::MAIL_STATUS     => Filter::DEFAULT  ,
        MediaShareLinkField::NOTIFIED        => Filter::DEFAULT  ,
        MediaShareLinkField::SALT            => Filter::DEFAULT  ,
        MediaShareLinkField::OPENED          => Filter::DEFAULT  ,
        MediaShareLinkField::LAST_OPENED     => Filter::DEFAULT  ,
        MediaShareLinkField::DOWNLOADS       => Filter::DEFAULT  ,
        MediaShareLinkField::MAX_DOWNLOADS   => Filter::DEFAULT  ,
        MediaShareLinkField::CAN_DOWNLOAD    => Filter::DEFAULT  ,
        MediaShareLinkField::FILES           => Filter::DEFAULT  ,
        MediaShareLinkField::BYTES           => Filter::DEFAULT  ,
        MediaShareLinkField::MAX_FILES       => Filter::DEFAULT  ,
        MediaShareLinkField::MAX_TOTAL_BYTES => Filter::DEFAULT  ,
        MediaShareLinkField::VOUCHED_BY      => Filter::JOIN     ,
        MediaShareLinkField::CLOSED_DATE     => Filter::DEFAULT  ,
        Schema::AUTHOR                       => Filter::JOIN     ,
        Schema::CREATED                      => Filter::DATETIME ,
        Schema::MODIFIED                     => Filter::DATETIME ,
    ] ;

    /**
     * The longest address of a recipient, in characters.
     */
    public const int EMAIL_MAX_LENGTH = 254 ;

    /**
     * The longest name of a link, in characters.
     */
    public const int NAME_MAX_LENGTH = 120 ;

    /**
     * The longest password, in bytes : what follows would not be read by the hash.
     */
    public const int PASSWORD_MAX_BYTES = 72 ;

    /**
     * The shortest password, in characters.
     */
    public const int PASSWORD_MIN_LENGTH = 8 ;

    /**
     * The random bytes of the salt of a link.
     */
    public const int SALT_BYTES = 16 ;

    /**
     * The properties a body may give a link, and change. The recipient of a personal link and the role are given once, when
     * the link is made.
     */
    public const array WRITES =
    [
        MediaShareLinkField::CAN_DOWNLOAD    ,
        MediaShareLinkField::EXPIRES         ,
        MediaShareLinkField::MAX_DOWNLOADS   ,
        MediaShareLinkField::MAX_FILES       ,
        MediaShareLinkField::MAX_TOTAL_BYTES ,
        MediaShareLinkField::PASSWORD        ,
        Schema::NAME                         ,
    ] ;

    /**
     * Returns the address of the page a link opens.
     *
     * @param object $link The link.
     *
     * @return string|null Null without a secret.
     */
    public function addressOf( object $link ) :?string
    {
        return $this->signer->address( $link ) ;
    }

    /**
     * Returns the links a user made, the most recent first.
     *
     * @param string $author The key of the user.
     *
     * @return list<object> The links, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     */
    public function by( string $author ) :array
    {
        $binds = [] ;

        return array_reverse( $this->read( [ equal( key( Schema::AUTHOR , AQL::DOC ) , aqlBind( $author , $binds , self::BIND_AUTHOR ) ) ] , $binds ) ) ;
    }

    /**
     * Whether what a link opens may be downloaded now : the link lets it, and so does the security of its catalogue
     * ({@see MediaSecurity::$canDownload}). The link keeps what it says : it lets download again once its catalogue does.
     *
     * @param object $link The link.
     *
     * @return bool
     */
    public function canDownload( object $link ) :bool
    {
        return self::letsDownload( $link ) && $this->securityOf( self::text( $link , MediaProp::CATALOGUE ) )?->canDownload !== false ;
    }

    /**
     * Counts the links that open objects now.
     *
     * @param string       $type The type of the objects, one of {@see MediaShareObject}.
     * @param list<string> $keys Their keys.
     *
     * @return array<int> How many, by key of object ; an object without any is not named.
     *
     * @throws BindException
     */
    public function countActive( string $type , array $keys ) :array
    {
        $counts = [] ;

        foreach ( $keys === [] ? [] : $this->ofAll( $type , $keys ) as $link )
        {
            if ( $this->statusOf( $link , $this->objectOf( $link ) ) === MediaShareStatus::ACTIVE )
            {
                $key            = self::text( $link , MediaShareLinkField::OBJECT ) ;
                $counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1 ;
            }
        }

        return $counts ;
    }

    /**
     * Makes a link to an object.
     *
     * 1. The catalogue of the object lets its media out by such a link, and a media has its file here : else
     *    {@see MediaShareRefusal::NOT_ALLOWED}. A media of the trash : {@see MediaShareRefusal::TRASHED}. What
     *    a closed folder holds, and the folder itself by a link that is not personal : {@see MediaShareRefusal::CLOSED}.
     * 2. Its end is a date to come, within the longest the configuration, the catalogue and the offers let : else
     *    {@see MediaShareRefusal::EXPIRES}. No end given takes the default one, or the longest when it comes first.
     * 3. Its password, if any, is {@see self::PASSWORD_MIN_LENGTH} characters at least and
     *    {@see self::PASSWORD_MAX_BYTES} bytes at most : else {@see MediaShareRefusal::PASSWORD}. There is one when the
     *    catalogue asks it of a link that is not personal ({@see MediaSecurity::$passwordRequired}) : else
     *    {@see MediaShareRefusal::PASSWORD_REQUIRED}. Its name, a text of
     *    {@see self::NAME_MAX_LENGTH} characters at most : else {@see MediaShareRefusal::NAME}.
     * 4. It lets download unless `canDownload` is false, and as many times as asked unless `maxDownloads` caps them ; one
     *    that lets see only has no cap : else {@see MediaShareRefusal::DOWNLOADS}. In a catalogue whose links only let
     *    see ({@see MediaSecurity::$canDownload}), it lets see unless it asks to download, or caps its downloads : else
     *    {@see MediaShareRefusal::DOWNLOADS}.
     * 5. With `email`, it is personal : the address is one, and no password goes with it, else
     *    {@see MediaShareRefusal::EMAIL}.
     * 6. With the `role` {@see MediaShareRole::DEPOSIT}, it takes files. It opens a folder : else {@see MediaShareRefusal::ROLE},
     *    as for a role no link has. It is personal : else {@see MediaShareRefusal::EMAIL}. The library has limits for it : else
     *    {@see MediaShareRefusal::UNAVAILABLE}. It says nothing of the downloads : else {@see MediaShareRefusal::DOWNLOADS}. Its
     *    caps, `maxFiles` and `maxTotalBytes`, are those of the library unless it asks for less ; a link that lets see has
     *    none : else {@see MediaShareRefusal::DEPOSIT}. The caller checks that its author sends files into the folder.
     *
     * Its author answers for a link to a closed folder : the caller checks he manages it ({@see MediaAccess::ceiling()}).
     *
     * @param string                $type   The type of the object, one of {@see MediaShareObject}.
     * @param object                $object The object, as {@see MediaShares::object()} reads it.
     * @param array<string,mixed>   $fields What the body gives, some of {@see self::WRITES}, `email` and `role`.
     * @param string                $author The key of the user who makes it.
     * @param list<MediaShareGrant> $offers What bounds him, when he shares without the capability of the catalogue
     *                                      ({@see MediaAccess::offers()}) ; empty bounds nothing more.
     *
     * @return object The link, with the fields of {@see self::FIELDS}.
     *
     * @throws MediaShareRefusedException When the link is refused.
     * @throws RandomException            When no salt can be drawn.
     */
    public function create( string $type , object $object , array $fields , string $author , array $offers = [] ) :object
    {
        $email   = self::email( $fields[ MediaShareLinkField::EMAIL ] ?? null ) ;
        $role    = self::role( $fields[ MediaShareLinkField::ROLE ] ?? null , $type ) ;
        $deposit = $role === MediaShareRole::DEPOSIT ;

        if ( $deposit && $email === null )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::EMAIL , 'A link that takes files is personal : it names the address of its recipient.' ) ;
        }

        [ $maxFiles , $maxTotalBytes ] = $this->capsOf( $fields , $deposit ) ;

        $this->assertOpen( $type , $object , $email !== null , $deposit ) ;

        if ( $email !== null )
        {
            self::assertNoPassword( $fields ) ;
        }

        $catalogue = self::text( $object , MediaProp::CATALOGUE ) ;
        $security  = $this->securityOf( $catalogue ) ;

        if ( $email === null && $security?->passwordRequired === true && ( $fields[ MediaShareLinkField::PASSWORD ] ?? null ) === null )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::PASSWORD_REQUIRED , self::PASSWORD_ASKED ) ;
        }

        if ( $deposit )
        {
            self::assertNoDownloads( $fields ) ;
        }

        [ $canDownload , $maxDownloads ] = self::downloadsOf( $deposit ? [] : $fields , !$deposit && $security?->canDownload !== false , null ) ;

        self::assertDownloads( $canDownload , $maxDownloads , $security ) ;

        $link = $this->links->insert
        ([
            Arango::DOC =>
            [
                Schema::ADDITIONAL_TYPE              => $type ,
                MediaShareLinkField::OBJECT          => self::text( $object , Schema::_KEY ) ,
                MediaShareLinkField::ROLE            => $role ,
                MediaProp::CATALOGUE                 => $catalogue ,
                Schema::NAME                         => self::name( $fields[ Schema::NAME ] ?? null ) ,
                MediaShareLinkField::EXPIRES         => $this->until( $fields[ MediaShareLinkField::EXPIRES ] ?? null , $catalogue , $offers , true ) ,
                MediaShareLinkField::PASSWORD        => self::hash( $fields[ MediaShareLinkField::PASSWORD ] ?? null ) ,
                MediaShareLinkField::EMAIL           => $email ,
                MediaShareLinkField::SALT            => self::salt() ,
                MediaShareLinkField::OPENED          => 0 ,
                MediaShareLinkField::LAST_OPENED     => null ,
                MediaShareLinkField::DOWNLOADS       => 0 ,
                MediaShareLinkField::MAX_DOWNLOADS   => $maxDownloads ,
                MediaShareLinkField::CAN_DOWNLOAD    => $canDownload ,
                MediaShareLinkField::FILES           => $deposit ? 0 : null ,
                MediaShareLinkField::BYTES           => $deposit ? 0 : null ,
                MediaShareLinkField::MAX_FILES       => $maxFiles ,
                MediaShareLinkField::MAX_TOTAL_BYTES => $maxTotalBytes ,
                ...( self::isClosed( $object ) ? self::vouch( $object , $author ) : [] ) ,
                Schema::AUTHOR                       => $author ,
            ] ,
        ]) ;

        $link = is_object( $link ) ? $link : (object) [] ;

        return $this->get( self::text( $link , Schema::_KEY ) ) ?? $link ;
    }

    /**
     * Returns the largest file a link takes : the smaller of the limit of the library and of that of its catalogue.
     *
     * @param object $link The link.
     *
     * @return int|null In bytes ; null for a link that takes no file, and when the library takes none by a link.
     */
    public function depositMaxBytes( object $link ) :?int
    {
        $rules = $this->catalogues->get( self::text( $link , MediaProp::CATALOGUE ) ) ;

        return $rules === null || $this->deposits === null || !self::isDeposit( $link ) ? null : min( $rules->maxBytes , $this->deposits->maxBytes ) ;
    }

    /**
     * Whether links are made : the configuration has their secret.
     *
     * @return bool
     */
    public function enabled() :bool
    {
        return $this->signer->enabled() ;
    }

    /**
     * Returns the links ended long enough to be purged : their end is older than the days they are kept.
     *
     * @param int|null $limit The most links returned ; null for all of them.
     *
     * @return list<object> The links, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     * @throws DateMalformedStringException
     */
    public function expired( ?int $limit = null ) :array
    {
        $binds  = [] ;
        $before = formatDate( $this->moment()->modify( sprintf( '-%d days' , $this->expiredRetention ) ) , DateFormat::ZULU ) ;

        return $this->read( [ lessThan( key( MediaShareLinkField::EXPIRES , AQL::DOC ) , aqlBind( $before , $binds , self::BIND_BEFORE ) ) ] , $binds , $limit ) ;
    }

    /**
     * Removes the links of the objects a model has just deleted : what to connect to the `afterDelete` signal of the
     * model of the folders, and to that of the media.
     *
     * ```php
     * $folders->afterDelete?->connect( fn( Payload $payload ) => $links->forget( MediaShareObject::FOLDER , $payload ) ) ;
     * ```
     *
     * @param string  $type    The type of the objects, one of {@see MediaShareObject}.
     * @param Payload $payload The document deleted, or the list of them, in `data`.
     *
     * @return int How many links are removed.
     *
     * @throws BindException
     */
    public function forget( string $type , Payload $payload ) :int
    {
        /** @var mixed $data */
        $data = $payload->data ;
        $keys = [] ;

        foreach ( is_array( $data ) ? $data : [ $data ] as $document )
        {
            $key = is_object( $document ) ? self::text( $document , Schema::_KEY ) : Char::EMPTY ;

            if ( $key !== Char::EMPTY )
            {
                $keys[] = $key ;
            }
        }

        return $this->removeOf( $type , ...$keys ) ;
    }

    /**
     * Returns a link.
     *
     * @param string $key The key of the link.
     *
     * @return object|null The link, with the fields of {@see self::FIELDS} ; null when no link has the key.
     */
    public function get( string $key ) :?object
    {
        if ( $key === Char::EMPTY )
        {
            return null ;
        }

        $link = $this->links->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::VALUE        => $key ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        return is_object( $link ) ? $link : null ;
    }

    /**
     * Gives back the room of a file taken ({@see takeFile()}) that was not kept.
     *
     * @param object $link  The link.
     * @param int    $bytes Its size, in bytes.
     *
     * @return void
     */
    public function giveBackFile( object $link , int $bytes ) :void
    {
        $files = key( MediaShareLinkField::FILES , AQL::DOC ) ;
        $total = key( MediaShareLinkField::BYTES , AQL::DOC ) ;

        $this->countIn
        (
            $link ,
            [ MediaShareLinkField::FILES => $files . ' - 1' , MediaShareLinkField::BYTES => $total . ' - ' . $bytes ] ,
            greaterThan( $files , 0 ) ,
            greaterThanOrEqual( $total , $bytes )
        ) ;
    }

    /**
     * Gives back a download taken ({@see takeDownload()}) whose file was not sent.
     *
     * @param object $link The link.
     *
     * @return void
     */
    public function giveBackDownload( object $link ) :void
    {
        $downloads = key( MediaShareLinkField::DOWNLOADS , AQL::DOC ) ;

        $this->countIn( $link , [ MediaShareLinkField::DOWNLOADS => $downloads . ' - 1' ] , greaterThan( $downloads , 0 ) ) ;
    }

    /**
     * Keeps what became of the mail of a link, without touching its date of change.
     *
     * @param object $link   The link.
     * @param string $status One of {@see MediaShareMailStatus}.
     *
     * @return void
     */
    public function markMail( object $link , string $status ) :void
    {
        $fields = [ MediaShareLinkField::MAIL_STATUS => $status ] ;
        $dated  = match ( $status )
        {
            MediaShareMailStatus::PENDING => MediaShareLinkField::MAIL_ASKED ,
            MediaShareMailStatus::SENT    => MediaShareLinkField::NOTIFIED ,
            default                       => null ,
        } ;

        if ( $dated !== null )
        {
            $fields[ $dated ] = formatDate( $this->moment() , DateFormat::ZULU ) ;
        }

        $this->count( $link , $fields ) ;
    }

    /**
     * Returns the object of a link.
     *
     * @param object $link The link.
     *
     * @return object|null The object, as {@see MediaShares::object()} reads it ; null when it is gone.
     */
    public function objectOf( object $link ) :?object
    {
        $type = self::text( $link , Schema::ADDITIONAL_TYPE ) ;

        return MediaShareObject::includes( $type , true ) ? $this->shares->object( $type , self::text( $link , MediaShareLinkField::OBJECT ) ) : null ;
    }

    /**
     * Returns the links of an object, the oldest first.
     *
     * @param string $type The type of the object, one of {@see MediaShareObject}.
     * @param string $key  Its key.
     *
     * @return list<object> The links, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     */
    public function of( string $type , string $key ) :array
    {
        return $this->ofAll( $type , [ $key ] ) ;
    }

    /**
     * Counts an opening of a link, and keeps its date. Two openings at the same instant may count for one.
     *
     * @param object $link The link.
     *
     * @return void
     */
    public function opened( object $link ) :void
    {
        $this->count
        (
            $link ,
            [
                MediaShareLinkField::OPENED      => self::number( $link , MediaShareLinkField::OPENED ) + 1 ,
                MediaShareLinkField::LAST_OPENED => formatDate( $this->moment() , DateFormat::ZULU ) ,
            ]
        ) ;
    }

    /**
     * Returns the links that nobody can hold again : their object is gone, or their author and whoever answers for them.
     *
     * @return list<object> The links, with the fields of {@see self::FIELDS}.
     */
    public function orphans() :array
    {
        return array_values
        (
            array_filter
            (
                $this->read( [] , [] ) ,
                fn( object $link ) :bool => $this->objectOf( $link ) === null
                    || ( $this->shares->user( self::authorOf( $link ) ) === null && $this->shares->user( self::voucherOf( $link ) ) === null )
            )
        ) ;
    }

    /**
     * The pass that proves the password of a link, or its code, was given ({@see MediaShareLinkSigner::pass()}).
     *
     * @param object $link The link.
     *
     * @return string|null Null without a secret.
     */
    public function pass( object $link ) :?string
    {
        return $this->signer->pass( $link , $this->moment()->getTimestamp() ) ;
    }

    /**
     * Whether a link is read : it asks for neither a password nor a code, or the pass given proves it.
     *
     * @param object      $link The link.
     * @param string|null $pass The pass ; null without one.
     *
     * @return bool
     */
    public function passes( object $link , ?string $pass ) :bool
    {
        return !self::isLocked( $link ) || ( $pass !== null && $this->signer->passes( $pass , $link , $this->moment()->getTimestamp() ) ) ;
    }

    /**
     * Returns why a link is paused : the first true of {@see MediaSharePause}, in the order it gives.
     *
     * @param object      $link   The link.
     * @param object|null $object Its object, as {@see objectOf()} reads it.
     *
     * @return string|null One of {@see MediaSharePause} ; null when the link is not paused — active, ended or
     *                     exhausted —, and when its object is gone.
     *
     * @throws BindException
     */
    public function pauseOf( object $link , ?object $object ) :?string
    {
        return $this->stateOf( $link , $object )[ 1 ] ;
    }

    /**
     * Serves links to those who govern them : the object named, whether there is a password — never the password, nor
     * the salt —, the state, why it is paused, and the counts. The address is served to the author of the link only ; who
     * answers for it, for a link whose object lies in a closed folder only.
     *
     * ```json
     * {
     *     "_key"          : "9001" ,
     *     "object"        : { "additionalType" : "folder" , "_key" : "200" , "name" : "Decks" } ,
     *     "role"          : "view" ,
     *     "catalogue"     : "posters" ,
     *     "name"          : "Oak Street" ,
     *     "url"           : "https://app.example.org/l/9001-8PqU0c5mV…" ,
     *     "expires"       : "2027-01-20T09:12:00Z" ,
     *     "hasPassword"   : true ,
     *     "email"         : null ,
     *     "mailStatus"    : null ,
     *     "notified"      : null ,
     *     "status"        : "active" ,
     *     "pauseReason"   : null ,
     *     "canResume"     : false ,
     *     "opened"        : 3 ,
     *     "lastOpened"    : "2026-12-22T14:03:00Z" ,
     *     "downloads"     : 1 ,
     *     "maxDownloads"  : null ,
     *     "canDownload"   : true ,
     *     "files"         : null ,
     *     "bytes"         : null ,
     *     "maxFiles"      : null ,
     *     "maxTotalBytes" : null ,
     *     "author"        : { "_key" : "1203" , "givenName" : "Lea" , "familyName" : "Dubois" } ,
     *     "vouchedBy"     : null ,
     *     "created"       : "2026-12-21T09:12:00.000Z" ,
     *     "modified"      : "2026-12-21T09:12:00.000Z"
     * }
     * ```
     *
     * A link that takes files says `"role" : "deposit"`, what it took, `files` and `bytes`, and its caps, `maxFiles` and
     * `maxTotalBytes` ; the four are null for any other.
     *
     * @param list<object> $links  The links, with the fields of {@see self::FIELDS}.
     * @param string|null  $viewer The key of the user they are served to.
     * @param bool         $reads  Whether he reads their objects now ; else what lies in a closed folder is named
     *                              only when he manages that folder.
     * @param bool         $names  Whether he is told the names of the closed folders themselves, never those of what
     *                              they hold : he administers them ({@see \oihana\api\medias\enums\MediaCapability::CLOSED_ADMIN}).
     *
     * @return list<array<string, mixed>>
     */
    public function present( array $links , ?string $viewer , bool $reads = true , bool $names = false ) :array
    {
        $served = [] ;

        foreach ( $links as $link )
        {
            $object              = $this->objectOf( $link ) ;
            $closed              = $object !== null && self::isClosed( $object ) ;
            $deposit             = self::isDeposit( $link ) ;
            $named               = $reads || !$closed || ( $names && self::isClosedItself( self::text( $link , Schema::ADDITIONAL_TYPE ) , $object ) ) ;
            $hidden              = $object === null || ( !$named && !$this->manages( $viewer ?? Char::EMPTY , $object ) ) ;
            [ $status , $pause ] = $this->stateOf( $link , $object ) ;

            $served[] =
            [
                Schema::_KEY                         => self::text( $link , Schema::_KEY ) ,
                MediaShareLinkField::OBJECT          =>
                [
                    Schema::ADDITIONAL_TYPE => self::text( $link , Schema::ADDITIONAL_TYPE ) ,
                    Schema::_KEY            => self::text( $link , MediaShareLinkField::OBJECT ) ,
                    Schema::NAME            => $hidden ? null : ( $object->{ Schema::NAME } ?? null ) ,
                ] ,
                MediaShareLinkField::ROLE            => $deposit ? MediaShareRole::DEPOSIT : MediaShareRole::VIEW ,
                MediaProp::CATALOGUE                 => $link->{ MediaProp::CATALOGUE } ?? null ,
                Schema::NAME                         => $link->{ Schema::NAME } ?? null ,
                Schema::URL                          => $viewer !== null && $viewer === self::authorOf( $link ) ? $this->signer->address( $link ) : null ,
                MediaShareLinkField::EXPIRES         => $link->{ MediaShareLinkField::EXPIRES } ?? null ,
                MediaShareLinkField::HAS_PASSWORD    => self::hasPassword( $link ) ,
                MediaShareLinkField::EMAIL           => self::recipientOf( $link ) ,
                MediaShareLinkField::MAIL_STATUS     => $this->shares->mailStatusOf( $link ) ,
                MediaShareLinkField::NOTIFIED        => $link->{ MediaShareLinkField::NOTIFIED } ?? null ,
                MediaShareLinkField::STATUS          => $status ,
                MediaShareLinkField::PAUSE_REASON    => $pause ,
                MediaShareLinkField::CAN_RESUME      => $viewer !== null && $object !== null && self::isResumable( $pause ) && $this->manages( $viewer , $object ) ,
                MediaShareLinkField::OPENED          => self::number( $link , MediaShareLinkField::OPENED ) ,
                MediaShareLinkField::LAST_OPENED     => $link->{ MediaShareLinkField::LAST_OPENED } ?? null ,
                MediaShareLinkField::DOWNLOADS       => self::number( $link , MediaShareLinkField::DOWNLOADS ) ,
                MediaShareLinkField::MAX_DOWNLOADS   => self::maxDownloads( $link ) ,
                MediaShareLinkField::CAN_DOWNLOAD    => $this->canDownload( $link ) ,
                MediaShareLinkField::FILES           => $deposit ? self::number( $link , MediaShareLinkField::FILES           ) : null ,
                MediaShareLinkField::BYTES           => $deposit ? self::number( $link , MediaShareLinkField::BYTES           ) : null ,
                MediaShareLinkField::MAX_FILES       => $deposit ? self::number( $link , MediaShareLinkField::MAX_FILES       ) : null ,
                MediaShareLinkField::MAX_TOTAL_BYTES => $deposit ? self::number( $link , MediaShareLinkField::MAX_TOTAL_BYTES ) : null ,
                Schema::AUTHOR                       => $link->{ Schema::AUTHOR } ?? null ,
                MediaShareLinkField::VOUCHED_BY      => $closed ? $link->{ MediaShareLinkField::VOUCHED_BY } ?? null : null ,
                Schema::CREATED                      => $link->{ Schema::CREATED } ?? null ,
                Schema::MODIFIED                     => $link->{ Schema::MODIFIED } ?? null ,
            ] ;
        }

        return $served ;
    }

    /**
     * Removes links.
     *
     * @param list<string> $keys The keys of the links.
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

        $removed = $this->links->delete( [ Arango::VALUE => $keys ] ) ;

        return match ( true )
        {
            is_array( $removed )  => count( $removed ) ,
            is_object( $removed ) => 1 ,
            default               => 0 ,
        } ;
    }

    /**
     * Removes the links of objects.
     *
     * @param string $type    The type of the objects, one of {@see MediaShareObject}.
     * @param string ...$keys Their keys.
     *
     * @return int How many are removed.
     *
     * @throws BindException
     */
    public function removeOf( string $type , string ...$keys ) :int
    {
        if ( $keys === [] )
        {
            return 0 ;
        }

        return $this->remove( array_map( static fn( object $link ) :string => self::text( $link , Schema::_KEY ) , $this->ofAll( $type , array_values( $keys ) ) ) ) ;
    }

    /**
     * Gives a link another address : the former one opens nothing any longer, and the passes given fall. No mail told the
     * new one : the state of the last mail is forgotten.
     *
     * @param object $link The link.
     *
     * @return object The link changed.
     *
     * @throws RandomException When no salt can be drawn.
     */
    public function renew( object $link ) :object
    {
        return $this->write
        (
            $link ,
            [
                MediaShareLinkField::SALT        => self::salt() ,
                MediaShareLinkField::MAIL_ASKED  => null ,
                MediaShareLinkField::MAIL_STATUS => null ,
                MediaShareLinkField::NOTIFIED    => null ,
            ]
        ) ;
    }

    /**
     * Lets a personal link into its folder, closed since the link was made or since it was last resumed : the user now
     * answers for it. The caller checks he manages the folder. A link that opens its folder already is left as it is.
     *
     * @param object $link The link, as {@see get()} reads it.
     * @param string $user The key of the user.
     *
     * @return object The link.
     *
     * @throws BindException
     * @throws MediaShareRefusedException When something else keeps the link from opening : {@see MediaShareRefusal::EXPIRED},
     *                                    {@see MediaShareRefusal::EXHAUSTED}, {@see MediaShareRefusal::CLOSED} for a link
     *                                    that never opens a closed folder, {@see MediaShareRefusal::PAUSED} for any other.
     */
    public function resume( object $link , string $user ) :object
    {
        $object              = $this->objectOf( $link ) ;
        [ $status , $pause ] = $this->stateOf( $link , $object ) ;

        if ( $status === MediaShareStatus::ACTIVE )
        {
            return $link ;
        }

        if ( $object !== null && self::isResumable( $pause ) )
        {
            return $this->write( $link , self::vouch( $object , $user ) ) ;
        }

        throw new MediaShareRefusedException
        (
            match ( true )
            {
                $status === MediaShareStatus::EXPIRED   => MediaShareRefusal::EXPIRED   ,
                $status === MediaShareStatus::EXHAUSTED => MediaShareRefusal::EXHAUSTED ,
                $pause  === MediaSharePause::CLOSED     => MediaShareRefusal::CLOSED    ,
                default                                 => MediaShareRefusal::PAUSED    ,
            } ,
            'The link is not resumed : it was not paused by the closing of its folder alone.'
        ) ;
    }

    /**
     * Seals the code of a personal link ({@see MediaShareLinkSigner::code()}).
     *
     * @param object $link The link.
     * @param string $code The code.
     *
     * @return string|null Null without a secret.
     */
    public function sealOf( object $link , string $code ) :?string
    {
        return $this->signer->code( $link , $code ) ;
    }

    /**
     * Returns the state of a link : ended, exhausted — it has no download left —, paused — what the class says —, or
     * active.
     *
     * @param object      $link   The link.
     * @param object|null $object Its object, as {@see objectOf()} reads it.
     *
     * @return string One of {@see MediaShareStatus}.
     *
     * @throws BindException
     */
    public function statusOf( object $link , ?object $object ) :string
    {
        return $this->stateOf( $link , $object )[ 0 ] ;
    }

    /**
     * Counts a download, unless the link has none left. Checked and written at once : of several visitors at the same
     * instant, no more take one than the link has left.
     *
     * @param object $link The link.
     *
     * @return bool False when none is left, or the link is gone : nothing is to be sent.
     */
    public function takeDownload( object $link ) :bool
    {
        $downloads = key( MediaShareLinkField::DOWNLOADS     , AQL::DOC ) ;
        $most      = key( MediaShareLinkField::MAX_DOWNLOADS , AQL::DOC ) ;

        return $this->countIn( $link , [ MediaShareLinkField::DOWNLOADS => $downloads . ' + 1' ] , betweenParentheses( logicalOr( equal( $most , AQL::NULL ) , lessThan( $downloads , $most ) ) ) ) ;
    }

    /**
     * Counts a file a link takes, unless it has no room for it. Checked and written at once : of several files sent at the
     * same instant, the link takes no more than its caps.
     *
     * @param object $link  The link.
     * @param int    $bytes The size of the file, in bytes.
     *
     * @return bool False when the link has no room for it, or is gone : the file is not kept.
     */
    public function takeFile( object $link , int $bytes ) :bool
    {
        $files = key( MediaShareLinkField::FILES , AQL::DOC ) ;
        $total = key( MediaShareLinkField::BYTES , AQL::DOC ) . ' + ' . $bytes ;

        return $this->countIn
        (
            $link ,
            [ MediaShareLinkField::FILES => $files . ' + 1' , MediaShareLinkField::BYTES => $total ] ,
            lessThan( $files , key( MediaShareLinkField::MAX_FILES , AQL::DOC ) ) ,
            lessThanOrEqual( $total , key( MediaShareLinkField::MAX_TOTAL_BYTES , AQL::DOC ) )
        ) ;
    }

    /**
     * Whether the library takes files by a link : it has limits for them, so something examines what is sent.
     *
     * @return bool
     */
    public function takesDeposits() :bool
    {
        return $this->deposits !== null ;
    }

    /**
     * Whether a password is that of a link.
     *
     * @param object $link     The link.
     * @param string $password The password.
     *
     * @return bool False for a link without a password.
     */
    public function unlocks( object $link , string $password ) :bool
    {
        return self::hasPassword( $link ) && password_verify( $password , self::text( $link , MediaShareLinkField::PASSWORD ) ) ;
    }

    /**
     * Changes the name, the end, the password or the downloads of a link ; what is not given is kept. A null password
     * removes it, a null name and a null cap too ; an end is never null. The downloads already given stay counted : a cap
     * raised opens the link again. Another password, or none, makes the passes given fall. A personal link takes no
     * password ; another keeps one while its catalogue asks it, and lets download only when its catalogue does. A link that
     * takes files changes its caps, not its downloads : a null cap is that of the library, and the files already sent stay
     * counted.
     *
     * @param object                $link   The link, as {@see get()} reads it.
     * @param array<string,mixed>   $fields What the body gives, some of {@see self::WRITES}.
     * @param list<MediaShareGrant> $offers What bounds the caller, as {@see create()} takes it.
     *
     * @return object The link changed.
     *
     * @throws MediaShareRefusedException When the change is refused, as {@see create()} would.
     */
    public function update( object $link , array $fields , array $offers = [] ) :object
    {
        $changes = [] ;
        $deposit = self::isDeposit( $link ) ;

        if ( array_key_exists( Schema::NAME , $fields ) )
        {
            $changes[ Schema::NAME ] = self::name( $fields[ Schema::NAME ] ) ;
        }

        if ( array_key_exists( MediaShareLinkField::EXPIRES , $fields ) )
        {
            $changes[ MediaShareLinkField::EXPIRES ] = $this->until( $fields[ MediaShareLinkField::EXPIRES ] , self::text( $link , MediaProp::CATALOGUE ) , $offers ) ;
        }

        if ( self::recipientOf( $link ) !== null )
        {
            self::assertNoPassword( $fields ) ;
        }

        $security = $this->securityOf( self::text( $link , MediaProp::CATALOGUE ) ) ;

        if ( array_key_exists( MediaShareLinkField::PASSWORD , $fields ) )
        {
            if ( $fields[ MediaShareLinkField::PASSWORD ] === null && self::recipientOf( $link ) === null && $security?->passwordRequired === true )
            {
                throw new MediaShareRefusedException( MediaShareRefusal::PASSWORD_REQUIRED , self::PASSWORD_ASKED ) ;
            }

            $changes[ MediaShareLinkField::PASSWORD ] = self::hash( $fields[ MediaShareLinkField::PASSWORD ] ) ;
        }

        if ( array_key_exists( MediaShareLinkField::MAX_FILES , $fields ) || array_key_exists( MediaShareLinkField::MAX_TOTAL_BYTES , $fields ) )
        {
            [ $maxFiles , $maxTotalBytes ] = $this->capsOf( $fields , $deposit ) ;

            $changes +=
            [
                ...( array_key_exists( MediaShareLinkField::MAX_FILES       , $fields ) ? [ MediaShareLinkField::MAX_FILES       => $maxFiles      ] : [] ) ,
                ...( array_key_exists( MediaShareLinkField::MAX_TOTAL_BYTES , $fields ) ? [ MediaShareLinkField::MAX_TOTAL_BYTES => $maxTotalBytes ] : [] ) ,
            ] ;
        }

        if ( $deposit )
        {
            self::assertNoDownloads( $fields ) ;
        }
        else if ( array_key_exists( MediaShareLinkField::CAN_DOWNLOAD , $fields ) || array_key_exists( MediaShareLinkField::MAX_DOWNLOADS , $fields ) )
        {
            [ $changes[ MediaShareLinkField::CAN_DOWNLOAD ] , $changes[ MediaShareLinkField::MAX_DOWNLOADS ] ] = self::downloadsOf( $fields , self::letsDownload( $link ) , self::maxDownloads( $link ) ) ;

            self::assertDownloads( $changes[ MediaShareLinkField::CAN_DOWNLOAD ] , $changes[ MediaShareLinkField::MAX_DOWNLOADS ] , $security ) ;
        }

        return $changes === [] ? $link : $this->write( $link , $changes ) ;
    }

    /**
     * Returns the link a token opens, and its object.
     *
     * @param string $token The token.
     *
     * @return array{0: object, 1: object}|null The link and its object ; null for a token that is not one, and for a
     *                                          link removed, ended, exhausted or paused — nothing tells which.
     */
    public function visit( string $token ) :?array
    {
        $key  = $this->signer->keyOf( $token ) ;
        $link = $key === null ? null : $this->get( $key ) ;

        if ( $link === null || !$this->signer->opens( $token , $link ) )
        {
            return null ;
        }

        $object = $this->objectOf( $link ) ;

        return $object !== null && $this->statusOf( $link , $object ) === MediaShareStatus::ACTIVE ? [ $link , $object ] : null ;
    }

    /**
     * Returns the key of the user who made a link.
     *
     * @param object $link The link.
     *
     * @return string Empty without one.
     */
    public static function authorOf( object $link ) :string
    {
        return MediaShareRights::keyOf( $link->{ Schema::AUTHOR } ?? null ) ;
    }

    /**
     * Returns how many bytes a link still takes.
     *
     * @param object $link The link.
     *
     * @return int|null Null for a link that takes no file.
     */
    public static function bytesLeft( object $link ) :?int
    {
        return self::isDeposit( $link ) ? max( 0 , self::number( $link , MediaShareLinkField::MAX_TOTAL_BYTES ) - self::number( $link , MediaShareLinkField::BYTES ) ) : null ;
    }

    /**
     * Returns how many downloads a link still gives.
     *
     * @param object $link The link.
     *
     * @return int|null Null without a cap.
     */
    public static function downloadsLeft( object $link ) :?int
    {
        $most = self::maxDownloads( $link ) ;

        return $most === null ? null : max( 0 , $most - self::number( $link , MediaShareLinkField::DOWNLOADS ) ) ;
    }

    /**
     * Returns how many files a link still takes.
     *
     * @param object $link The link.
     *
     * @return int|null Null for a link that takes no file.
     */
    public static function filesLeft( object $link ) :?int
    {
        return self::isDeposit( $link ) ? max( 0 , self::number( $link , MediaShareLinkField::MAX_FILES ) - self::number( $link , MediaShareLinkField::FILES ) ) : null ;
    }

    /**
     * Whether a link asks for a password.
     *
     * @param object $link The link.
     *
     * @return bool
     */
    public static function hasPassword( object $link ) :bool
    {
        return self::text( $link , MediaShareLinkField::PASSWORD ) !== Char::EMPTY ;
    }

    /**
     * Whether a link takes files into its folder, and shows nothing of it.
     *
     * @param object $link The link.
     *
     * @return bool False for a link that lets see, and for one that says nothing of its role.
     */
    public static function isDeposit( object $link ) :bool
    {
        return self::text( $link , MediaShareLinkField::ROLE ) === MediaShareRole::DEPOSIT ;
    }

    /**
     * Whether a link asks for something before it is read : a password, or the code of a personal one.
     *
     * @param object $link The link.
     *
     * @return bool
     */
    public static function isLocked( object $link ) :bool
    {
        return self::hasPassword( $link ) || self::recipientOf( $link ) !== null ;
    }

    /**
     * Whether what a link opens may be downloaded ; else it is only seen.
     *
     * @param object $link The link.
     *
     * @return bool True for a link that says nothing of it.
     */
    public static function letsDownload( object $link ) :bool
    {
        return ( $link->{ MediaShareLinkField::CAN_DOWNLOAD } ?? true ) !== false ;
    }

    /**
     * Returns the most downloads a link gives.
     *
     * @param object $link The link.
     *
     * @return int|null Null without a cap.
     */
    public static function maxDownloads( object $link ) :?int
    {
        $most = $link->{ MediaShareLinkField::MAX_DOWNLOADS } ?? null ;

        return is_int( $most ) ? $most : null ;
    }

    /**
     * Whether an object is a closed folder itself, and not what one holds.
     *
     * @param string $type   The type of the object, one of {@see MediaShareObject}.
     * @param object $object The object, as {@see MediaShares::object()} reads it.
     *
     * @return bool
     */
    public static function isClosedItself( string $type , object $object ) :bool
    {
        $closedIn = MediaShareRights::keyOf( $object->{ MediaProp::CLOSED_IN } ?? null ) ;

        return $type === MediaShareObject::FOLDER && $closedIn !== Char::EMPTY && $closedIn === MediaShareRights::keyOf( $object ) ;
    }

    /**
     * Returns the address of the recipient of a personal link.
     *
     * @param object $link The link.
     *
     * @return string|null Null for a link anyone who holds its address opens.
     */
    public static function recipientOf( object $link ) :?string
    {
        $email = self::text( $link , MediaShareLinkField::EMAIL ) ;

        return $email === Char::EMPTY ? null : $email ;
    }

    /**
     * Refuses a link that lets download, or caps its downloads, in a catalogue whose links only let see
     * ({@see MediaSecurity::$canDownload}).
     *
     * @param bool               $canDownload  Whether the link lets download.
     * @param int|null           $maxDownloads The cap of its downloads.
     * @param MediaSecurity|null $security     The security of its catalogue.
     *
     * @return void
     *
     * @throws MediaShareRefusedException When the catalogue does not let its links download.
     */
    private static function assertDownloads( bool $canDownload , ?int $maxDownloads , ?MediaSecurity $security ) :void
    {
        if ( $security?->canDownload === false && ( $canDownload || $maxDownloads !== null ) )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::DOWNLOADS , 'The catalogue does not let its links download : a link there only lets see.' ) ;
        }
    }

    /**
     * Refuses what is said of the downloads on a link that takes files : it shows none.
     *
     * @param array<string,mixed> $fields What the body gives.
     *
     * @return void
     *
     * @throws MediaShareRefusedException
     */
    private static function assertNoDownloads( array $fields ) :void
    {
        if ( ( $fields[ MediaShareLinkField::CAN_DOWNLOAD ] ?? $fields[ MediaShareLinkField::MAX_DOWNLOADS ] ?? null ) !== null )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::DOWNLOADS , 'A link that takes files gives none : it says nothing of the downloads.' ) ;
        }
    }

    /**
     * Refuses a password on a personal link : its code takes its place.
     *
     * @param array<string,mixed> $fields What the body gives.
     *
     * @return void
     *
     * @throws MediaShareRefusedException
     */
    private static function assertNoPassword( array $fields ) :void
    {
        if ( ( $fields[ MediaShareLinkField::PASSWORD ] ?? null ) !== null )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::EMAIL , 'A personal link has no password : a code sent to its recipient opens it.' ) ;
        }
    }

    /**
     * Refuses a link to an object it could not open now.
     *
     * @param string $type     The type of the object, one of {@see MediaShareObject}.
     * @param object $object   The object.
     * @param bool   $personal Whether the link names its recipient.
     * @param bool   $deposit  Whether it takes files.
     *
     * @return void
     *
     * @throws MediaShareRefusedException
     */
    private function assertOpen( string $type , object $object , bool $personal , bool $deposit ) :void
    {
        $reason = $this->refusalOf( $type , $object , $personal , $deposit ) ;

        if ( $reason !== null )
        {
            throw new MediaShareRefusedException( $reason , match ( true )
            {
                $reason === MediaShareRefusal::CLOSED  => 'A closed folder is opened by a personal link to the folder itself only.' ,
                $reason === MediaShareRefusal::TRASHED => 'A media of the trash is not opened by a link.' ,
                $deposit                               => 'The catalogue takes no file by a link, or is archived.' ,
                default                                => 'The catalogue does not let its media out by such a link, or the media has no file here.' ,
            }) ;
        }
    }

    /**
     * Reads the caps of the files a link takes : those of the library, unless the body asks for less.
     *
     * @param array<string,mixed> $fields  What the body gives.
     * @param bool                $deposit Whether the link takes files.
     *
     * @return array{int|null, int|null} The most files, and the most bytes ; null for a link that takes none.
     *
     * @throws MediaShareRefusedException When the library takes no file by a link, or a cap cannot be read, is above that of
     *                                    the library, or is given to a link that lets see.
     */
    private function capsOf( array $fields , bool $deposit ) :array
    {
        $files = $fields[ MediaShareLinkField::MAX_FILES       ] ?? null ;
        $bytes = $fields[ MediaShareLinkField::MAX_TOTAL_BYTES ] ?? null ;

        if ( !$deposit )
        {
            return $files === null && $bytes === null
                 ? [ null , null ]
                 : throw new MediaShareRefusedException( MediaShareRefusal::DEPOSIT , 'A link that lets see takes no file : it has no cap of them.' ) ;
        }

        if ( $this->deposits === null )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::UNAVAILABLE , 'The library takes no file by a link : nothing examines them.' ) ;
        }

        $files ??= $this->deposits->maxFiles ;
        $bytes ??= $this->deposits->maxTotalBytes ;

        if ( !is_int( $files ) || $files < 1 || $files > $this->deposits->maxFiles || !is_int( $bytes ) || $bytes < 1 || $bytes > $this->deposits->maxTotalBytes )
        {
            throw new MediaShareRefusedException
            (
                MediaShareRefusal::DEPOSIT ,
                sprintf( 'A link takes from 1 to %d files, and from 1 to %d bytes in all : whole numbers, or null.' , $this->deposits->maxFiles , $this->deposits->maxTotalBytes )
            ) ;
        }

        return [ $files , $bytes ] ;
    }

    /**
     * Writes the counts of a link, without touching its date of change.
     *
     * @param object              $link   The link.
     * @param array<string,mixed> $fields The counts.
     *
     * @return void
     */
    private function count( object $link , array $fields ) :void
    {
        $this->links->update( [ Arango::DOC => $fields , Arango::TOUCH => false , Arango::VALUE => self::text( $link , Schema::_KEY ) ] ) ;
    }

    /**
     * Changes counts of a link in one writing, without touching its date of change. The collection is held for that instant
     * (`exclusive`) : two writings follow each other, rather than one failing on the other.
     *
     * @param object                $link          The link.
     * @param array<string, string> $counts        The counts, AQL expressions by field.
     * @param string                ...$conditions What must hold for them to be written, AQL conditions.
     *
     * @return bool Whether they were written.
     */
    private function countIn( object $link , array $counts , string ...$conditions ) :bool
    {
        return $this->links->update
        ([
            Arango::CONDITIONS => array_values( $conditions ) ,
            Arango::DOC        => aqlDocument( $counts , [ AQL::RAW_KEYS => array_keys( $counts ) ] ) ,
            Arango::OPTIONS    => [ UpdateOptions::EXCLUSIVE => true ] ,
            Arango::TOUCH      => false ,
            Arango::VALUE      => self::text( $link , Schema::_KEY ) ,
        ]) !== null ;
    }

    /**
     * Reads what a body says of the downloads.
     *
     * @param array<string,mixed> $fields       What the body gives.
     * @param bool                $canDownload  Whether they are let, when it does not say.
     * @param int|null            $maxDownloads Their cap, when it does not say.
     *
     * @return array{0: bool, 1: int|null}
     *
     * @throws MediaShareRefusedException When it cannot be read, or caps the downloads of a link that lets none.
     */
    private static function downloadsOf( array $fields , bool $canDownload , ?int $maxDownloads ) :array
    {
        $can  = array_key_exists( MediaShareLinkField::CAN_DOWNLOAD  , $fields ) ? $fields[ MediaShareLinkField::CAN_DOWNLOAD  ] : $canDownload ;
        $most = array_key_exists( MediaShareLinkField::MAX_DOWNLOADS , $fields ) ? $fields[ MediaShareLinkField::MAX_DOWNLOADS ] : $maxDownloads ;

        if ( !is_bool( $can ) || ( $most !== null && ( !is_int( $most ) || $most < 1 ) ) )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::DOWNLOADS , 'A link lets download, or not, by a boolean ; their cap is a whole number from 1, or null.' ) ;
        }

        if ( !$can && $most !== null )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::DOWNLOADS , 'A link that lets see only has no cap of downloads.' ) ;
        }

        return [ $can , $most ] ;
    }

    /**
     * Reads the address of the recipient of a personal link.
     *
     * @param mixed $email The address ; null for a link that is not personal.
     *
     * @return string|null
     *
     * @throws MediaShareRefusedException When it is not an address.
     */
    private static function email( mixed $email ) :?string
    {
        if ( $email === null )
        {
            return null ;
        }

        $address = is_string( $email ) ? filter_var( trim( $email ) , FILTER_VALIDATE_EMAIL ) : false ;

        if ( !is_string( $address ) || strlen( $address ) > self::EMAIL_MAX_LENGTH )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::EMAIL , 'The recipient of a personal link is an email address, or null.' ) ;
        }

        return $address ;
    }

    /**
     * Hashes the password of a link.
     *
     * @param mixed $password The password ; null for none.
     *
     * @return string|null
     *
     * @throws MediaShareRefusedException When it is not a text, or is too short or too long.
     */
    private static function hash( mixed $password ) :?string
    {
        if ( $password === null )
        {
            return null ;
        }

        if ( !is_string( $password ) || mb_strlen( $password ) < self::PASSWORD_MIN_LENGTH || strlen( $password ) > self::PASSWORD_MAX_BYTES )
        {
            throw new MediaShareRefusedException
            (
                MediaShareRefusal::PASSWORD ,
                sprintf( 'The password of a link is a text of %d characters at least and %d bytes at most, or null.' , self::PASSWORD_MIN_LENGTH , self::PASSWORD_MAX_BYTES )
            ) ;
        }

        return password_hash( $password , PASSWORD_DEFAULT ) ;
    }

    /**
     * Whether an object is a closed folder, or lies in one.
     *
     * @param object $object The object.
     *
     * @return bool
     */
    private static function isClosed( object $object ) :bool
    {
        return MediaShareRights::keyOf( $object->{ MediaProp::CLOSED_IN } ?? null ) !== Char::EMPTY ;
    }

    /**
     * Whether a pause is lifted by resuming the link : nobody answers for it in its closed folder.
     *
     * @param string|null $pause Why the link is paused, one of {@see MediaSharePause} ; null when it is not.
     *
     * @return bool
     */
    private static function isResumable( ?string $pause ) :bool
    {
        return $pause === MediaSharePause::CLOSED_AGAIN || $pause === MediaSharePause::NOT_MANAGER ;
    }

    /**
     * Returns a date some days later.
     *
     * @param DateTimeImmutable $moment The date.
     * @param int               $days   The days.
     *
     * @return DateTimeImmutable
     */
    private static function later( DateTimeImmutable $moment , int $days ) :DateTimeImmutable
    {
        return $moment->setTimestamp( $moment->getTimestamp() + $days * self::DAY_SECONDS ) ;
    }

    /**
     * Whether a user, not disabled, manages the closed folder an object lies in ({@see MediaShares::managers()}).
     *
     * @param string $user   The key of the user.
     * @param object $object The object.
     *
     * @return bool
     *
     * @throws BindException
     */
    private function manages( string $user , object $object ) :bool
    {
        $folder = MediaShareRights::keyOf( $object->{ MediaProp::CLOSED_IN } ?? null ) ;

        return $user !== Char::EMPTY && $folder !== Char::EMPTY && array_any
        (
            $this->shares->managers( [ $folder ] )[ $folder ] ?? [] ,
            fn( object $share ) :bool => ( $this->shares->recipientOf( $share )[ 1 ] ?? null ) === $user
        ) ;
    }

    /**
     * Reads the name of a link.
     *
     * @param mixed $name The name ; null for none.
     *
     * @return string|null
     *
     * @throws MediaShareRefusedException When it is not a text, or is too long.
     */
    private static function name( mixed $name ) :?string
    {
        if ( $name !== null && ( !is_string( $name ) || mb_strlen( $name ) > self::NAME_MAX_LENGTH ) )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::NAME , sprintf( 'The name of a link is a text of %d characters at most, or null.' , self::NAME_MAX_LENGTH ) ) ;
        }

        $name = trim( $name ?? Char::EMPTY ) ;

        return $name === Char::EMPTY ? null : $name ;
    }

    /**
     * A count of a link.
     *
     * @param object $link     The link.
     * @param string $property The property.
     *
     * @return int
     */
    private static function number( object $link , string $property ) :int
    {
        $value = $link->{ $property } ?? null ;

        return is_int( $value ) ? $value : 0 ;
    }

    /**
     * Returns the links of objects, the oldest first.
     *
     * @param string       $type The type of the objects, one of {@see MediaShareObject}.
     * @param list<string> $keys Their keys.
     *
     * @return list<object>
     *
     * @throws BindException
     */
    private function ofAll( string $type , array $keys ) :array
    {
        $binds = [] ;

        return $this->read
        (
            [
                in   ( key( MediaShareLinkField::OBJECT , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND_OBJECT ) ) ,
                equal( key( Schema::ADDITIONAL_TYPE     , AQL::DOC ) , aqlBind( $type , $binds , self::BIND_TYPE   ) ) ,
            ] ,
            $binds
        ) ;
    }

    /**
     * Reads links, the oldest first.
     *
     * @param list<string> $conditions The conditions.
     * @param array<mixed> $binds      Their bind variables.
     * @param int|null     $limit      The most links returned ; null for all of them.
     *
     * @return list<object>
     */
    private function read( array $conditions , array $binds , ?int $limit = null ) :array
    {
        $init =
        [
            Arango::CONDITIONS   => $conditions ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ] ;

        if ( $limit !== null )
        {
            $init[ Arango::LIMIT ] = $limit ;
        }

        $links = array_values( array_filter( $this->links->list( $init ) , is_object( ... ) ) ) ;

        usort( $links , static fn( object $a , object $b ) :int => strcmp( self::text( $a , Schema::CREATED ) , self::text( $b , Schema::CREATED ) ) ) ;

        return $links ;
    }

    /**
     * Returns why no link opens an object now. A closed folder is opened by a personal link to itself, never by one to what
     * it holds.
     *
     * A link that takes files lets nothing out : its catalogue lets it by {@see MediaSecurity::$deposit}, while it is active. A
     * closed folder asks for its own way too.
     *
     * @param string $type     The type of the object, one of {@see MediaShareObject}.
     * @param object $object   The object.
     * @param bool   $personal Whether the link names its recipient.
     * @param bool   $deposit  Whether it takes files.
     *
     * @return string|null One of {@see MediaShareRefusal} ; null when a link may open it.
     */
    private function refusalOf( string $type , object $object , bool $personal , bool $deposit ) :?string
    {
        $closed = self::isClosed( $object ) ;
        $itself = self::isClosedItself( $type , $object ) ;
        $way    = match ( true )
        {
            $closed   => MediaExternal::CLOSED ,
            $personal => MediaExternal::CODE   ,
            default   => MediaExternal::LINK   ,
        } ;

        $rules   = $this->catalogues->get( self::text( $object , MediaProp::CATALOGUE ) ) ;
        $takes   = $rules?->active === true && $rules->security->deposit ;
        $allowed = ( $deposit && !$closed ) || $rules?->security->allows( $way ) === true ;
        $hosted  = ( $object->{ MediaProp::NATURE } ?? MediaNature::HOSTED ) === MediaNature::HOSTED ;

        return match ( true )
        {
            $closed && !( $itself && $personal )                 => MediaShareRefusal::CLOSED      ,
            ( $object->{ MediaProp::TRASHED } ?? null ) !== null => MediaShareRefusal::TRASHED     ,
            !$allowed || !$hosted || ( $deposit && !$takes )     => MediaShareRefusal::NOT_ALLOWED ,
            default                                              => null                           ,
        } ;
    }

    /**
     * Returns why a link does not open its object now, whoever answers for it.
     *
     * @param object $link   The link.
     * @param object $object Its object.
     *
     * @return string|null One of {@see MediaShareRefusal} ; null when it may open it.
     */
    private function refusalOfLink( object $link , object $object ) :?string
    {
        return $this->refusalOf( self::text( $link , Schema::ADDITIONAL_TYPE ) , $object , self::recipientOf( $link ) !== null , self::isDeposit( $link ) ) ;
    }

    /**
     * Reads the role of a link.
     *
     * @param mixed  $role The role ; null for a link that lets see.
     * @param string $type The type of its object, one of {@see MediaShareObject}.
     *
     * @return string {@see MediaShareRole::VIEW} or {@see MediaShareRole::DEPOSIT}.
     *
     * @throws MediaShareRefusedException When it is none of them, or a media would take files.
     */
    private static function role( mixed $role , string $type ) :string
    {
        $role ??= MediaShareRole::VIEW ;

        if ( $role === MediaShareRole::VIEW || ( $role === MediaShareRole::DEPOSIT && $type === MediaShareObject::FOLDER ) )
        {
            return $role ;
        }

        throw new MediaShareRefusedException
        (
            MediaShareRefusal::ROLE ,
            sprintf( 'The role of a link is "%s", or "%s" for a folder.' , MediaShareRole::VIEW , MediaShareRole::DEPOSIT )
        ) ;
    }

    /**
     * Draws a salt.
     *
     * @return string
     *
     * @throws RandomException
     */
    private static function salt() :string
    {
        return bin2hex( random_bytes( self::SALT_BYTES ) ) ;
    }

    /**
     * Returns the security of a catalogue.
     *
     * @param string $catalogue The key of the catalogue.
     *
     * @return MediaSecurity|null Null for a catalogue the register does not know.
     */
    private function securityOf( string $catalogue ) :?MediaSecurity
    {
        return $this->catalogues->get( $catalogue )?->security ;
    }

    /**
     * Returns the state of a link, and why it is paused.
     *
     * @param object      $link   The link.
     * @param object|null $object Its object, as {@see objectOf()} reads it.
     *
     * @return array{string, string|null} One of {@see MediaShareStatus}, and one of {@see MediaSharePause} when it is
     *                                     paused — null else, and when its object is gone.
     *
     * @throws BindException
     */
    private function stateOf( object $link , ?object $object ) :array
    {
        $expires = parseDateTime( self::text( $link , MediaShareLinkField::EXPIRES ) ) ;

        if ( $expires === null || $expires <= $this->moment() )
        {
            return [ MediaShareStatus::EXPIRED , null ] ;
        }

        if ( self::downloadsLeft( $link ) === 0 )
        {
            return [ MediaShareStatus::EXHAUSTED , null ] ;
        }

        if ( $object === null )
        {
            return [ MediaShareStatus::PAUSED , null ] ;
        }

        $pause = $this->refusalOfLink( $link , $object ) ?? $this->unlocked( $link ) ?? $this->unanswered( $link , $object ) ;

        return [ $pause === null ? MediaShareStatus::ACTIVE : MediaShareStatus::PAUSED , $pause ] ;
    }

    /**
     * A property of a document, as a text.
     *
     * @param object $document The document.
     * @param string $property The property.
     *
     * @return string Empty when it is missing.
     */
    private static function text( object $document , string $property ) :string
    {
        $value = $document->{ $property } ?? null ;

        return is_string( $value ) ? $value : Char::EMPTY ;
    }

    /**
     * Returns why nobody answers for a link : for a link to a closed folder, the folder was closed again since a user
     * who manages it let the link in, or that user manages it no longer ; for another, its author is disabled or gone.
     *
     * @param object $link   The link.
     * @param object $object Its object.
     *
     * @return string|null {@see MediaSharePause::CLOSED_AGAIN}, {@see MediaSharePause::NOT_MANAGER} or
     *                     {@see MediaSharePause::AUTHOR_DISABLED} ; null when someone answers for it.
     *
     * @throws BindException
     */
    private function unanswered( object $link , object $object ) :?string
    {
        if ( self::isClosed( $object ) )
        {
            return match ( true )
            {
                self::text( $link , MediaShareLinkField::CLOSED_DATE ) !== self::text( $object , MediaProp::CLOSED_DATE ) => MediaSharePause::CLOSED_AGAIN ,
                !$this->manages( self::voucherOf( $link ) , $object )                                                     => MediaSharePause::NOT_MANAGER  ,
                default                                                                                                   => null                          ,
            } ;
        }

        $author = $this->shares->user( self::authorOf( $link ) ) ;

        return $author !== null && ( $author->{ Schema::STATUS } ?? null ) !== UserStatus::DISABLED ? null : MediaSharePause::AUTHOR_DISABLED ;
    }

    /**
     * Returns why a link opens nothing while it has no password : it is not personal, and its catalogue asks one
     * ({@see MediaSecurity::$passwordRequired}). Giving it a password, or the catalogue asking none, resumes it.
     *
     * @param object $link The link.
     *
     * @return string|null {@see MediaSharePause::PASSWORD_MISSING} ; null when it may open without one.
     */
    private function unlocked( object $link ) :?string
    {
        $asked = self::recipientOf( $link ) === null && $this->securityOf( self::text( $link , MediaProp::CATALOGUE ) )?->passwordRequired === true ;

        return $asked && !self::hasPassword( $link ) ? MediaSharePause::PASSWORD_MISSING : null ;
    }

    /**
     * Reads the end of a link, within the longest it may last.
     *
     * @param mixed                 $expires   The end given.
     * @param string                $catalogue The key of the catalogue, which may shorten it.
     * @param list<MediaShareGrant> $offers    What bounds who gives it ; the latest end of them.
     * @param bool                  $default   Whether none may be given : the default one is then taken.
     *
     * @return string The end, in UTC.
     *
     * @throws MediaShareRefusedException When it is not a date to come, or comes too late.
     */
    private function until( mixed $expires , string $catalogue , array $offers , bool $default = false ) :string
    {
        $now  = $this->moment() ;
        $days = min( $this->signer->maxExpires , $this->catalogues->get( $catalogue )?->security->maxExpires ?? $this->signer->maxExpires ) ;
        $last = self::later( $now , $days ) ;
        $ends = array_map( static fn( MediaShareGrant $offer ) :?DateTimeImmutable => parseDateTime( $offer->expires ) , $offers ) ;

        if ( $ends !== [] && !in_array( null , $ends , true ) )
        {
            $last = min( $last , max( $ends ) ) ;
        }

        if ( $expires === null && $default )
        {
            return formatDate( min( $last , self::later( $now , $this->signer->expires ) ) , DateFormat::ZULU ) ;
        }

        $moment = is_string( $expires ) ? parseDateTime( $expires ) : null ;

        if ( $moment === null || $moment <= $now || $moment > $last )
        {
            throw new MediaShareRefusedException( MediaShareRefusal::EXPIRES , sprintf( 'The end of the link is a date to come, %s at the latest.' , formatDate( $last , DateFormat::ZULU ) ) ) ;
        }

        return formatDate( $moment , DateFormat::ZULU ) ;
    }

    /**
     * Returns what is kept of who answers for a link to a closed folder : the user, and the closing he let it into.
     *
     * @param object $object The folder.
     * @param string $user   The key of the user.
     *
     * @return array<string, string|null>
     */
    private static function vouch( object $object , string $user ) :array
    {
        $date = self::text( $object , MediaProp::CLOSED_DATE ) ;

        return
        [
            MediaShareLinkField::VOUCHED_BY  => $user ,
            MediaShareLinkField::CLOSED_DATE => $date === Char::EMPTY ? null : $date ,
        ] ;
    }

    /**
     * Returns the key of the user who answers for a link to a closed folder, read as a join or as a key.
     *
     * @param object $link The link.
     *
     * @return string Empty when nobody does, or their account is gone.
     */
    private static function voucherOf( object $link ) :string
    {
        return MediaShareRights::keyOf( $link->{ MediaShareLinkField::VOUCHED_BY } ?? null ) ;
    }

    /**
     * Writes fields of a link.
     *
     * @param object              $link   The link.
     * @param array<string,mixed> $fields The fields.
     *
     * @return object The link, read again.
     */
    private function write( object $link , array $fields ) :object
    {
        $key = self::text( $link , Schema::_KEY ) ;

        $this->links->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;

        return $this->get( $key ) ?? $link ;
    }
}
