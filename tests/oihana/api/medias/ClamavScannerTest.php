<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\ClamavScanner ;
use oihana\api\medias\exceptions\MediaScannerUnavailableException ;
use oihana\files\exceptions\FileException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use ReflectionMethod ;

/**
 * Tests of {@see ClamavScanner} : a file is clean only when ClamAV has read it whole and says so. The daemon is a false one
 * ({@see FakeClamd}).
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( ClamavScanner::class )]
final class ClamavScannerTest extends TestCase
{
    /**
     * The false daemon of the test.
     */
    private ?FakeClamd $clamd = null ;

    /**
     * The file examined.
     */
    private string $file ;

    protected function setUp() :void
    {
        $this->file = (string) tempnam( sys_get_temp_dir() , 'scan-' ) ;

        file_put_contents( $this->file , 'a plan of the oak street' ) ;
    }

    protected function tearDown() :void
    {
        $this->clamd?->stop() ;

        unlink( $this->file ) ;
    }

    /**
     * The examiner, over a daemon that gives an answer.
     */
    private function scanner( string $answer , int $maxBytes = ClamavScanner::MAX_BYTES , float $timeout = 10 ) :ClamavScanner
    {
        $this->clamd = new FakeClamd( $answer ) ;

        return new ClamavScanner( $this->clamd->address , $maxBytes , $timeout ) ;
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function answers() :array
    {
        return
        [
            'nothing found'            => [ 'stream: OK'                                                     , 'clean'      , null ] ,
            'an answer in pieces'      => [ 'pieces'                                                         , 'clean'      , null ] ,
            'a virus'                  => [ 'stream: Win.Test.Sample-1 FOUND'                                , 'infected'   , 'Win.Test.Sample-1' ] ,
            'another heuristic'        => [ 'stream: Heuristics.Phishing.Email.SpoofedDomain FOUND'          , 'infected'   , 'Heuristics.Phishing.Email.SpoofedDomain' ] ,
            'an archive with a secret' => [ 'stream: Heuristics.Encrypted.Zip FOUND'                         , 'unexamined' , 'Heuristics.Encrypted.Zip' ] ,
            'too large once open'      => [ 'stream: Heuristics.Limits.Exceeded.MaxScanSize FOUND'           , 'unexamined' , 'Heuristics.Limits.Exceeded.MaxScanSize' ] ,
            'too long'                 => [ 'stream: Heuristics.Limits.Exceeded.MaxScanTime FOUND'           , 'unexamined' , 'Heuristics.Limits.Exceeded.MaxScanTime' ] ,
            'above the stream'         => [ 'INSTREAM size limit exceeded. ERROR'                            , 'unexamined' , 'Heuristics.Limits.Exceeded.MaxFileSize' ] ,
        ] ;
    }

    #[DataProvider( 'answers' )]
    public function testAnAnswerGivesAVerdict( string $answer , string $verdict , ?string $threat ) :void
    {
        $scan = $this->scanner( $answer )->scan( $this->file ) ;

        $this->assertSame( [ $verdict , $threat ] , [ $scan->verdict , $scan->threat ] ) ;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function failures() :array
    {
        return
        [
            'an error'                         => [ "stream: Can't allocate memory ERROR" ] ,
            'an error of its disk'             => [ 'Error writing to temporary file ERROR' ] ,
            'an answer of nothing'             => [ '' ] ,
            'an answer that looks like it'     => [ 'stream: OK, or so it seems' ] ,
            'an OK for something else'         => [ 'OK' ] ,
            'an answer cut'                    => [ 'cut' ] ,
            'an answer without end'            => [ 'endless' ] ,
        ] ;
    }

    #[DataProvider( 'failures' )]
    public function testAnyOtherAnswerIsNoVerdict( string $answer ) :void
    {
        $scanner = $this->scanner( $answer ) ;

        $this->expectException( MediaScannerUnavailableException::class ) ;

        $scanner->scan( $this->file ) ;
    }

    /**
     * @return array<string, array{int}>
     */
    public static function sizes() :array
    {
        return
        [
            'an empty file'       => [ 0       ] ,
            'one byte'            => [ 1       ] ,
            'exactly one piece'   => [ 65536   ] ,
            'one byte more'       => [ 65537   ] ,
            'many pieces'         => [ 5000000 ] ,
        ] ;
    }

    /**
     * 🔑 The daemon gives back the hash of what it received.
     */
    #[DataProvider( 'sizes' )]
    public function testEveryByteIsSent( int $size ) :void
    {
        file_put_contents( $this->file , $size < 1 ? '' : random_bytes( $size ) ) ;

        $this->assertSame( hash_file( 'sha256' , $this->file ) , $this->scanner( 'hash' )->scan( $this->file )->threat ) ;
    }

    /**
     * 🔑 An OK that comes before the end of the file says nothing of the rest.
     */
    public function testAnOkGivenTooEarlyIsNoVerdict() :void
    {
        file_put_contents( $this->file , random_bytes( 5000000 ) ) ;

        $scanner = $this->scanner( 'too early' ) ;

        $this->expectException( MediaScannerUnavailableException::class ) ;

        $scanner->scan( $this->file ) ;
    }

    public function testAFileRefusedWhileItIsSentIsUnexamined() :void
    {
        file_put_contents( $this->file , random_bytes( 5000000 ) ) ;

        // A daemon that hangs up may take its answer away : then there is no verdict. It is never clean.

        try
        {
            $this->assertSame( 'unexamined' , $this->scanner( 'too large' )->scan( $this->file )->verdict ) ;
        }
        catch ( MediaScannerUnavailableException $error )
        {
            $this->assertStringContainsString( 'broke off' , $error->getMessage() ) ;
        }
    }

    /**
     * 🔑 Without the last piece, a length of zero, the daemon never gives a verdict on what it received.
     */
    public function testAFileThatChangesIsNeverSentWhole() :void
    {
        $pieces = new ReflectionMethod( ClamavScanner::class , 'chunks' )->invoke( new ClamavScanner() , $this->file , 25 ) ;
        $sent   = [] ;

        $this->assertIsIterable( $pieces ) ;

        try
        {
            foreach ( $pieces as $piece )
            {
                $sent[] = $piece ;
            }

            $this->fail( 'The file is not the one that was measured.' ) ;
        }
        catch ( FileException )
        {
            $this->assertSame( [ "\0\0\0\x18a plan of the oak street" ] , $sent ) ;
        }
    }

    public function testAFileAboveTheLimitIsNotSent() :void
    {
        $scan = new ClamavScanner( 'unix:///nowhere/clamd' , 23 )->scan( $this->file ) ;

        $this->assertSame( [ 'unexamined' , 'Heuristics.Limits.Exceeded.MaxFileSize' ] , [ $scan->verdict , $scan->threat ] , 'no daemon was asked' ) ;
        $this->assertTrue( $this->scanner( 'stream: OK' , 24 )->scan( $this->file )->isClean() , 'just the limit' ) ;
    }

    public function testADaemonThatSaysNothingIsNotWaitedForLong() :void
    {
        $scanner = $this->scanner( 'silence' , timeout : 0.3 ) ;
        $start   = hrtime( true ) ;

        try
        {
            $scanner->scan( $this->file ) ;
            $this->fail( 'A daemon that says nothing gives no verdict.' ) ;
        }
        catch ( MediaScannerUnavailableException )
        {
            $this->assertLessThan( 3 , ( hrtime( true ) - $start ) / 1e9 ) ;
        }
    }

    public function testADaemonThatIsStoppedIsNoVerdict() :void
    {
        $scanner = new ClamavScanner( 'unix:///nowhere/clamd' ) ;

        foreach ( [ fn() => $scanner->scan( $this->file ) , fn() => $scanner->version() ] as $call )
        {
            try
            {
                $call() ;
                $this->fail( 'A daemon that is stopped does not answer.' ) ;
            }
            catch ( MediaScannerUnavailableException $error )
            {
                $this->assertStringStartsWith( 'clamd does not answer' , $error->getMessage() ) ;
            }
        }
    }

    public function testAFileThatIsMissingIsNotClean() :void
    {
        $this->expectException( FileException::class ) ;

        $this->scanner( 'stream: OK' )->scan( $this->file . '-gone' ) ;
    }

    public function testTheVersionIsThatOfTheDaemon() :void
    {
        $this->assertSame( 'ClamAV 1.4.6/27860/Tue Dec 22 08:24:11 2026' , $this->scanner( 'stream: OK' )->version() ) ;
    }

    public function testAnotherAnswerIsNoVersion() :void
    {
        $scanner = $this->scanner( 'mute version' ) ;

        $this->expectException( MediaScannerUnavailableException::class ) ;

        $scanner->version() ;
    }

    /**
     * @return array<string, array{string, int, float, float}>
     */
    public static function unreadable() :array
    {
        return
        [
            'no address'         => [ ''          , 1 , 1.0 , 1.0 ] ,
            'no byte'            => [ 'unix:///a' , 0 , 1.0 , 1.0 ] ,
            'no time to examine' => [ 'unix:///a' , 1 , 0.0 , 1.0 ] ,
            'no time to connect' => [ 'unix:///a' , 1 , 1.0 , 0.0 ] ,
        ] ;
    }

    #[DataProvider( 'unreadable' )]
    public function testWhatCannotWorkIsRefused( string $address , int $maxBytes , float $timeout , float $connectTimeout ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new ClamavScanner( $address , $maxBytes , $timeout , $connectTimeout ) ;
    }
}
