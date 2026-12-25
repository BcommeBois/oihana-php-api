<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\embeds\Vimeo ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaSource ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaCatalogue ;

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
            MediaConfig::MAX_PIXELS => 40000000 ,
            MediaConfig::DUPLICATES => MediaDuplicates::REUSE ,
            MediaConfig::STORAGE    => 'disk' ,
            MediaConfig::PUBLIC     => true ,
            MediaConfig::TRASH_DAYS => 90 ,
        ] ;
    }

    public function testAdmitsTheTypesItsRulesTake() :void
    {
        $catalogue = Catalogue::fromArray( self::posters() ) ;

        $this->assertTrue ( $catalogue->admits( 'image/webp'      ) ) ;
        $this->assertTrue ( $catalogue->admits( 'application/pdf' ) ) ;
        $this->assertFalse( $catalogue->admits( 'image/svg+xml'   ) ) ;
        $this->assertFalse( $catalogue->admits( 'video/mp4'       ) ) ;
        $this->assertFalse( $catalogue->admits( ''                ) ) ;
    }

    public function testReadsEveryRule() :void
    {
        $catalogue = Catalogue::fromArray( self::posters() ) ;

        $this->assertSame( 'posters'                          , $catalogue->key       ) ;
        $this->assertSame( 'Posters'                          , $catalogue->name      ) ;
        $this->assertSame( [ 'image/*' , 'application/pdf' ]  , $catalogue->mimeTypes ) ;
        $this->assertSame( 10485760                           , $catalogue->maxBytes  ) ;
        $this->assertSame( 40000000                           , $catalogue->maxPixels ) ;
        $this->assertSame( MediaDuplicates::REUSE             , $catalogue->duplicates ) ;
        $this->assertSame( 'disk'                             , $catalogue->storage   ) ;
        $this->assertSame( 90                                 , $catalogue->trashDays ) ;
        $this->assertTrue( $catalogue->public ) ;
    }

    public function testADuplicateIsAllowedAndTheStorageIsTheOnlyOneByDefault() :void
    {
        $definition = self::posters() ;

        unset( $definition[ MediaConfig::DUPLICATES ] , $definition[ MediaConfig::STORAGE ] ) ;

        $catalogue = Catalogue::fromArray( $definition ) ;

        $this->assertSame( MediaDuplicates::ALLOW , $catalogue->duplicates ) ;
        $this->assertNull( $catalogue->storage ) ;
    }

    public function testTheTrashKeepsAMediaThirtyDaysByDefault() :void
    {
        $definition = self::posters() ;

        unset( $definition[ MediaConfig::TRASH_DAYS ] ) ;

        $this->assertSame( Catalogue::TRASH_DAYS , Catalogue::fromArray( $definition )->trashDays ) ;
        $this->assertSame( 30 , Catalogue::TRASH_DAYS ) ;
    }

    public function testTheRoomOfAllItsFilesIsRead() :void
    {
        $definition = self::posters() ;

        $this->assertNull( Catalogue::fromArray( $definition )->maxTotalBytes , 'no limit by default' ) ;

        $definition[ MediaConfig::MAX_TOTAL_BYTES ] = 5368709120 ;

        $this->assertSame( 5368709120 , Catalogue::fromArray( $definition )->maxTotalBytes ) ;
    }

    public function testTheRoomOfAllItsFilesIsANumberOfBytes() :void
    {
        $definition = self::posters() ;

        $definition[ MediaConfig::MAX_TOTAL_BYTES ] = '5G' ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'number of bytes' ) ;

        Catalogue::fromArray( $definition ) ;
    }

    public function testTheRoomOfAllItsFilesHoldsItsLargestFile() :void
    {
        $definition = self::posters() ;

        $definition[ MediaConfig::MAX_TOTAL_BYTES ] = 1024 ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'room for its largest file' ) ;

        Catalogue::fromArray( $definition ) ;
    }

    public function testACatalogueOfImagesMustSayItsLargestImage() :void
    {
        $definition = self::posters() ;

        unset( $definition[ MediaConfig::MAX_PIXELS ] ) ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'maxPixels' ) ;

        Catalogue::fromArray( $definition ) ;
    }

    /**
     * @return array<string, array{0: list<string>, 1: bool}>
     */
    public static function takenTypes() :array
    {
        return
        [
            'every image'         => [ [ 'image/*' ]                             , true  ] ,
            'one image type'      => [ [ 'application/pdf' , 'image/webp' ]      , true  ] ,
            'svg only'            => [ [ 'image/svg+xml' ]                       , false ] ,
            'documents only'      => [ [ 'application/pdf' , 'text/plain' ]      , false ] ,
        ] ;
    }

    /**
     * @param list<string> $mimeTypes
     */
    #[DataProvider( 'takenTypes' )]
    public function testTellsWhetherItTakesImagesToMeasure( array $mimeTypes , bool $expected ) :void
    {
        $catalogue = new Catalogue( 'sheets' , 'Sheets' , $mimeTypes , 1024 , false , $expected ? 100 : null ) ;

        $this->assertSame( $expected , $catalogue->takesImages() ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function catalogueSizes() :array
    {
        return
        [
            'images and their sizes'     => [ [ MediaConfig::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 320 ] ] ] , false ] ,
            'images without sizes'       => [ [] , true ] ,
            'images copied on upload'    => [ [ MediaConfig::COPIES => 'upload' ] , true ] ,
            'images that make no copy'   => [ [ MediaConfig::COPIES => 'none' ] , false ] ,
            'svg only'                   => [ [ MediaConfig::MIME_TYPES => [ 'image/svg+xml' ] , MediaConfig::MAX_PIXELS => null ] , false ] ,
            'documents only'             => [ [ MediaConfig::MIME_TYPES => [ 'application/pdf' ] , MediaConfig::MAX_PIXELS => null ] , false ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $definition
     */
    #[DataProvider( 'catalogueSizes' )]
    public function testTellsWhetherItLacksTheSizesOfTheCopiesOfItsImages( array $definition , bool $expected ) :void
    {
        $catalogue = Catalogue::fromArray
        ([
            MediaConfig::KEY        => 'posters' ,
            MediaConfig::MIME_TYPES => [ 'image/*' ] ,
            MediaConfig::MAX_BYTES  => 1024 ,
            MediaConfig::MAX_PIXELS => 1000000 ,
            ...$definition ,
        ]) ;

        $this->assertSame( $expected , $catalogue->lacksSizes() ) ;
    }

    public function testACatalogueWithoutImagesNeedsNoLargestImage() :void
    {
        $catalogue = Catalogue::fromArray
        ([
            MediaConfig::KEY        => 'datasheets' ,
            MediaConfig::MIME_TYPES => [ 'application/pdf' , 'image/svg+xml' ] ,
            MediaConfig::MAX_BYTES  => 1024 ,
        ]) ;

        $this->assertNull( $catalogue->maxPixels ) ;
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
            'at once, as text'        => [ [ ...$posters , MediaCatalogue::AUTO_PUBLISH => 'yes' ] ] ,
            'at once, not public'     => [ [ ...$posters , MediaCatalogue::AUTO_PUBLISH => true , MediaConfig::PUBLIC => false ] ] ,
            'public as text'          => [ [ ...$posters , MediaConfig::PUBLIC => 'yes' ] ] ,
            'a largest image of zero' => [ [ ...$posters , MediaConfig::MAX_PIXELS => 0 ] ] ,
            'a largest image as text' => [ [ ...$posters , MediaConfig::MAX_PIXELS => '40M' ] ] ,
            'an unknown duplicates'   => [ [ ...$posters , MediaConfig::DUPLICATES => 'merge' ] ] ,
            'duplicates not a string' => [ [ ...$posters , MediaConfig::DUPLICATES => true ] ] ,
            'a storage not a string'  => [ [ ...$posters , MediaConfig::STORAGE => 42 ] ] ,
            'a dashed storage'        => [ [ ...$posters , MediaConfig::STORAGE => 'local-disk' ] ] ,
            'a trash of zero day'     => [ [ ...$posters , MediaConfig::TRASH_DAYS => 0 ] ] ,
            'a trash as text'         => [ [ ...$posters , MediaConfig::TRASH_DAYS => '30' ] ] ,
            'a label as a number'     => [ [ ...$posters , Schema::ALTERNATE_NAME => 42 ] ] ,
            'a label by no language'  => [ [ ...$posters , Schema::ALTERNATE_NAME => [ 'french' => 'Affiches' ] ] ] ,
            'an empty label'          => [ [ ...$posters , Schema::DESCRIPTION => [] ] ] ,
            'captures as text'        => [ [ ...$posters , MediaCatalogue::CAPTURES => 'voice' ] ] ,
            'a capture as text'       => [ [ ...$posters , MediaCatalogue::CAPTURES => [ 'voice' ] ] ] ,
            'captures not a list'     => [ [ ...$posters , MediaCatalogue::CAPTURES => [ 'additionalType' => 'voice' ] ] ] ,
            'sites as text'           => [ [ ...$posters , MediaCatalogue::EMBEDS => 'youtube' ] ] ,
            'sites not a list'        => [ [ ...$posters , MediaCatalogue::EMBEDS => [ 'video' => 'youtube' ] ] ] ,
            'a site not a text'       => [ [ ...$posters , MediaCatalogue::EMBEDS => [ 12 ] ] ] ,
            'a site it cannot read'   => [ [ ...$posters , MediaCatalogue::EMBEDS => [ 'https://youtu.be' ] ] ] ,
            'a site twice'            => [ [ ...$posters , MediaCatalogue::EMBEDS => [ 'youtube' , 'youtube' ] ] ] ,
            'a capture twice'         => [ [ ...$posters , MediaCatalogue::CAPTURES => [ [ 'additionalType' => 'voice' ] , [ 'additionalType' => 'voice' , 'maxDuration' => 60 ] ] ] ] ,
            'an order as text'        => [ [ ...$posters , MediaCatalogue::ORDER => '2' ] ] ,
            'a color without its hash' => [ [ ...$posters , MediaCatalogue::COLOR => 'F59E0B' ] ] ,
            'a short color'           => [ [ ...$posters , MediaCatalogue::COLOR => '#FFF' ] ] ,
            'a color by its name'     => [ [ ...$posters , MediaCatalogue::COLOR => 'orange' ] ] ,
            'a color as a number'     => [ [ ...$posters , MediaCatalogue::COLOR => 42 ] ] ,
            'an active flag as text'  => [ [ ...$posters , Schema::ACTIVE => 'yes' ] ] ,
            'a system flag as number' => [ [ ...$posters , MediaCatalogue::SYSTEM => 1 ] ] ,
            'a protected flag text'  => [ [ ...$posters , MediaCatalogue::PROTECTED => 'no' ] ] ,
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

    public function testItsDisplayAndItsFlagsAreRead() :void
    {
        $catalogue = Catalogue::fromArray
        ([
            ...self::posters() ,
            Schema::ALTERNATE_NAME    => [ 'fr' => 'Affiches' , 'en' => 'Posters' ] ,
            Schema::DESCRIPTION       => 'The posters of the shows' ,
            MediaCatalogue::ORDER     => 2 ,
            MediaCatalogue::COLOR     => '#f59e0b' ,
            Schema::ACTIVE            => false ,
            MediaCatalogue::SYSTEM    => true ,
            MediaCatalogue::PROTECTED => true ,
        ]) ;

        $this->assertSame( [ 'fr' => 'Affiches' , 'en' => 'Posters' ] , $catalogue->alternateName ) ;
        $this->assertSame( 'The posters of the shows' , $catalogue->description ) ;
        $this->assertSame( 2 , $catalogue->order ) ;
        $this->assertSame( '#f59e0b' , $catalogue->color , 'kept as written' ) ;
        $this->assertFalse( $catalogue->active ) ;
        $this->assertTrue( $catalogue->system ) ;
        $this->assertTrue( $catalogue->protected ) ;
    }

    public function testACatalogueIsActiveWithoutFlagsNorDisplayByDefault() :void
    {
        $catalogue = Catalogue::fromArray( self::posters() ) ;

        $this->assertNull( $catalogue->alternateName ) ;
        $this->assertNull( $catalogue->description ) ;
        $this->assertNull( $catalogue->order ) ;
        $this->assertNull( $catalogue->color ) ;
        $this->assertTrue( $catalogue->active ) ;
        $this->assertFalse( $catalogue->system ) ;
        $this->assertFalse( $catalogue->protected ) ;
    }

    public function testItsLabelsAreAlwaysByLanguage() :void
    {
        $byLanguage = Catalogue::fromArray( [ ...self::posters() , Schema::ALTERNATE_NAME => [ 'fr' => 'Affiches' , 'en' => 'Posters' ] ] ) ;
        $text       = Catalogue::fromArray( [ ...self::posters() , Schema::ALTERNATE_NAME => 'Affiches' ] ) ;
        $none       = Catalogue::fromArray( self::posters() ) ;

        $this->assertSame( [ 'fr' => 'Affiches' , 'en' => 'Posters' ] , $byLanguage->labels( 'en' ) ) ;
        $this->assertSame( [ 'fr' => 'Affiches' ] , $text->labels( 'fr' ) ) ;
        $this->assertSame( [ 'en' => $none->name ] , $none->labels( 'en' ) ) ;
    }

    public function testTheConstructorRefusesALabelItCannotRead() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( '"alternateName"' ) ;

        new Catalogue( 'posters' , 'posters' , [ 'text/plain' ] , 100 , alternateName : [ 'FR' => 'Affiches' ] ) ;
    }

    public function testItsSecurityLetsNothingOutByDefault() :void
    {
        $this->assertFalse( Catalogue::fromArray( self::posters() )->security->allows( 'link' ) ) ;
        $this->assertTrue( Catalogue::fromArray( [ ...self::posters() , 'security' => [ 'external' => [ 'link' ] ] ] )->security->allows( 'link' ) ) ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'security' ) ;

        Catalogue::fromArray( [ ...self::posters() , 'security' => 'link' ] ) ;
    }

    /**
     * 🔑 A catalogue may offer what it does not take : the application shows it when both hold.
     */
    public function testItsCapturesKeepTheirOrderAndNeedNoTypeOfFile() :void
    {
        $catalogue = Catalogue::fromArray( [ ...self::posters() , MediaCatalogue::CAPTURES => [ [ 'additionalType' => 'voice' ] , [ 'additionalType' => 'photo' ] ] ] ) ;

        $this->assertSame( [ 'voice' , 'photo' ] , array_column( $catalogue->captures , 'additionalType' ) ) ;
        $this->assertFalse( $catalogue->admits( 'audio/mp4' ) , 'it takes what it took' ) ;
        $this->assertSame( [] , Catalogue::fromArray( self::posters() )->captures , 'none by default' ) ;
    }

    public function testItsSitesKeepTheirOrderAndAreNoneByDefault() :void
    {
        $this->assertSame( [] , Catalogue::fromArray( self::posters() )->embeds ) ;
        $this->assertSame( [ 'vimeo' , 'youtube' ] , Catalogue::fromArray( [ ...self::posters() , MediaCatalogue::EMBEDS => [ 'vimeo' , 'youtube' ] ] )->embeds ) ;
    }

    /**
     * A media of another site is judged by its site, any other by the type of its file.
     */
    public function testItTakesAMediaByItsSiteOrByTheTypeOfItsFile() :void
    {
        $catalogue = Catalogue::fromArray( [ ...self::posters() , MediaCatalogue::EMBEDS => [ YouTube::NAME ] ] ) ;

        $embedded = static fn( mixed $source ) :object => (object) [ MediaProp::NATURE => MediaNature::EMBEDDED , MediaProp::SOURCE => $source ] ;
        $hosted   = static fn( ?string $format ) :object => (object) [ MediaProp::NATURE => MediaNature::HOSTED , MediaProp::SOURCE => [ MediaSource::NAME => YouTube::NAME ] , Schema::ENCODING_FORMAT => $format ] ;

        $this->assertTrue ( $catalogue->takes( $embedded( [ MediaSource::NAME => YouTube::NAME ] ) ) ) ;
        $this->assertTrue ( $catalogue->takes( $embedded( (object) [ MediaSource::NAME => YouTube::NAME ] ) ) , 'as the model reads it' ) ;
        $this->assertFalse( $catalogue->takes( $embedded( [ MediaSource::NAME => Vimeo::NAME ] ) ) ) ;
        $this->assertFalse( $catalogue->takes( $embedded( null ) ) ) ;
        $this->assertTrue ( $catalogue->takes( $hosted( 'image/webp' ) ) ) ;
        $this->assertFalse( $catalogue->takes( $hosted( 'video/mp4' ) ) , 'a file brought in from a site is a file' ) ;
        $this->assertFalse( $catalogue->takes( $hosted( null ) ) ) ;
    }

    public function testItsFilesArePublishedAtOnceWhenItSaysSo() :void
    {
        $this->assertFalse( Catalogue::fromArray( self::posters() )->autoPublish , 'a public catalogue waits for someone to publish' ) ;
        $this->assertTrue ( Catalogue::fromArray( [ ...self::posters() , MediaCatalogue::AUTO_PUBLISH => true ] )->autoPublish ) ;
    }

    public function testItsFilesArePublishedAtOnceOnlyWhenItIsPublic() :void
    {
        $this->expectExceptionMessage( 'The catalogue "posters" publishes its files as soon as they enter (autoPublish) : it must be public.' ) ;

        new Catalogue( 'posters' , 'Posters' , [ 'application/pdf' ] , 1024 , autoPublish : true ) ;
    }
}
