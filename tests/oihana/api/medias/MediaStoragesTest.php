<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaStorages ;
use oihana\api\medias\enums\MediaStorageChange ;
use oihana\api\medias\enums\MediaStorageDriver ;
use oihana\api\medias\enums\MediaStorageRefusal ;
use oihana\api\medias\exceptions\MediaStorageRefusedException ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\MediaStorage ;

use function oihana\files\deleteDirectory ;

/**
 * The storages as documents : made, changed by the command and by a route, archived, destroyed, imported, exported.
 */
#[CoversClass( MediaStorages::class )]
final class MediaStoragesTest extends TestCase
{
    private string $directory ;

    private MediaPropertiesModel $model ;

    private MediaStorageRecordsModel $records ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oihana-media-storages-' . bin2hex( random_bytes( 4 ) ) ;

        mkdir( $this->directory . '/files'  , 0777 , true ) ;
        mkdir( $this->directory . '/copies' , 0777 , true ) ;
        mkdir( $this->directory . '/other'  , 0777 , true ) ;

        $this->model  = new MediaPropertiesModel( MediaStorage::class ) ;
        $this->records = new MediaStorageRecordsModel() ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * The storages, with catalogues that name the storages given.
     */
    private function storages( ?string ...$named ) :MediaStorages
    {
        $catalogues = [] ;

        foreach ( array_values( $named ) as $index => $storage )
        {
            $catalogues[] = new Catalogue( 'catalogue' . $index , 'Catalogue' , [ 'text/plain' ] , 100 , storage : $storage ) ;
        }


        return new MediaStorages( $this->model , $this->records , new Catalogues( $catalogues ) ) ;
    }

    /**
     * The fields of a storage on the disk of the test.
     *
     * @return array<string, mixed>
     */
    private function disk( array $fields = [] ) :array
    {
        return [ MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => $this->directory . '/files' , ...$fields ] ;
    }

    /**
     * Runs a change, and returns the reason of its refusal.
     */
    private static function refusal( callable $change ) :?string
    {
        try
        {
            $change() ;
        }
        catch ( MediaStorageRefusedException $exception )
        {
            return $exception->reason ;
        }

        return null ;
    }

    public function testCreatesAStorageNamedByItsKey() :void
    {
        $written = $this->storages()->create( 'disk' , $this->disk() , 'u42' ) ;

        $this->assertIsObject( $written ) ;

        $document = $this->model->documents[ 'disk' ] ;

        $this->assertSame( 'disk' , $document[ Schema::NAME ] ) ;
        $this->assertSame( MediaStorageDriver::DISK , $document[ MediaStorage::DRIVER ] ) ;
        $this->assertTrue( $document[ Schema::ACTIVE ] ) ;
        $this->assertFalse( $document[ MediaStorage::PROTECTED ] ) ;
        $this->assertFalse( $document[ MediaStorage::SYSTEM ] ) ;
        $this->assertSame( 'u42' , $document[ Schema::AUTHOR ] ) ;
    }

    public function testCreatesAStorageWithItsLabelsAndRoom() :void
    {
        $this->storages()->create( 'disk' , $this->disk
        ([
            Schema::NAME                   => 'Disk' ,
            Schema::ALTERNATE_NAME         => [ 'fr' => 'Disque' , 'en' => 'Disk' ] ,
            MediaStorage::CACHE            => $this->directory . '/copies' ,
            MediaStorage::MIN_FREE_BYTES   => 1000 ,
            MediaStorage::ALERT_FREE_BYTES => 2000 ,
        ]) ) ;

        $document = $this->model->documents[ 'disk' ] ;

        $this->assertSame( 'Disk' , $document[ Schema::NAME ] ) ;
        $this->assertSame( [ 'fr' => 'Disque' , 'en' => 'Disk' ] , $document[ Schema::ALTERNATE_NAME ] ) ;
        $this->assertSame( 1000 , $document[ MediaStorage::MIN_FREE_BYTES ] ) ;
        $this->assertSame( 2000 , $document[ MediaStorage::ALERT_FREE_BYTES ] ) ;
    }

    public function testAKeyAlreadyTakenIsNotMadeAgain() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk' , $this->disk() ) ;

        $this->assertNull( $storages->create( 'disk' , $this->disk() ) ) ;
        $this->assertSame( 1 , $this->model->writes ) ;
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function unusableStorages() :array
    {
        return
        [
            'a dashed key'             => [ 'local-disk' , [] ] ,
            'an unknown field'         => [ 'disk' , [ 'bucket' => 'x' ] ] ,
            'an unknown driver'        => [ 'disk' , [ MediaStorage::DRIVER => 'cloud' ] ] ,
            'a root that is missing'   => [ 'disk' , [ MediaStorage::ROOT => '/oihana-missing-' . bin2hex( random_bytes( 4 ) ) ] ] ,
            'a cache that is missing'  => [ 'disk' , [ MediaStorage::CACHE => '/oihana-missing-' . bin2hex( random_bytes( 4 ) ) ] ] ,
            'an empty name'            => [ 'disk' , [ Schema::NAME => ' ' ] ] ,
            'a label not a language'   => [ 'disk' , [ Schema::ALTERNATE_NAME => [ 'french' => 'Disque' ] ] ] ,
            'a room in text'           => [ 'disk' , [ MediaStorage::MIN_FREE_BYTES => '10 GiB' ] ] ,
            'a negative room'          => [ 'disk' , [ MediaStorage::ALERT_FREE_BYTES => -1 ] ] ,
            'an alert under the guard' => [ 'disk' , [ MediaStorage::MIN_FREE_BYTES => 2000 , MediaStorage::ALERT_FREE_BYTES => 1000 ] ] ,
            'an empty secret'          => [ 'disk' , [ MediaStorage::SECRET => '' ] ] ,
            'a flag given'             => [ 'disk' , [ MediaStorage::SYSTEM => true ] ] ,
            'a driver emptied'         => [ 'disk' , [ MediaStorage::DRIVER => null ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'unusableStorages' )]
    public function testAStorageThatCannotBeUsedIsRefused( string $key , array $fields ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        try
        {
            $this->storages()->create( $key , $this->disk( $fields ) ) ;
        }
        finally
        {
            $this->assertSame( [] , $this->model->documents ) ;
        }
    }

    public function testTheCommandChangesTheDirectories() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk' , $this->disk() ) ;

        $storages->change( 'disk' , [ MediaStorage::ROOT => $this->directory . '/other' , MediaStorage::CACHE => $this->directory . '/copies' ] ) ;

        $this->assertSame( $this->directory . '/other'  , $this->model->documents[ 'disk' ][ MediaStorage::ROOT  ] ) ;
        $this->assertSame( $this->directory . '/copies' , $this->model->documents[ 'disk' ][ MediaStorage::CACHE ] ) ;

        $storages->change( 'disk' , [ MediaStorage::CACHE => null ] ) ;

        $this->assertNull( $this->model->documents[ 'disk' ][ MediaStorage::CACHE ] ) ;
        $this->assertNull( $storages->change( 'archive' , [ Schema::NAME => 'Archive' ] ) ) ;
    }

    public function testTheCommandChecksTheDirectoryItMovesTo() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk' , $this->disk() ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $storages->change( 'disk' , [ MediaStorage::ROOT => $this->directory . '/missing' ] ) ;
    }

    public function testARouteChangesTheLabels() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk' , $this->disk() ) ;

        $storages->update( 'disk' , [ Schema::NAME => 'Main disk' , Schema::DESCRIPTION => [ 'en' => 'The disk of the server' ] ] ) ;

        $this->assertSame( 'Main disk' , $this->model->documents[ 'disk' ][ Schema::NAME ] ) ;
        $this->assertSame( [ 'en' => 'The disk of the server' ] , $this->model->documents[ 'disk' ][ Schema::DESCRIPTION ] ) ;
        $this->assertNull( $storages->update( 'archive' , [ Schema::NAME => 'Archive' ] ) ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function fieldsNoRouteChanges() :array
    {
        return
        [
            'the root'   => [ [ MediaStorage::ROOT   => '/tmp' ] ] ,
            'the cache'  => [ [ MediaStorage::CACHE  => '/tmp' ] ] ,
            'the secret' => [ [ MediaStorage::SECRET => 'archive' ] ] ,
            'the driver' => [ [ MediaStorage::DRIVER => MediaStorageDriver::DISK ] ] ,
            'a flag'     => [ [ MediaStorage::PROTECTED => true ] ] ,
            'the key'    => [ [ Schema::_KEY => 'archive' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'fieldsNoRouteChanges' )]
    public function testARouteNeverChangesTheDirectoriesNorTheFlags( array $fields ) :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk' , $this->disk() ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $storages->update( 'disk' , $fields , rules : true ) ;
    }

    /**
     * The base merges an object with the one that is there : a language taken out stayed.
     */
    public function testALanguageTakenOutIsGone() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk' , $this->disk( [ Schema::ALTERNATE_NAME => [ 'fr' => 'Disque' , 'en' => 'Disk' ] ] ) ) ;
        $storages->update( 'disk' , [ Schema::ALTERNATE_NAME => [ 'fr' => 'Le disque' ] ] ) ;

        $this->assertSame( [ 'fr' => 'Le disque' ] , $this->model->documents[ 'disk' ][ Schema::ALTERNATE_NAME ] ) ;
    }

    public function testARouteChangesTheRoomWithTheRightOfTheRulesOnly() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk' , $this->disk() ) ;

        $this->assertSame( MediaStorageRefusal::RULES , self::refusal( fn() => $storages->update( 'disk' , [ MediaStorage::MIN_FREE_BYTES => 1000 ] ) ) ) ;
        $this->assertArrayNotHasKey( MediaStorage::MIN_FREE_BYTES , $this->model->documents[ 'disk' ] ) ;

        $storages->update( 'disk' , [ MediaStorage::MIN_FREE_BYTES => 1000 ] , rules : true ) ;

        $this->assertSame( 1000 , $this->model->documents[ 'disk' ][ MediaStorage::MIN_FREE_BYTES ] ) ;
    }

    public function testTheRoomOfAProtectedStorageDoesNotChangeThroughARoute() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk' , $this->disk() ) ;
        $storages->protect( 'disk' , true ) ;

        $this->assertSame( MediaStorageRefusal::PROTECTED , self::refusal( fn() => $storages->update( 'disk' , [ MediaStorage::ALERT_FREE_BYTES => 1000 ] , rules : true ) ) ) ;

        $storages->update( 'disk' , [ Schema::NAME => 'Protected disk' , MediaStorage::COLOR => '#10B981' ] ) ;

        $this->assertSame( 'Protected disk' , $this->model->documents[ 'disk' ][ Schema::NAME ] , 'its labels still change' ) ;
        $this->assertSame( '#10B981' , $this->model->documents[ 'disk' ][ MediaStorage::COLOR ] , 'and its color' ) ;
    }

    public function testARouteErasesTheColorAndRefusesOneItCannotRead() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk' , [ ...$this->disk() , MediaStorage::COLOR => '#10b981' ] ) ;

        $this->assertSame( '#10b981' , $this->model->documents[ 'disk' ][ MediaStorage::COLOR ] ) ;

        foreach ( [ '#FFF' , 'green' , 'A1B2C3' , 42 ] as $color )
        {
            try
            {
                $storages->update( 'disk' , [ MediaStorage::COLOR => $color ] ) ;
                $this->fail( 'a color that is not #RRGGBB is refused' ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $this->assertStringContainsString( '#RRGGBB' , $exception->getMessage() ) ;
            }
        }

        $this->assertSame( '#10b981' , $this->model->documents[ 'disk' ][ MediaStorage::COLOR ] , 'nothing is written' ) ;

        $storages->update( 'disk' , [ MediaStorage::COLOR => null ] ) ;

        $this->assertNull( $this->model->documents[ 'disk' ][ MediaStorage::COLOR ] ?? null ) ;
    }

    public function testAStorageACatalogueNamesIsNotArchived() :void
    {
        $storages = $this->storages( 'disk' ) ;

        $storages->create( 'disk' , $this->disk() ) ;

        $this->assertSame( MediaStorageRefusal::IN_USE , self::refusal( fn() => $storages->archive( 'disk' ) ) ) ;
        $this->assertSame( [ 'catalogue0' ] , $storages->cataloguesOf( 'disk' ) ) ;
    }

    public function testACatalogueThatNamesNoStorageUsesTheOnlyOne() :void
    {
        $storages = $this->storages( null ) ;

        $storages->create( 'disk' , $this->disk() ) ;

        $this->assertSame( [ 'catalogue0' ] , $storages->cataloguesOf( 'disk' ) ) ;

        $storages->create( 'archive' , $this->disk() ) ;

        $this->assertSame( [] , $storages->cataloguesOf( 'disk' ) , 'two storages : the catalogue must name one' ) ;
    }

    public function testArchivesAndRestoresAStorageNoCatalogueNames() :void
    {
        $storages = $this->storages( 'disk' ) ;

        $storages->create( 'disk'    , $this->disk() ) ;
        $storages->create( 'archive' , $this->disk() ) ;

        $storages->archive( 'archive' ) ;

        $this->assertFalse( $this->model->documents[ 'archive' ][ Schema::ACTIVE ] ) ;

        $storages->restore( 'archive' ) ;

        $this->assertTrue( $this->model->documents[ 'archive' ][ Schema::ACTIVE ] ) ;
        $this->assertNull( $storages->archive( 'cloud' ) ) ;
    }

    public function testASystemStorageIsNeitherArchivedNorDestroyed() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk'    , $this->disk() ) ;
        $storages->create( 'archive' , $this->disk() ) ;
        $storages->system( 'archive' , true ) ;

        $this->assertSame( MediaStorageRefusal::SYSTEM , self::refusal( fn() => $storages->archive( 'archive' ) ) ) ;
        $this->assertSame( MediaStorageRefusal::SYSTEM , self::refusal( fn() => $storages->destroy( 'archive' ) ) ) ;

        $storages->system( 'archive' , false ) ;

        $this->assertNotNull( $storages->destroy( 'archive' ) ) ;
        $this->assertArrayNotHasKey( 'archive' , $this->model->documents ) ;
    }

    public function testAStorageThatKeepsFilesIsNotDestroyed() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk'    , $this->disk() ) ;
        $storages->create( 'archive' , $this->disk() ) ;

        $this->records->counts[ 'archive' ] = 3 ;

        $this->assertSame( 3 , $storages->mediaCount( 'archive' ) ) ;
        $this->assertSame( MediaStorageRefusal::HOLDS_MEDIA , self::refusal( fn() => $storages->destroy( 'archive' ) ) ) ;
        $this->assertArrayHasKey( 'archive' , $this->model->documents ) ;
        $this->assertNull( $storages->destroy( 'cloud' ) ) ;
    }

    public function testTellsWhatTheRecordsKeepInEachStorage() :void
    {
        $this->records->counts     = [ 'disk' => 3 , 'archive' => 1 ] ;
        $this->records->trash      = [ 'disk' => 2 ] ;
        $this->records->bytes      = [ 'disk' => 3000 ] ;
        $this->records->trashBytes = [ 'disk' => 1200 ] ;

        $this->assertSame
        (
            [
                'disk'    => [ MediaStorages::COUNT => 3 , MediaStorages::TRASH => 2 , MediaStorages::BYTES => 3000 , MediaStorages::TRASH_BYTES => 1200 ] ,
                'archive' => [ MediaStorages::COUNT => 1 , MediaStorages::TRASH => 0 , MediaStorages::BYTES => 0    , MediaStorages::TRASH_BYTES => 0    ] ,
            ] ,
            $this->storages()->usage()
        ) ;
    }

    public function testTheUsageCountsOutOfTheTrashAndTheTrashApartInOneReading() :void
    {
        $this->storages()->usage() ;

        $this->assertSame
        (
            [
                MediaStorages::BYTES       => 'SUM(doc.contentSize)' ,
                MediaStorages::COUNT       => 'SUM(doc.trashed == null ? 1 : 0)' ,
                MediaStorages::TRASH       => 'SUM(doc.trashed != null ? 1 : 0)' ,
                MediaStorages::TRASH_BYTES => 'SUM(doc.trashed != null ? doc.contentSize : 0)' ,
            ] ,
            $this->records->aggregate
        ) ;
    }

    public function testAStorageACatalogueNamesIsNotDestroyed() :void
    {
        $storages = $this->storages( 'archive' ) ;

        $storages->create( 'disk'    , $this->disk() ) ;
        $storages->create( 'archive' , $this->disk() ) ;

        $this->assertSame( MediaStorageRefusal::IN_USE , self::refusal( fn() => $storages->destroy( 'archive' ) ) ) ;
    }

    public function testTheExportWritesTheDirectoryOfTheProject() :void
    {
        $storages = $this->storages() ;

        $storages->create( 'disk' , $this->disk( [ MediaStorage::CACHE => $this->directory . '/copies' ] ) ) ;

        $export = $storages->all( $this->directory ) ;

        $this->assertCount( 1 , $export ) ;
        $this->assertSame( 'disk' , $export[ 0 ][ Schema::_KEY ] ) ;
        $this->assertSame( MediaStorages::PROJECT_PATH . '/files'  , $export[ 0 ][ MediaStorage::ROOT  ] ) ;
        $this->assertSame( MediaStorages::PROJECT_PATH . '/copies' , $export[ 0 ][ MediaStorage::CACHE ] ) ;
        $this->assertArrayNotHasKey( Schema::AUTHOR , $export[ 0 ] ) ;
        $this->assertSame( [] , array_diff( array_keys( $export[ 0 ] ) , array_keys( $this->model->documents[ 'disk' ] ?? [] ) ) , 'nothing of its class' ) ;

        $this->assertSame( $this->directory . '/files' , $storages->all()[ 0 ][ MediaStorage::ROOT ] , 'without a project, as written' ) ;
        $this->assertSame( $this->directory . '/files' , $storages->all( '/elsewhere' )[ 0 ][ MediaStorage::ROOT ] , 'out of the project, as written' ) ;
    }

    public function testTheImportTellsWhatChangesBeforeItWrites() :void
    {
        $storages = $this->storages() ;
        $seed     =
        [
            [ Schema::_KEY => 'disk' , ...$this->disk() , MediaStorage::SYSTEM => true ] ,
            [ Schema::_KEY => 'archive' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => MediaStorages::PROJECT_PATH . '/other' ] ,
        ] ;

        $this->assertSame
        (
            [ 'disk' => MediaStorageChange::CREATED , 'archive' => MediaStorageChange::CREATED ] ,
            $storages->import( $seed , projectPath : $this->directory )
        ) ;
        $this->assertSame( [] , $this->model->documents , 'nothing written without apply' ) ;

        $storages->import( $seed , apply : true , projectPath : $this->directory ) ;

        $this->assertTrue( $this->model->documents[ 'disk' ][ MediaStorage::SYSTEM ] ) ;
        $this->assertSame( $this->directory . '/other' , $this->model->documents[ 'archive' ][ MediaStorage::ROOT ] ) ;
        $this->assertSame( 'archive' , $this->model->documents[ 'archive' ][ Schema::NAME ] ) ;

        $this->assertSame
        (
            [ 'disk' => MediaStorageChange::UNCHANGED , 'archive' => MediaStorageChange::UNCHANGED ] ,
            $storages->import( $seed , projectPath : $this->directory )
        ) ;

        $seed[ 1 ][ Schema::NAME ] = 'Archive' ;

        $this->assertSame( MediaStorageChange::UPDATED , $storages->import( $seed , apply : true , projectPath : $this->directory )[ 'archive' ] ) ;
        $this->assertSame( 'Archive' , $this->model->documents[ 'archive' ][ Schema::NAME ] ) ;
    }

    public function testTheImportReplacesARootThatDoesNotExistHere() :void
    {
        $storages = $this->storages() ;
        $seed     = [ [ Schema::_KEY => 'disk' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => '/srv/oihana-missing' ] ] ;

        try
        {
            $storages->import( $seed ) ;
            $this->fail( 'A root that does not exist is refused.' ) ;
        }
        catch ( InvalidArgumentException )
        {
            $this->assertSame( [] , $this->model->documents ) ;
        }

        $storages->import( $seed , apply : true , roots : [ 'disk' => $this->directory . '/other' ] ) ;

        $this->assertSame( $this->directory . '/other' , $this->model->documents[ 'disk' ][ MediaStorage::ROOT ] ) ;
    }

    /**
     * @return array<string, array{0: list<mixed>}>
     */
    public static function unreadableImports() :array
    {
        return
        [
            'not a table'             => [ [ 'disk' ] ] ,
            'no key'                  => [ [ [ MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => '/tmp' ] ] ] ,
            'a key twice'             => [ [ [ Schema::_KEY => 'disk' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => '/tmp' ] , [ Schema::_KEY => 'disk' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => '/tmp' ] ] ] ,
            'the project, not given'  => [ [ [ Schema::_KEY => 'disk' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => MediaStorages::PROJECT_PATH . '/files' ] ] ] ,
            'a flag not a boolean'    => [ [ [ Schema::_KEY => 'disk' , MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => '/tmp' , MediaStorage::SYSTEM => 'yes' ] ] ] ,
        ] ;
    }

    /**
     * @param list<mixed> $documents
     */
    #[DataProvider( 'unreadableImports' )]
    public function testAnImportThatCannotBeReadWritesNothing( array $documents ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        try
        {
            $this->storages()->import( $documents , apply : true ) ;
        }
        finally
        {
            $this->assertSame( [] , $this->model->documents ) ;
        }
    }
}
