<?php

namespace oihana\api\medias ;

use Throwable ;

use oihana\api\medias\enums\MediaDepositField ;
use oihana\api\medias\enums\MediaDepositReason ;
use oihana\api\medias\enums\MediaDepositStatus ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaScanVerdict ;
use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\exceptions\MediaScannerUnavailableException ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\FileException ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use function oihana\api\medias\helpers\mediaIsLocked ;

/**
 * Examines the files that wait ({@see MediaDeposits}), and lets the clean ones into their folder.
 *
 * | What the examiner says ({@see MediaScanner})  | What becomes of the file                                           |
 * | :--                                           | :--                                                                |
 * | clean                                         | it becomes a media of the folder, by the way in ({@see MediaRecorder}) |
 * | clean, but it opens with a password ({@see mediaIsLocked()}) | it is held : someone decides                         |
 * | infected                                      | it is refused, and kept closed until its day of purge              |
 * | it could not look into it                     | it is held : someone decides                                       |
 * | nothing : it does not answer                  | it waits, and is examined later                                    |
 *
 * A clean file still waits when its catalogue or the disk is full, or its folder is gone : it is tried again each hour, until
 * its day of purge. One its catalogue does not take is refused.
 *
 * An examination that fails while the examiner answers, or that breaks off, is made once more, then the file is held : the
 * same file never stops the others.
 *
 * The media belongs to who made the link (`owner`), has no author, and names who sent it (`depositedBy`).
 *
 * ```php
 * $examiner->examine( $deposit ) ; // one, just received
 * $examiner->run() ;               // all those that wait, by a scheduled task
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaDepositExaminer
{
    /**
     * Creates the examiner of the deposits.
     *
     * @param MediaDeposits         $deposits The waiting room.
     * @param MediaScanner          $scanner  What examines a file.
     * @param MediaRecorder         $recorder The way in of the media library.
     * @param MediaFolders          $folders  The tree of the folders.
     * @param MediaShareEvents|null $events   The journal of the shares ; null keeps no line.
     * @param LoggerInterface|null  $logger   The logger of what fails.
     */
    public function __construct
    (
        private MediaDeposits     $deposits ,
        private MediaScanner      $scanner ,
        private MediaRecorder     $recorder ,
        private MediaFolders      $folders ,
        private ?MediaShareEvents $events = null ,
        private ?LoggerInterface  $logger = null
    )
    {
    }

    /**
     * The minutes a file waits for the examiner before someone must know.
     */
    public const int LATE_MINUTES = 30 ;

    /**
     * What is said to be found in a document with a password.
     */
    public const string LOCKED = 'Document.Encrypted' ;

    /**
     * The seconds after which a run examines no other file.
     */
    public const int MAX_SECONDS = 240 ;

    /**
     * What a clean file waits for : it is not refused for them.
     */
    private const array WAITS =
    [
        MediaRejection::ARCHIVED_CATALOGUE ,
        MediaRejection::CATALOGUE_FULL ,
        MediaRejection::STORAGE_FULL ,
        MediaRejection::UNKNOWN_CATALOGUE ,
    ] ;

    /**
     * Examines a deposit, and says what became of it.
     *
     * @param object $deposit The deposit, as {@see MediaDeposits} reads it.
     *
     * @return object|null The deposit ; null when it no longer waits, or another one examines it.
     *
     * @throws BindException
     * @throws MediaScannerUnavailableException When the examiner does not answer : the deposit waits as before.
     */
    public function examine( object $deposit ) :?object
    {
        $before = self::text( $deposit , MediaDepositField::REASON ) ;
        $first  = $before !== MediaDepositReason::EXAMINING && $before !== MediaDepositReason::EXAMINATION_FAILED ;
        $taken  = $this->deposits->claim( $deposit , $first ? MediaDepositReason::EXAMINING : MediaDepositReason::EXAMINATION_FAILED ) ;

        if ( $taken === null )
        {
            return null ;
        }

        // Two examinations broke off without a word, one after the other : there is no third.

        if ( $before === MediaDepositReason::EXAMINATION_FAILED )
        {
            return $this->hold( $taken ) ;
        }

        try
        {
            $file = $this->deposits->fileOf( $taken ) ;
            $scan = $file === null ? null : $this->scanner->scan( $file ) ;
            $kept = $file === null ? null : $this->deposits->fileOf( $taken ) ;
        }
        catch ( MediaScannerUnavailableException | FileException $error )
        {
            if ( $error instanceof MediaScannerUnavailableException && !$this->answers() )
            {
                $this->deposits->release( $deposit ) ;

                throw $error ;
            }

            $this->logger?->warning( sprintf( 'The examination of the deposit "%s" failed : %s' , self::text( $taken , Schema::_KEY ) , $error->getMessage() ) ) ;

            return $first ? $taken : $this->hold( $taken ) ;
        }

        if ( $scan === null || $kept === null )
        {
            return $this->refuse( $taken , MediaDepositReason::FILE_LOST ) ;
        }

        return match ( true )
        {
            $scan->verdict === MediaScanVerdict::INFECTED => $this->refuse( $taken , MediaDepositReason::INFECTED , $scan->threat ) ,
            !$scan->isClean()                             => $this->hold( $taken , $scan->threat ) ,
            mediaIsLocked( $kept )                        => $this->hold( $taken , self::LOCKED ) ,
            default                                       => $this->admit( $taken , $kept ) ,
        } ;
    }

    /**
     * Examines the deposits that wait, the oldest first, until none is left or {@see self::MAX_SECONDS} seconds are over. It
     * stops when the examiner does not answer.
     *
     * @param int $seconds The seconds after which no other file is examined.
     *
     * @return MediaDepositsRun
     *
     * @throws Throwable When the waiting room cannot be read.
     */
    public function run( int $seconds = self::MAX_SECONDS ) :MediaDepositsRun
    {
        $counts   = [] ;
        $failures = [] ;
        $end      = hrtime( true ) + $seconds * 1_000_000_000 ;

        foreach ( $this->deposits->due() as $deposit )
        {
            if ( hrtime( true ) >= $end )
            {
                break ;
            }

            try
            {
                $status = self::text( $this->examine( $deposit ) ?? $deposit , MediaDepositField::STATUS ) ;

                $counts[ $status ] = ( $counts[ $status ] ?? 0 ) + 1 ;
            }
            catch ( MediaScannerUnavailableException $error )
            {
                // The oldest comes first : when it is not late, none is.

                return new MediaDepositsRun( $counts , $failures , $error->getMessage() , $this->deposits->isOlder( $deposit , self::LATE_MINUTES ) ) ;
            }
            catch ( Throwable $error )
            {
                $failures[] = sprintf( '%s : %s' , self::text( $deposit , Schema::_KEY ) , $error->getMessage() ) ;
            }
        }

        return new MediaDepositsRun( $counts , $failures ) ;
    }

    /**
     * Lets a clean file into its folder.
     *
     * @param object $deposit The deposit.
     * @param string $file    The path of its file.
     *
     * @return object|null The deposit.
     */
    private function admit( object $deposit , string $file ) :?object
    {
        $catalogue = self::text( $deposit , MediaDepositField::CATALOGUE ) ;
        $key       = self::text( $deposit , Schema::IS_PART_OF ) ;
        $name      = self::text( $deposit , Schema::NAME ) ;
        $folder    = $this->folders->find( $key ) ;

        if ( $folder === null || self::text( $folder , MediaProp::CATALOGUE ) !== $catalogue )
        {
            return $this->wait( $deposit , MediaDepositReason::FOLDER_GONE ) ;
        }

        $closedIn = $this->folders->closedInOf( $key ) ;

        try
        {
            $media = $this->recorder->record
            (
                catalogue  : $catalogue ,
                file       : $file ,
                provenance : MediaProvenance::DEPOSITED ,
                fields     :
                [
                    Schema::NAME            => $name ,
                    Schema::IS_PART_OF      => $key ,
                    Schema::OWNER           => self::text( $deposit , Schema::OWNER ) ,
                    MediaProp::ANCESTORS    => $this->folders->ancestorsOf( $key ) ,
                    MediaProp::DEPOSITED_BY => self::text( $deposit , MediaDepositField::DEPOSITED_BY ) ,
                    ...( $closedIn === null ? [] : [ MediaProp::CLOSED_IN => $closedIn ] ) ,
                ] ,
                reusable   : static fn() :bool => false ,
                filename   : $name
            ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return in_array( $rejection->reason , self::WAITS , true )
                 ? $this->wait( $deposit , $rejection->reason )
                 : $this->refuse( $deposit , $rejection->reason ) ;
        }
        catch ( Throwable $error )
        {
            $this->logger?->error( sprintf( 'The deposit "%s" is clean and cannot be stored : %s' , self::text( $deposit , Schema::_KEY ) , $error->getMessage() ) ) ;

            return $this->wait( $deposit , MediaDepositReason::NOT_STORED ) ;
        }

        $entered = is_object( $media ) ? $media : (object) [] ;
        $id      = self::text( $entered , Schema::_KEY ) ;

        $written = $this->deposits->write
        (
            $deposit ,
            [
                MediaDepositField::MEDIA  => $id ,
                MediaDepositField::REASON => null ,
                MediaDepositField::STATUS => MediaDepositStatus::ADMITTED ,
                MediaDepositField::THREAT => null ,
            ]
        ) ;

        $this->folders->settle( MediaShareObject::MEDIA , $id , $key , $closedIn ) ;
        $this->deposits->erase( $deposit ) ;

        $this->journal( MediaShareEventType::DEPOSIT_ADMITTED , $deposit , $folder , $entered ) ;

        return $written ;
    }

    /**
     * Whether the examiner works : a file it does not examine is then the one to blame.
     *
     * @return bool
     */
    private function answers() :bool
    {
        try
        {
            return $this->scanner->version() !== Char::EMPTY ;
        }
        catch ( MediaScannerUnavailableException )
        {
            return false ;
        }
    }

    /**
     * Holds a file the examiner could not look into, until someone decides.
     *
     * @param object      $deposit The deposit.
     * @param string|null $threat  What the examiner says of it.
     *
     * @return object|null The deposit.
     */
    private function hold( object $deposit , ?string $threat = null ) :?object
    {
        return $this->deposits->write
        (
            $deposit ,
            [
                MediaDepositField::REASON => MediaDepositReason::UNEXAMINED ,
                MediaDepositField::STATUS => MediaDepositStatus::HELD ,
                MediaDepositField::THREAT => $threat ,
            ]
        ) ;
    }

    /**
     * Writes a line in the journal of the shares, about the link of a deposit — which may be gone.
     *
     * @param string                $type    The kind of the line.
     * @param object                $deposit The deposit.
     * @param object                $folder  Its folder.
     * @param object|null           $media   The media it became.
     * @param array<string, string> $fields  What the line tells more.
     *
     * @return void
     */
    private function journal( string $type , object $deposit , object $folder , ?object $media = null , array $fields = [] ) :void
    {
        $this->events?->write
        (
            $type ,
            (object) [ Schema::_KEY => self::text( $deposit , MediaDepositField::LINK ) , Schema::ADDITIONAL_TYPE => MediaShareObject::FOLDER ] ,
            $folder ,
            $media ,
            fields : [ MediaShareEventField::DEPOSIT => self::text( $deposit , Schema::_KEY ) , ...$fields ]
        ) ;
    }

    /**
     * Refuses a file : it never enters its folder.
     *
     * @param object      $deposit The deposit.
     * @param string      $reason  Why, one of {@see MediaDepositReason} or {@see MediaRejection}.
     * @param string|null $threat  What the examiner found in it.
     *
     * @return object|null The deposit.
     */
    private function refuse( object $deposit , string $reason , ?string $threat = null ) :?object
    {
        $written = $this->deposits->write
        (
            $deposit ,
            [
                MediaDepositField::REASON => $reason ,
                MediaDepositField::STATUS => MediaDepositStatus::REFUSED ,
                MediaDepositField::THREAT => $threat ,
            ]
        ) ;

        $key = self::text( $deposit , Schema::IS_PART_OF ) ;

        $this->journal
        (
            MediaShareEventType::DEPOSIT_REFUSED ,
            $deposit ,
            $this->folders->find( $key ) ?? (object) [ Schema::_KEY => $key , MediaProp::CATALOGUE => self::text( $deposit , MediaDepositField::CATALOGUE ) ] ,
            fields : [ MediaShareEventField::REASON => $reason ]
        ) ;

        return $written ;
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

    /**
     * Leaves a clean file in the waiting room : it is tried again later.
     *
     * @param object $deposit The deposit.
     * @param string $reason  What it waits for.
     *
     * @return object|null The deposit.
     */
    private function wait( object $deposit , string $reason ) :?object
    {
        return $this->deposits->write( $deposit , [ MediaDepositField::REASON => $reason ] ) ;
    }
}
