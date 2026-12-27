<?php

namespace oihana\api\medias ;

use DateTimeImmutable ;
use DateTimeZone ;
use InvalidArgumentException ;
use Throwable ;

use oihana\api\medias\diagnosis\MediaDiagnosis ;
use oihana\api\medias\enums\MediaAlertConfig ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaRoomCase ;
use oihana\api\medias\enums\MediaRoomField ;
use oihana\api\medias\enums\MediaRoomSubject ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Address ;
use Symfony\Component\Mime\Email ;

use function oihana\commands\helpers\alertOrigin ;
use function oihana\core\date\isValidTimezone ;
use function oihana\files\formatFileSize ;
use function oihana\masking\maskEmailsIn ;

/**
 * Tells the team, by email, when the media library runs short of room — in French, in plain text, one email a problem.
 *
 * Three cases ({@see MediaRoomCase}), for a storage, the copies of a storage, or a catalogue :
 *
 * - **alert** — the daily diagnosis finds a storage under its `alertFreeBytes`, or a catalogue that takes
 *   {@see MediaDoctor::ALERT_RATIO} of its `maxTotalBytes` : an email each run while it lasts, with the trend since the
 *   last measure ({@see diagnosed()}) ;
 * - **refused** — a file is refused for want of room (`507`) : an email at once, then none for the same thing during
 *   {@see REFUSAL_DELAY} seconds ({@see refusedStorage()}, {@see refusedCatalogue()}) ;
 * - **normal** — the diagnosis finds above its threshold what had alerted or refused : one email, which says since when.
 *
 * Every measure and every email is written in the journal ({@see MediaHistory}), where the trend, the delay and the
 * state of an alert are read again. The recipients are those of the media library when it names some, else those of
 * the alerts of the scheduled jobs ; `enabled`, the environment and the machine are always those of the alerts.
 *
 * **It never throws** : an email that cannot leave, or a journal that cannot be written, is logged — a refused file is
 * answered `507` all the same.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final class MediaRoomAlerter
{
    /**
     * Creates the alerter.
     *
     * @param MediaHistory         $history  The journal of the media library.
     * @param MailerInterface|null $mailer   The mailer ; null : no email can leave.
     * @param array<mixed>         $alerts   The alerts of the scheduled jobs : `enabled`, `emails`, `environment`,
     *                                       `machine`.
     * @param array<mixed>         $emails   The recipients of the media library ; empty : those of `$alerts`.
     * @param array<mixed>         $sender   The sender : `from`, `fromName`.
     * @param string               $instance The directory of the instance, printed in the email.
     * @param LoggerInterface|null $logger   Where a failure is told.
     * @param string|null          $timezone The timezone of the dates of the email ; the one of PHP when null.
     * @param callable():int|null  $clock    Returns the current Unix time ; `time()` when null.
     *
     * @throws InvalidArgumentException When the timezone is not one PHP knows.
     */
    public function __construct
    (
        private readonly MediaHistory     $history ,
        private readonly ?MailerInterface $mailer   = null ,
        private readonly array            $alerts   = [] ,
        private readonly array            $emails   = [] ,
        private readonly array            $sender   = [] ,
        private readonly string           $instance = '' ,
        private readonly ?LoggerInterface $logger   = null ,
        ?string                           $timezone = null ,
        ?callable                         $clock    = null
    )
    {
        $timezone ??= date_default_timezone_get() ;

        if ( !isValidTimezone( $timezone ) )
        {
            throw new InvalidArgumentException( sprintf( 'The timezone "%s" is not one PHP knows.' , $timezone ) ) ;
        }

        $this->clock    = $clock ;
        $this->timezone = $timezone ;
    }

    /**
     * The format of a date in an email.
     */
    public const string DATE_FORMAT = 'd/m/Y H:i' ;

    /**
     * The seconds during which a refusal of the same storage, or of the same catalogue, sends no other email.
     */
    public const int REFUSAL_DELAY = 3600 ;

    /**
     * The environment printed when the alerts name none.
     */
    public const string UNKNOWN_ENVIRONMENT = 'INCONNU' ;

    /**
     * The injected clock, if any.
     *
     * @var callable():int|null
     */
    private $clock ;

    /**
     * The timezone of the dates of an email.
     */
    private string $timezone ;

    /**
     * Measures the room a diagnosis found, writes it in the journal, and sends the emails it calls for : an alert for
     * each storage and each catalogue under its threshold, a return to normal for each one back above it.
     *
     * @param MediaDiagnosis $diagnosis The diagnosis.
     * @param Storages       $storages  The storages, whose thresholds are read.
     *
     * @return bool Whether every email that had to leave left — false tells the caller to alert by itself.
     */
    public function diagnosed( MediaDiagnosis $diagnosis , Storages $storages ) :bool
    {
        $sent = true ;

        foreach ( $diagnosis->storages as $key => $room )
        {
            if ( $room->free === null )
            {
                continue ;
            }

            $sent = $this->check
            (
                subject  : MediaRoomSubject::STORAGE ,
                key      : (string) $key ,
                measure  :
                [
                    MediaRoomField::FREE_BYTES  => $room->free  ,
                    MediaRoomField::TOTAL_BYTES => $room->total ,
                    MediaRoomField::USED_BYTES  => $room->bytes ,
                ] ,
                short    : $room->free < ( $storages->alertFreeBytes( (string) $key ) ?? PHP_INT_MIN ) ,
                limits   :
                [
                    MediaRoomField::LIMIT_BYTES => $storages->alertFreeBytes( (string) $key ) ,
                    MediaConfig::MIN_FREE_BYTES => $storages->minFreeBytes  ( (string) $key ) ,
                ] ,
            ) && $sent ;
        }

        foreach ( $diagnosis->catalogues as $key => $room )
        {
            if ( $room->maxTotalBytes === null )
            {
                continue ;
            }

            $sent = $this->check
            (
                subject  : MediaRoomSubject::CATALOGUE ,
                key      : (string) $key ,
                measure  : [ MediaRoomField::USED_BYTES => $room->bytes ] ,
                short    : ( $room->share() ?? 0 ) >= MediaDoctor::ALERT_RATIO ,
                limits   : [ MediaRoomField::LIMIT_BYTES => $room->maxTotalBytes ] ,
            ) && $sent ;
        }

        return $sent ;
    }

    /**
     * Tells that a file was refused because its catalogue is full : an email, unless one left for this catalogue less
     * than {@see REFUSAL_DELAY} seconds ago.
     *
     * @param string $catalogue     The key of the catalogue.
     * @param int    $usedBytes     The bytes its files take.
     * @param int    $maxTotalBytes The bytes it has room for.
     *
     * @return void
     */
    public function refusedCatalogue( string $catalogue , int $usedBytes , int $maxTotalBytes ) :void
    {
        $this->refused
        (
            MediaRoomSubject::CATALOGUE ,
            $catalogue ,
            [
                MediaRoomField::USED_BYTES  => $usedBytes ,
                MediaRoomField::LIMIT_BYTES => $maxTotalBytes ,
            ]
        ) ;
    }

    /**
     * Tells that a file, or a copy, was refused because a storage keeps too little room free : an email, unless one
     * left for this storage less than {@see REFUSAL_DELAY} seconds ago.
     *
     * @param string   $storage      The key of the storage.
     * @param int|null $freeBytes    The bytes free on its disk.
     * @param int      $minFreeBytes The bytes it keeps free.
     * @param bool     $copies       Whether the copies were refused, and not the originals.
     *
     * @return void
     */
    public function refusedStorage( string $storage , ?int $freeBytes , int $minFreeBytes , bool $copies = false ) :void
    {
        $this->refused
        (
            $copies ? MediaRoomSubject::STORAGE_COPIES : MediaRoomSubject::STORAGE ,
            $storage ,
            [
                MediaRoomField::FREE_BYTES  => $freeBytes ,
                MediaRoomField::LIMIT_BYTES => $minFreeBytes ,
            ]
        ) ;
    }

    /**
     * Writes a measure, and sends the alert or the return to normal it calls for.
     *
     * @param array<string, int|null> $measure What was measured.
     * @param bool                    $short   Whether it is under its threshold.
     * @param array<string, int|null> $limits  Its thresholds.
     *
     * @return bool Whether the email that had to leave left.
     */
    private function check( string $subject , string $key , array $measure , bool $short , array $limits ) :bool
    {
        $previous = $this->read( fn() => $this->history->lastMeasure( $subject , $key ) ) ;
        $last     = $this->read( fn() => $this->history->lastAlert  ( $subject , $key ) ) ;

        $this->journal( fn() => $this->history->writeMeasure( $subject , $key , $measure ) ) ;

        $lasting = in_array( self::result( $last , MediaRoomField::CASE ) , [ MediaRoomCase::ALERT , MediaRoomCase::REFUSED ] , true ) ;
        $since   = $lasting ? ( self::result( $last , MediaRoomField::SINCE ) ) : null ;
        $since   = is_int( $since ) ? $since : MediaHistory::timeOf( $last ) ;

        if ( $short )
        {
            return $this->send
            (
                $subject , $key , MediaRoomCase::ALERT ,
                [ ...$measure , ...$limits , MediaRoomField::SINCE => $lasting ? $since : $this->now() ] ,
                $previous
            ) ;
        }

        if ( $lasting )
        {
            return $this->send( $subject , $key , MediaRoomCase::NORMAL , [ ...$measure , ...$limits , MediaRoomField::SINCE => $since ] , $previous ) ;
        }

        return true ;
    }


    /**
     * A date, in the timezone of the email.
     */
    private function date( int $time ) :string
    {
        return new DateTimeImmutable( '@' . $time )->setTimezone( new DateTimeZone( $this->timezone ) )->format( self::DATE_FORMAT ) ;
    }


    /**
     * Writes in the journal ; a failure is logged.
     */
    private function journal( callable $write ) :void
    {
        try
        {
            $write() ;
        }
        catch ( Throwable $exception )
        {
            $this->logger?->warning( 'The journal of the media library cannot be written : ' . $exception->getMessage() ) ;
        }
    }


    /**
     * The lines of the email.
     *
     * @param array<string, int|null> $room
     *
     * @return list<string>
     */
    private function lines( string $subject , string $key , string $case , array $room , ?object $previous , string $environment ) :array
    {
        $free  = $room[ MediaRoomField::FREE_BYTES  ] ?? null ;
        $total = $room[ MediaRoomField::TOTAL_BYTES ] ?? null ;
        $used  = $room[ MediaRoomField::USED_BYTES  ] ?? null ;
        $limit = $room[ MediaRoomField::LIMIT_BYTES ] ?? null ;
        $min   = $room[ MediaConfig::MIN_FREE_BYTES ] ?? null ;
        $since = $room[ MediaRoomField::SINCE       ] ?? null ;

        $lines =
        [
            alertOrigin( $environment , $this->alerts[ MediaAlertConfig::MACHINE ] ?? null , $this->instance ) ,
            '' ,
            $this->sentence( $subject , $key , $case ) ,
            '' ,
        ] ;

        if ( $subject === MediaRoomSubject::CATALOGUE )
        {
            $lines[] = '  Occupé par ses fichiers : ' . self::size( $used ) . ' sur ' . self::size( $limit ) . self::share( $used , $limit ) ;
        }
        else
        {
            $lines[] = '  Place libre             : ' . self::size( $free ) . ( $total !== null ? ' sur ' . self::size( $total ) : '' ) ;

            if ( $case === MediaRoomCase::REFUSED )
            {
                $lines[] = '  Envois refusés sous     : ' . self::size( $limit ) ;
            }
            else
            {
                $lines[] = '  Alerte sous             : ' . self::size( $limit ) ;
                $lines[] = '  Envois refusés sous     : ' . self::size( $min ) ;
            }

            if ( $used !== null )
            {
                $lines[] = '  Occupé par les médias   : ' . self::size( $used ) ;
            }
        }

        if ( $case !== MediaRoomCase::REFUSED )
        {
            $lines[] = '  Tendance                : ' . $this->trend( $subject , $room , $previous ) ;
        }

        if ( is_int( $since ) && $case !== MediaRoomCase::REFUSED )
        {
            $lines[] = '  En alerte depuis le     : ' . $this->date( $since ) ;
        }

        if ( $case !== MediaRoomCase::NORMAL )
        {
            $lines[] = '' ;
            $lines[] = 'Que faire :' ;
            $lines[] = '  - libérer de la place sur le disque ;' ;
            $lines[] = '  - vider la corbeille : command:medias:trash:purge --yes ;' ;
            $lines[] = '  - retirer ce qui ne sert plus : command:medias:doctor --prune ;' ;
            $lines[] = $subject === MediaRoomSubject::CATALOGUE
                ? '  - revoir la place du catalogue (maxTotalBytes).'
                : '  - revoir les seuils : PATCH /medias/storages/' . $key . ', ou command:medias:storages change ' . $key . '.' ;
        }

        return $lines ;
    }


    /**
     * The current Unix time.
     */
    private function now() :int
    {
        return $this->clock !== null ? ( $this->clock )() : time() ;
    }


    /**
     * Reads the journal ; a failure is logged, and reads as nothing.
     */
    private function read( callable $read ) :?object
    {
        try
        {
            $line = $read() ;
            return is_object( $line ) ? $line : null ;
        }
        catch ( Throwable $exception )
        {
            $this->logger?->warning( 'The journal of the media library cannot be read : ' . $exception->getMessage() ) ;
            return null ;
        }
    }


    /**
     * The recipients of a list, trimmed ; what is not an address is left out.
     *
     * @return list<string>
     */
    private static function recipients( mixed $emails ) :array
    {
        $emails = is_array( $emails ) ? $emails : [] ;

        return array_values( array_map( fn( string $email ) => trim( $email ) , array_filter( $emails , fn( $email ) => is_string( $email ) && trim( $email ) !== '' ) ) ) ;
    }


    /**
     * A field of the `result` of a line of the journal ; null when the line, or the field, is missing.
     */
    private static function result( ?object $line , string $field ) :mixed
    {
        $result = $line === null ? null : ( get_object_vars( $line )[ Schema::RESULT ] ?? null ) ;

        return match ( true )
        {
            is_object( $result ) => get_object_vars( $result )[ $field ] ?? null ,
            is_array ( $result ) => $result[ $field ] ?? null ,
            default              => null ,
        } ;
    }

    /**
     * Sends the email of a refusal, unless one left for the same thing a short while ago.
     *
     * @param array<string, int|null> $room
     */
    private function refused( string $subject , string $key , array $room ) :void
    {
        $last  = $this->read( fn() => $this->history->lastAlert( $subject , $key ) ) ;
        $case  = self::result( $last , MediaRoomField::CASE ) ;
        $time  = MediaHistory::timeOf( $last ) ;

        if ( $case === MediaRoomCase::REFUSED && $time !== null && $this->now() - $time < self::REFUSAL_DELAY )
        {
            return ;
        }

        $lasting = in_array( $case , [ MediaRoomCase::ALERT , MediaRoomCase::REFUSED ] , true ) ;
        $since   = $lasting ? ( self::result( $last , MediaRoomField::SINCE ) ?? $time ) : null ;

        $this->send( $subject , $key , MediaRoomCase::REFUSED , [ ...$room , MediaRoomField::SINCE => is_int( $since ) ? $since : $this->now() ] ) ;
    }


    /**
     * Sends an email, and writes it in the journal once it left.
     *
     * @param array<string, int|null> $room
     *
     * @return bool Whether it left — true too when the configuration sends nothing.
     */
    private function send( string $subject , string $key , string $case , array $room , ?object $previous = null ) :bool
    {
        if ( !boolval( $this->alerts[ MediaAlertConfig::ENABLED ] ?? false ) )
        {
            return true ;
        }

        $recipients = self::recipients( $this->emails ) ;
        $recipients = $recipients !== [] ? $recipients : self::recipients( $this->alerts[ MediaAlertConfig::EMAILS ] ?? [] ) ;
        $from       = $this->sender[ MediaAlertConfig::FROM ] ?? null ;

        if ( $recipients === [] )
        {
            return true ;
        }

        if ( $this->mailer === null || !is_string( $from ) || trim( $from ) === '' )
        {
            $this->logger?->warning( 'An alert about the room of the media library cannot leave : no mailer, or no sender.' ) ;
            return false ;
        }

        $environment = $this->alerts[ MediaAlertConfig::ENVIRONMENT ] ?? null ;
        $environment = is_string( $environment ) && trim( $environment ) !== '' ? strtoupper( trim( $environment ) ) : self::UNKNOWN_ENVIRONMENT ;
        $fromName    = $this->sender[ MediaAlertConfig::FROM_NAME ] ?? '' ;

        try
        {
            $this->mailer->send
            (
                new Email()
                    ->from    ( new Address( trim( $from ) , is_string( $fromName ) ? $fromName : '' ) )
                    ->to      ( ...array_map( fn( string $recipient ) => new Address( $recipient ) , $recipients ) )
                    ->subject ( '[' . $environment . '] Médiathèque : ' . $this->subject( $subject , $key , $case , $room ) )
                    ->text    ( implode( "\n" , $this->lines( $subject , $key , $case , $room , $previous , $environment ) ) )
            ) ;
        }
        catch ( Throwable $exception )
        {
            $this->logger?->warning( 'An alert about the room of the media library cannot leave : ' . maskEmailsIn( $exception->getMessage() ) ) ;
            return false ;
        }

        $this->journal( fn() => $this->history->writeAlert( $subject , $key , $case , $room ) ) ;

        return true ;
    }


    /**
     * The first sentence of the body.
     */
    private function sentence( string $subject , string $key , string $case ) :string
    {
        $what   = ucfirst( self::what( $subject , $key ) ) ;
        $copies = $subject === MediaRoomSubject::STORAGE_COPIES ;

        return match ( $case )
        {
            MediaRoomCase::ALERT   => $what . ( $copies ? ' manquent' : ' manque' ) . ' de place.' ,
            MediaRoomCase::REFUSED => $what . ( $copies ? ' ont refusé une copie' : ' a refusé un fichier' ) . ' : la place manque, l\'appelant a reçu « 507 ».' ,
            default                => $what . ( $copies ? ' ont' : ' a' ) . ' de nouveau de la place.' ,
        } ;
    }


    /**
     * The share of a room, between parentheses ; empty when it cannot be told.
     */
    private static function share( ?int $used , ?int $limit ) :string
    {
        return $used === null || $limit === null || $limit <= 0 ? '' : sprintf( ' (%d %%)' , (int) floor( $used / $limit * 100 ) ) ;
    }


    /**
     * A size, readable ; a dash when it is not known.
     */
    private static function size( ?int $bytes ) :string
    {
        return $bytes === null ? '-' : formatFileSize( $bytes ) ;
    }


    /**
     * The subject of the email, after its head.
     *
     * @param array<string, int|null> $room
     */
    private function subject( string $subject , string $key , string $case , array $room ) :string
    {
        $what = self::what( $subject , $key ) ;
        $free = self::size( $room[ MediaRoomField::FREE_BYTES ] ?? null ) ;

        if ( $subject === MediaRoomSubject::CATALOGUE )
        {
            $share = self::share( $room[ MediaRoomField::USED_BYTES ] ?? null , $room[ MediaRoomField::LIMIT_BYTES ] ?? null ) ;

            return match ( $case )
            {
                MediaRoomCase::ALERT   => $what . ' est plein' . $share ,
                MediaRoomCase::REFUSED => $what . ' est plein : envoi refusé' ,
                default                => $what . ' a de nouveau de la place' . $share ,
            } ;
        }

        if ( $subject === MediaRoomSubject::STORAGE_COPIES )
        {
            return match ( $case )
            {
                MediaRoomCase::ALERT   => $what . ' n\'ont plus que ' . $free . ' libres' ,
                MediaRoomCase::REFUSED => $what . ' refusent les copies : ' . $free . ' libres' ,
                default                => $what . ' ont de nouveau ' . $free . ' libres' ,
            } ;
        }

        return match ( $case )
        {
            MediaRoomCase::ALERT   => $what . ' n\'a plus que ' . $free . ' libres' ,
            MediaRoomCase::REFUSED => $what . ' refuse les fichiers : ' . $free . ' libres' ,
            default                => $what . ' a de nouveau ' . $free . ' libres' ,
        } ;
    }


    /**
     * How the room moved since the measure before.
     *
     * @param array<string, int|null> $room
     */
    private function trend( string $subject , array $room , ?object $previous ) :string
    {
        $field  = $subject === MediaRoomSubject::CATALOGUE ? MediaRoomField::USED_BYTES : MediaRoomField::FREE_BYTES ;
        $now    = $room[ $field ] ?? null ;
        $before = self::result( $previous , $field ) ;
        $time   = MediaHistory::timeOf( $previous ) ;

        if ( !is_int( $now ) || !is_int( $before ) || $time === null )
        {
            return 'première mesure' ;
        }

        $since = ' depuis le ' . $this->date( $time ) ;
        $delta = $now - $before ;

        return match ( true )
        {
            $delta === 0 => 'sans changement' . $since ,
            $delta  <  0 => '−' . formatFileSize( -$delta ) . $since ,
            default      => '+' . formatFileSize(  $delta ) . $since ,
        } ;
    }


    /**
     * What an email is about, in words.
     */
    private static function what( string $subject , string $key ) :string
    {
        return match ( $subject )
        {
            MediaRoomSubject::CATALOGUE      => 'le catalogue « ' . $key . ' »' ,
            MediaRoomSubject::STORAGE_COPIES => 'les copies du stockage « ' . $key . ' »' ,
            default                          => 'le stockage « ' . $key . ' »' ,
        } ;
    }
}
