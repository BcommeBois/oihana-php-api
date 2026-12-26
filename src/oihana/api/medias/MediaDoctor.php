<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;
use LogicException ;

use oihana\api\medias\diagnosis\CatalogueRoom ;
use oihana\api\medias\diagnosis\FileIssue ;
use oihana\api\medias\diagnosis\MediaDiagnosis ;
use oihana\api\medias\diagnosis\OrphanFile ;
use oihana\api\medias\diagnosis\StorageRoom ;
use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\exceptions\BindException ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\exceptions\StorageException ;
use oihana\files\storage\Storage ;
use oihana\files\storage\StorageInventory ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\StreamModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaHolderConditions ;
use function oihana\api\medias\helpers\mediaPropertyIssues ;
use function oihana\api\medias\helpers\mediaSvgThreats ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\functions\length ;
use function oihana\arango\db\functions\numerics\sum ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\objects\toAssociativeArray ;
use function oihana\core\strings\key ;
use function oihana\files\formatFileSize ;

/**
 * The diagnosis of the media library : it measures the room of the storages, of their copies and of the catalogues, and
 * checks that the records and the files agree. It reads, and writes nothing — but {@see prune()}, {@see pruneCopies()}
 * and {@see pruneLinks()}, when it is asked to.
 *
 * Six checks :
 *
 * 1. **a record without its file** — the file is not on its storage, or the storage is no longer declared : a loss ;
 * 2. **a file that does not weigh what its record says** — a file damaged or replaced ;
 * 3. **a file no record holds** — room taken for nothing (the record goes before the file when a media is purged, and
 *    a restored database may lack the records of its last files) : reported, never an alert ;
 * 4. **a file that no longer gives its hash** — only with `verify`, which reads every byte ;
 * 5. **a broken link** — a link to a resource, or to a media, that is gone — : counted, never an alert ; only when the
 *    diagnosis has the links ({@see MediaAttacher::broken()}) ;
 * 6. **a SVG that is not safe** ({@see mediaSvgThreats()}) — it entered before the way in looked into it, or the rules became
 *    stricter since : an alert, until the media is thrown away. The file is never changed nor removed.
 *
 * With {@see MediaDepositDoctor}, it also checks that the files sent by the share links are examined : what is wrong is an alert.
 *
 * The files kept with a media ({@see MediaCompanion}) are checked as its own, and told apart : without one, the media
 * loses its picture or its subtitles, not its content. Those of a media of another site are checked too, though it has no
 * file here.
 *
 * A file several records hold is checked once. Only a storage that lists itself ({@see StorageInventory}) is searched
 * for the files no record holds, and measured.
 *
 * ```php
 * $doctor    = new MediaDoctor( $catalogues , $storages , $model ) ;
 * $diagnosis = $doctor->diagnose() ;
 *
 * foreach ( $doctor->alerts( $diagnosis ) as $alert )
 * {
 *     echo $alert ; // The storage "disk" has 20 GB left, under the 25 GB of the alert.
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final class MediaDoctor
{
    /**
     * Creates the diagnosis.
     *
     * @param Catalogues                         $catalogues     The catalogues.
     * @param Storages                           $storages       The storages.
     * @param CountModel&ListModel&StreamModel   $model          The model of the collection of the records.
     * @param int                                $pruneAfterDays How many days a file no record holds stays before
     *                                                           {@see prune()} may remove it ; at least one.
     * @param callable():int|null                $clock          Returns the current Unix time ; `time()` when null.
     * @param MediaAttacher|null                 $attacher       The links to the resources, to find the broken ones.
     * @param MediaCopier|null                   $copier         The copies, to remove those no original asks for.
     * @param MediaRoomAlerter|null              $alerter        Tells the room by email ({@see tellRoom()}) ; null :
     *                                                           the room is an alert as the rest.
     * @param ListModel|null                     $properties     The model of the properties of media, to tell those
     *                                                           whose catalogues no longer take a file ; null leaves
     *                                                           them aside.
     * @param MediaTypes                         $types          The types of file the media library takes : what the
     *                                                           configuration could not give, and the catalogues that
     *                                                           name another, are alerts.
     * @param MediaFolders|null                  $folders        The tree of the folders, needed to check the marks of the
     *                                                           closed folders ; without it, they are not checked.
     * @param MediaClosedFolders|null            $closed         The closed folders, to find those nobody manages ; null
     *                                                           leaves them aside.
     * @param MediaShareLinks|null               $shareLinks     The share links, to find those whose object or author is
     *                                                           gone ; null looks for none.
     * @param MediaDepositDoctor|null            $deposits       What examines the files sent by the share links ; null leaves
     *                                                           it aside.
     * @param MediaEmbeds                        $embeds         The sites whose media the instance takes : what the
     *                                                           configuration could not give, and the catalogues that
     *                                                           name another, are alerts.
     * @param MediaReleaser|null                 $releaser       What becomes of the media of the broken links removed ; null
     *                                                           keeps them all.
     * @param MediaPropertyDoctor|null           $propertyDoctor The diagnosis of the properties of media : those missing, those
     *                                                           that no longer hold, the links to one that is gone. With it,
     *                                                           `$properties` is not asked ; null leaves it aside.
     *
     * @throws InvalidArgumentException When the days before a prune are fewer than one.
     */
    public function __construct
    (
        private readonly Catalogues                       $catalogues ,
        private readonly Storages                         $storages   ,
        private readonly CountModel&ListModel&StreamModel $model      ,
        public  readonly int                              $pruneAfterDays = self::PRUNE_AFTER_DAYS ,
        ?callable                                         $clock          = null ,
        private readonly ?MediaAttacher                   $attacher       = null ,
        private readonly ?MediaCopier                     $copier         = null ,
        private readonly ?MediaRoomAlerter                $alerter        = null ,
        private readonly ?ListModel                       $properties     = null ,
        private readonly MediaTypes                       $types          = new MediaTypes() ,
        private readonly ?MediaFolders                    $folders        = null ,
        private readonly ?MediaClosedFolders              $closed         = null ,
        private readonly ?MediaShareLinks                 $shareLinks     = null ,
        private readonly ?MediaDepositDoctor              $deposits       = null ,
        private readonly MediaEmbeds                      $embeds         = new MediaEmbeds() ,
        private readonly ?MediaReleaser                   $releaser       = null ,
        private readonly ?MediaPropertyDoctor             $propertyDoctor = null
    )
    {
        if ( $pruneAfterDays < 1 )
        {
            throw new InvalidArgumentException( sprintf( 'A file no record holds must stay at least one day before it is pruned, %d given.' , $pruneAfterDays ) ) ;
        }

        $this->clock = $clock ;
    }

    /**
     * The share of its room a catalogue may take before it alerts.
     */
    public const float ALERT_RATIO = 0.9 ;

    /**
     * The bind variable of the hash of a file, when its holders are counted.
     */
    public const string BIND_SHA256 = 'mediaDoctorSha256' ;

    /**
     * The bind variable of the storage of a file, when its holders are counted.
     */
    public const string BIND_STORAGE = 'mediaDoctorStorage' ;

    /**
     * The variable of the sum of the sizes, in the room of the catalogues.
     */
    public const string BYTES = 'bytes' ;

    /**
     * The variable of the catalogue, in the room of the catalogues.
     */
    public const string CATALOGUE = 'catalogue' ;

    /**
     * The seconds of a day.
     */
    private const int DAY_SECONDS = 86400 ;

    /**
     * The fields of a record the diagnosis reads, and their filter.
     */
    public const array FIELDS =
    [
        Schema::_KEY            => Filter::DEFAULT ,
        Schema::CONTENT_SIZE    => Filter::DEFAULT ,
        Schema::ENCODING_FORMAT => Filter::DEFAULT ,
        Schema::SHA256          => Filter::DEFAULT ,
        MediaProp::CATALOGUE    => Filter::DEFAULT ,
        MediaProp::COMPANIONS   => Filter::DEFAULT ,
        MediaProp::NATURE       => Filter::DEFAULT ,
        MediaProp::STORAGE      => Filter::DEFAULT ,
        MediaProp::TRASHED      => Filter::DEFAULT ,
    ] ;

    /**
     * How many days a file no record holds stays before it may be pruned, when nothing says.
     */
    public const int PRUNE_AFTER_DAYS = 7 ;

    /**
     * The variable of the count of the records, in the room of the catalogues.
     */
    public const string RECORDS = 'records' ;

    /**
     * The variable that tells the trash, in the room of the catalogues.
     */
    public const string TRASHED = 'trashed' ;

    /**
     * The injected clock, if any.
     *
     * @var callable():int|null
     */
    private $clock ;

    /**
     * Returns what goes wrong in a diagnosis, one sentence each — what an alert says. Empty when all is well.
     *
     * - a storage whose document cannot be read ({@see Storages::unreadable()}) : its media cannot be read ;
     * - a catalogue whose document cannot be read ({@see Catalogues::unreadable()}) : it takes no media, its media are
     *   not served ;
     * - a property of media that is missing, no longer holds, or lacks a media it needs, and the links to one that is gone
     *   ({@see MediaPropertyDoctor::alerts()}) — without that diagnosis, only one whose catalogues no longer take a file, or are
     *   not declared ({@see mediaPropertyIssues()}) ;
     * - an entry of `[medias] types` or `[[medias.extraTypes]]` left out ({@see MediaTypes::$issues}), and a catalogue
     *   that names a type of file the media library does not take — it admits no file of that type ;
     * - an entry of `[medias.embeds] services` left out ({@see MediaEmbeds::$issues}), and a catalogue that names a site
     *   the instance does not keep — it takes no media of that site ;
     * - a storage with less room left than its own `alertFreeBytes` ({@see Storages::alertFreeBytes()}) ;
     * - a record without its file, a file kept with a media that is missing, a file that does not weigh what its record
     *   says, a file that no longer gives its hash, a SVG that is not safe ;
     * - a media or a folder whose mark of a closed folder is wrong, a closed folder nobody manages any longer ;
     * - a catalogue that takes {@see ALERT_RATIO} of its room, or more.
     *
     * A file no record holds is not an alert.
     *
     * The room — a storage under its `alertFreeBytes`, a catalogue near its room — is left out when `$room` is false :
     * a {@see MediaRoomAlerter} tells it by its own email.
     *
     * @param MediaDiagnosis $diagnosis The diagnosis.
     * @param bool           $room      Whether the room is an alert.
     *
     * @return list<string>
     */
    public function alerts( MediaDiagnosis $diagnosis , bool $room = true ) :array
    {
        $alerts = [] ;

        foreach ( $this->storages->unreadable() as $key => $reason )
        {
            $alerts[] = sprintf( 'The storage "%s" cannot be read : %s' , $key , $reason ) ;
        }

        foreach ( $this->catalogues->unreadable() as $key => $reason )
        {
            $alerts[] = sprintf( 'The catalogue "%s" cannot be read : %s' , $key , $reason ) ;
        }

        foreach ( $this->propertyIssues() as $key => $issues )
        {
            $alerts[] = sprintf( 'The property of media "%s" : %s.' , $key , implode( ', ' , $issues ) ) ;
        }

        array_push( $alerts , ...( $diagnosis->properties ?? [] ) , ...$this->types->issues , ...$this->embeds->issues ) ;

        foreach ( $this->catalogues->values() as $catalogue )
        {
            $unknown = $this->types->unknown( $catalogue->mimeTypes ) ;

            if ( $unknown !== [] )
            {
                $alerts[] = sprintf( 'The catalogue "%s" names types of file the media library does not take : %s — it admits no file of them.' , $catalogue->key , implode( ', ' , $unknown ) ) ;
            }

            $sites = $this->embeds->unknown( $catalogue->embeds ) ;

            if ( $sites !== [] )
            {
                $alerts[] = sprintf( 'The catalogue "%s" names sites whose media the media library does not take : %s — it admits none of them.' , $catalogue->key , implode( ', ' , $sites ) ) ;
            }
        }

        foreach ( $room ? $diagnosis->storages : [] as $key => $storage )
        {
            $alertFreeBytes = $this->storages->alertFreeBytes( $key ) ;

            if ( $alertFreeBytes !== null && $storage->free !== null && $storage->free < $alertFreeBytes )
            {
                $alerts[] = sprintf
                (
                    'The storage "%s" has %s left, under the %s of the alert.' ,
                    $key ,
                    formatFileSize( $storage->free ) ,
                    formatFileSize( $alertFreeBytes )
                ) ;
            }
        }

        $companions = count( array_filter( $diagnosis->missing , static fn( FileIssue $issue ) :bool => $issue->companion !== null ) ) ;
        $lost       = count( $diagnosis->missing ) - $companions ;

        if ( $lost > 0 )
        {
            $alerts[] = sprintf( '%d record(s) without their file.' , $lost ) ;
        }

        if ( $companions > 0 )
        {
            $alerts[] = sprintf( '%d file(s) kept with a media are missing : its picture or its subtitles, not its content.' , $companions ) ;
        }

        if ( $diagnosis->mismatched !== [] )
        {
            $alerts[] = sprintf( '%d file(s) that do not weigh what their record says.' , count( $diagnosis->mismatched ) ) ;
        }

        if ( $diagnosis->corrupt !== [] )
        {
            $alerts[] = sprintf( '%d file(s) that no longer give their hash.' , count( $diagnosis->corrupt ) ) ;
        }

        if ( $diagnosis->unsafe !== [] )
        {
            $alerts[] = sprintf( '%d SVG(s) that are not safe : they carry code, load something from elsewhere, or cannot be read.' , count( $diagnosis->unsafe ) ) ;
        }

        if ( ( $diagnosis->misplaced ?? [] ) !== [] )
        {
            $alerts[] = sprintf( '%d media or folder(s) whose mark of a closed folder is wrong.' , count( $diagnosis->misplaced ) ) ;
        }

        if ( ( $diagnosis->unmanaged ?? [] ) !== [] )
        {
            $alerts[] = sprintf( '%d closed folder(s) nobody manages any longer : name someone.' , count( $diagnosis->unmanaged ) ) ;
        }

        array_push( $alerts , ...( $diagnosis->deposits ?? [] ) ) ;

        foreach ( $room ? $diagnosis->catalogues : [] as $key => $catalogue )
        {
            $share = $catalogue->share() ;

            if ( $share !== null && $share >= self::ALERT_RATIO )
            {
                $alerts[] = sprintf
                (
                    'The catalogue "%s" takes %s of its %s (%d %%).' ,
                    $key ,
                    formatFileSize( $catalogue->bytes ) ,
                    formatFileSize( $catalogue->maxTotalBytes ?? 0 ) ,
                    (int) floor( $share * 100 )
                ) ;
            }
        }

        return $alerts ;
    }

    /**
     * Measures the storages and the catalogues, checks every hosted record against its file, and reads every SVG again.
     *
     * @param bool $verify Whether to read every file again and compare its hash : thorough, and as long as reading
     *                     the whole storage.
     *
     * @return MediaDiagnosis
     *
     * @throws BindException
     * @throws LogicException   When no temporary file can be made to read a SVG.
     * @throws StorageException When a storage cannot be read.
     */
    public function diagnose( bool $verify = false ) :MediaDiagnosis
    {
        $held       = [] ;
        $checked    = [] ;
        $missing    = [] ;
        $mismatched = [] ;
        $corrupt    = [] ;
        $threats    = [] ;
        $unsafe     = [] ;

        foreach ( $this->records() as $record )
        {
            [ $key , $catalogue , $storageKey , $sha256 , $size , $companion , $drawing ] = $record ;

            $held[ $storageKey ][ $sha256 ] = true ;

            $storage = $this->storages->get( $storageKey ) ;

            if ( $storage === null || !( $checked[ $storageKey ][ $sha256 ] ??= $storage->has( $sha256 ) ) )
            {
                $missing[] = new FileIssue( $key , $catalogue , $storageKey , $sha256 , companion : $companion ) ;
                continue ;
            }

            $actual = $storage->size( $sha256 ) ;

            if ( $size !== null && $actual !== $size )
            {
                $mismatched[] = new FileIssue( $key , $catalogue , $storageKey , $sha256 , $size , $actual , $companion ) ;
                continue ;
            }

            if ( $verify && !$this->givesItsHash( $storage , $sha256 ) )
            {
                $corrupt[] = new FileIssue( $key , $catalogue , $storageKey , $sha256 , companion : $companion ) ;
            }

            if ( $drawing )
            {
                $found = $threats[ $storageKey ][ $sha256 ] ??= mediaSvgThreats( $storage , $sha256 ) ;

                if ( $found !== [] )
                {
                    $unsafe[] = new FileIssue( $key , $catalogue , $storageKey , $sha256 , threats : $found ) ;
                }
            }
        }

        [ $storages , $orphans ] = $this->inventory( $held ) ;

        return new MediaDiagnosis
        (
            storages   : $storages ,
            catalogues : $this->rooms() ,
            missing    : $missing ,
            mismatched : $mismatched ,
            corrupt    : $corrupt ,
            orphans    : $orphans ,
            verified   : $verify ,
            copies     : $this->copies() ,
            links      : $this->attacher?->broken() ,
            undated    : $this->undated() ,
            misplaced  : $this->folders?->misplaced() ,
            unmanaged  : $this->closed?->orphans() ,
            lost       : $this->shareLinks?->orphans() ,
            deposits   : $this->deposits?->alerts() ,
            unsafe     : $unsafe ,
            properties : $this->propertyDoctor?->alerts() ,
            measures   : $this->propertyDoctor?->measures()
        ) ;
    }

    /**
     * Removes the files no record holds, once they are older than `pruneAfterDays` and still held by no record.
     *
     * The age guards a file being written : the way in stores the file, then writes its record ; a diagnosis between
     * the two sees a file no record holds, which a young age keeps. A file is counted again just before it goes.
     *
     * @param MediaDiagnosis $diagnosis The diagnosis that found the files.
     * @param bool           $apply     Whether to remove them ; false only lists them.
     *
     * @return list<OrphanFile> The files removed — or that would be.
     *
     * @throws BindException
     * @throws StorageException When a file cannot be removed.
     */
    public function prune( MediaDiagnosis $diagnosis , bool $apply = false ) :array
    {
        $now    = $this->clock !== null ? ( $this->clock )() : time() ;
        $cutoff = $now - $this->pruneAfterDays * self::DAY_SECONDS ;
        $pruned = [] ;

        foreach ( $diagnosis->orphans as $orphan )
        {
            if ( $orphan->modified === null || $orphan->modified > $cutoff )
            {
                continue ;
            }

            $storage = $this->storages->get( $orphan->storage ) ;

            if ( $storage === null || $this->holders( $orphan->storage , $orphan->key ) > 0 )
            {
                continue ;
            }

            if ( $apply )
            {
                $storage->delete( $orphan->key ) ;
            }

            $pruned[] = $orphan ;
        }

        return $pruned ;
    }

    /**
     * Removes the copies no original of a catalogue asks for any more ({@see MediaCopier::prune()}).
     *
     * @param bool $apply Whether to remove them ; false only lists them.
     *
     * @return list<OrphanFile>|null The copies removed — or that would be — ; null when the diagnosis has no copies.
     *
     * @throws BindException
     * @throws StorageException When a copy cannot be removed.
     */
    public function pruneCopies( bool $apply = false ) :?array
    {
        return $this->copier?->prune( $apply ) ;
    }

    /**
     * Removes the broken links : those whose resource, or whose media, is gone ({@see MediaAttacher::detachBroken()}). The
     * media sent for a resource that is gone leaves then, when its property says so ({@see MediaReleaser}).
     *
     * @param bool                     $apply    Whether to remove them ; false only lists them.
     * @param string|null              $type     The key of a type of resource ; null for every type.
     * @param array<array-key, string> $released Set to what became of the media that left — or would become of them —, one of
     *                                           {@see \oihana\api\medias\enums\MediaOnRemove}, by key.
     *
     * @param-out array<array-key, string> $released
     *
     * @return list<object>|null The links removed — or that would be — ; null when the diagnosis has no links.
     *
     * @throws BindException
     */
    public function pruneLinks( bool $apply = false , ?string $type = null , array &$released = [] ) :?array
    {
        $released = [] ;

        if ( $this->attacher === null )
        {
            return null ;
        }

        if ( !$apply )
        {
            $links    = $this->attacher->broken( $type ) ;
            $released = $this->releaser?->releasable( $links ) ?? [] ;

            return $links ;
        }

        $links = [] ;

        $this->attacher->detachBroken( $type , $links ) ;

        $released = $this->releaser?->release( $links ) ?? [] ;

        return $links ;
    }

    /**
     * Tells the room a diagnosis found by the email of the media library ({@see MediaRoomAlerter::diagnosed()}) : an
     * alert for what runs short, a return to normal for what had alerted ; each measure is written in its journal.
     *
     * @param MediaDiagnosis $diagnosis The diagnosis.
     *
     * @return bool|null Whether every email that had to leave left ; null when the diagnosis has no alerter.
     */
    public function tellRoom( MediaDiagnosis $diagnosis ) :?bool
    {
        return $this->alerter?->diagnosed( $diagnosis , $this->storages ) ;
    }

    /**
     * Measures the copies of each storage that keeps them : the room of their disk, their files and their bytes.
     *
     * @return array<string, StorageRoom>
     *
     * @throws StorageException When a storage of copies cannot be read.
     */
    private function copies() :array
    {
        $rooms = [] ;

        foreach ( $this->storages->cacheKeys() as $storageKey )
        {
            $copies = $this->storages->cache( $storageKey ) ;

            if ( !$copies instanceof StorageInventory )
            {
                $rooms[ $storageKey ] = new StorageRoom() ;
                continue ;
            }

            $files = 0 ;
            $bytes = 0 ;

            foreach ( $copies->keys() as $key )
            {
                $files++ ;
                $bytes += $copies->size( $key ) ;
            }

            $rooms[ $storageKey ] = new StorageRoom( $copies->freeBytes() , $copies->totalBytes() , $files , $bytes ) ;
        }

        return $rooms ;
    }

    /**
     * Reads the content of a file again, and tells whether it still gives its hash.
     *
     * @throws StorageException When the file cannot be opened.
     */
    private function givesItsHash( Storage $storage , string $sha256 ) :bool
    {
        $stream  = $storage->open( $sha256 ) ;
        $context = hash_init( 'sha256' ) ;

        try
        {
            hash_update_stream( $context , $stream ) ;
        }
        finally
        {
            fclose( $stream ) ;
        }

        return hash_final( $context ) === $sha256 ;
    }

    /**
     * Counts the records, in the trash or not, that hold a file of a storage — their own, or one kept with it.
     *
     * @throws BindException
     */
    private function holders( string $storageKey , string $sha256 ) :int
    {
        $binds      = [] ;
        $conditions = mediaHolderConditions( $storageKey , $sha256 , $binds , self::BIND_STORAGE , self::BIND_SHA256 ) ;

        return $this->model->count( [ Arango::CONDITIONS => $conditions , Arango::BINDS => $binds ] ) ;
    }

    /**
     * Walks the storages that list themselves : their room, their files, and the files no record holds.
     *
     * @param array<string, array<string, true>> $held The hashes the records hold, by storage.
     *
     * @return array{0: array<string, StorageRoom>, 1: list<OrphanFile>}
     *
     * @throws StorageException When a storage cannot be read.
     */
    private function inventory( array $held ) :array
    {
        $storages = [] ;
        $orphans  = [] ;

        foreach ( $this->storages->keys() as $storageKey )
        {
            $storage = $this->storages->get( $storageKey ) ;

            if ( !$storage instanceof StorageInventory )
            {
                $storages[ $storageKey ] = new StorageRoom() ;
                continue ;
            }

            $files = 0 ;
            $bytes = 0 ;

            foreach ( $storage->keys() as $key )
            {
                $size = $storage->size( $key ) ;

                $files++ ;
                $bytes += $size ;

                if ( !isset( $held[ $storageKey ][ $key ] ) )
                {
                    $orphans[] = new OrphanFile( $storageKey , $key , $size , $storage->modified( $key ) ) ;
                }
            }

            $storages[ $storageKey ] = new StorageRoom( $storage->freeBytes() , $storage->totalBytes() , $files , $bytes ) ;
        }

        return [ $storages , $orphans ] ;
    }

    /**
     * Returns what goes wrong with each property of media, by key : those whose catalogues no longer take a file, or
     * are not declared. Empty with the diagnosis of the properties, which tells more.
     *
     * @return array<string, list<string>>
     */
    private function propertyIssues() :array
    {
        $issues = [] ;

        foreach ( $this->propertyDoctor === null ? ( $this->properties?->list() ?? [] ) : [] as $document )
        {
            $fields = is_array( $document ) || is_object( $document ) ? toAssociativeArray( $document ) : [] ;
            $key    = $fields[ Schema::_KEY ] ?? null ;
            $named  = $fields[ MediaPropertyField::CATALOGUES ] ?? null ;

            if ( !is_string( $key ) || !is_array( $named ) )
            {
                continue ;
            }

            $found = mediaPropertyIssues( $named , $this->catalogues ) ;

            if ( $found !== [] )
            {
                $issues[ $key ] = $found ;
            }
        }

        ksort( $issues ) ;

        return $issues ;
    }

    /**
     * Reads the files of the records that name a storage, one at a time, with what the checks need : the file of a record,
     * then those kept with it. A media the API does not keep has no file of its own, and may have a picture.
     *
     * @return iterable<array{0: string, 1: string, 2: string, 3: string, 4: ?int, 5: ?string, 6: bool}> key, catalogue,
     *         storage, hash, size, role — null for the file of the record itself —, whether it is a SVG to read again.
     *
     * @throws BindException
     */
    private function records() :iterable
    {
        $records = $this->model->stream
        ([
            Arango::CONDITIONS   => [ notEqual( key( MediaProp::STORAGE , AQL::DOC ) , AQL::NULL ) ] ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        foreach ( $records as $record )
        {
            if ( !is_object( $record ) )
            {
                continue ;
            }

            $text = static fn( string $property ) :string => is_string( $record->{ $property } ?? null ) ? $record->{ $property } : '' ;

            $sha256     = $text( Schema::SHA256     ) ;
            $storageKey = $text( MediaProp::STORAGE ) ;

            if ( $storageKey === '' )
            {
                continue ;
            }

            $size = $record->{ Schema::CONTENT_SIZE } ?? null ;

            $key       = $text( Schema::_KEY         ) ;
            $catalogue = $text( MediaProp::CATALOGUE ) ;
            $drawing   = $text( Schema::ENCODING_FORMAT ) === ImageMimeType::SVG && ( $record->{ MediaProp::TRASHED } ?? null ) === null ;

            if ( $sha256 !== '' && $text( MediaProp::NATURE ) === MediaNature::HOSTED )
            {
                yield [ $key , $catalogue , $storageKey , $sha256 , is_int( $size ) ? $size : null , null , $drawing ] ;
            }

            foreach ( MediaCompanion::of( $record ) as $companion )
            {
                yield [ $key , $catalogue , $storageKey , $companion->sha256 , $companion->contentSize , $companion->role , false ] ;
            }
        }
    }

    /**
     * The room each catalogue takes : its records and their bytes, the part in the trash, and the room it has.
     *
     * @return array<string, CatalogueRoom>
     */
    private function rooms() :array
    {
        $rows = $this->model->list
        ([
            Arango::COLLECT =>
            [
                AQL::ASSIGN =>
                [
                    self::CATALOGUE => key( MediaProp::CATALOGUE , AQL::DOC ) ,
                    self::TRASHED   => mediaTrashCondition( true ) ,
                ] ,
                AQL::AGGREGATE =>
                [
                    self::BYTES   => sum( key( Schema::CONTENT_SIZE , AQL::DOC ) ) ,
                    self::RECORDS => length( 1 ) ,
                ] ,
            ] ,
        ]) ;

        $counts = [] ;

        foreach ( $this->catalogues->keys() as $key )
        {
            $counts[ $key ] = [ 0 , 0 , 0 , 0 ] ;
        }

        foreach ( $rows as $row )
        {
            if ( !is_object( $row ) || !is_string( $row->{ self::CATALOGUE } ?? null ) )
            {
                continue ;
            }

            $key     = $row->{ self::CATALOGUE } ;
            $records = is_numeric( $row->{ self::RECORDS } ?? null ) ? (int) $row->{ self::RECORDS } : 0 ;
            $bytes   = is_numeric( $row->{ self::BYTES   } ?? null ) ? (int) $row->{ self::BYTES   } : 0 ;
            $trashed = ( $row->{ self::TRASHED } ?? false ) === true ;

            $counts[ $key ] ??= [ 0 , 0 , 0 , 0 ] ;

            $counts[ $key ][ 0 ] += $records ;
            $counts[ $key ][ 1 ] += $bytes ;
            $counts[ $key ][ 2 ] += $trashed ? $records : 0 ;
            $counts[ $key ][ 3 ] += $trashed ? $bytes   : 0 ;
        }

        $rooms = [] ;

        foreach ( $counts as $key => [ $records , $bytes , $trashedRecords , $trashedBytes ] )
        {
            $rooms[ (string) $key ] = new CatalogueRoom
            (
                $records ,
                $bytes ,
                $trashedRecords ,
                $trashedBytes ,
                $this->catalogues->get( (string) $key )?->maxTotalBytes
            ) ;
        }

        return $rooms ;
    }

    /**
     * The keys of the records of the trash whose day of purge, `purgeDate`, was never written.
     *
     * @return list<string>
     *
     * @throws BindException
     */
    private function undated() :array
    {
        $keys = [] ;

        $records = $this->model->list
        ([
            Arango::CONDITIONS   =>
            [
                mediaTrashCondition( true ) ,
                equal( key( MediaProp::PURGE_DATE , AQL::DOC ) , AQL::NULL ) ,
            ] ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
        ]) ;

        foreach ( $records as $record )
        {
            $key = is_object( $record ) ? ( $record->{ Schema::_KEY } ?? null ) : null ;

            if ( is_string( $key ) )
            {
                $keys[] = $key ;
            }
        }

        return $keys ;
    }
}
