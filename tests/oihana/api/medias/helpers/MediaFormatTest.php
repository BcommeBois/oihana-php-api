<?php

namespace tests\oihana\api\medias\helpers ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\AudioObject ;
use xyz\oihana\schema\medias\ImageObject ;
use xyz\oihana\schema\medias\VideoObject ;

use function oihana\api\medias\helpers\mediaFormat ;

/**
 * Tests of {@see mediaFormat()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[ CoversFunction( 'oihana\api\medias\helpers\mediaFormat' ) ]
final class MediaFormatTest extends TestCase
{
    /**
     * @return array<string, array{ array<string, mixed> , string }>
     */
    public static function medias() :array
    {
        return
        [
            'the type of its file'       => [ [ Schema::ADDITIONAL_TYPE => VideoObject::getSchemaType() , Schema::ENCODING_FORMAT => 'video/mp4' ] , 'video/mp4' ] ,
            'a video of another site'    => [ [ Schema::ADDITIONAL_TYPE => VideoObject::getSchemaType() ] , 'video/*' ] ,
            'a sound of another site'    => [ [ Schema::ADDITIONAL_TYPE => AudioObject::getSchemaType() , Schema::ENCODING_FORMAT => null ] , 'audio/*' ] ,
            'an empty type'              => [ [ Schema::ADDITIONAL_TYPE => AudioObject::getSchemaType() , Schema::ENCODING_FORMAT => '' ] , 'audio/*' ] ,
            'an image without its type'  => [ [ Schema::ADDITIONAL_TYPE => ImageObject::getSchemaType() ] , '' ] ,
            'nothing'                    => [ [] , '' ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $media
     */
    #[ DataProvider( 'medias' ) ]
    public function testTheTypeARuleCompares( array $media , string $expected ) :void
    {
        $this->assertSame( $expected , mediaFormat( (object) $media ) ) ;
    }
}
