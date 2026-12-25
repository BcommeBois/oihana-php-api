<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaScanVerdict ;
use oihana\api\medias\exceptions\MediaScannerUnavailableException ;
use oihana\enums\Char ;
use oihana\files\exceptions\FileException ;

use function oihana\files\assertFile ;

/**
 * Examines a file with ClamAV, through the socket of its daemon `clamd`. The bytes of the file are sent (`INSTREAM`) : the
 * daemon needs no right on the file, and may run elsewhere.
 *
 * ```php
 * $scanner = new ClamavScanner( 'unix:///var/run/clamav/clamd.ctl' ) ;
 *
 * $scanner->scan( '/tmp/upload-7f3a' )->isClean() ;
 * $scanner->version() ; // 'ClamAV 1.4.6/27860/Tue Dec 22 08:24:11 2026'
 * ```
 *
 * 🚨 **ClamAV answers `OK` for a file it did not examine whole**, unless `clamd.conf` says otherwise :
 *
 * ```
 * AlertExceedsMax yes    # too large once open, too many files, too deep, too long
 * AlertEncrypted  yes    # an archive or a PDF with a password
 * MaxFileSize     200M   # above MaxScanSize, always : the next lines say why
 * MaxScanSize     100M
 * ```
 *
 * ClamAV cuts a file it unfolds from an archive at `MaxFileSize`, examines the start and says nothing of the rest, whatever
 * `AlertExceedsMax` says. Past `MaxScanSize` it tells it : this limit must be met first.
 *
 * It then names what stopped it, as it names a virus : these names ({@see self::UNEXAMINED}) give
 * {@see MediaScanVerdict::UNEXAMINED}, never `infected`. Nothing here can tell that a line is missing : {@see MediaDepositDoctor}
 * does. ClamAV has no such name for an Office document with a password, nor for an archive it cannot unfold :
 * {@see MediaDepositExaminer} looks for them.
 *
 * A file above `$maxBytes` is not sent : it is `unexamined`. Keep it no higher than `StreamMaxLength` of `clamd.conf`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class ClamavScanner implements MediaScanner
{
    /**
     * Creates the examiner.
     *
     * @param string $address        The address of the socket of `clamd` : `unix:///path` or `tcp://host:port`.
     * @param int    $maxBytes       The largest file sent, in bytes.
     * @param float  $timeout        The longest an examination lasts, in seconds, the sending included. Keep it above
     *                               `MaxScanTime` of `clamd.conf`.
     * @param float  $connectTimeout The longest the socket is waited for, in seconds.
     *
     * @throws InvalidArgumentException If the address is empty, or a number is not positive.
     */
    public function __construct
    (
        private string $address        = self::ADDRESS ,
        private int    $maxBytes       = self::MAX_BYTES ,
        private float  $timeout        = self::TIMEOUT ,
        private float  $connectTimeout = self::CONNECT_TIMEOUT
    )
    {
        if ( $address === Char::EMPTY )
        {
            throw new InvalidArgumentException( 'The examiner needs the address of the socket of clamd.' ) ;
        }

        if ( $maxBytes < 1 || $timeout <= 0 || $connectTimeout <= 0 )
        {
            throw new InvalidArgumentException( 'The largest file sent to clamd and the times it is waited for are positive.' ) ;
        }
    }

    /**
     * The address of the socket, as Debian installs `clamd`.
     */
    public const string ADDRESS = 'unix:///var/run/clamav/clamd.ctl' ;

    /**
     * The longest the socket is waited for, by default, in seconds.
     */
    public const float CONNECT_TIMEOUT = 5.0 ;

    /**
     * The largest file sent, by default : 25 MiB, the limits of `clamd` as Debian installs it.
     */
    public const int MAX_BYTES = 25 * 1024 ** 2 ;

    /**
     * The longest an examination lasts, by default, in seconds : `clamd` stops by itself after 120.
     */
    public const float TIMEOUT = 150.0 ;

    /**
     * The name given to a file that is too large to be examined : that of ClamAV.
     */
    public const string TOO_LARGE = 'Heuristics.Limits.Exceeded.MaxFileSize' ;

    /**
     * How the names begin that ClamAV gives to a file it did not examine, or not whole.
     */
    public const array UNEXAMINED = [ 'Heuristics.Encrypted' , 'Heuristics.Limits.Exceeded' ] ;

    /**
     * The bytes sent at once.
     */
    private const int CHUNK = 65536 ;

    /**
     * The end of a command and of an answer.
     */
    private const string END = "\0" ;

    /**
     * The answer for a file in which a name was found.
     */
    private const string FOUND = '/^stream: (.+) FOUND$/' ;

    /**
     * The command that sends a file.
     */
    private const string INSTREAM = 'zINSTREAM' . self::END ;

    /**
     * The longest answer read, in bytes.
     */
    private const int MAX_ANSWER = 4096 ;

    /**
     * The microseconds of a second.
     */
    private const int MICROSECONDS = 1000000 ;

    /**
     * The nanoseconds of a second.
     */
    private const int NANOSECONDS = 1000000000 ;

    /**
     * The answer for a file in which nothing was found.
     */
    private const string OK = 'stream: OK' ;

    /**
     * The start of the answer for a file above `StreamMaxLength`, given before it is sent whole.
     */
    private const string SIZE_EXCEEDED = 'INSTREAM size limit exceeded' ;

    /**
     * The command that asks for the version.
     */
    private const string VERSION = 'zVERSION' . self::END ;

    /**
     * The start of the answer to {@see self::VERSION}.
     */
    private const string VERSION_PREFIX = 'ClamAV ' ;

    /**
     * Examines a file ({@see MediaScanner::scan()}).
     *
     * @param string $file The path of the file.
     *
     * @return MediaScan What ClamAV says of it.
     *
     * @throws FileException                    When the file cannot be read whole.
     * @throws MediaScannerUnavailableException When `clamd` does not answer, breaks off or fails.
     */
    public function scan( string $file ) :MediaScan
    {
        assertFile( $file ) ;

        clearstatcache( true , $file ) ;

        $size = filesize( $file ) ;

        if ( $size === false )
        {
            throw new FileException( 'The size of the file to examine cannot be read.' ) ;
        }

        if ( $size > $this->maxBytes )
        {
            return new MediaScan( MediaScanVerdict::UNEXAMINED , self::TOO_LARGE ) ;
        }

        [ $answer , $whole ] = $this->ask( self::INSTREAM , $this->chunks( $file , $size ) ) ;

        if ( str_starts_with( $answer , self::SIZE_EXCEEDED ) )
        {
            return new MediaScan( MediaScanVerdict::UNEXAMINED , self::TOO_LARGE ) ;
        }

        if ( preg_match( self::FOUND , $answer , $found ) === 1 )
        {
            $unexamined = array_any( self::UNEXAMINED , static fn( string $start ) :bool => str_starts_with( $found[ 1 ] , $start ) ) ;

            return new MediaScan( $unexamined ? MediaScanVerdict::UNEXAMINED : MediaScanVerdict::INFECTED , $found[ 1 ] ) ;
        }

        // An OK given before the end of the file says nothing of the rest.

        if ( $answer === self::OK && $whole )
        {
            return new MediaScan( MediaScanVerdict::CLEAN ) ;
        }

        throw new MediaScannerUnavailableException( sprintf( 'clamd gives no verdict : "%s".' , $answer ) ) ;
    }

    /**
     * Returns the version of ClamAV, the number of its signatures and their date ({@see MediaScanner::version()}).
     *
     * @return string
     *
     * @throws MediaScannerUnavailableException When `clamd` does not answer.
     */
    public function version() :string
    {
        [ $answer ] = $this->ask( self::VERSION ) ;

        if ( !str_starts_with( $answer , self::VERSION_PREFIX ) )
        {
            throw new MediaScannerUnavailableException( sprintf( 'clamd does not give its version : "%s".' , $answer ) ) ;
        }

        return $answer ;
    }

    /**
     * Sends a command to `clamd`, and reads its answer. The answer is read while the command is sent : `clamd` refuses a file
     * that is too large before its end, then reads no more.
     *
     * @param string           $command The command.
     * @param iterable<string> $body    What follows it, in pieces.
     *
     * @return array{string, bool} The answer, without its end, and whether all was sent before it.
     *
     * @throws FileException                    When the file sent cannot be read whole.
     * @throws MediaScannerUnavailableException When `clamd` does not answer, or not whole.
     */
    private function ask( string $command , iterable $body = [] ) :array
    {
        $socket = @stream_socket_client( $this->address , $code , $error , $this->connectTimeout ) ;

        if ( $socket === false )
        {
            throw new MediaScannerUnavailableException( sprintf( 'clamd does not answer : %s (%d).' , $error , $code ) ) ;
        }

        try
        {
            stream_set_blocking( $socket , false ) ;

            $answer = Char::EMPTY ;
            $limit  = hrtime( true ) / self::NANOSECONDS + $this->timeout ;
            $pieces = ( static function() use ( $command , $body ) { yield $command ; yield from $body ; } )() ;
            $rest   = $pieces->current() ;
            $sends  = true ;
            $whole  = false ;

            while ( true )
            {
                $left = $limit - hrtime( true ) / self::NANOSECONDS ;

                if ( $left <= 0 )
                {
                    throw new MediaScannerUnavailableException( sprintf( 'clamd did not answer in %s seconds.' , $this->timeout ) ) ;
                }

                $reads  = [ $socket ] ;
                $writes = $sends ? [ $socket ] : [] ;
                $others = [] ;

                // A signal interrupts the wait : it starts again, for the time left.

                if ( @stream_select( $reads , $writes , $others , (int) $left , (int) ( fmod( $left , 1 ) * self::MICROSECONDS ) ) === false )
                {
                    continue ;
                }

                // The socket does not block : nothing is read when nothing is there.

                $read = @fread( $socket , self::CHUNK ) ;

                if ( ( ( $read === false || $read === Char::EMPTY ) && feof( $socket ) ) || strlen( $answer ) > self::MAX_ANSWER )
                {
                    throw new MediaScannerUnavailableException( 'clamd broke off before the end of its answer.' ) ;
                }

                $answer .= (string) $read ;

                // It has answered : what would be sent now was not examined.

                if ( str_contains( $answer , self::END ) )
                {
                    break ;
                }

                if ( $writes !== [] )
                {
                    $sent = @fwrite( $socket , $rest ) ;

                    // It reads no more : its answer says why.

                    if ( $sent === false )
                    {
                        $sends = false ;

                        continue ;
                    }

                    $rest = substr( $rest , $sent ) ;

                    if ( $rest === Char::EMPTY )
                    {
                        $pieces->next() ;

                        $whole = !$pieces->valid() ;
                        $sends = !$whole ;
                        $rest  = $whole ? Char::EMPTY : $pieces->current() ;
                    }
                }
            }

            return [ rtrim( strstr( $answer , self::END , true ) ?: Char::EMPTY ) , $whole ] ;
        }
        finally
        {
            fclose( $socket ) ;
        }
    }

    /**
     * Reads a file in pieces, as `INSTREAM` takes them : the length of each on four bytes, the highest first, then its bytes ;
     * a length of zero ends them.
     *
     * @param string $file The path of the file.
     * @param int    $size Its size, in bytes.
     *
     * @return iterable<string>
     *
     * @throws FileException When the file cannot be read, or is not whole : what was sent would not be the file.
     */
    private function chunks( string $file , int $size ) :iterable
    {
        $handle = @fopen( $file , 'rb' ) ;

        if ( $handle === false )
        {
            throw new FileException( 'The file to examine cannot be opened.' ) ;
        }

        try
        {
            $read = 0 ;

            while ( !feof( $handle ) )
            {
                $bytes = @fread( $handle , self::CHUNK ) ;

                if ( $bytes === false )
                {
                    throw new FileException( 'The file to examine cannot be read whole.' ) ;
                }

                if ( $bytes !== Char::EMPTY )
                {
                    $read += strlen( $bytes ) ;

                    yield pack( 'N' , strlen( $bytes ) ) . $bytes ;
                }
            }

            if ( $read !== $size )
            {
                throw new FileException( sprintf( 'The file changed while it was examined : %d bytes read of %d.' , $read , $size ) ) ;
            }

            yield pack( 'N' , 0 ) ;
        }
        finally
        {
            fclose( $handle ) ;
        }
    }
}
