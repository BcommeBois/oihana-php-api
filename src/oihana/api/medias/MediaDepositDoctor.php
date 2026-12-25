<?php

namespace oihana\api\medias ;

use Throwable ;

use oihana\api\medias\enums\MediaDepositField ;
use oihana\api\medias\enums\MediaScanVerdict ;
use oihana\api\medias\exceptions\MediaScannerUnavailableException ;
use oihana\enums\Char ;
use oihana\files\exceptions\FileException ;

use function oihana\api\medias\helpers\mediaTar ;
use function oihana\api\medias\helpers\mediaZipEntry ;

/**
 * Checks that the files sent by the share links are really examined ({@see MediaDepositExaminer}) : an examiner badly set
 * answers that all is well.
 *
 * It gives the examiner four small files it makes, none of which is harmful :
 *
 * | File                                                          | What it must say                            | Else                                      |
 * | :--                                                           | :--                                         | :--                                       |
 * | the test file all the antivirus know (EICAR)                  | infected                                    | it knows no virus                         |
 * | an archive whose content is encrypted                         | not examined (ClamAV : `AlertEncrypted`)    | it calls clean what it cannot open        |
 * | an archive in an archive, {@see self::DEPTH} times            | not examined (ClamAV : `AlertExceedsMax`)   | it calls clean what it gave up on         |
 * | EICAR after {@see self::PADDING} bytes, in a tar in a zip     | infected, or not examined (ClamAV : `MaxFileSize` above `MaxScanSize`) | it calls clean a file it cut |
 *
 * The fourth tells what `MaxFileSize` of ClamAV hides : it cuts a file it unfolds from an archive at this size, examines the start,
 * and says nothing of the rest. It must be above `MaxScanSize`, which is told. The tar is the large file, and EICAR a file of its own
 * at its end : ClamAV knows EICAR at the very start of a file only.
 *
 * It also tells the files that have waited for it for too long.
 *
 * ```php
 * $doctor->alerts() ; // [ 'The examiner of the files sent by the share links calls clean an encrypted archive…' ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaDepositDoctor
{
    /**
     * Creates the checks.
     *
     * @param MediaDeposits $deposits The waiting room.
     * @param MediaScanner  $scanner  The examiner.
     */
    public function __construct
    (
        private MediaDeposits $deposits ,
        private MediaScanner  $scanner
    )
    {
    }

    /**
     * How many archives hold one another in the test : more than the hundred ClamAV opens at the very most.
     */
    public const int DEPTH = 120 ;

    /**
     * The test file all the antivirus know, in two parts : in one, they would find it here.
     */
    private const array EICAR = [ 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-' , 'ANTIVIRUS-TEST-FILE!$H+H*' ] ;

    /**
     * The bytes before the test virus, in the archive that holds a large file : 27 MiB, more than the 25 MiB where ClamAV cuts a
     * file as Debian installs it.
     */
    public const int PADDING = 27 * 1024 ** 2 ;

    /**
     * Returns what must be looked at.
     *
     * @return list<string> Empty when all is well.
     *
     * @throws Throwable When the waiting room cannot be read.
     */
    public function alerts() :array
    {
        return [ ...$this->late() , ...$this->settings() ] ;
    }

    /**
     * Tells the files never examined that have waited for more than {@see MediaDepositExaminer::LATE_MINUTES} minutes.
     *
     * @return list<string>
     *
     * @throws Throwable When the waiting room cannot be read.
     */
    private function late() :array
    {
        $late = array_filter
        (
            $this->deposits->due() ,
            fn( object $deposit ) :bool => ( $deposit->{ MediaDepositField::EXAMINED } ?? null ) === null && $this->deposits->isOlder( $deposit , MediaDepositExaminer::LATE_MINUTES )
        ) ;

        return $late === [] ? [] : [ sprintf( '%d file(s) sent by the share links have waited for more than %d minutes to be examined.' , count( $late ) , MediaDepositExaminer::LATE_MINUTES ) ] ;
    }

    /**
     * Gives the examiner the test files.
     *
     * @return list<string>
     */
    private function settings() :array
    {
        try
        {
            $this->scanner->version() ;
        }
        catch ( MediaScannerUnavailableException $error )
        {
            return [ sprintf( 'The examiner of the files sent by the share links does not answer, the files wait : %s' , $error->getMessage() ) ] ;
        }

        $nested = 'empty' ;

        for ( $i = 0 ; $i < self::DEPTH ; $i++ )
        {
            $nested = mediaZipEntry( 'archive.zip' , $nested ) ;
        }

        $eicar   = implode( Char::EMPTY , self::EICAR ) ;
        $half    = str_repeat( '0' , intdiv( self::PADDING , 2 ) ) ; // Two files, each below the size where ClamAV cuts : only the tar is above.
        $large   = mediaZipEntry( 'archive.tar' , mediaTar( [ 'first.txt' => $half , 'second.txt' => $half , 'eicar.txt' => $eicar ] ) , deflated : true ) ;
        $alerts  = [] ;
        $samples =
        [
            [ $eicar                                                    , [ MediaScanVerdict::INFECTED ]                                , 'the test virus : it knows no virus, or its base is missing' ] ,
            [ mediaZipEntry( 'secret.txt' , random_bytes( 32 ) , true ) , [ MediaScanVerdict::UNEXAMINED ]                              , 'an encrypted archive : it must report what it cannot open (ClamAV : AlertEncrypted yes)' ] ,
            [ $nested                                                   , [ MediaScanVerdict::UNEXAMINED ]                              , 'an archive too deep to be examined : it must report what it gives up on (ClamAV : AlertExceedsMax yes)' ] ,
            [ $large                                                    , [ MediaScanVerdict::INFECTED , MediaScanVerdict::UNEXAMINED ] , 'a virus at the end of a large file in an archive : it must not cut the file (ClamAV : MaxFileSize above MaxScanSize)' ] ,
        ] ;

        foreach ( $samples as [ $content , $expected , $name ] )
        {
            try
            {
                $verdict = $this->verdictOf( $content ) ;
            }
            catch ( FileException | MediaScannerUnavailableException $error )
            {
                $alerts[] = sprintf( 'The examiner of the files sent by the share links cannot be checked : %s' , $error->getMessage() ) ;
                continue ;
            }

            if ( !in_array( $verdict , $expected , true ) )
            {
                $alerts[] = sprintf( 'The examiner of the files sent by the share links says "%s" of %s.' , $verdict , $name ) ;
            }
        }

        return $alerts ;
    }

    /**
     * Asks the examiner what it says of a content.
     *
     * @param string $content The content.
     *
     * @return string One of {@see MediaScanVerdict}.
     *
     * @throws FileException                    When the content cannot be written or read.
     * @throws MediaScannerUnavailableException When the examiner gives no verdict.
     */
    private function verdictOf( string $content ) :string
    {
        $file = tempnam( sys_get_temp_dir() , 'media-scan-' ) ;

        if ( $file === false )
        {
            throw new FileException( 'No temporary file can be made.' ) ;
        }

        try
        {
            if ( file_put_contents( $file , $content ) !== strlen( $content ) )
            {
                throw new FileException( 'The temporary file cannot be written.' ) ;
            }

            return $this->scanner->scan( $file )->verdict ;
        }
        finally
        {
            if ( is_file( $file ) )
            {
                unlink( $file ) ;
            }
        }
    }
}
