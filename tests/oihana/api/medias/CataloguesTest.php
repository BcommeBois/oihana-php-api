<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaConfig ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see Catalogues} : the register of the catalogues, read from the `[medias]` section.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( Catalogues::class )]
final class CataloguesTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function block( string $key ) :array
    {
        return [ MediaConfig::KEY => $key , MediaConfig::MIME_TYPES => [ 'image/*' ] , MediaConfig::MAX_BYTES => 1024 , MediaConfig::MAX_PIXELS => 1000000 ] ;
    }

    public function testNoSectionIsAnEmptyRegister() :void
    {
        $this->assertSame( [] , Catalogues::fromConfig( null )->keys() ) ;
        $this->assertSame( [] , Catalogues::fromConfig( [] )->keys() ) ;
        $this->assertSame( [] , Catalogues::fromConfig( [ MediaConfig::CATALOGUES => [] ] )->keys() ) ;
    }

    public function testReadsTheCataloguesInTheOrderOfTheConfiguration() :void
    {
        $catalogues = Catalogues::fromConfig( [ MediaConfig::CATALOGUES => [ self::block( 'posters' ) , self::block( 'datasheets' ) ] ] ) ;

        $this->assertSame( [ 'posters' , 'datasheets' ] , $catalogues->keys() ) ;
        $this->assertTrue( $catalogues->has( 'datasheets' ) ) ;
        $this->assertFalse( $catalogues->has( 'avatars' ) ) ;
        $this->assertInstanceOf( Catalogue::class , $catalogues->get( 'posters' ) ) ;
        $this->assertSame( 'posters' , $catalogues->get( 'posters' )->key ) ;
        $this->assertNull( $catalogues->get( 'avatars' ) ) ;
    }

    public function testValuesGivesTheCataloguesInTheOrderOfTheConfiguration() :void
    {
        $catalogues = Catalogues::fromConfig( [ MediaConfig::CATALOGUES => [ self::block( 'posters' ) , self::block( 'datasheets' ) ] ] ) ;

        $this->assertSame( [ 'posters' , 'datasheets' ] , array_map( static fn( Catalogue $catalogue ) :string => $catalogue->key , $catalogues->values() ) ) ;
        $this->assertSame( [] , Catalogues::fromConfig( null )->values() ) ;
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unreadableSections() :array
    {
        return
        [
            'a section not a table'    => [ 'posters' ] ,
            'catalogues not a list'    => [ [ MediaConfig::CATALOGUES => [ 'posters' => self::block( 'posters' ) ] ] ] ,
            'catalogues as text'       => [ [ MediaConfig::CATALOGUES => 'posters' ] ] ,
            'a catalogue not a table'  => [ [ MediaConfig::CATALOGUES => [ 'posters' ] ] ] ,
            'a catalogue unreadable'   => [ [ MediaConfig::CATALOGUES => [ self::block( 'posters' ) , [ MediaConfig::KEY => 'datasheets' ] ] ] ] ,
            'a key declared twice'     => [ [ MediaConfig::CATALOGUES => [ self::block( 'posters' ) , self::block( 'posters' ) ] ] ] ,
        ] ;
    }

    #[DataProvider( 'unreadableSections' )]
    public function testAnUnreadableSectionIsRefusedWhole( mixed $section ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        Catalogues::fromConfig( $section ) ;
    }
}
