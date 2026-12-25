<?php

namespace oihana\api\medias ;

use Closure ;
use DateMalformedStringException ;
use InvalidArgumentException ;
use Throwable ;

use oihana\api\medias\enums\MediaDepositField ;
use oihana\api\medias\enums\MediaDepositReason ;
use oihana\api\medias\enums\MediaDepositStatus ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\traits\MediaMomentTrait ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\options\UpdateOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\core\date\DateFormat ;
use oihana\enums\Char ;
use oihana\enums\HashAlgorithm ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;
use oihana\files\storage\Storage ;
use oihana\files\storage\StorageInventory ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaMimeType ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\lessThan ;
use function oihana\arango\db\operators\lessThanOrEqual ;
use function oihana\arango\db\operators\logicalAnd ;
use function oihana\arango\db\operators\logicalOr ;
use function oihana\core\date\formatDate ;
use function oihana\core\date\parseDateTime ;
use function oihana\core\objects\toAssociativeArray ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;
use function oihana\files\assertFile ;
use function oihana\files\fileChecksum ;
use function oihana\files\matchesMimeType ;

/**
 * The waiting room of the files sent by share links ({@see MediaShareLinks}, `role` = `deposit`) : a file someone without an
 * account sends waits here until it is examined, and nothing of the media library reads it. {@see MediaDepositExaminer}
 * lets it into its folder, or not.
 *
 * It has its own collection and its own directory. **The directory is not a storage of the media library** : the diagnosis
 * would prune its files, which no media holds.
 *
 * - {@see receive()} checks a file, counts it on its link and keeps it ;
 * - {@see due()} reads those to examine, {@see claim()} takes one, {@see write()} says what became of it ;
 * - {@see ofFolder()} reads what is not in a folder, {@see waiting()} counts what waits for several ;
 * - {@see expired()} reads those whose day of purge is over, {@see strays()} the files no deposit holds.
 *
 * The key of a deposit is made of its link and of the hash of its file, and names its file in the directory. The same file
 * sent again by the same link is the same deposit : no second record, no second count, even at the same instant.
 *
 * A deposit is kept {@see self::KEEP_DAYS} days after it came, whatever became of it. One let into its folder loses its file
 * at once ; its record still tells that the file came.
 *
 * ```php
 * $room = new MediaDeposits( $model , new DiskStorage( '/srv/api/storage/medias-deposits' ) , $links , $catalogues ) ;
 *
 * [ $deposit , $fresh ] = $room->receive( $link , '/tmp/upload-7f3a' , 'plan.pdf' ) ;
 * ```
 *
 * The model of the collection must let `created`, `examined` and `purgeDate` be read as they are written ; an index on
 * `[ status , examined ]`, one on `purgeDate` and one on `[ isPartOf , status ]` keep the readings cheap.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaDeposits
{
    /**
     * Creates the waiting room.
     *
     * @param DeleteModel&GetModel&InsertModel&ListModel&UpdateModel $model        The model of the collection.
     * @param Storage&StorageInventory                              $storage      The directory of the files.
     * @param MediaShareLinks                                       $links        The links, which count what they take.
     * @param Catalogues                                            $catalogues   The register of the catalogues.
     * @param MediaTypes                                            $types        The types of file the media library takes.
     * @param int                                                   $keepDays     How many days a deposit is kept ; at least one.
     * @param int                                                   $minFreeBytes The bytes kept free on the disk of the directory.
     * @param Closure():string|null                                 $clock        Returns the current date, as `now()` writes it ;
     *                                                                            `now()` when null.
     *
     * @throws InvalidArgumentException When a deposit is kept less than a day, or the bytes kept free are negative.
     */
    public function __construct
    (
        private DeleteModel&GetModel&InsertModel&ListModel&UpdateModel $model ,
        private Storage&StorageInventory                              $storage ,
        private MediaShareLinks                                       $links ,
        private Catalogues                                            $catalogues ,
        private MediaTypes                                            $types        = new MediaTypes() ,
        public  int                                                   $keepDays     = self::KEEP_DAYS ,
        public  int                                                   $minFreeBytes = self::MIN_FREE_BYTES ,
        private ?Closure                                              $clock        = null
    )
    {
        if ( $keepDays < 1 || $minFreeBytes < 0 )
        {
            throw new InvalidArgumentException( sprintf( 'A deposit is kept one day at least, and the bytes kept free are not negative : %d and %d given.' , $keepDays , $minFreeBytes ) ) ;
        }
    }

    use MediaMomentTrait ;

    /**
     * The bind variable of the moment before which an examination that waits for something is tried again.
     */
    public const string BIND_AGAIN = 'mediaDepositsAgain' ;

    /**
     * The bind variable of the date of the last examination, when a deposit is taken to be examined.
     */
    public const string BIND_EXAMINED = 'mediaDepositsExamined' ;

    /**
     * The bind variable of the folder the deposits wait for.
     */
    public const string BIND_FOLDER = 'mediaDepositsFolder' ;

    /**
     * The bind variable of the folders whose deposits are counted.
     */
    public const string BIND_FOLDERS = 'mediaDepositsFolders' ;

    /**
     * The bind variable of the current moment, when the expired deposits are read.
     */
    public const string BIND_NOW = 'mediaDepositsNow' ;

    /**
     * The bind variable of the reasons of an examination under way.
     */
    public const string BIND_REASONS = 'mediaDepositsReasons' ;

    /**
     * The bind variable of the state of the deposits.
     */
    public const string BIND_STATUS = 'mediaDepositsStatus' ;

    /**
     * The bind variable of the states of the deposits that are not in their folder.
     */
    public const string BIND_STATUSES = 'mediaDepositsStatuses' ;

    /**
     * The bind variable of the moment before which an examination under way has broken off.
     */
    public const string BIND_STOPPED = 'mediaDepositsStopped' ;

    /**
     * The fields of a deposit the waiting room reads.
     */
    public const array FIELDS =
    [
        Schema::_KEY                    => Filter::DEFAULT ,
        Schema::NAME                    => Filter::DEFAULT ,
        Schema::ENCODING_FORMAT         => Filter::DEFAULT ,
        Schema::CONTENT_SIZE            => Filter::DEFAULT ,
        Schema::SHA256                  => Filter::DEFAULT ,
        Schema::IS_PART_OF              => Filter::DEFAULT ,
        Schema::OWNER                   => Filter::DEFAULT ,
        Schema::CREATED                 => Filter::DEFAULT ,
        MediaDepositField::CATALOGUE    => Filter::DEFAULT ,
        MediaDepositField::DEPOSITED_BY => Filter::DEFAULT ,
        MediaDepositField::EXAMINED     => Filter::DEFAULT ,
        MediaDepositField::LINK         => Filter::DEFAULT ,
        MediaDepositField::MEDIA        => Filter::DEFAULT ,
        MediaDepositField::NOTIFIED     => Filter::DEFAULT ,
        MediaDepositField::PURGE_DATE   => Filter::DEFAULT ,
        MediaDepositField::REASON       => Filter::DEFAULT ,
        MediaDepositField::STATUS       => Filter::DEFAULT ,
        MediaDepositField::THREAT       => Filter::DEFAULT ,
    ] ;

    /**
     * How many days a deposit is kept, by default.
     */
    public const int KEEP_DAYS = 30 ;

    /**
     * The bytes kept free on the disk, by default : 1 GiB.
     */
    public const int MIN_FREE_BYTES = 1024 ** 3 ;

    /**
     * The longest name kept, in characters.
     */
    public const int NAME_MAX_LENGTH = 200 ;

    /**
     * The name of a file sent without one.
     */
    public const string NAMELESS = 'file' ;

    /**
     * The minutes after which a deposit that waits for some room, or for its folder, is examined again.
     */
    public const int RETRY_MINUTES = 60 ;

    /**
     * The minutes after which an examination under way is taken for broken off : longer than an examination may last.
     */
    public const int STOPPED_MINUTES = 10 ;

    /**
     * The states of a file that is not in its folder.
     */
    public const array OUTSIDE = [ MediaDepositStatus::HELD , MediaDepositStatus::PENDING , MediaDepositStatus::REFUSED ] ;

    /**
     * The seconds a file no deposit holds is left alone : one that is being received has none yet.
     */
    public const int STRAY_SECONDS = 86400 ;

    /**
     * The states of a file something is still to happen to : its examination, or the decision of someone.
     */
    public const array WAITING = [ MediaDepositStatus::HELD , MediaDepositStatus::PENDING ] ;

    /**
     * The name of the count, in the rows of {@see waiting()}.
     */
    private const string COUNT = 'count' ;

    /**
     * Takes a deposit to examine it, or to decide what becomes of it. Of two that ask for it at the same instant, one gets
     * it. A deposit held waits again once taken : when what follows breaks off, it is examined, and held again.
     *
     * @param object $deposit The deposit, as it was read.
     * @param string $reason  Which examination it is : {@see MediaDepositReason::EXAMINING}, the first, or
     *                        {@see MediaDepositReason::EXAMINATION_FAILED}, the second.
     * @param string $status  The state it must be in, {@see MediaDepositStatus::PENDING} or {@see MediaDepositStatus::HELD}.
     *
     * @return object|null The deposit ; null when it is no longer in that state, or another one took it.
     *
     * @throws BindException
     */
    public function claim( object $deposit , string $reason = MediaDepositReason::EXAMINING , string $status = MediaDepositStatus::PENDING ) :?object
    {
        $binds = [] ;
        $seen  = self::text( $deposit , MediaDepositField::EXAMINED ) ;

        $conditions =
        [
            equal( key( MediaDepositField::STATUS   , AQL::DOC ) , aqlBind( $status , $binds , self::BIND_STATUS ) ) ,
            equal( key( MediaDepositField::EXAMINED , AQL::DOC ) , $seen === Char::EMPTY ? AQL::NULL : aqlBind( $seen , $binds , self::BIND_EXAMINED ) ) ,
        ] ;

        $taken = $this->model->update
        ([
            Arango::BINDS      => $binds ,
            Arango::CONDITIONS => $conditions ,
            Arango::DOC        =>
            [
                MediaDepositField::EXAMINED => $this->date() ,
                MediaDepositField::REASON   => $reason ,
                MediaDepositField::STATUS   => MediaDepositStatus::PENDING ,
            ] ,
            Arango::OPTIONS    => [ UpdateOptions::EXCLUSIVE => true ] ,
            Arango::VALUE      => self::text( $deposit , Schema::_KEY ) ,
        ]) ;

        return $taken === null ? null : $this->get( self::text( $deposit , Schema::_KEY ) ) ;
    }

    /**
     * Removes a deposit nobody wants, with its file — never while it is examined : the file would enter its folder all the
     * same.
     *
     * @param object $deposit The deposit, as it was read.
     *
     * @return bool False when it is being examined : it stays.
     *
     * @throws BindException
     * @throws StorageException When the file cannot be erased : the deposit stays.
     */
    public function discard( object $deposit ) :bool
    {
        $status = self::text( $deposit , MediaDepositField::STATUS ) ;

        if ( $this->isExamined( $deposit ) )
        {
            return false ;
        }

        if ( in_array( $status , [ MediaDepositStatus::HELD , MediaDepositStatus::PENDING ] , true ) && $this->claim( $deposit , status : $status ) === null )
        {
            return false ;
        }

        return $this->remove( [ self::text( $deposit , Schema::_KEY ) ] ) === 1 ;
    }

    /**
     * Returns the deposits to examine now, the oldest first : those never examined, those whose examination broke off, and
     * those that wait for some room or for their folder, once an hour.
     *
     * @return list<object> With the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     * @throws DateMalformedStringException
     */
    public function due() :array
    {
        $binds    = [] ;
        $examined = key( MediaDepositField::EXAMINED , AQL::DOC ) ;

        $stopped = betweenParentheses( logicalAnd
        (
            lessThan( $examined , aqlBind( $this->date( - self::STOPPED_MINUTES ) , $binds , self::BIND_STOPPED ) ) ,
            in( key( MediaDepositField::REASON , AQL::DOC ) , aqlBind( [ MediaDepositReason::EXAMINING , MediaDepositReason::EXAMINATION_FAILED ] , $binds , self::BIND_REASONS ) )
        ) ) ;

        $again = lessThan( $examined , aqlBind( $this->date( - self::RETRY_MINUTES ) , $binds , self::BIND_AGAIN ) ) ;

        return $this->read
        (
            [
                equal( key( MediaDepositField::STATUS , AQL::DOC ) , aqlBind( MediaDepositStatus::PENDING , $binds , self::BIND_STATUS ) ) ,
                betweenParentheses( logicalOr( logicalOr( equal( $examined , AQL::NULL ) , $again ) , $stopped ) ) ,
            ] ,
            $binds
        ) ;
    }

    /**
     * Erases the file of a deposit : its record stays.
     *
     * @param object $deposit The deposit.
     *
     * @return bool False when it had none.
     *
     * @throws StorageException When the file cannot be erased.
     */
    public function erase( object $deposit ) :bool
    {
        return $this->storage->delete( self::text( $deposit , Schema::_KEY ) ) ;
    }

    /**
     * Returns the deposits whose day of purge is over.
     *
     * @param int|null $limit The most of them returned ; null for all.
     *
     * @return list<object> With the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     */
    public function expired( ?int $limit = null ) :array
    {
        $binds = [] ;

        return $this->read( [ lessThanOrEqual( key( MediaDepositField::PURGE_DATE , AQL::DOC ) , aqlBind( $this->date() , $binds , self::BIND_NOW ) ) ] , $binds , $limit ) ;
    }

    /**
     * Returns the path of the file of a deposit.
     *
     * @param object $deposit The deposit.
     *
     * @return string|null Null when the file is missing, or is not the one received.
     *
     * @throws FileException When the file cannot be read.
     */
    public function fileOf( object $deposit ) :?string
    {
        $path = $this->storage->path( self::text( $deposit , Schema::_KEY ) ) ;

        return $path !== null && fileChecksum( $path ) === self::text( $deposit , Schema::SHA256 ) ? $path : null ;
    }

    /**
     * Returns a deposit.
     *
     * @param string $key Its key.
     *
     * @return object|null With the fields of {@see self::FIELDS} ; null when there is none.
     */
    public function get( string $key ) :?object
    {
        if ( $key === Char::EMPTY )
        {
            return null ;
        }

        $deposit = $this->model->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::VALUE        => $key ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        return is_object( $deposit ) ? $deposit : null ;
    }

    /**
     * Whether a deposit is being examined at this moment.
     *
     * @param object $deposit The deposit.
     *
     * @return bool False for one whose examination broke off.
     */
    public function isExamined( object $deposit ) :bool
    {
        return self::text( $deposit , MediaDepositField::STATUS ) === MediaDepositStatus::PENDING
            && in_array( self::text( $deposit , MediaDepositField::REASON ) , [ MediaDepositReason::EXAMINING , MediaDepositReason::EXAMINATION_FAILED ] , true )
            && self::text( $deposit , MediaDepositField::EXAMINED ) >= $this->date( - self::STOPPED_MINUTES ) ;
    }

    /**
     * Whether a deposit came more than some minutes ago.
     *
     * @param object $deposit The deposit.
     * @param int    $minutes The minutes.
     *
     * @return bool
     */
    public function isOlder( object $deposit , int $minutes ) :bool
    {
        $created = parseDateTime( self::text( $deposit , Schema::CREATED ) ) ;

        return $created !== null && $created->getTimestamp() < $this->moment()->getTimestamp() - $minutes * 60 ;
    }

    /**
     * Writes that who answers for some deposits was told of them.
     *
     * @param object ...$deposits The deposits.
     *
     * @return void
     */
    public function markNotified( object ...$deposits ) :void
    {
        $date = $this->date() ;

        foreach ( $deposits as $deposit )
        {
            $this->model->update( [ Arango::DOC => [ MediaDepositField::NOTIFIED => $date ] , Arango::VALUE => self::text( $deposit , Schema::_KEY ) ] ) ;
        }
    }

    /**
     * Returns the files sent for a folder that are not in it, the oldest first : those that wait, those that are held and
     * those refused.
     *
     * @param string $folder The key of the folder ; what is sent for the folders it holds is left out.
     *
     * @return list<object> With the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     */
    public function ofFolder( string $folder ) :array
    {
        $binds = [] ;

        return $this->read
        (
            [
                equal( key( Schema::IS_PART_OF , AQL::DOC ) , aqlBind( $folder , $binds , self::BIND_FOLDER ) ) ,
                in( key( MediaDepositField::STATUS , AQL::DOC ) , aqlBind( self::OUTSIDE , $binds , self::BIND_STATUSES ) ) ,
            ] ,
            $binds
        ) ;
    }

    /**
     * Receives a file a link takes, and keeps it until it is examined.
     *
     * 1. It holds something : else {@see MediaRejection::EMPTY}. It weighs what the link takes for one file at most
     *    ({@see MediaShareLinks::depositMaxBytes()}) : else {@see MediaRejection::TOO_LARGE}.
     * 2. Its type is one the catalogue and the media library take, read as they read it ({@see mediaMimeType()}) : else
     *    {@see MediaRejection::TYPE_NOT_ALLOWED}.
     * 3. The same file sent before by the same link gives the deposit it is : nothing more is counted.
     * 4. The disk has room for it : else {@see MediaRejection::STORAGE_FULL}.
     * 5. The link has room for it : else {@see MediaRejection::LINK_FULL}. It counts it.
     *
     * The messages of the refusals are read by someone without an account : they name neither the catalogue nor the disk.
     *
     * The file given is neither moved nor removed.
     *
     * @param object      $link     The link, as {@see MediaShareLinks::visit()} gives it.
     * @param string      $file     The path of the file.
     * @param string|null $filename The name its sender gives it.
     *
     * @return array{0: object, 1: bool} The deposit, and whether it is a new one.
     *
     * @throws FileException          When the file cannot be read.
     * @throws MediaRejectedException When the file is refused.
     * @throws StorageException       When the file cannot be kept.
     * @throws Throwable              When the record cannot be written : the room taken on the link is given back.
     */
    public function receive( object $link , string $file , ?string $filename = null ) :array
    {
        assertFile( $file ) ;

        clearstatcache( true , $file ) ;

        $catalogue = self::text( $link , MediaProp::CATALOGUE ) ;
        $rules     = $this->catalogues->get( $catalogue ) ;
        $maxBytes  = $this->links->depositMaxBytes( $link ) ;
        $size      = (int) filesize( $file ) ;
        $name      = self::nameOf( $filename ) ;

        if ( $rules === null || $maxBytes === null )
        {
            throw new MediaRejectedException( MediaRejection::ARCHIVED_CATALOGUE , $catalogue , 'The link takes no file.' ) ;
        }

        if ( $size === 0 )
        {
            throw new MediaRejectedException( MediaRejection::EMPTY , $catalogue , 'The file holds nothing.' ) ;
        }

        if ( $size > $maxBytes )
        {
            throw new MediaRejectedException( MediaRejection::TOO_LARGE , $catalogue , sprintf( 'The file weighs %d bytes, the link takes %d at most for one file.' , $size , $maxBytes ) ) ;
        }

        $mimeType = mediaMimeType( $rules , $this->types , $file , [ $name ] ) ;

        if ( !matchesMimeType( $mimeType , $rules->mimeTypes ) || !$this->types->admits( $mimeType ) )
        {
            throw new MediaRejectedException( MediaRejection::TYPE_NOT_ALLOWED , $catalogue , sprintf( 'The link does not take the type "%s".' , $mimeType ) ) ;
        }

        $sha256 = fileChecksum( $file ) ;
        $from   = self::text( $link , Schema::_KEY ) ;
        $key    = hash( HashAlgorithm::SHA256 , $from . Char::COLON . $sha256 ) ;
        $known  = $this->get( $key ) ;

        if ( $known !== null )
        {
            return [ $known , false ] ;
        }

        $free = $this->storage->freeBytes() ;

        if ( $free !== null && $free - $size < $this->minFreeBytes )
        {
            throw new MediaRejectedException( MediaRejection::STORAGE_FULL , $catalogue , 'There is no room left for the file.' ) ;
        }

        if ( !$this->links->takeFile( $link , $size ) )
        {
            throw new MediaRejectedException( MediaRejection::LINK_FULL , $catalogue , 'The link has no room left for the file.' ) ;
        }

        // The file first, the record after : a file without a record is harmless, and swept away the next day.

        try
        {
            $this->storage->put( $key , $file ) ;

            $this->model->insert
            ([
                Arango::DOC =>
                [
                    Schema::_KEY                    => $key ,
                    Schema::NAME                    => $name ,
                    Schema::ENCODING_FORMAT         => $mimeType ,
                    Schema::CONTENT_SIZE            => $size ,
                    Schema::SHA256                  => $sha256 ,
                    Schema::IS_PART_OF              => self::text( $link , MediaShareLinkField::OBJECT ) ,
                    Schema::OWNER                   => MediaShareLinks::authorOf( $link ) ,
                    MediaDepositField::CATALOGUE    => $catalogue ,
                    MediaDepositField::DEPOSITED_BY => MediaShareLinks::recipientOf( $link ) ,
                    MediaDepositField::LINK         => $from ,
                    MediaDepositField::PURGE_DATE   => $this->date( $this->keepDays * 1440 ) ,
                    MediaDepositField::STATUS       => MediaDepositStatus::PENDING ,
                ] ,
            ]) ;

            return [ $this->get( $key ) ?? throw new StorageException( 'The deposit cannot be read again.' ) , true ] ;
        }
        catch ( Throwable $error )
        {
            $this->links->giveBackFile( $link , $size ) ;

            // The same file came twice at the same instant : the other one is kept.

            $known = $this->get( $key ) ;

            return $known === null ? throw $error : [ $known , false ] ;
        }
    }

    /**
     * Gives back a deposit taken by {@see claim()} whose examination did not start : it waits as before.
     *
     * @param object $deposit The deposit, as it was before it was taken.
     *
     * @return object|null The deposit ; null when it is gone.
     */
    public function release( object $deposit ) :?object
    {
        return $this->write
        (
            $deposit ,
            [
                MediaDepositField::EXAMINED => $deposit->{ MediaDepositField::EXAMINED } ?? null ,
                MediaDepositField::REASON   => $deposit->{ MediaDepositField::REASON   } ?? null ,
            ]
        ) ;
    }

    /**
     * Removes deposits, with their files.
     *
     * @param list<string> $keys Their keys.
     *
     * @return int How many are removed.
     *
     * @throws StorageException When a file cannot be erased : its deposit, and those after it, stay.
     */
    public function remove( array $keys ) :int
    {
        foreach ( $keys as $key )
        {
            $this->storage->delete( $key ) ;
            $this->model->delete( [ Arango::VALUE => $key ] ) ;
        }

        return count( $keys ) ;
    }

    /**
     * Returns the files no deposit holds, for more than a day : what is left of one that could not be received.
     *
     * @return list<string> Their keys, which {@see remove()} takes.
     *
     * @throws StorageException When the directory cannot be read.
     */
    public function strays() :array
    {
        $before = $this->moment()->getTimestamp() - self::STRAY_SECONDS ;
        $strays = [] ;

        foreach ( $this->storage->keys() as $key )
        {
            $modified = $this->storage->modified( $key ) ;

            if ( $modified !== null && $modified < $before && $this->get( $key ) === null )
            {
                $strays[] = $key ;
            }
        }

        return $strays ;
    }

    /**
     * Returns the deposits who answers for them was not told of yet, the oldest first, whatever became of them.
     *
     * @return list<object> With the fields of {@see self::FIELDS}.
     */
    public function untold() :array
    {
        return $this->read( [ equal( key( MediaDepositField::NOTIFIED , AQL::DOC ) , AQL::NULL ) ] , [] ) ;
    }

    /**
     * Returns how many files wait for each folder, in one reading, by key : those not examined yet, and those held until
     * someone decides ({@see self::WAITING}). A folder none waits for is not named ; what is sent for the folders it holds is
     * left out, as {@see ofFolder()} does.
     *
     * ```php
     * $room->waiting( [ '200' , '210' ] ) ; // [ 200 => 2 ]
     * ```
     *
     * @param list<string> $folders The keys of the folders ; none asks nothing of the base.
     *
     * @return array<int> By key of folder.
     *
     * @throws BindException
     */
    public function waiting( array $folders ) :array
    {
        if ( $folders === [] )
        {
            return [] ;
        }

        $binds  = [] ;
        $folder = key( Schema::IS_PART_OF , AQL::DOC ) ;

        $rows = $this->model->list
        ([
            Arango::CONDITIONS =>
            [
                in( $folder , aqlBind( $folders , $binds , self::BIND_FOLDERS ) ) ,
                in( key( MediaDepositField::STATUS , AQL::DOC ) , aqlBind( self::WAITING , $binds , self::BIND_STATUSES ) ) ,
            ] ,
            Arango::BINDS   => $binds ,
            Arango::COLLECT => [ AQL::ASSIGN => [ Schema::IS_PART_OF => $folder ] , AQL::WITH_COUNT => self::COUNT ] ,
        ]) ;

        $counts = [] ;

        foreach ( $rows as $row )
        {
            $row   = is_object( $row ) || is_array( $row ) ? toAssociativeArray( $row ) : [] ;
            $key   = $row[ Schema::IS_PART_OF ] ?? null ;
            $count = $row[ self::COUNT ] ?? null ;

            if ( is_string( $key ) && is_int( $count ) )
            {
                $counts[ $key ] = $count ;
            }
        }

        return $counts ;
    }

    /**
     * Writes fields of a deposit.
     *
     * @param object              $deposit The deposit.
     * @param array<string,mixed> $fields  The fields.
     *
     * @return object|null The deposit, read again ; null when it is gone.
     */
    public function write( object $deposit , array $fields ) :?object
    {
        $key = self::text( $deposit , Schema::_KEY ) ;

        $this->model->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;

        return $this->get( $key ) ;
    }

    /**
     * Writes a moment, some minutes from now.
     *
     * @param int $minutes The minutes ; negative for a moment gone by.
     *
     * @return string
     */
    private function date( int $minutes = 0 ) :string
    {
        return formatDate( $this->moment()->modify( sprintf( '%+d minutes' , $minutes ) ) , DateFormat::ZULU ) ;
    }

    /**
     * Cleans the name a file is sent with : its path, and the characters nobody sees — which may turn `gpj.exe` round —, are
     * taken out.
     *
     * @param string|null $filename The name.
     *
     * @return string {@see self::NAMELESS} when nothing is left.
     */
    private static function nameOf( ?string $filename ) :string
    {
        $name = str_replace( Char::BACK_SLASH , Char::SLASH , mb_scrub( $filename ?? Char::EMPTY , 'UTF-8' ) ) ;
        $name = trim( (string) preg_replace( '/\p{C}+/u' , Char::EMPTY , substr( $name , (int) strrpos( Char::SLASH . $name , Char::SLASH ) ) ) ) ;

        if ( mb_strlen( $name ) > self::NAME_MAX_LENGTH )
        {
            $extension = pathinfo( $name , PATHINFO_EXTENSION ) ;
            $end       = $extension === Char::EMPTY || mb_strlen( $extension ) > 10 ? Char::EMPTY : Char::DOT . $extension ;
            $name      = mb_substr( $name , 0 , self::NAME_MAX_LENGTH - mb_strlen( $end ) ) . $end ;
        }

        return $name === Char::EMPTY ? self::NAMELESS : $name ;
    }

    /**
     * Reads deposits, the oldest first.
     *
     * @param list<string> $conditions The conditions.
     * @param array<mixed> $binds      Their bind variables.
     * @param int|null     $limit      The most of them returned ; null for all.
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

        $deposits = array_values( array_filter( $this->model->list( $init ) , is_object( ... ) ) ) ;

        usort( $deposits , static fn( object $a , object $b ) :int => strcmp( self::text( $a , Schema::CREATED ) , self::text( $b , Schema::CREATED ) ) ) ;

        return $deposits ;
    }

    /**
     * Reads a text of a document.
     *
     * @param object $document The document.
     * @param string $property The property.
     *
     * @return string Empty when it holds none.
     */
    private static function text( object $document , string $property ) :string
    {
        $value = $document->{ $property } ?? null ;

        return is_string( $value ) ? $value : Char::EMPTY ;
    }
}
