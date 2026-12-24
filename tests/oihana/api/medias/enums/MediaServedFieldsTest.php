<?php

namespace tests\oihana\api\medias\enums ;

use PHPUnit\Framework\Attributes\CoversNothing ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaUsageField ;

use ReflectionClass ;

/**
 * Tests of the names of the fields a media library serves.
 *
 * @package tests\oihana\api\medias\enums
 * @author  Marc Alcaraz
 */
#[CoversNothing]
final class MediaServedFieldsTest extends TestCase
{
    /**
     * @return array<string, array{class-string}>
     */
    public static function fields() :array
    {
        return
        [
            'line of the journal' => [ MediaShareEventField::class ] ,
            'media and folder'    => [ MediaProp::class            ] ,
            'share'               => [ MediaShareField::class      ] ,
            'share link'          => [ MediaShareLinkField::class  ] ,
            'usage'               => [ MediaUsageField::class      ] ,
        ] ;
    }

    /**
     * 🔑 A resource tells its kind with `additionalType`, the name `Thing` gives it, never with a `type` of its own.
     *
     * @param class-string $fields The names of the fields.
     */
    #[DataProvider( 'fields' )]
    public function testNoFieldIsNamedType( string $fields ) :void
    {
        $this->assertNotContains( 'type' , new ReflectionClass( $fields )->getConstants() ) ;
    }
}
