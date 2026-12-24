<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaScanVerdict ;
use oihana\api\medias\MediaScan ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaScan} : what an examiner says of a file.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaScan::class )]
final class MediaScanTest extends TestCase
{
    public function testOnlyACleanFileIsClean() :void
    {
        $this->assertTrue ( new MediaScan( MediaScanVerdict::CLEAN )->isClean() ) ;
        $this->assertFalse( new MediaScan( MediaScanVerdict::INFECTED   , 'Win.Test.Sample-1'        )->isClean() ) ;
        $this->assertFalse( new MediaScan( MediaScanVerdict::UNEXAMINED , 'Heuristics.Encrypted.Zip' )->isClean() ) ;
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function unreadable() :array
    {
        return
        [
            'an unknown verdict'            => [ 'fine'       , null ] ,
            'a verdict of nothing'          => [ ''           , null ] ,
            'a clean file with a threat'    => [ 'clean'      , 'Win.Test.Sample-1' ] ,
            'an infected file without name' => [ 'infected'   , null ] ,
            'an unexamined file, unnamed'   => [ 'unexamined' , '' ] ,
        ] ;
    }

    #[DataProvider( 'unreadable' )]
    public function testWhatContradictsItselfIsRefused( string $verdict , ?string $threat ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaScan( $verdict , $threat ) ;
    }
}
