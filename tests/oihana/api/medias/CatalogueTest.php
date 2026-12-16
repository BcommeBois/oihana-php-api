<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaConfig ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see Catalogue} : a catalogue read from one block of the configuration, or refused.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( Catalogue::class )]
final class CatalogueTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function posters() :array
    {
        return
        [
            MediaConfig::KEY        => 'posters' ,
            MediaConfig::NAME       => 'Posters' ,
            MediaConfig::MIME_TYPES => [ 'image/*' , 'application/pdf' ] ,
            MediaConfig::MAX_BYTES  => 10485760 ,
            MediaConfig::PUBLIC     => true ,
        ] ;
    }

    public function testReadsEveryRule() :void
    {
        $catalogue = Catalogue::fromArray( self::posters() ) ;

        $this->assertSame( 'posters'                          , $catalogue->key       ) ;
        $this->assertSame( 'Posters'                          , $catalogue->name      ) ;
        $this->assertSame( [ 'image/*' , 'application/pdf' ]  , $catalogue->mimeTypes ) ;
        $this->assertSame( 10485760                           , $catalogue->maxBytes  ) ;
        $this->assertTrue( $catalogue->public ) ;
    }

    public function testTheNameFallsBackOnTheKeyAndTheCatalogueIsClosedByDefault() :void
    {
        $definition = self::posters() ;

        unset( $definition[ MediaConfig::NAME ] , $definition[ MediaConfig::PUBLIC ] ) ;

        $catalogue = Catalogue::fromArray( $definition ) ;

        $this->assertSame( 'posters' , $catalogue->name ) ;
        $this->assertFalse( $catalogue->public ) ;
    }

    public function testTakesTheTypesOfFileItKnows() :void
    {
        $definition = [ ...self::posters() , MediaConfig::MIME_TYPES => [ 'image/svg+xml' , 'application/vnd.ms-excel' , 'video/*' ] ] ;

        $this->assertSame( [ 'image/svg+xml' , 'application/vnd.ms-excel' , 'video/*' ] , Catalogue::fromArray( $definition )->mimeTypes ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadableBlocks() :array
    {
        $posters = self::posters() ;

        $without = function( string $key ) use ( $posters ) :array
        {
            unset( $posters[ $key ] ) ;
            return $posters ;
        } ;

        return
        [
            'no key'                  => [ $without( MediaConfig::KEY ) ] ,
            'a key not a string'      => [ [ ...$posters , MediaConfig::KEY => 42 ] ] ,
            'an uppercase key'        => [ [ ...$posters , MediaConfig::KEY => 'Posters' ] ] ,
            'a dashed key'            => [ [ ...$posters , MediaConfig::KEY => 'old-posters' ] ] ,
            'a key starting a digit'  => [ [ ...$posters , MediaConfig::KEY => '2posters' ] ] ,
            'an unknown key'          => [ [ ...$posters , 'maxbytes' => 1 ] ] ,
            'an empty name'           => [ [ ...$posters , MediaConfig::NAME => ' ' ] ] ,
            'a name not a string'     => [ [ ...$posters , MediaConfig::NAME => 42 ] ] ,
            'no type of file'         => [ $without( MediaConfig::MIME_TYPES ) ] ,
            'an empty list of types'  => [ [ ...$posters , MediaConfig::MIME_TYPES => [] ] ] ,
            'types not a list'        => [ [ ...$posters , MediaConfig::MIME_TYPES => 'image/*' ] ] ,
            'types as a table'        => [ [ ...$posters , MediaConfig::MIME_TYPES => [ 'a' => 'image/png' ] ] ] ,
            'a type not a string'     => [ [ ...$posters , MediaConfig::MIME_TYPES => [ 42 ] ] ] ,
            'a type without subtype'  => [ [ ...$posters , MediaConfig::MIME_TYPES => [ 'image' ] ] ] ,
            'a type for everything'   => [ [ ...$posters , MediaConfig::MIME_TYPES => [ '*/*' ] ] ] ,
            'an uppercase type'       => [ [ ...$posters , MediaConfig::MIME_TYPES => [ 'Image/PNG' ] ] ] ,
            'no largest file'         => [ $without( MediaConfig::MAX_BYTES ) ] ,
            'a largest file of zero'  => [ [ ...$posters , MediaConfig::MAX_BYTES => 0 ] ] ,
            'a negative largest file' => [ [ ...$posters , MediaConfig::MAX_BYTES => -1 ] ] ,
            'a largest file as text'  => [ [ ...$posters , MediaConfig::MAX_BYTES => '10M' ] ] ,
            'public as text'          => [ [ ...$posters , MediaConfig::PUBLIC => 'yes' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $definition
     */
    #[DataProvider( 'unreadableBlocks' )]
    public function testAnUnreadableBlockIsRefused( array $definition ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        Catalogue::fromArray( $definition ) ;
    }

    public function testTheRefusalNamesTheCatalogue() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( '"posters"' ) ;

        Catalogue::fromArray( [ ...self::posters() , MediaConfig::MAX_BYTES => 0 ] ) ;
    }
}
