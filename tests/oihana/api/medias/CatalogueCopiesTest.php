<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaCopies ;
use oihana\files\enums\ImageFit ;
use oihana\files\enums\ImageFormat ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * The copies of a catalogue : its sizes, their moment, their formats and their quality.
 */
#[CoversClass( Catalogue::class )]
final class CatalogueCopiesTest extends TestCase
{
    /**
     * A block of the configuration of a catalogue of images.
     *
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private static function images( array $more = [] ) :array
    {
        return [ MediaConfig::KEY => 'products' , MediaConfig::MIME_TYPES => [ 'image/*' ] , MediaConfig::MAX_BYTES => 1024 , MediaConfig::MAX_PIXELS => 1000 , ...$more ] ;
    }

    public function testACatalogueWithoutSizesMakesNoCopy() :void
    {
        $catalogue = Catalogue::fromArray( self::images() ) ;

        $this->assertSame( [] , $catalogue->sizes ) ;
        $this->assertSame( MediaCopies::DEMAND , $catalogue->copies ) ;
        $this->assertSame( [ ImageFormat::WEBP ] , $catalogue->formats ) ;
        $this->assertSame( 80 , $catalogue->quality ) ;
        $this->assertFalse( $catalogue->hasCopies() ) ;
        $this->assertNull( $catalogue->size( 'thumb' ) ) ;
    }

    public function testTheCopiesAreReadFromTheConfiguration() :void
    {
        $catalogue = Catalogue::fromArray( self::images
        ([
            MediaConfig::SIZES   =>
            [
                [ MediaConfig::NAME => 'thumb'  , MediaConfig::WIDTH => 160 , MediaConfig::HEIGHT => 160 , MediaConfig::FIT => ImageFit::COVER ] ,
                [ MediaConfig::NAME => 'medium' , MediaConfig::WIDTH => 640 ] ,
            ] ,
            MediaConfig::COPIES  => MediaCopies::UPLOAD ,
            MediaConfig::FORMATS => [ ImageFormat::WEBP , ImageFormat::JPEG ] ,
            MediaConfig::QUALITY => 82 ,
        ]) ) ;

        $this->assertEquals( [ new MediaSize( 'thumb' , 160 , 160 , ImageFit::COVER ) , new MediaSize( 'medium' , 640 ) ] , $catalogue->sizes ) ;
        $this->assertSame( MediaCopies::UPLOAD , $catalogue->copies ) ;
        $this->assertSame( [ ImageFormat::WEBP , ImageFormat::JPEG ] , $catalogue->formats ) ;
        $this->assertSame( 82 , $catalogue->quality ) ;
        $this->assertTrue( $catalogue->hasCopies() ) ;
        $this->assertEquals( new MediaSize( 'medium' , 640 ) , $catalogue->size( 'medium' ) ) ;
        $this->assertNull( $catalogue->size( 'huge' ) ) ;
    }

    public function testNoneKeepsTheSizesAndMakesNoCopy() :void
    {
        $catalogue = Catalogue::fromArray( self::images( [ MediaConfig::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 160 ] ] , MediaConfig::COPIES => MediaCopies::NONE ] ) ) ;

        $this->assertCount( 1 , $catalogue->sizes ) ;
        $this->assertFalse( $catalogue->hasCopies() ) ;
    }

    public function testACatalogueThatTakesNoImageMakesCopiesOfThePicturesKeptWithItsMedia() :void
    {
        $sizes = [ MediaConfig::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 160 ] ] ] ;

        foreach ( [ 'application/pdf' , 'image/svg+xml' ] as $mimeType )
        {
            $catalogue = Catalogue::fromArray( [ ...self::images( $sizes ) , MediaConfig::MIME_TYPES => [ $mimeType ] ] ) ;

            $this->assertTrue( $catalogue->hasCopies() , $mimeType ) ;
            $this->assertFalse( $catalogue->takesImages() , $mimeType ) ;
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadableCopies() :array
    {
        $thumb = [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 160 ] ;

        return
        [
            'sizes not a list'           => [ self::images( [ MediaConfig::SIZES => [ 'thumb' => $thumb ] ] ) ] ,
            'a size not a table'         => [ self::images( [ MediaConfig::SIZES => [ 'thumb' ] ] ) ] ,
            'a size declared twice'      => [ self::images( [ MediaConfig::SIZES => [ $thumb , $thumb ] ] ) ] ,
            'an unreadable size'         => [ self::images( [ MediaConfig::SIZES => [ [ MediaConfig::NAME => 'thumb' ] ] ] ) ] ,
            'an unknown moment'          => [ self::images( [ MediaConfig::COPIES => 'weekly' ] ) ] ,
            'a moment not a string'      => [ self::images( [ MediaConfig::COPIES => true ] ) ] ,
            'no format'                  => [ self::images( [ MediaConfig::FORMATS => [] ] ) ] ,
            'a format twice'             => [ self::images( [ MediaConfig::FORMATS => [ ImageFormat::WEBP , ImageFormat::WEBP ] ] ) ] ,
            'a format it cannot make'    => [ self::images( [ MediaConfig::FORMATS => [ ImageFormat::GIF ] ] ) ] ,
            'formats not a list'         => [ self::images( [ MediaConfig::FORMATS => ImageFormat::WEBP ] ) ] ,
            'a quality of zero'          => [ self::images( [ MediaConfig::QUALITY => 0 ] ) ] ,
            'a quality above 100'        => [ self::images( [ MediaConfig::QUALITY => 101 ] ) ] ,
            'a quality as text'          => [ self::images( [ MediaConfig::QUALITY => '80' ] ) ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $definition
     */
    #[DataProvider( 'unreadableCopies' )]
    public function testUnreadableCopiesAreRefused( array $definition ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        Catalogue::fromArray( $definition ) ;
    }
}
