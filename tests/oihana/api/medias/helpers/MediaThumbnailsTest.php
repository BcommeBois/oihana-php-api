<?php

namespace tests\oihana\api\medias\helpers ;

use stdClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\files\enums\FileMimeType ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\ImageObject ;
use xyz\oihana\schema\medias\PdfObject ;

use function oihana\api\medias\helpers\mediaCopyVersion ;
use function oihana\api\medias\helpers\mediaThumbnails ;

/**
 * The copies of the media records : a hosted image of a catalogue that makes copies gets them, anything else is left
 * as it is.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaThumbnails' )]
final class MediaThumbnailsTest extends TestCase
{
    private const string PUBLIC_URL = 'https://api.example.org/files' ;

    private static function catalogues() :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'photos'  , 'Photos'  , [ 'image/*' ] , 1024 , maxPixels : 1000 , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ,
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
            new Catalogue( 'gallery' , 'Gallery' , [ 'image/*' ] , 1024 , public : true , maxPixels : 1000 , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 1024 , public : true ) ,
            new Catalogue( 'files'   , 'Files'   , [ 'application/pdf' ] , 1024 , public : true , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ,
        ]) ;
    }

    /**
     * A PDF with the picture of its first page.
     *
     * @return array<string, mixed>
     */
    private static function sheet( string $catalogue = 'files' ) :array
    {
        return
        [
            '_key'           => '7' ,
            'contentUrl'     => 'https://api.example.org/medias/7/content' ,
            'catalogue'      => $catalogue ,
            'nature'         => 'hosted' ,
            'encodingFormat' => 'application/pdf' ,
            'sha256'         => str_repeat( 'a1' , 32 ) ,
            'companions'     => [ [ 'role' => 'thumbnail' , 'sha256' => str_repeat( 'b2' , 32 ) , 'encodingFormat' => 'image/webp' , 'width' => 905 , 'height' => 1280 ] ] ,
        ] ;
    }

    private static function image( string $catalogue = 'photos' , string $nature = 'hosted' , string $mimeType = 'image/jpeg' ) :stdClass
    {
        return (object)
        [
            'contentUrl'     => 'https://api.example.org/medias/42/content' ,
            'catalogue'      => $catalogue ,
            'nature'         => $nature ,
            'encodingFormat' => $mimeType ,
            'width'          => 640 ,
            'height'         => 480 ,
        ] ;
    }

    public function testOneRecordGetsItsCopies() :void
    {
        $media = self::image() ;

        mediaThumbnails( self::catalogues() , $media ) ;

        $this->assertSame( [ [ 'name' => 'thumb' , 'width' => 160 , 'height' => 120 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=thumb' ] ] , $media->thumbnail ?? null ) ;
    }

    public function testTheHashOfTheOriginalGivesEachCopyItsVersion() :void
    {
        $sha256 = str_repeat( 'a1' , 32 ) ;
        $media  = self::image() ;

        $media->sha256 = $sha256 ;

        mediaThumbnails( self::catalogues() , $media ) ;

        $version = mediaCopyVersion( $sha256 , self::catalogues()->get( 'photos' ) , new MediaSize( 'thumb' , 160 , 160 ) ) ;

        $this->assertSame( 'https://api.example.org/medias/42/content?size=thumb&v=' . $version , $media->thumbnail[ 0 ][ 'contentUrl' ] ?? null ) ;
    }

    public function testEveryRecordOfAListGetsItsCopies() :void
    {
        $list = [ self::image() , self::image() ] ;

        mediaThumbnails( self::catalogues() , $list ) ;

        $this->assertCount( 1 , (array) ( $list[ 0 ]->thumbnail ?? [] ) ) ;
        $this->assertCount( 1 , (array) ( $list[ 1 ]->thumbnail ?? [] ) ) ;
    }

    public function testAnythingElseIsLeftAsItIs() :void
    {
        $list = [ self::image( 'posters' ) , self::image( nature : 'remote' ) , self::image( mimeType : 'image/svg+xml' ) , self::image( 'unknown' ) ] ;

        $nothing = null ;
        $word    = 'photos' ;

        mediaThumbnails( self::catalogues() , $list ) ;
        mediaThumbnails( self::catalogues() , $nothing ) ;
        mediaThumbnails( self::catalogues() , $word ) ;

        foreach ( $list as $media )
        {
            $this->assertObjectNotHasProperty( 'thumbnail' , $media ) ;
        }

        $this->assertNull( $nothing ) ;
        $this->assertSame( 'photos' , $word ) ;
    }

    public function testAMediaOfItsClassGetsItsCopiesOrItsPublicAddress() :void
    {
        $image = new ImageObject( (array) self::image() ) ;
        $plain = new ImageObject( (array) self::image( 'posters' ) ) ;
        $sheet = new PdfObject( [ '_key' => '7' , 'catalogue' => 'sheets' , 'nature' => 'hosted' , 'encodingFormat' => 'application/pdf' , 'contentUrl' => 'https://api.example.org/medias/7/content' , 'datePublished' => '2026-01-02T10:00:00+00:00' ] ) ;
        $list  = [ $image , $plain , $sheet ] ;

        mediaThumbnails( self::catalogues() , $list , self::PUBLIC_URL ) ;

        $this->assertSame( [ [ 'name' => 'thumb' , 'width' => 160 , 'height' => 120 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=thumb' ] ] , $image->jsonSerialize()[ 'thumbnail' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'thumbnail' , $plain->jsonSerialize() , 'a catalogue that makes no copy' ) ;
        $this->assertSame( self::PUBLIC_URL . '/7' , $sheet->contentUrl ) ;
    }

    public function testARecordGivenAsAnArrayGetsItsCopies() :void
    {
        $media = (array) self::image() ;

        mediaThumbnails( self::catalogues() , $media ) ;

        $this->assertSame( [ [ 'name' => 'thumb' , 'width' => 160 , 'height' => 120 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=thumb' ] ] , $media[ 'thumbnail' ] ?? null ) ;
    }

    public function testEveryArrayOfAListGetsItsCopies() :void
    {
        $list = [ (array) self::image() , (array) self::image( 'posters' ) , (array) self::image() ] ;

        mediaThumbnails( self::catalogues() , $list ) ;

        $this->assertCount( 1 , $list[ 0 ][ 'thumbnail' ] ?? [] ) ;
        $this->assertArrayNotHasKey( 'thumbnail' , $list[ 1 ] ) ;
        $this->assertCount( 1 , $list[ 2 ][ 'thumbnail' ] ?? [] ) ;
    }

    public function testAListMayMixObjectsAndArrays() :void
    {
        $list = [ self::image() , (array) self::image() ] ;

        mediaThumbnails( self::catalogues() , $list ) ;

        $this->assertCount( 1 , (array) ( $list[ 0 ]->thumbnail ?? [] ) ) ;
        $this->assertCount( 1 , $list[ 1 ][ 'thumbnail' ] ?? [] ) ;
    }

    /**
     * What is served of a record, whatever its shape.
     *
     * @param array<string, mixed>|object $media
     *
     * @return array<mixed>
     */
    private static function servedOf( array|object $media ) :array
    {
        mediaThumbnails( self::catalogues() , $media , self::PUBLIC_URL ) ;

        $served = json_decode( (string) json_encode( $media ) , true ) ;

        self::assertIsArray( $served ) ;

        return $served ;
    }

    public function testADocumentGetsTheCopiesOfThePictureKeptWithIt() :void
    {
        $catalogue = self::catalogues()->get( 'files' ) ;

        $this->assertNotNull( $catalogue ) ;

        $version = mediaCopyVersion( str_repeat( 'b2' , 32 ) , $catalogue , new MediaSize( 'thumb' , 160 , 160 ) ) ;
        $copies  = [ [ 'name' => 'thumb' , 'width' => 113 , 'height' => 160 , 'contentUrl' => 'https://api.example.org/medias/7/content?size=thumb&v=' . $version ] ] ;

        foreach ( [ self::sheet() , (object) self::sheet() , new PdfObject( self::sheet() ) ] as $media )
        {
            $this->assertSame( $copies , self::servedOf( $media )[ 'thumbnail' ] ?? null ) ;
        }
    }

    public function testAMediaOfAnotherSiteGetsTheCopiesOfItsPictureAndNoAddressOfAFile() :void
    {
        $film = [ ...self::sheet() , 'nature' => 'embedded' , 'datePublished' => '2026-01-02T10:00:00+00:00' ] ;

        unset( $film[ 'encodingFormat' ] , $film[ 'sha256' ] ) ;

        foreach ( [ $film , (object) $film ] as $media )
        {
            $served = self::servedOf( $media ) ;
            $copy   = array_column( (array) ( $served[ 'thumbnail' ] ?? [] ) , 'contentUrl' )[ 0 ] ?? null ;

            $this->assertIsString( $copy ) ;
            $this->assertStringStartsWith( 'https://api.example.org/medias/7/content?size=thumb&v=' , $copy , 'never public' ) ;
            $this->assertArrayNotHasKey( 'contentUrl' , $served ) ;
        }

        $film[ 'companions' ] = [] ;

        $served = self::servedOf( $film ) ;

        $this->assertArrayNotHasKey( 'thumbnail'  , $served ) ;
        $this->assertArrayNotHasKey( 'contentUrl' , $served ) ;
    }

    public function testAVideoGetsItsSubtitlesWithOrWithoutSizes() :void
    {
        $video = static fn( string $catalogue , string $nature = MediaNature::HOSTED ) :array =>
        [
            ...self::sheet( $catalogue ) ,
            Schema::ENCODING_FORMAT => FileMimeType::MP4 ,
            MediaProp::NATURE       => $nature ,
            MediaProp::COMPANIONS   => [ new MediaCompanion( MediaCompanionRole::SUBTITLE , str_repeat( 'c3' , 32 ) , FileMimeType::VTT , inLanguage : 'fr' , name : 'Français' )->toArray() ] ,
        ] ;

        $address = 'https://api.example.org/medias/7/content?subtitle=fr&v=' . str_repeat( 'c3' , 8 ) ;

        foreach ( [ 'sheets' , 'files' ] as $catalogue )
        {
            $array  = $video( $catalogue ) ;
            $object = (object) $array ;

            mediaThumbnails( self::catalogues() , $array ) ;
            mediaThumbnails( self::catalogues() , $object ) ;

            foreach ( [ $array , get_object_vars( $object ) ] as $media )
            {
                $this->assertSame( [ $address ] , array_column( (array) ( $media[ MediaProp::SUBTITLES ] ?? [] ) , Schema::CONTENT_URL ) ) ;
                $this->assertArrayNotHasKey( MediaProp::COMPANIONS , $media ) ;
            }
        }

        $embedded = $video( 'files' , MediaNature::EMBEDDED ) ;

        mediaThumbnails( self::catalogues() , $embedded ) ;

        $this->assertArrayNotHasKey( MediaProp::SUBTITLES , $embedded ) ;
    }

    public function testTheSubtitlesOfAPublishedVideoAreReadAtItsPublicAddress() :void
    {
        $video =
        [
            ...self::sheet( 'sheets' ) ,
            Schema::ENCODING_FORMAT => FileMimeType::MP4 ,
            MediaProp::COMPANIONS   => [ new MediaCompanion( MediaCompanionRole::SUBTITLE , str_repeat( 'c3' , 32 ) , FileMimeType::VTT , inLanguage : 'fr' , name : 'Français' )->toArray() ] ,
        ] ;

        $query     = '?subtitle=fr&v=' . str_repeat( 'c3' , 8 ) ;
        $addresses = static fn( array $media ) :array => array_column( (array) ( self::servedOf( $media )[ MediaProp::SUBTITLES ] ?? [] ) , Schema::CONTENT_URL ) ;

        $this->assertSame( [ self::PUBLIC_URL . '/7' . $query ] , $addresses( [ ...$video , Schema::DATE_PUBLISHED => '2026-01-02T10:00:00Z' ] ) ) ;
        $this->assertSame( [ 'https://api.example.org/medias/7/content' . $query ] , $addresses( $video ) , 'a video that is not published' ) ;
    }

    public function testAMediaWithoutSubtitlesHasNoSuchField() :void
    {
        $media = self::sheet() ;

        mediaThumbnails( self::catalogues() , $media ) ;

        $this->assertArrayNotHasKey( MediaProp::SUBTITLES , $media ) ;
    }

    public function testAPublishedDocumentGetsPublicCopiesAndItsPublicAddress() :void
    {
        $served = self::servedOf( [ ...self::sheet() , 'datePublished' => '2026-01-02T10:00:00+00:00' ] ) ;
        $copy   = array_column( (array) ( $served[ 'thumbnail' ] ?? [] ) , 'contentUrl' )[ 0 ] ?? null ;

        $this->assertSame( self::PUBLIC_URL . '/7' , $served[ 'contentUrl' ] ?? null ) ;
        $this->assertIsString( $copy ) ;
        $this->assertStringStartsWith( self::PUBLIC_URL . '/7?size=thumb&v=' , $copy ) ;
    }

    public function testTheFilesKeptWithAMediaAreNeverServed() :void
    {
        $medias = [ self::sheet() , self::sheet( 'sheets' ) , self::sheet( 'unknown' ) , [ ...self::sheet() , 'nature' => 'remote' ] , (object) self::sheet( 'sheets' ) , new PdfObject( self::sheet() ) ] ;

        foreach ( $medias as $media )
        {
            $this->assertArrayNotHasKey( 'companions' , self::servedOf( $media ) ) ;
        }

        $list = [ self::sheet() , (object) self::sheet( 'sheets' ) ] ;

        mediaThumbnails( self::catalogues() , $list ) ;

        $this->assertStringNotContainsString( 'companions' , (string) json_encode( $list ) , 'in a list too' ) ;
    }

    public function testAnEmptyListIsLeftEmpty() :void
    {
        $list = [] ;

        mediaThumbnails( self::catalogues() , $list ) ;

        $this->assertSame( [] , $list ) ;
    }

    public function testAPublishedImageOfAPublicCatalogueGetsPublicCopiesAndKeepsItsOriginal() :void
    {
        $media = self::image( 'gallery' ) ;

        $media->_key          = '42' ;
        $media->datePublished = '2026-01-02T10:00:00+00:00' ;

        mediaThumbnails( self::catalogues() , $media , self::PUBLIC_URL ) ;

        $this->assertSame( 'https://api.example.org/medias/42/content' , $media->contentUrl ) ;
        $this->assertSame( self::PUBLIC_URL . '/42?size=thumb' , $media->thumbnail[ 0 ][ 'contentUrl' ] ?? null ) ;
    }

    public function testAPublishedDocumentOfAPublicCatalogueGetsItsPublicAddress() :void
    {
        $media = [ '_key' => '7' , 'catalogue' => 'sheets' , 'nature' => 'hosted' , 'encodingFormat' => 'application/pdf' , 'contentUrl' => 'https://api.example.org/medias/7/content' , 'datePublished' => '2026-01-02T10:00:00+00:00' ] ;

        mediaThumbnails( self::catalogues() , $media , self::PUBLIC_URL ) ;

        $this->assertSame( self::PUBLIC_URL . '/7' , $media[ 'contentUrl' ] ) ;
        $this->assertArrayNotHasKey( 'thumbnail' , $media ) ;
    }

    public function testAMediaThatIsNotPublicKeepsItsAddressesWithAToken() :void
    {
        $unpublished = self::image( 'gallery' ) ;
        $private     = self::image() ;
        $withoutUrl  = self::image( 'gallery' ) ;

        $unpublished->_key = $private->_key = $withoutUrl->_key = '42' ;

        $private->datePublished = $withoutUrl->datePublished = '2026-01-02T10:00:00+00:00' ;

        mediaThumbnails( self::catalogues() , $unpublished , self::PUBLIC_URL ) ;
        mediaThumbnails( self::catalogues() , $private     , self::PUBLIC_URL ) ;
        mediaThumbnails( self::catalogues() , $withoutUrl ) ;

        foreach ( [ $unpublished , $private , $withoutUrl ] as $media )
        {
            $this->assertSame( 'https://api.example.org/medias/42/content?size=thumb' , $media->thumbnail[ 0 ][ 'contentUrl' ] ?? null ) ;
        }
    }
}
