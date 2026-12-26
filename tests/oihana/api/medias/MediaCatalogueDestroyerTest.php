<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\enums\RoleName ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaCatalogueDestroyer ;
use oihana\api\medias\MediaCatalogueProperties ;
use oihana\api\medias\MediaCatalogueRights ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaReleaser ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaCatalogueRefusal ;
use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaOnRemove ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\exceptions\MediaCatalogueRefusedException ;
use oihana\arango\models\Edges ;
use oihana\files\storage\DiskStorage ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\api\medias\helpers\mediaPurgeDate ;
use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaCatalogueDestroyer} : a catalogue emptied into the trash, destroyed once empty, destroyed now
 * after its export.
 *
 * The catalogue `notes` holds two records, one of them in the trash, and a folder ; `posters` holds one record and a
 * folder, and the property `shops.logo` names it ; `drafts` holds nothing.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaCatalogueDestroyer::class )]
final class MediaCatalogueDestroyerTest extends TestCase
{
    private MediaCatalogues $catalogues ;

    private string $directory ;

    /**
     * The edges removed : the key of the permission they gave.
     *
     * @var list<string>
     */
    private array $edgesRemoved = [] ;

    private MediaRecordsModel $folders ;

    private MediaLinksModel $links ;

    private MediaPropertiesModel $model ;

    private MediaRightsModel $permissions ;

    private MediaPropertiesModel $properties ;

    private MediaRecordsModel $records ;

    private MediaCatalogueRights $rights ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oihana-media-catalogue-destroyer-' . bin2hex( random_bytes( 4 ) ) ;

        mkdir( $this->directory , 0777 , true ) ;

        $this->links       = new MediaLinksModel() ;
        $this->model       = new MediaPropertiesModel( MediaCatalogue::class ) ;
        $this->properties  = new MediaPropertiesModel() ;
        $this->permissions = new MediaRightsModel() ;
        $this->records     = new MediaRecordsModel() ;
        $this->folders     = new MediaRecordsModel() ;
        $this->catalogues  = new MediaCatalogues( $this->model , new MediaCatalogueRecordsModel() , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ) ;

        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' , 'deleteEdgeTo' ] )->getStub() ;

        $edges->method( 'insertEdge' )->willReturn( (object) [] ) ;
        $edges->method( 'deleteEdgeTo' )->willReturnCallback( function( string $to ) :?object
        {
            $this->edgesRemoved[] = $to ;
            return null ;
        }) ;

        $this->rights = new MediaCatalogueRights
        (
            $this->permissions ,
            new MediaRightsModel( [ [ Schema::_KEY => 'r1' , Schema::NAME => RoleName::SUPERADMIN ] ] ) ,
            new MediaRightsModel() ,
            $edges ,
            $edges ,
            '/medias' ,
            'medias'
        ) ;

        foreach ( [ 'notes' , 'drafts' ] as $key )
        {
            $this->catalogues->create( $key , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;
        }

        $this->catalogues->create( 'posters' , [ MediaCatalogue::MIME_TYPES => [ 'image/*' ] , MediaCatalogue::MAX_BYTES => 1024 , MediaCatalogue::MAX_PIXELS => 1000000 , MediaCatalogue::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 320 ] ] ] ) ;

        $this->records->records =
        [
            [ Schema::_KEY => 'm1' , MediaProp::CATALOGUE => 'notes'   , Schema::NAME => 'a.txt' ] ,
            [ Schema::_KEY => 'm2' , MediaProp::CATALOGUE => 'notes'   , Schema::NAME => 'b.txt' , MediaProp::TRASHED => '2026-12-01T10:00:00+01:00' ] ,
            [ Schema::_KEY => 'm3' , MediaProp::CATALOGUE => 'posters' , Schema::NAME => 'c.png' ] ,
        ] ;

        $this->folders->records =
        [
            [ Schema::_KEY => 'f1' , MediaProp::CATALOGUE => 'notes'   , Schema::NAME => 'Minutes' ] ,
            [ Schema::_KEY => 'f2' , MediaProp::CATALOGUE => 'posters' , Schema::NAME => 'Summer' ] ,
        ] ;

        $this->properties->insert
        ([
            'doc' =>
            [
                Schema::_KEY                   => 'shops.logo' ,
                MediaPropertyField::RESOURCE   => 'shops' ,
                MediaPropertyField::NAME       => 'logo' ,
                MediaPropertyField::CATALOGUES => [ 'posters' ] ,
            ] ,
        ]) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    private function destroyer( bool $purger = true ) :MediaCatalogueDestroyer
    {
        $resources = new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) ;

        return new MediaCatalogueDestroyer
        (
            $this->catalogues ,
            $this->model ,
            $this->records ,
            $this->folders ,
            $this->rights ,
            new MediaCatalogueProperties( $this->properties , $resources ) ,
            $purger ? new MediaPurger( new Catalogues( [] ) , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) , $this->records ) : null ,
            new MediaAttacher( $this->links , $this->createStub( GetModel::class ) , new MediaProperties( $this->properties , $resources , new Catalogues( [] ) ) , 'medias' )
        ) ;
    }

    /**
     * The reason of the refusal an action ends with.
     *
     * @param callable():mixed $action
     */
    private function refusal( callable $action ) :string
    {
        try
        {
            $action() ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            return $exception->reason ;
        }

        $this->fail( 'The action should be refused.' ) ;
    }

    public function testTrashTellsFirstThenSendsEveryRecordToTheTrashAndArchives() :void
    {
        $this->assertSame( 1 , $this->destroyer()->trash( 'notes' ) , 'the one out of the trash' ) ;
        $this->assertNull( $this->records->find( 'm1' )[ MediaProp::TRASHED ] ?? null , 'nothing is written' ) ;
        $this->assertTrue( $this->model->documents[ 'notes' ][ Schema::ACTIVE ] ) ;

        $this->assertSame( 1 , $this->destroyer()->trash( 'notes' , 'cicd' , apply : true ) ) ;

        $this->assertNotNull( $this->records->find( 'm1' )[ MediaProp::TRASHED ] ?? null ) ;
        $this->assertSame( 'cicd' , $this->records->find( 'm1' )[ MediaProp::TRASHED_BY ] ?? null ) ;
        $this->assertSame
        (
            mediaPurgeDate( $this->records->find( 'm1' )[ MediaProp::TRASHED ] , 30 ) ,
            $this->records->find( 'm1' )[ MediaProp::PURGE_DATE ] ?? null ,
            'the day of its purge, written with the days the catalogue keeps now'
        ) ;
        $this->assertNull( $this->records->find( 'm2' )[ MediaProp::PURGE_DATE ] ?? null , 'already there : kept as it was' ) ;
        $this->assertSame( '2026-12-01T10:00:00+01:00' , $this->records->find( 'm2' )[ MediaProp::TRASHED ] ?? null , 'already there : kept as it was' ) ;
        $this->assertNull( $this->records->find( 'm3' )[ MediaProp::TRASHED ] ?? null , 'another catalogue' ) ;
        $this->assertFalse( $this->model->documents[ 'notes' ][ Schema::ACTIVE ] ) ;
    }

    public function testASystemOrAProtectedCatalogueIsNeitherEmptiedNorDestroyed() :void
    {
        $this->catalogues->system( 'notes' , true ) ;
        $this->catalogues->protect( 'drafts' , true ) ;

        $this->assertSame( MediaCatalogueRefusal::SYSTEM    , $this->refusal( fn() => $this->destroyer()->trash( 'notes' , apply : true ) ) ) ;
        $this->assertSame( MediaCatalogueRefusal::PROTECTED , $this->refusal( fn() => $this->destroyer()->destroy( 'drafts' ) ) ) ;
        $this->assertSame( MediaCatalogueRefusal::PROTECTED , $this->refusal( fn() => $this->destroyer()->destroyNow( 'drafts' , $this->directory . '/drafts.json' ) ) ) ;
        $this->assertNull( $this->records->find( 'm1' )[ MediaProp::TRASHED ] ?? null ) ;
    }

    public function testACatalogueThatHoldsRecordsIsNotDestroyed() :void
    {
        $this->assertSame( MediaCatalogueRefusal::NOT_EMPTY , $this->refusal( fn() => $this->destroyer()->destroy( 'notes' ) ) ) ;

        $this->destroyer()->trash( 'notes' , apply : true ) ;

        $this->assertSame( MediaCatalogueRefusal::NOT_EMPTY , $this->refusal( fn() => $this->destroyer()->destroy( 'notes' ) ) , 'the trash holds them still' ) ;
        $this->assertArrayHasKey( 'notes' , $this->model->documents ) ;
    }

    public function testACatalogueAPropertyNamesIsNotDestroyed() :void
    {
        $this->records->records = [] ;

        try
        {
            $this->destroyer()->destroy( 'posters' ) ;
            $this->fail( 'The destruction should be refused.' ) ;
        }
        catch ( MediaCatalogueRefusedException $exception )
        {
            $this->assertSame( MediaCatalogueRefusal::PROPERTIES , $exception->reason ) ;
            $this->assertSame( [ 'shops.logo' ] , $exception->properties ) ;
        }

        $this->assertSame( 0 , $this->destroyer()->trash( 'posters' ) , 'emptying it stays allowed' ) ;
    }

    public function testDestroyRemovesAnEmptyCatalogueWithItsFoldersAndItsRights() :void
    {
        $this->folders->records[] = [ Schema::_KEY => 'f3' , MediaProp::CATALOGUE => 'drafts' , Schema::NAME => 'Old' ] ;

        $drafts = Catalogues::fromDocuments( [ (array) $this->catalogues->find( 'drafts' ) ] )->get( 'drafts' ) ;

        $this->assertNotNull( $drafts ) ;

        $this->rights->grant( $drafts ) ;

        $destroyed = $this->destroyer()->destroy( 'drafts' ) ;

        $this->assertSame( 1 , $destroyed[ MediaCatalogueDestroyer::FOLDERS ] ?? null ) ;
        $this->assertCount( 3 , $destroyed[ MediaCatalogueDestroyer::PERMISSIONS ] ?? [] , 'not public : no capability to publish' ) ;
        $this->assertArrayNotHasKey( 'drafts' , $this->model->documents ) ;
        $this->assertSame( [ 'f1' , 'f2' ] , array_column( $this->folders->records , Schema::_KEY ) ) ;
        $this->assertSame( [] , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;
        $this->assertCount( 6 , $this->edgesRemoved , 'the edges of the role and of the policies' ) ;
    }

    /**
     * The link to the icon of a catalogue goes with it, and the icon follows its rule : here, the trash.
     */
    public function testDestroyLetsTheIconOfTheCatalogueGo() :void
    {
        $catalogues = new MediaResource( 'catalogues' , 'medias_catalogues' , 'models:catalogues' , '/medias/catalogues' ) ;
        $properties = new MediaProperties( $this->properties , new MediaResources( [ $catalogues ] ) , new Catalogues( [] ) ) ;
        $attacher   = new MediaAttacher( $this->links , $this->records , $properties , 'medias' ) ;
        $purger     = new MediaPurger( new Catalogues( [] ) , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) , $this->records ) ;
        $releaser   = new MediaReleaser( $attacher , $properties , $this->records , $purger , new Catalogues( [] ) ) ;

        $this->properties->documents[ 'catalogues.icon' ] =
        [
            Schema::_KEY                   => 'catalogues.icon' ,
            MediaPropertyField::RESOURCE   => 'catalogues' ,
            MediaPropertyField::NAME       => 'icon' ,
            MediaPropertyField::CATALOGUES => [ 'posters' ] ,
            MediaPropertyField::ON_REMOVE  => MediaOnRemove::TRASH ,
        ] ;

        foreach ( [ 'drafts' => 'm3' , 'notes' => 'm1' ] as $catalogue => $media )
        {
            $this->links->edges[ $catalogue ] =
            [
                Schema::_KEY             => $catalogue ,
                Schema::_FROM            => 'medias_catalogues/' . $catalogue ,
                Schema::_TO              => 'medias/' . $media ,
                Schema::ADDITIONAL_TYPE  => 'catalogues' ,
                MediaLinkField::OWN      => true ,
                MediaLinkField::PROPERTY => 'icon' ,
            ] ;
        }

        new MediaCatalogueDestroyer( $this->catalogues , $this->model , $this->records , $this->folders , $this->rights , attacher : $attacher , releaser : $releaser , resource : $catalogues )->destroy( 'drafts' ) ;

        $this->assertSame( [ 'notes' ] , array_column( $this->links->edges , Schema::_KEY ) , 'the link of another catalogue stays' ) ;
        $this->assertNotNull( $this->records->find( 'm3' )[ MediaProp::TRASHED ] ?? null ) ;
        $this->assertNull( $this->records->find( 'm1' )[ MediaProp::TRASHED ] ?? null ) ;
    }

    public function testDestroyNowWritesTheExportThenPurgesAndDestroys() :void
    {
        $file      = $this->directory . '/backups/medias-catalogue-notes.json' ;
        $destroyed = $this->destroyer()->destroyNow( 'notes' , $file ) ;

        $this->assertSame( 2 , $destroyed[ MediaCatalogueDestroyer::MEDIA ] ?? null , 'the trash included' ) ;
        $this->assertSame( $file , $destroyed[ MediaCatalogueDestroyer::FILE ] ?? null ) ;
        $this->assertSame( [ 'm3' ] , array_column( $this->records->records , Schema::_KEY ) ) ;
        $this->assertArrayNotHasKey( 'notes' , $this->model->documents ) ;
        $this->assertSame( [ 'f2' ] , array_column( $this->folders->records , Schema::_KEY ) ) ;

        $export = json_decode( (string) file_get_contents( $file ) , true ) ;

        $this->assertIsArray( $export ) ;
        $this->assertSame( 'notes' , $export[ MediaCatalogueDestroyer::CATALOGUE ][ Schema::_KEY ] ?? null ) ;
        $this->assertArrayNotHasKey( Schema::AT_TYPE , $export[ MediaCatalogueDestroyer::CATALOGUE ] , 'nothing of its class' ) ;
        $this->assertSame( [ 'm1' , 'm2' ] , array_column( $export[ MediaCatalogueDestroyer::MEDIA ] ?? [] , Schema::_KEY ) ) ;
    }

    public function testDestroyNowNeedsThePurge() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->destroyer( purger : false )->destroyNow( 'notes' , $this->directory . '/notes.json' ) ;
    }

    public function testACatalogueThatIsNotThere() :void
    {
        $this->assertNull( $this->destroyer()->trash( 'invoices' ) ) ;
        $this->assertNull( $this->destroyer()->destroy( 'invoices' ) ) ;
        $this->assertNull( $this->destroyer()->destroyNow( 'invoices' , $this->directory . '/invoices.json' ) ) ;
        $this->assertFileDoesNotExist( $this->directory . '/invoices.json' ) ;
    }

    /**
     * Links a media to the logo of a shop.
     */
    private function link( string $media ) :void
    {
        $this->links->edges[ 'e-' . $media ] =
        [
            Schema::_KEY            => 'e-' . $media ,
            Schema::_FROM           => 'places/7' ,
            Schema::_TO             => 'medias/' . $media ,
            Schema::ADDITIONAL_TYPE => 'shops' ,
            'property'              => 'logo' ,
        ] ;
    }

    public function testTheMediaUsedAreCountedAndDoNotKeepTheCatalogue() :void
    {
        $this->link( 'm1' ) ;
        $this->link( 'm2' ) ;
        $this->link( 'm3' ) ;

        $this->assertSame( 1 , $this->destroyer()->used( 'notes' ) , 'neither the trash nor another catalogue' ) ;
        $this->assertSame( 0 , $this->destroyer()->used( 'drafts' ) ) ;
        $this->assertSame( 1 , $this->destroyer()->trash( 'notes' , apply : true ) ) ;
        $this->assertCount( 3 , $this->links->edges , 'the links stay' ) ;
    }

    public function testACatalogueThatHoldsAMediaAPropertyNeedsStays() :void
    {
        $this->properties->documents[ 'shops.logo' ][ MediaPropertyField::REQUIRED ] = true ;

        $file = $this->directory . '/notes.json' ;

        $this->link( 'm2' ) ;

        $this->assertSame( 1 , $this->destroyer()->trash( 'notes' ) , 'the media of the trash is already taken away' ) ;

        $this->link( 'm1' ) ;

        $this->assertSame( MediaCatalogueRefusal::REQUIRED_PROPERTY , $this->refusal( fn() => $this->destroyer()->trash( 'notes' ) ) , 'told before writing' ) ;
        $this->assertSame( MediaCatalogueRefusal::REQUIRED_PROPERTY , $this->refusal( fn() => $this->destroyer()->trash( 'notes' , apply : true ) ) ) ;
        $this->assertSame( MediaCatalogueRefusal::REQUIRED_PROPERTY , $this->refusal( fn() => $this->destroyer()->destroyNow( 'notes' , $file ) ) ) ;
        $this->assertNull( $this->records->find( 'm1' )[ MediaProp::TRASHED ] ?? null ) ;
        $this->assertTrue( $this->model->documents[ 'notes' ][ Schema::ACTIVE ] ) ;
        $this->assertFileDoesNotExist( $file ) ;
    }
}
