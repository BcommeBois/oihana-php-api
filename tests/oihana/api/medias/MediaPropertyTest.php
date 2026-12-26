<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaOnRemove ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\enums\MediaPropertyRefusal ;
use oihana\api\medias\exceptions\MediaPropertyRefusedException ;
use oihana\api\medias\MediaProperty ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaProperty} : a property of a type of resource, its rules, and what its catalogues allow.
 *
 * The catalogues of the test : `posters` takes every image and SVG, 2 MiB at most ; `sheets` takes PDF, 4 MiB at most.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaProperty::class )]
#[CoversClass( MediaPropertyRefusedException::class )]
final class MediaPropertyTest extends TestCase
{
    private static function catalogues() :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' , 'image/svg+xml' ] , 2097152 , maxPixels : 1000000 ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ]           , 4194304 ) ,
        ]) ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function property( array $fields = [] ) :MediaProperty
    {
        return MediaProperty::fromArray
        ([
            MediaPropertyField::RESOURCE   => 'shops' ,
            MediaPropertyField::NAME       => 'photos' ,
            MediaPropertyField::MAX        => 12 ,
            MediaPropertyField::CATALOGUES => [ 'posters' ] ,
            ...$fields ,
        ]) ;
    }

    private static function resources() :MediaResources
    {
        return new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) ;
    }

    public function testReadsAPropertyWithItsDefaults() :void
    {
        $property = MediaProperty::fromArray( [ MediaPropertyField::RESOURCE => 'shops' , MediaPropertyField::NAME => 'logo' , MediaPropertyField::CATALOGUES => [ 'posters' ] ] ) ;

        $this->assertSame( 'shops.logo' , $property->key() ) ;
        $this->assertSame( 1 , $property->max ) ;
        $this->assertFalse( $property->isList() ) ;
        $this->assertSame( [] , $property->mimeTypes ) ;
        $this->assertNull( $property->maxBytes ) ;
        $this->assertNull( $property->minWidth ) ;
        $this->assertNull( $property->minHeight ) ;
        $this->assertSame( [] , $property->photoData ) ;
        $this->assertTrue( $property->active ) ;
        $this->assertFalse( $property->required ) ;
        $this->assertSame( MediaOnRemove::KEEP , $property->onRemove , 'its media stay' ) ;
        $this->assertFalse( $property->system ) ;
    }

    public function testAPropertyOfMoreThanOneMediaIsAList() :void
    {
        $this->assertTrue( self::property()->isList() ) ;
    }

    public function testReadsADocumentAndLeavesItsOtherFieldsAside() :void
    {
        $property = MediaProperty::fromArray
        ((object)
        [
            '_key'                         => 'shops.photos' ,
            'created'                      => '2027-01-12T09:30:00+01:00' ,
            MediaPropertyField::RESOURCE   => 'shops' ,
            MediaPropertyField::NAME       => 'photos' ,
            MediaPropertyField::CATALOGUES => [ 'posters' ] ,
            MediaPropertyField::PHOTO_DATA => (object) [ 'location' => 'drop' ] ,
        ]) ;

        $this->assertSame( [ 'location' => 'drop' ] , $property->photoData ) ;
    }

    public function testWritesItsRules() :void
    {
        $this->assertSame
        (
            [
                'resource'   => 'shops' ,
                'name'       => 'photos' ,
                'max'        => 12 ,
                'catalogues' => [ 'posters' ] ,
                'mimeTypes'  => [ 'image/webp' ] ,
                'maxBytes'   => 1048576 ,
                'minWidth'   => 800 ,
                'minHeight'  => null ,
                'photoData'  => [ 'location' => 'drop' ] ,
                'active'     => false ,
                'required'   => true ,
                'onRemove'   => 'trash' ,
                'system'     => true ,
            ] ,
            self::property
            ([
                MediaPropertyField::MIME_TYPES => [ 'image/webp' ] ,
                MediaPropertyField::MAX_BYTES  => 1048576 ,
                MediaPropertyField::MIN_WIDTH  => 800 ,
                MediaPropertyField::PHOTO_DATA => [ 'location' => 'drop' ] ,
                MediaPropertyField::ACTIVE     => false ,
                MediaPropertyField::REQUIRED   => true ,
                MediaPropertyField::ON_REMOVE  => MediaOnRemove::TRASH ,
                MediaPropertyField::SYSTEM     => true ,
            ])->toArray()
        ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadableProperties() :array
    {
        return
        [
            'a text for system'        => [ [ MediaPropertyField::SYSTEM => 'yes' ] ] ,
            'an unknown onRemove'      => [ [ MediaPropertyField::ON_REMOVE => 'erase' ] ] ,
            'a number for onRemove'    => [ [ MediaPropertyField::ON_REMOVE => 1 ] ] ,
            'a text for required'      => [ [ MediaPropertyField::REQUIRED => 'yes' ] ] ,
            'no type'                  => [ [ MediaPropertyField::RESOURCE => null ] ] ,
            'a type in uppercase'      => [ [ MediaPropertyField::RESOURCE => 'Shops' ] ] ,
            'no name'                  => [ [ MediaPropertyField::NAME => null ] ] ,
            'a name with a dot'        => [ [ MediaPropertyField::NAME => 'photos.main' ] ] ,
            'a name in capitals'       => [ [ MediaPropertyField::NAME => 'Photos' ] ] ,
            'no media'                 => [ [ MediaPropertyField::MAX => 0 ] ] ,
            'a max as text'            => [ [ MediaPropertyField::MAX => '12' ] ] ,
            'no catalogue'             => [ [ MediaPropertyField::CATALOGUES => [] ] ] ,
            'catalogues as text'       => [ [ MediaPropertyField::CATALOGUES => 'posters' ] ] ,
            'a catalogue twice'        => [ [ MediaPropertyField::CATALOGUES => [ 'posters' , 'posters' ] ] ] ,
            'a type of file twice'     => [ [ MediaPropertyField::MIME_TYPES => [ 'image/webp' , 'image/webp' ] ] ] ,
            'an unreadable type'       => [ [ MediaPropertyField::MIME_TYPES => [ 'webp' ] ] ] ,
            'no byte'                  => [ [ MediaPropertyField::MAX_BYTES => 0 ] ] ,
            'a width as text'          => [ [ MediaPropertyField::MIN_WIDTH => '800' ] ] ,
            'a negative height'        => [ [ MediaPropertyField::MIN_HEIGHT => -1 ] ] ,
            'an unknown data'          => [ [ MediaPropertyField::PHOTO_DATA => [ 'weather' => 'drop' ] ] ] ,
            'an unknown rule'          => [ [ MediaPropertyField::PHOTO_DATA => [ 'location' => 'hide' ] ] ] ,
            'active as text'           => [ [ MediaPropertyField::ACTIVE => 'yes' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'unreadableProperties' )]
    public function testAnUnreadablePropertyIsRefused( array $fields ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        self::property( $fields ) ;
    }

    public function testAPropertyWithinItsCataloguesIsAccepted() :void
    {
        self::property
        ([
            MediaPropertyField::CATALOGUES => [ 'posters' , 'sheets' ] ,
            MediaPropertyField::MIME_TYPES => [ 'image/webp' , 'image/svg+xml' , 'application/pdf' , 'image/*' ] ,
            MediaPropertyField::MAX_BYTES  => 4194304 ,
            MediaPropertyField::MIN_WIDTH  => 800 ,
        ])->check( self::resources() , self::catalogues() ) ;

        $this->addToAssertionCount( 1 ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function propertiesAskingTooMuch() :array
    {
        return
        [
            'an undeclared type'           => [ [ MediaPropertyField::RESOURCE => 'customers' ] , 'receives no media' ] ,
            'an undeclared catalogue'      => [ [ MediaPropertyField::CATALOGUES => [ 'posters' , 'avatars' ] ] , 'not declared' ] ,
            'a type no catalogue takes'    => [ [ MediaPropertyField::MIME_TYPES => [ 'application/pdf' ] ] , 'none of its catalogues takes' ] ,
            'a wildcard no catalogue names' => [ [ MediaPropertyField::CATALOGUES => [ 'sheets' ] , MediaPropertyField::MIME_TYPES => [ 'application/*' ] ] , 'none of its catalogues takes' ] ,
            'larger files'                 => [ [ MediaPropertyField::MAX_BYTES => 2097153 ] , 'larger than its catalogues' ] ,
            'a smallest image without one' => [ [ MediaPropertyField::CATALOGUES => [ 'sheets' ] , MediaPropertyField::MIN_HEIGHT => 600 ] , 'none of its catalogues takes images' ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'propertiesAskingTooMuch' )]
    public function testAPropertyNeverAsksMoreThanItsCataloguesAllow( array $fields , string $reason ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( $reason ) ;

        self::property( $fields )->check( self::resources() , self::catalogues() ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: array<string, mixed>, 3: string}>
     */
    public static function refusals() :array
    {
        return
        [
            'an undeclared type' =>
            [
                [ MediaPropertyField::RESOURCE => 'customers' ] ,
                MediaPropertyRefusal::UNKNOWN_RESOURCE ,
                [ 'resource' => 'customers' ] ,
                'The property "customers.photos" names a type of resource that receives no media : "customers".' ,
            ] ,
            'every undeclared catalogue, not the first alone' =>
            [
                [ MediaPropertyField::CATALOGUES => [ 'logos' , 'posters' , 'badges' ] ] ,
                MediaPropertyRefusal::UNKNOWN_CATALOGUE ,
                [ 'catalogues' => [ 'logos' , 'badges' ] ] ,
                'The property "shops.photos" names a catalogue that is not declared : "logos", "badges".' ,
            ] ,
            'every type no catalogue takes, as a list' =>
            [
                [ MediaPropertyField::MIME_TYPES => [ 'image/png' , 'application/pdf' , 'text/csv' ] ] ,
                MediaPropertyRefusal::MIME_TYPES ,
                [ 'mimeTypes' => [ 'application/pdf' , 'text/csv' ] ] ,
                'The property "shops.photos" takes a type of file none of its catalogues takes : "application/pdf", "text/csv".' ,
            ] ,
            'larger files, with the largest its catalogues take' =>
            [
                [ MediaPropertyField::CATALOGUES => [ 'sheets' , 'posters' ] , MediaPropertyField::MAX_BYTES => 4194305 ] ,
                MediaPropertyRefusal::MAX_BYTES ,
                [ 'maxBytes' => 4194305 , 'limit' => 4194304 ] ,
                'The property "shops.photos" takes files of 4194305 bytes, larger than its catalogues take : 4194304.' ,
            ] ,
            'a smallest height alone, without images' =>
            [
                [ MediaPropertyField::CATALOGUES => [ 'sheets' ] , MediaPropertyField::MIN_HEIGHT => 600 ] ,
                MediaPropertyRefusal::IMAGES ,
                [ 'minHeight' => 600 ] ,
                'The property "shops.photos" sets a smallest image, but none of its catalogues takes images.' ,
            ] ,
            'a smallest width and height, without images' =>
            [
                [ MediaPropertyField::CATALOGUES => [ 'sheets' ] , MediaPropertyField::MIN_WIDTH => 800 , MediaPropertyField::MIN_HEIGHT => 600 ] ,
                MediaPropertyRefusal::IMAGES ,
                [ 'minWidth' => 800 , 'minHeight' => 600 ] ,
                'The property "shops.photos" sets a smallest image, but none of its catalogues takes images.' ,
            ] ,
            'the first rule broken alone' =>
            [
                [ MediaPropertyField::CATALOGUES => [ 'logos' ] , MediaPropertyField::MIME_TYPES => [ 'text/csv' ] , MediaPropertyField::MAX_BYTES => 99999999 ] ,
                MediaPropertyRefusal::UNKNOWN_CATALOGUE ,
                [ 'catalogues' => [ 'logos' ] ] ,
                'The property "shops.photos" names a catalogue that is not declared : "logos".' ,
            ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $details
     */
    #[DataProvider( 'refusals' )]
    public function testARefusalTellsItsReasonAndTheValuesAtFault( array $fields , string $reason , array $details , string $message ) :void
    {
        $property = self::property( $fields ) ;

        try
        {
            $property->check( self::resources() , self::catalogues() ) ;
            $this->fail( 'The property should be refused.' ) ;
        }
        catch ( MediaPropertyRefusedException $exception )
        {
            $this->assertSame( $reason          , $exception->reason       ) ;
            $this->assertSame( $property->key() , $exception->property     ) ;
            $this->assertSame( $details         , $exception->details      ) ;
            $this->assertSame( $message         , $exception->getMessage() ) ;
        }
    }

    public function testNarrowedLeavesOutWhatItsCataloguesNoLongerTake() :void
    {
        $property = self::property( [ MediaPropertyField::MIME_TYPES => [ 'image/png' , 'application/pdf' ] , MediaPropertyField::MAX_BYTES => 3000000 , MediaPropertyField::MIN_WIDTH => 100 ] ) ;
        $narrowed = $property->narrowed( self::catalogues() ) ;

        $this->assertNotNull( $narrowed ) ;
        $this->assertSame( [ 'image/png' ] , $narrowed->mimeTypes , 'the posters take no PDF' ) ;
        $this->assertSame( 2097152 , $narrowed->maxBytes ) ;
        $this->assertSame( 100 , $narrowed->minWidth ) ;
        $this->assertSame( 'shops.photos' , $narrowed->key() ) ;
    }

    public function testNarrowedLeavesOutTheSmallestImageWithoutACatalogueOfImages() :void
    {
        $narrowed = self::property( [ MediaPropertyField::CATALOGUES => [ 'sheets' ] , MediaPropertyField::MIN_HEIGHT => 50 ] )->narrowed( self::catalogues() ) ;

        $this->assertNull( $narrowed?->minHeight ) ;
        $this->assertSame( [] , $narrowed?->mimeTypes , 'no type given : those of its catalogues, as before' ) ;
    }

    public function testNarrowedIsNullWhenNoTypeWouldBeLeft() :void
    {
        $this->assertNull( self::property( [ MediaPropertyField::MIME_TYPES => [ 'application/pdf' ] ] )->narrowed( self::catalogues() ) ) ;
        $this->assertNull( self::property( [ MediaPropertyField::CATALOGUES => [ 'invoices' ] ] )->narrowed( self::catalogues() ) , 'no catalogue declared' ) ;
    }

    /**
     * The size of an image is measured ; that of a video is told by its sender, and gives it no right.
     */
    public function testOnlyTheSizeOfAnImageAnswersASmallestOne() :void
    {
        foreach ( [ MediaPropertyField::MIN_WIDTH , MediaPropertyField::MIN_HEIGHT ] as $limit )
        {
            $property = self::property( [ $limit => 800 ] ) ;

            $this->assertNull( $property->refusal( 'posters' , 'image/png' , 1024 , 800 , 800 ) , $limit ) ;
            $this->assertNotNull( $property->refusal( 'posters' , 'image/png' , 1024 , 799 , 799 ) , $limit ) ;
            $this->assertNotNull( $property->refusal( 'posters' , 'image/png' , 1024 ) , $limit ) ;
            $this->assertNotNull( $property->refusal( 'posters' , 'video/mp4' , 1024 , 9999 , 9999 ) , $limit ) ;
        }

        $this->assertNull( self::property()->refusal( 'posters' , 'video/mp4' , 1024 , 9999 , 9999 ) , 'no smallest size asked' ) ;
    }

    /**
     * Every reason is told, in the order the sentence of a refusal takes the first of them.
     */
    public function testTellsEveryReasonAndTheSentenceOfTheFirst() :void
    {
        $property = self::property( [ MediaPropertyField::MIME_TYPES => [ 'image/webp' ] , MediaPropertyField::MAX_BYTES => 1000 , MediaPropertyField::MIN_WIDTH => 800 , MediaPropertyField::MIN_HEIGHT => 600 ] ) ;

        $refused =
        [
            'not one of'         => [ 'sheets'  , 'image/png'  , 1001 , 799 , 599 ] ,
            'does not take'      => [ 'posters' , 'image/png'  , 1001 , 799 , 599 ] ,
            '1000 bytes'         => [ 'posters' , 'image/webp' , 1001 , 799 , 599 ] ,
            '800 pixels wide'    => [ 'posters' , 'image/webp' , 1000 , 799 , 599 ] ,
            '600 pixels high'    => [ 'posters' , 'image/webp' , 1000 , 800 , 599 ] ,
        ] ;
        $reasons = [ 'catalogue' , 'mimeType' , 'maxBytes' , 'minWidth' , 'minHeight' ] ;

        foreach ( $refused as $sentence => $media )
        {
            $this->assertSame( $reasons , $property->reasons( ...$media ) ) ;
            $this->assertStringContainsString( $sentence , (string) $property->refusal( ...$media ) ) ;

            array_shift( $reasons ) ;
        }

        $this->assertSame( [] , $property->reasons( 'posters' , 'image/webp' , 1000 , 800 , 600 ) ) ;
        $this->assertNull( $property->refusal( 'posters' , 'image/webp' , 1000 , 800 , 600 ) ) ;
    }

    /**
     * A smallest size keeps a blurred image out ; a SVG is never blurred. The other rules still hold for it.
     */
    public function testASvgHasNoSmallestSize() :void
    {
        $property = self::property( [ MediaPropertyField::MIN_WIDTH => 800 , MediaPropertyField::MIN_HEIGHT => 600 , MediaPropertyField::MAX_BYTES => 2048 ] ) ;

        $this->assertNull( $property->refusal( 'posters' , 'image/svg+xml' , 1024 , 24 , 24 ) ) ;
        $this->assertNull( $property->refusal( 'posters' , 'image/svg+xml' , 1024 ) , 'a SVG that tells no dimensions' ) ;

        $this->assertStringContainsString( '2048 bytes' , (string) $property->refusal( 'posters' , 'image/svg+xml' , 2049 , 24 , 24 ) ) ;
        $this->assertStringContainsString( 'not one of' , (string) $property->refusal( 'sheets'  , 'image/svg+xml' , 1024 , 24 , 24 ) ) ;

        $photos = self::property( [ MediaPropertyField::MIN_WIDTH => 800 , MediaPropertyField::MIME_TYPES => [ 'image/png' ] ] ) ;

        $this->assertStringContainsString( 'does not take the type' , (string) $photos->refusal( 'posters' , 'image/svg+xml' , 1024 , 24 , 24 ) ) ;
    }

    public function testNarrowedAPropertyKeepsWhatItSaysOfItsMedia() :void
    {
        $narrowed = self::property
        ([
            MediaPropertyField::REQUIRED  => true ,
            MediaPropertyField::ON_REMOVE => MediaOnRemove::PURGE ,
            MediaPropertyField::SYSTEM    => true ,
        ])->narrowed( self::catalogues() ) ;

        $this->assertTrue( $narrowed?->required ) ;
        $this->assertSame( MediaOnRemove::PURGE , $narrowed->onRemove ) ;
        $this->assertTrue( $narrowed->system ) ;
    }

    /**
     * A SVG is never taken by a wildcard, on either side.
     */
    public function testAcceptsFromACatalogueTheTypesBothTake() :void
    {
        $accepts = static fn( array $property , array $catalogue ) :array =>
            self::property( [ MediaPropertyField::MIME_TYPES => $property ] )->accepts( new Catalogue( 'posters' , 'Posters' , $catalogue , 2097152 , maxPixels : 1000000 ) ) ;

        $this->assertSame( [ 'image/*' , 'application/pdf' ] , $accepts( [] , [ 'image/*' , 'application/pdf' ] ) , 'no type given : those of the catalogue' ) ;
        $this->assertSame( [ 'image/webp' ] , $accepts( [ 'image/webp' , 'application/pdf' ] , [ 'image/*' ] ) ) ;
        $this->assertSame( [ 'image/webp' ] , $accepts( [ 'image/*' ] , [ 'image/webp' , 'image/svg+xml' ] ) ) ;
        $this->assertSame( [ 'image/*' ] , $accepts( [ 'image/*' ] , [ 'image/*' ] ) , 'a wildcard both name, once' ) ;
        $this->assertSame( [] , $accepts( [ 'application/pdf' ] , [ 'image/*' ] ) ) ;
        $this->assertSame( [] , $accepts( [ 'image/svg+xml' ] , [ 'image/*' ] ) ) ;
    }

    public function testASmallestImageAcceptsTheTypesOfImagesAlone() :void
    {
        $accepts = static fn( array $property , array $catalogue ) :array =>
            self::property( $property )->accepts( new Catalogue( 'posters' , 'Posters' , $catalogue , 2097152 , maxPixels : 1000000 ) ) ;

        $width  = [ MediaPropertyField::MIN_WIDTH  => 800 ] ;
        $height = [ MediaPropertyField::MIN_HEIGHT => 600 ] ;

        $this->assertSame( [ 'image/*' ]                      , $accepts( $width  , [ 'application/pdf' , 'image/*' ] ) ) ;
        $this->assertSame( [ 'image/webp' ]                   , $accepts( [ ...$height , MediaPropertyField::MIME_TYPES => [ 'application/pdf' , 'image/webp' ] ] , [ 'application/pdf' , 'image/*' ] ) ) ;
        $this->assertSame( [ 'image/webp' , 'image/svg+xml' ] , $accepts( $width  , [ 'image/webp' , 'image/svg+xml' ] ) , 'a SVG passes' ) ;
        $this->assertSame( []                                 , $accepts( $height , [ 'application/pdf' ] ) ) ;
    }

    public function testAsksImagesWhenItAsksForASmallestOne() :void
    {
        $this->assertFalse( self::property( [] )->asksImages() ) ;
        $this->assertTrue ( self::property( [ MediaPropertyField::MIN_WIDTH  => 800 ] )->asksImages() ) ;
        $this->assertTrue ( self::property( [ MediaPropertyField::MIN_HEIGHT => 600 ] )->asksImages() ) ;
    }

}
