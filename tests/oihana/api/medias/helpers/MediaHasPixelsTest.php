<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaHasPixels ;

/**
 * The images made of pixels : every `image/…` but SVG.
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaHasPixels' )]
final class MediaHasPixelsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function types() :array
    {
        return
        [
            'a JPEG'   => [ 'image/jpeg'      , true  ] ,
            'a HEIC'   => [ 'image/heic'      , true  ] ,
            'a PNG'    => [ 'image/png'       , true  ] ,
            'an SVG'   => [ 'image/svg+xml'   , false ] ,
            'a PDF'    => [ 'application/pdf' , false ] ,
            'a video'  => [ 'video/mp4'       , false ] ,
            'nothing'  => [ ''                , false ] ,
        ] ;
    }

    #[DataProvider( 'types' )]
    public function testAnImageMadeOfPixels( string $mimeType , bool $expected ) :void
    {
        $this->assertSame( $expected , mediaHasPixels( $mimeType ) ) ;
    }
}
