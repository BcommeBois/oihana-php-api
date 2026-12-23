<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\MediaTypes ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaFamily ;
use oihana\api\medias\enums\MediaTypeField ;

use function oihana\api\medias\helpers\mediaAdditionalType ;

/**
 * Tests of {@see mediaAdditionalType()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaAdditionalType' )]
final class MediaAdditionalTypeTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function types() :array
    {
        return
        [
            'an image'                     => [ 'image/png'               , 'https://schema.oihana.xyz/ImageObject'    ] ,
            'an svg'                       => [ 'image/svg+xml'           , 'https://schema.oihana.xyz/ImageObject'    ] ,
            'a video'                      => [ 'video/mp4'               , 'https://schema.oihana.xyz/VideoObject'    ] ,
            'a sound'                      => [ 'audio/mpeg'              , 'https://schema.oihana.xyz/AudioObject'    ] ,
            'a pdf'                        => [ 'application/pdf'         , 'https://schema.oihana.xyz/PdfObject'      ] ,
            'a pdf, written otherwise'     => [ 'Application/PDF'         , 'https://schema.oihana.xyz/PdfObject'      ] ,
            'a text'                       => [ 'text/plain'              , 'https://schema.oihana.xyz/DocumentObject' ] ,
            'an archive'                   => [ 'application/zip'         , 'https://schema.oihana.xyz/ArchiveObject'  ] ,
            'a family in a name'           => [ 'application/x-image/png' , 'https://schema.oihana.xyz/MediaObject'    ] ,
            'an extra type, by its family' => [ 'image/vnd.dwg'           , 'https://schema.oihana.xyz/DocumentObject' ] ,
            'an image no longer known'     => [ 'image/x-example'         , 'https://schema.oihana.xyz/ImageObject'    ] ,
            'a type of no family'          => [ 'model/gltf+json'         , 'https://schema.oihana.xyz/MediaObject'    ] ,
        ] ;
    }

    #[DataProvider( 'types' )]
    public function testTheTypeOfTheMediaFollowsTheFamilyOfItsContent( string $mimeType , string $expected ) :void
    {
        $types = MediaTypes::fromConfig
        (
            [
                MediaConfig::EXTRA_TYPES => [ [ MediaTypeField::MIME_TYPE => 'image/vnd.dwg' , MediaTypeField::FAMILY => MediaFamily::DOCUMENT , MediaTypeField::EXTENSIONS => [ 'dwg' ] ] ] ,
            ] ,
            []
        ) ;

        $this->assertSame( $expected , mediaAdditionalType( $mimeType , $types ) ) ;
    }
}
