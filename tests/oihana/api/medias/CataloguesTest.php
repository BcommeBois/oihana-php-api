<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaCatalogue ;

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

    /**
     * A document of the base : the block of a catalogue, its key in `_key`.
     *
     * @return array<string, mixed>
     */
    private static function document( string $key , array $fields = [] ) :array
    {
        $block = self::block( $key ) ;

        unset( $block[ MediaConfig::KEY ] ) ;

        return [ Schema::_KEY => $key , ...$block , ...$fields ] ;
    }

    public function testReadsTheDocumentsByTheirOrderThenByKey() :void
    {
        $catalogues = Catalogues::fromDocuments
        ([
            (object) self::document( 'zebras' ) ,
            (object) self::document( 'posters'    , [ MediaCatalogue::ORDER => 2 ] ) ,
            (object) self::document( 'apples' ) ,
            (object) self::document( 'datasheets' , [ MediaCatalogue::ORDER => 1 ] ) ,
        ]) ;

        $this->assertSame( [ 'datasheets' , 'posters' , 'apples' , 'zebras' ] , $catalogues->keys() ) ;
        $this->assertSame( [] , $catalogues->unreadable() ) ;
    }

    public function testADocumentIsReadWithItsObjectsAndWithoutTheFieldsOfTheBase() :void
    {
        $document = (object)
        [
            ...self::document( 'posters' ) ,
            '_id'                        => 'medias_catalogues/posters' ,
            '_rev'                       => '_abc' ,
            Schema::AUTHOR               => 'u42' ,
            Schema::ALTERNATE_NAME       => (object) [ 'fr' => 'Affiches' , 'en' => 'Posters' ] ,
            MediaConfig::SIZES           => [ (object) [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 160 ] ] ,
            MediaConfig::MAX_TOTAL_BYTES => null ,
            MediaConfig::SECURITY        => (object) [ 'external' => [ 'link' ] , 'maxExpires' => null ] ,
        ] ;

        $posters = Catalogues::fromDocuments( [ $document ] )->get( 'posters' ) ;

        $this->assertNotNull( $posters ) ;
        $this->assertSame( [ 'fr' => 'Affiches' , 'en' => 'Posters' ] , $posters->alternateName ) ;
        $this->assertSame( 'thumb' , $posters->sizes[ 0 ]->name ) ;
        $this->assertNull( $posters->maxTotalBytes ) ;
        $this->assertTrue( $posters->security->allows( 'link' ) ) ;
    }

    public function testAnArchivedCatalogueStaysButIsNotActive() :void
    {
        $catalogues = Catalogues::fromDocuments
        ([
            self::document( 'posters' ) ,
            self::document( 'drafts' , [ Schema::ACTIVE => false ] ) ,
        ]) ;

        $this->assertTrue( $catalogues->has( 'drafts' ) ) ;
        $this->assertFalse( $catalogues->isActive( 'drafts' ) ) ;
        $this->assertTrue( $catalogues->isActive( 'posters' ) ) ;
        $this->assertFalse( $catalogues->isActive( 'avatars' ) ) ;
        $this->assertSame( [ 'drafts' , 'posters' ] , $catalogues->keys() ) ;
        $this->assertSame( [ 'posters' ] , array_map( static fn( Catalogue $catalogue ) :string => $catalogue->key , $catalogues->active() ) ) ;
    }

    public function testADocumentThatCannotBeReadIsSetApart() :void
    {
        $catalogues = Catalogues::fromDocuments
        ([
            self::document( 'posters' ) ,
            self::document( 'drafts' , [ MediaConfig::MAX_BYTES => 0 ] ) ,
            [ Schema::_KEY => 'Bad-Key' ] ,
            'not a document' ,
        ]) ;

        $this->assertSame( [ 'posters' ] , $catalogues->keys() ) ;
        $this->assertSame( [ 'drafts' , '#3' , '#4' ] , array_keys( $catalogues->unreadable() ) ) ;
        $this->assertStringContainsString( '"drafts"' , $catalogues->unreadable()[ 'drafts' ] ) ;
    }

    public function testADocumentGivenTwiceIsSetApart() :void
    {
        $catalogues = Catalogues::fromDocuments
        ([
            self::document( 'posters' ) ,
            self::document( 'drafts' ) ,
            self::document( 'posters' ) ,
        ]) ;

        $this->assertSame( [ 'drafts' ] , $catalogues->keys() ) ;
        $this->assertArrayHasKey( 'posters' , $catalogues->unreadable() ) ;
    }

    public function testTheConfigurationKeepsItsOrder() :void
    {
        $catalogues = Catalogues::fromConfig( [ MediaConfig::CATALOGUES => [ self::block( 'posters' ) , [ ...self::block( 'datasheets' ) , MediaCatalogue::ORDER => 1 ] ] ] ) ;

        $this->assertSame( [ 'posters' , 'datasheets' ] , $catalogues->keys() ) ;
        $this->assertSame( [] , $catalogues->unreadable() ) ;
    }

    public function testOnlyACatalogueThatTakesNewMediaOpens() :void
    {
        $catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/png' ] , 1024 , maxPixels : 100 ) ,
            new Catalogue( 'drafts'  , 'Drafts'  , [ 'image/png' ] , 1024 , maxPixels : 100 , active : false ) ,
        ]) ;

        $this->assertSame( $catalogues->get( 'posters' ) , $catalogues->open( 'posters' ) ) ;

        foreach ( [ 'drafts' => MediaRejection::ARCHIVED_CATALOGUE , 'elsewhere' => MediaRejection::UNKNOWN_CATALOGUE ] as $key => $reason )
        {
            try
            {
                $catalogues->open( $key ) ;
                $this->fail( $key ) ;
            }
            catch ( MediaRejectedException $rejection )
            {
                $this->assertSame( [ $reason , $key ] , [ $rejection->reason , $rejection->catalogue ] ) ;
            }
        }
    }
}
