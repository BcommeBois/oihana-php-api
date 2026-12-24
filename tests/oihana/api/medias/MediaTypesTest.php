<?php

namespace tests\oihana\api\medias ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaFamily ;
use oihana\api\medias\enums\MediaTypeField ;
use oihana\api\medias\MediaType ;
use oihana\api\medias\MediaTypes ;

use function oihana\files\normalizeMimeType ;

final class MediaTypesTest extends TestCase
{
    /**
     * The formats of an ImageMagick that reads the usual images, but no HEIC.
     */
    private const array FORMATS = [ 'AVIF' , 'BMP' , 'GIF' , 'JPEG' , 'JPG' , 'PNG' , 'TIFF' , 'WEBP' ] ;

    /**
     * @param list<MediaType> $types
     *
     * @return list<string>
     */
    private static function names( array $types ) :array
    {
        return array_map( static fn( MediaType $type ) :string => $type->mimeType , $types ) ;
    }

    public function testTheRepertoireNeverHoldsADeniedType() :void
    {
        $denied = array_map( normalizeMimeType( ... ) , MediaTypes::DENIED ) ;

        $this->assertSame( [] , array_values( array_intersect( array_keys( MediaTypes::REPERTOIRE ) , $denied ) ) ) ;
    }

    public function testEveryTypeOfTheRepertoireHasItsFamilyAndItsExtensions() :void
    {
        foreach ( new MediaTypes( formats : [] )->all() as $type )
        {
            $this->assertContains( $type->family , MediaFamily::ORDER , $type->mimeType ) ;
            $this->assertNotSame( [] , $type->extensions , $type->mimeType ) ;
            $this->assertSame( array_filter( $type->extensions , static fn( string $extension ) :bool => !str_starts_with( $extension , '.' ) ) , $type->extensions , 'without their dot' ) ;
        }
    }

    public function testATypeKnowsItsExtensionsAndItsPixels() :void
    {
        $types = new MediaTypes( formats : [] ) ;
        $all   = array_combine( self::names( $types->all() ) , $types->all() ) ;

        $this->assertSame( [ 'jpeg' , 'jpg' ] , $all[ 'image/jpeg' ]->extensions ) ;
        $this->assertTrue( $all[ 'image/jpeg' ]->pixels ) ;
        $this->assertFalse( $all[ 'image/svg+xml' ]->pixels , 'an SVG is drawn' ) ;
        $this->assertFalse( $all[ 'application/pdf' ]->pixels ) ;
        $this->assertSame( MediaFamily::DOCUMENT , $all[ 'application/pdf' ]->family ) ;
    }

    public function testTheTypesComeByFamilyThenByType() :void
    {
        $families = array_map( static fn( MediaType $type ) :string => $type->family , new MediaTypes( formats : [] )->all() ) ;

        $this->assertSame( MediaFamily::ORDER , array_values( array_unique( $families ) ) ) ;
        $this->assertSame( 'image/avif' , new MediaTypes( formats : [] )->all()[ 0 ]->mimeType ) ;
    }

    public function testTheTextsAreTypesOfTheListOfTheFamilyOfTheDocuments() :void
    {
        $types = new MediaTypes( formats : [] ) ;

        foreach ( MediaTypes::TEXTS as $mimeType )
        {
            $this->assertTrue( $types->admits( $mimeType ) , $mimeType ) ;
            $this->assertSame( MediaFamily::DOCUMENT , $types->familyOf( $mimeType ) , $mimeType ) ;
        }

        $this->assertTrue( $types->admits( 'text/rtf' ) , 'the name finfo gives an RTF' ) ;
    }

    public function testEveryTypeIsKeptWithoutConfiguration() :void
    {
        $types = MediaTypes::fromConfig( [] , [] ) ;

        $this->assertCount( count( MediaTypes::REPERTOIRE ) , $types->all() ) ;
        $this->assertSame( [] , $types->issues ) ;
        $this->assertTrue( $types->admits( 'audio/mpeg' ) ) ;
        $this->assertTrue( $types->admits( 'audio/x-wav' ) , 'an alias finfo reports' ) ;
        $this->assertFalse( $types->admits( 'text/html' ) ) ;
    }

    public function testTheFilesOfAppleAreTakenUnderTheNameOfTheirFormat() :void
    {
        $types = new MediaTypes( formats : [] ) ;

        $this->assertTrue( $types->admits( 'audio/x-m4a' ) , 'the name finfo gives an M4A' ) ;
        $this->assertTrue( $types->admits( 'video/x-m4v' ) , 'the name finfo gives an M4V' ) ;
        $this->assertSame( MediaFamily::AUDIO , $types->familyOf( 'audio/x-m4a' ) ) ;
        $this->assertSame( MediaFamily::VIDEO , $types->familyOf( 'video/x-m4v' ) ) ;
    }

    public function testASoundAndAFilmInAWebmAreTwoTypesWithOneExtension() :void
    {
        $known = array_column( new MediaTypes( formats : [] )->all() , null , 'mimeType' ) ;

        $this->assertSame( [ MediaFamily::AUDIO , [ 'webm' ] ] , [ $known[ 'audio/webm' ]->family , $known[ 'audio/webm' ]->extensions ] ) ;
        $this->assertSame( [ MediaFamily::VIDEO , [ 'webm' ] ] , [ $known[ 'video/webm' ]->family , $known[ 'video/webm' ]->extensions ] ) ;
    }

    public function testTheInstanceNarrowsByTypeAndByWildcard() :void
    {
        $types = MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'image/*' , 'Application/PDF' ] ] , [] ) ;

        $this->assertTrue( $types->admits( 'image/webp' ) ) ;
        $this->assertTrue( $types->admits( 'image/jpeg' ) ) ;
        $this->assertFalse( $types->admits( 'image/svg+xml' ) , 'a wildcard never takes SVG' ) ;
        $this->assertTrue( $types->admits( 'application/pdf' ) ) ;
        $this->assertFalse( $types->admits( 'audio/mpeg' ) ) ;
        $this->assertSame( [ 'audio/mpeg' ] , $types->unknown( [ 'audio/mpeg' , 'image/*' ] ) ) ;
        $this->assertSame( [ 'audio/*' ] , $types->unknown( [ 'audio/*' ] ) , 'a wildcard that covers nothing kept' ) ;
        $this->assertCount( count( MediaTypes::REPERTOIRE ) , $types->known() , 'the console still sees them all' ) ;
    }

    public function testTheInstanceNeverAddsByNarrowing() :void
    {
        $types = MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'text/html' , 'image/png' , 'application/*' , 42 ] ] , [] ) ;

        $this->assertSame( [ 'image/png' ] , self::names( $types->all() ) ) ;
        $this->assertCount( 3 , $types->issues ) ;
        $this->assertStringContainsString( '"text/html"' , $types->issues[ 0 ] ) ;
    }

    public function testTypesThatAreNotAListKeepEveryType() :void
    {
        $types = MediaTypes::fromConfig( [ MediaConfig::TYPES => 'image/*' ] , [] ) ;

        $this->assertCount( count( MediaTypes::REPERTOIRE ) , $types->all() ) ;
        $this->assertCount( 1 , $types->issues ) ;
    }

    public function testAnExtraTypeIsAdded() :void
    {
        $types = MediaTypes::fromConfig
        ([
            MediaConfig::EXTRA_TYPES =>
            [
                [ MediaTypeField::MIME_TYPE => 'Image/VND.DWG' , MediaTypeField::FAMILY => MediaFamily::DOCUMENT , MediaTypeField::EXTENSIONS => [ '.DWG' ] ] ,
            ] ,
        ] , [] ) ;

        $this->assertSame( [] , $types->issues ) ;
        $this->assertTrue( $types->admits( 'image/vnd.dwg' ) ) ;
        $this->assertContains( 'image/vnd.dwg' , $types->covers( 'image/*' ) , 'a wildcard covers by the type, not by the family' ) ;

        $dwg = array_values( array_filter( $types->all() , static fn( MediaType $type ) :bool => $type->mimeType === 'image/vnd.dwg' ) )[ 0 ] ;

        $this->assertSame( MediaFamily::DOCUMENT , $dwg->family ) ;
        $this->assertSame( [ 'dwg' ] , $dwg->extensions ) ;
    }

    public function testTheFamilyOfATypeIsTheOneOfTheListElseTheOneOfItsWildcard() :void
    {
        $types = MediaTypes::fromConfig
        ([
            MediaConfig::TYPES       => [ 'image/*' ] ,
            MediaConfig::EXTRA_TYPES =>
            [
                [ MediaTypeField::MIME_TYPE => 'image/vnd.dwg' , MediaTypeField::FAMILY => MediaFamily::DOCUMENT , MediaTypeField::EXTENSIONS => [ 'dwg' ] ] ,
            ] ,
        ] , [] ) ;

        $this->assertSame( MediaFamily::IMAGE    , $types->familyOf( 'image/svg+xml'   ) ) ;
        $this->assertSame( MediaFamily::DOCUMENT , $types->familyOf( 'image/vnd.dwg'   ) , 'the family it is declared with' ) ;
        $this->assertSame( MediaFamily::DOCUMENT , $types->familyOf( 'Application/PDF' ) , 'known, though this instance takes images only' ) ;
        $this->assertSame( MediaFamily::AUDIO    , $types->familyOf( 'audio/x-example' ) , 'a type of a media sent before the list lost it' ) ;
        $this->assertNull( $types->familyOf( 'model/gltf+json' ) ) ;
        $this->assertNull( $types->familyOf( '' ) ) ;
    }

    public function testAnInstanceNarrowsItsExtraTypesToo() :void
    {
        $extra = [ [ MediaTypeField::MIME_TYPE => 'application/vnd.dxf' , MediaTypeField::FAMILY => MediaFamily::DOCUMENT , MediaTypeField::EXTENSIONS => [ 'dxf' ] ] ] ;

        $kept  = MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'application/vnd.dxf' ] , MediaConfig::EXTRA_TYPES => $extra ] , [] ) ;
        $other = MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'application/pdf' ] , MediaConfig::EXTRA_TYPES => $extra ] , [] ) ;

        $this->assertSame( [ 'application/vnd.dxf' ] , self::names( $kept->all() ) ) ;
        $this->assertFalse( $other->admits( 'application/vnd.dxf' ) ) ;
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unreadableExtras() :array
    {
        $entry = [ MediaTypeField::MIME_TYPE => 'application/vnd.dxf' , MediaTypeField::FAMILY => MediaFamily::DOCUMENT , MediaTypeField::EXTENSIONS => [ 'dxf' ] ] ;

        return
        [
            'a page'                => [ [ [ ...$entry , MediaTypeField::MIME_TYPE => 'text/html' ] ] ] ,
            'a script as finfo reads it' => [ [ [ ...$entry , MediaTypeField::MIME_TYPE => 'text/x-shellscript' ] ] ] ,
            'a program'             => [ [ [ ...$entry , MediaTypeField::MIME_TYPE => 'application/x-pie-executable' ] ] ] ,
            'PHP'                   => [ [ [ ...$entry , MediaTypeField::MIME_TYPE => 'application/x-php' ] ] ] ,
            'a document with macros' => [ [ [ ...$entry , MediaTypeField::MIME_TYPE => 'application/vnd.ms-excel.sheet.macroEnabled.12' ] ] ] ,
            'a type known already'  => [ [ [ ...$entry , MediaTypeField::MIME_TYPE => 'application/pdf' ] ] ] ,
            'a wildcard'            => [ [ [ ...$entry , MediaTypeField::MIME_TYPE => 'application/*' ] ] ] ,
            'no type'               => [ [ [ MediaTypeField::FAMILY => MediaFamily::DOCUMENT , MediaTypeField::EXTENSIONS => [ 'dxf' ] ] ] ] ,
            'a family unknown'      => [ [ [ ...$entry , MediaTypeField::FAMILY => 'plans' ] ] ] ,
            'no extension'          => [ [ [ ...$entry , MediaTypeField::EXTENSIONS => [] ] ] ] ,
            'an extension unread'   => [ [ [ ...$entry , MediaTypeField::EXTENSIONS => [ 'd x f' ] ] ] ] ,
            'not a table'           => [ [ 'application/vnd.dxf' ] ] ,
            'not a list'            => [ [ 'dxf' => $entry ] ] ,
        ] ;
    }

    #[DataProvider( 'unreadableExtras' )]
    public function testAnExtraTypeThatCannotBeReadIsLeftOutAndSaid( mixed $extraTypes ) :void
    {
        $types = MediaTypes::fromConfig( [ MediaConfig::EXTRA_TYPES => $extraTypes ] , [] ) ;

        $this->assertCount( count( MediaTypes::REPERTOIRE ) , $types->all() ) ;
        $this->assertCount( 1 , $types->issues ) ;
    }

    public function testACatalogueNamesOnlyKnownTypesAndThreeWildcards() :void
    {
        $types = new MediaTypes( formats : [] ) ;

        $this->assertTrue( $types->knows( 'image/*' ) ) ;
        $this->assertTrue( $types->knows( 'audio/*' ) ) ;
        $this->assertTrue( $types->knows( 'video/*' ) ) ;
        $this->assertTrue( $types->knows( 'image/svg+xml' ) , 'named, SVG is taken' ) ;
        $this->assertSame( [ 'image/jepg' , 'application/*' , 'text/*' , 'text/html' ] , $types->unknown( [ 'image/jpeg' , 'image/jepg' , 'application/*' , 'text/*' , 'text/html' , 42 ] ) ) ;
    }

    public function testAWildcardCoversItsTypesButSvg() :void
    {
        $types = new MediaTypes( formats : [] ) ;

        $this->assertNotContains( 'image/svg+xml' , $types->covers( 'image/*' ) ) ;
        $this->assertContains( 'image/webp' , $types->covers( 'image/*' ) ) ;
        $this->assertSame( [ 'video/mp4' , 'video/quicktime' , 'video/webm' ] , $types->covers( 'video/*' ) ) ;
        $this->assertContains( 'audio/webm' , $types->covers( 'audio/*' ) , 'a sound in a WebM' ) ;
        $this->assertSame( [] , $types->covers( 'application/*' ) ) ;
        $this->assertSame( [ 'image/*' , 'audio/*' , 'video/*' ] , array_keys( $types->wildcards() ) ) ;
    }

    public function testTheServerReadsAnImageItsImageMagickOpens() :void
    {
        $types = new MediaTypes( formats : self::FORMATS ) ;

        $this->assertTrue( $types->readable( 'image/jpeg' ) ) ;
        $this->assertTrue( $types->readable( 'image/tiff' ) ) ;
        $this->assertFalse( $types->readable( 'image/heic' ) ) ;
        $this->assertFalse( $types->readable( 'image/heif' ) ) ;
        $this->assertTrue( $types->readable( 'application/pdf' ) , 'a type without pixels is not opened' ) ;
        $this->assertTrue( $types->readable( 'image/svg+xml' ) ) ;
        $this->assertFalse( $types->readable( 'text/html' ) , 'a type unknown' ) ;

        $heic = new MediaTypes( formats : [ 'HEIC' ] ) ;

        $this->assertTrue( $heic->readable( 'image/heic' ) ) ;
        $this->assertTrue( $heic->readable( 'image/heif' ) , 'read by the HEIC format of ImageMagick' ) ;
    }
}
