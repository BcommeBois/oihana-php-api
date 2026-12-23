<?php

namespace tests\oihana\api\medias\enums ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\enums\MediaProp ;

use ReflectionClass ;

use xyz\oihana\schema\medias\MediaFolder ;
use xyz\oihana\schema\medias\MediaObject ;

/**
 * Tests of {@see MediaProp}.
 *
 * @package tests\oihana\api\medias\enums
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaProp::class )]
final class MediaPropTest extends TestCase
{
    /**
     * A property written on an object that does not declare it is not served.
     */
    public function testEveryNameIsAPropertyOfAMediaOrOfAFolder() :void
    {
        $undeclared = array_filter
        (
            new ReflectionClass( MediaProp::class )->getConstants() ,
            static fn( mixed $name ) :bool => is_string( $name ) && !property_exists( MediaObject::class , $name ) && !property_exists( MediaFolder::class , $name )
        ) ;

        $this->assertSame( [ 'PUBLISHED' => 'published' ] , $undeclared , 'the field of a request, that no record holds' ) ;
    }
}
