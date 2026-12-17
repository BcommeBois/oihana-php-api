<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaAdditionalType ;

/**
 * Tests of {@see mediaAdditionalType()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaAdditionalTypeTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function types() :array
    {
        return
        [
            'an image'           => [ 'image/png'       , 'https://schema.org/ImageObject' ] ,
            'an svg'             => [ 'image/svg+xml'   , 'https://schema.org/ImageObject' ] ,
            'a video'            => [ 'video/mp4'       , 'https://schema.org/VideoObject' ] ,
            'a sound'            => [ 'audio/mpeg'      , 'https://schema.org/AudioObject' ] ,
            'a pdf'              => [ 'application/pdf' , 'https://schema.org/MediaObject' ] ,
            'a text'             => [ 'text/plain'      , 'https://schema.org/MediaObject' ] ,
            'a family in a name' => [ 'application/x-image/png' , 'https://schema.org/MediaObject' ] ,
        ] ;
    }

    #[DataProvider( 'types' )]
    public function testTheTypeOfTheMediaFollowsTheFamilyOfItsContent( string $mimeType , string $expected ) :void
    {
        $this->assertSame( $expected , mediaAdditionalType( $mimeType ) ) ;
    }
}
