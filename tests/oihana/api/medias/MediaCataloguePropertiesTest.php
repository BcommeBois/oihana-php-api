<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\MediaCatalogueProperties ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaCatalogueRefusal ;
use oihana\api\medias\enums\MediaCopies ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\exceptions\MediaCatalogueRefusedException ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\files\deleteDirectory ;

/**
 * The properties of media follow their catalogues : a change of the rules that would break one is refused, or narrows
 * it when asked.
 *
 * The catalogue `sheets` takes PDF and PNG, 4 KiB at most, images up to a million pixels. The property `shops.sheet`
 * takes both types, 4 KiB at most, images of 100 pixels wide at least ; `shops.logo` takes the PNG only.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaCatalogueProperties::class )]
#[CoversClass( MediaCatalogues::class )]
final class MediaCataloguePropertiesTest extends TestCase
{
    private MediaCatalogues $catalogues ;

    private string $directory ;

    private MediaPropertiesModel $model ;

    private MediaPropertiesModel $properties ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oihana-media-catalogue-properties-' . bin2hex( random_bytes( 4 ) ) ;

        mkdir( $this->directory , 0777 , true ) ;

        $this->model      = new MediaPropertiesModel( MediaCatalogue::class ) ;
        $this->properties = new MediaPropertiesModel() ;
        $this->catalogues = new MediaCatalogues
        (
            $this->model ,
            new MediaCatalogueRecordsModel() ,
            new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ,
            new MediaCatalogueProperties( $this->properties , new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) )
        ) ;

        $this->catalogues->create( 'sheets' , [ MediaCatalogue::MIME_TYPES => [ 'application/pdf' , 'image/png' ] , MediaCatalogue::MAX_BYTES => 4096 , MediaCatalogue::MAX_PIXELS => 1000000 , MediaCatalogue::COPIES => MediaCopies::NONE ] ) ;

        $this->property( 'sheet' , [ MediaPropertyField::MIME_TYPES => [ 'application/pdf' , 'image/png' ] , MediaPropertyField::MAX_BYTES => 4096 , MediaPropertyField::MIN_WIDTH => 100 ] ) ;
        $this->property( 'logo'  , [ MediaPropertyField::MIME_TYPES => [ 'image/png' ] ] ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Writes a property of the shops, on the catalogue `sheets`.
     *
     * @param array<string, mixed> $fields
     */
    private function property( string $name , array $fields ) :void
    {
        $this->properties->insert
        ([
            'doc' =>
            [
                Schema::_KEY                   => 'shops.' . $name ,
                MediaPropertyField::RESOURCE   => 'shops' ,
                MediaPropertyField::NAME       => $name ,
                MediaPropertyField::CATALOGUES => [ 'sheets' ] ,
                ...$fields ,
            ] ,
        ]) ;
    }

    public function testWideningTheRulesLeavesThePropertiesAsTheyAre() :void
    {
        $this->assertNotNull( $this->catalogues->change( 'sheets' , [ MediaCatalogue::MAX_BYTES => 8192 ] ) ) ;
        $this->assertSame( 4096 , $this->properties->documents[ 'shops.sheet' ][ MediaPropertyField::MAX_BYTES ] ) ;
    }

    public function testNarrowingTheRulesBelowAPropertyIsRefusedAndNamesIt() :void
    {
        try
        {
            $this->catalogues->change( 'sheets' , [ MediaCatalogue::MAX_BYTES => 2048 ] ) ;
            $this->fail( 'The change should be refused.' ) ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            $this->assertSame( MediaCatalogueRefusal::PROPERTIES , $exception->reason ) ;
            $this->assertSame( [ 'shops.sheet' ] , $exception->properties ) ;
        }

        $this->assertSame( 4096 , $this->model->documents[ 'sheets' ][ MediaCatalogue::MAX_BYTES ] , 'nothing is written' ) ;
    }

    public function testARouteIsRefusedToo() :void
    {
        $this->expectException( MediaCatalogueRefusedException::class ) ;

        $this->catalogues->update( 'sheets' , [ MediaCatalogue::MIME_TYPES => [ 'application/pdf' ] ] , rules : true ) ;
    }

    public function testTheCommandNarrowsThePropertiesWhenAsked() :void
    {
        $narrowed = [] ;

        $this->catalogues->change( 'sheets' , [ MediaCatalogue::MAX_BYTES => 2048 , MediaCatalogue::MIME_TYPES => [ 'application/pdf' , 'image/png' ] ] , true , $narrowed ) ;

        $this->assertSame( [ 'shops.sheet' ] , array_keys( $narrowed ) ) ;
        $this->assertSame( 4096 , $narrowed[ 'shops.sheet' ][ MediaCatalogueProperties::BEFORE ][ MediaPropertyField::MAX_BYTES ] ) ;
        $this->assertSame( 2048 , $narrowed[ 'shops.sheet' ][ MediaCatalogueProperties::AFTER  ][ MediaPropertyField::MAX_BYTES ] ) ;
        $this->assertSame( 2048 , $this->properties->documents[ 'shops.sheet' ][ MediaPropertyField::MAX_BYTES ] ) ;
        $this->assertSame( 2048 , $this->model->documents[ 'sheets' ][ MediaCatalogue::MAX_BYTES ] ) ;
    }

    public function testATypeNoLongerTakenAndASmallestImageAreLeftOut() :void
    {
        $this->properties->delete( [ 'value' => 'shops.logo' ] ) ;

        $narrowed = [] ;

        $this->catalogues->change( 'sheets' , [ MediaCatalogue::MIME_TYPES => [ 'application/pdf' ] , MediaCatalogue::MAX_PIXELS => null ] , true , $narrowed ) ;

        $sheet = $this->properties->documents[ 'shops.sheet' ] ;

        $this->assertSame( [ 'application/pdf' ] , $sheet[ MediaPropertyField::MIME_TYPES ] ) ;
        $this->assertNull( $sheet[ MediaPropertyField::MIN_WIDTH ] , 'no catalogue takes images any longer' ) ;
    }

    public function testAPropertyThatWouldTakeNoTypeIsNotNarrowed() :void
    {
        try
        {
            $this->catalogues->change( 'sheets' , [ MediaCatalogue::MIME_TYPES => [ 'application/pdf' ] ] , true ) ;
            $this->fail( 'The change should be refused.' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( 'shops.logo' , $exception->getMessage() ) ;
        }

        $this->assertSame( [ 'application/pdf' , 'image/png' ] , $this->properties->documents[ 'shops.sheet' ][ MediaPropertyField::MIME_TYPES ] , 'nothing is written' ) ;
        $this->assertSame( [ 'application/pdf' , 'image/png' ] , $this->model->documents[ 'sheets' ][ MediaCatalogue::MIME_TYPES ] ) ;
    }

    public function testAPropertyAlreadyBrokenIsNotTheDoingOfTheChange() :void
    {
        $this->properties->documents[ 'shops.logo' ][ MediaPropertyField::MAX_BYTES ] = 9999 ;

        $this->assertNotNull( $this->catalogues->change( 'sheets' , [ MediaCatalogue::MAX_BYTES => 8192 ] ) ) ;
    }

    public function testTheDisplayChangesWithoutLookingAtTheProperties() :void
    {
        $this->assertNotNull( $this->catalogues->update( 'sheets' , [ Schema::NAME => 'Sheets' ] ) ) ;
    }

    public function testNamingListsThePropertiesOfACatalogue() :void
    {
        $properties = new MediaCatalogueProperties( $this->properties , new MediaResources( [] ) ) ;

        $this->assertSame( [ 'shops.logo' , 'shops.sheet' ] , $properties->naming( 'sheets' ) ) ;
        $this->assertSame( [] , $properties->naming( 'posters' ) ) ;
    }
}
