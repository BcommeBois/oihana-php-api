<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaDoctor ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPropertyDoctor ;
use oihana\api\medias\MediaPropertyReview ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaReleaser ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\MediaTypes ;
use oihana\api\medias\Storages ;
use oihana\api\medias\diagnosis\CatalogueRoom ;
use oihana\api\medias\diagnosis\FileIssue ;
use oihana\api\medias\diagnosis\MediaDiagnosis ;
use oihana\api\medias\diagnosis\OrphanFile ;
use oihana\api\medias\diagnosis\StorageRoom ;
use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\embeds\Vimeo ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\arango\enums\Arango ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\enums\SvgThreat ;
use oihana\files\storage\DiskStorage ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;
use function oihana\files\storage\hashPath ;

/**
 * The diagnosis of the media library : the room of the storages and the catalogues, the records against their files,
 * the files no record holds, the alerts, and the prune.
 */
#[CoversClass( MediaDoctor::class )]
#[CoversClass( MediaDiagnosis::class )]
#[CoversClass( CatalogueRoom::class )]
final class MediaDoctorTest extends TestCase
{
    /**
     * The time of the tests.
     */
    private const int NOW = 1_800_000_000 ;

    private string $directory ;

    private MediaDoctorModel $model ;

    private RoomStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oihana-media-doctor-' . bin2hex( random_bytes( 4 ) ) ;

        mkdir( $this->directory . '/storage' , 0777 , true ) ;

        $this->model   = new MediaDoctorModel() ;
        $this->storage = new RoomStorage( new DiskStorage( $this->directory . '/storage' ) , free : 5_000 , total : 10_000 ) ;
    }

    protected function tearDown() :void
    {
        if ( is_dir( $this->directory ) )
        {
            deleteDirectory( $this->directory ) ;
        }
    }

    /**
     * The diagnosis, with two catalogues — posters, with room for 100 bytes ; notes, without a limit — and one storage.
     */
    private function doctor( ?int $alertFreeBytes = null , int $pruneAfterDays = 7 ) :MediaDoctor
    {
        return new MediaDoctor
        (
            new Catalogues
            ([
                new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 50 , maxTotalBytes : 100 ) ,
                new Catalogue( 'notes'   , 'Notes'   , [ 'text/plain' ] , 50 ) ,
            ]) ,
            new Storages( [ 'disk' => $this->storage ] , alertFreeBytes : $alertFreeBytes === null ? [] : [ 'disk' => $alertFreeBytes ] ) ,
            $this->model ,
            pruneAfterDays : $pruneAfterDays ,
            clock          : fn() :int => self::NOW
        ) ;
    }

    /**
     * Stores a content, and gives its hash.
     */
    private function store( string $content ) :string
    {
        $file = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) . '.txt' ;
        file_put_contents( $file , $content ) ;

        $sha256 = hash( 'sha256' , $content ) ;
        $this->storage->put( $sha256 , $file ) ;

        return $sha256 ;
    }

    /**
     * Writes a record.
     */
    private function record( string $key , string $catalogue , string $sha256 , int $size , ?string $trashed = null , string $nature = MediaNature::HOSTED , string $storage = 'disk' ) :void
    {
        $this->model->records[] =
        [
            Schema::_KEY          => $key ,
            Schema::CONTENT_SIZE  => $size ,
            Schema::SHA256        => $sha256 ,
            MediaProp::CATALOGUE  => $catalogue ,
            MediaProp::NATURE     => $nature ,
            MediaProp::STORAGE    => $storage ,
            MediaProp::TRASHED    => $trashed ,
        ] ;
    }

    /**
     * Writes a record of a SVG.
     */
    private function drawing( string $key , string $catalogue , string $content , ?string $trashed = null ) :string
    {
        $sha256 = $this->store( $content ) ;

        $this->record( $key , $catalogue , $sha256 , strlen( $content ) , $trashed ) ;

        $this->model->records[ array_key_last( $this->model->records ) ][ Schema::ENCODING_FORMAT ] = ImageMimeType::SVG ;

        return $sha256 ;
    }

    public function testTheTypesOfFileTheMediaLibraryDoesNotTakeAreAlerts() :void
    {
        $doctor = new MediaDoctor
        (
            new Catalogues
            ([
                new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 50 ) ,
                new Catalogue( 'notes'   , 'Notes'   , [ 'text/plain' , 'application/pdf' , 'text/*' ] , 50 ) ,
            ]) ,
            new Storages( [ 'disk' => $this->storage ] ) ,
            $this->model ,
            clock : fn() :int => self::NOW ,
            types : MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'text/plain' , 'text/html' ] ] , [] )
        ) ;

        $alerts = $doctor->alerts( $doctor->diagnose() ) ;

        $this->assertCount( 2 , $alerts ) ;
        $this->assertStringContainsString( '"text/html"' , $alerts[ 0 ] ) ;
        $this->assertSame( 'The catalogue "notes" names types of file the media library does not take : application/pdf, text/* — it admits no file of them.' , $alerts[ 1 ] ) ;
    }

    public function testRecordsAndFilesThatAgreeRaiseNothing() :void
    {
        $this->record( '1' , 'posters' , $this->store( 'spring fair' ) , 11 ) ;
        $this->record( '2' , 'notes'   , $this->store( 'autumn' )      , 6  ) ;

        $doctor    = $this->doctor() ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertTrue( $diagnosis->agrees() ) ;
        $this->assertSame( [] , $diagnosis->orphans ) ;
        $this->assertSame( [] , $doctor->alerts( $diagnosis ) ) ;
        $this->assertEquals( new StorageRoom( 5_000 , 10_000 , 2 , 17 ) , $diagnosis->storages[ 'disk' ] ) ;
        $this->assertFalse( $diagnosis->verified ) ;
    }

    public function testOnlyTheRecordsThatNameAStorageAreReadWithTheFieldsTheChecksNeed() :void
    {
        $this->record( '1' , 'posters' , hash( 'sha256' , 'far away' ) , 8 , nature : MediaNature::REMOTE ) ;
        $this->record( '2' , 'posters' , '' , 8 ) ;

        $this->assertTrue( $this->doctor()->diagnose()->agrees() , 'a remote media has no file here, nor has a record without a hash' ) ;
        $this->assertSame( MediaDoctor::FIELDS , $this->model->streams[ 0 ][ Arango::QUERY_FIELDS ] ) ;
        $this->assertSame( [ 'doc.storage != null' ] , $this->model->streams[ 0 ][ Arango::CONDITIONS ] ) ;
    }

    public function testThePictureOfAMediaOfAnotherSiteIsCheckedAndNeverPruned() :void
    {
        $picture = $this->store( 'its picture' ) ;
        $lost    = hash( 'sha256' , 'lost picture' ) ;

        touch( $this->directory . '/storage/' . hashPath( $picture ) , self::NOW - 8 * 86400 ) ;

        foreach ( [ '1' => $picture , '2' => $lost ] as $key => $sha256 )
        {
            $this->model->records[] =
            [
                Schema::_KEY          => (string) $key ,
                MediaProp::CATALOGUE  => 'posters' ,
                MediaProp::COMPANIONS => [ [ MediaCompanion::ROLE => MediaCompanionRole::THUMBNAIL , Schema::SHA256 => $sha256 , Schema::CONTENT_SIZE => 11 ] ] ,
                MediaProp::NATURE     => MediaNature::EMBEDDED ,
                MediaProp::STORAGE    => 'disk' ,
            ] ;
        }

        $doctor    = $this->doctor() ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertSame( [] , $diagnosis->orphans ) ;
        $this->assertEquals( [ new FileIssue( '2' , 'posters' , 'disk' , $lost , companion : MediaCompanionRole::THUMBNAIL ) ] , $diagnosis->missing , 'it has no file of its own' ) ;

        $doctor->prune( $diagnosis , apply : true ) ;

        $this->assertTrue( $this->storage->has( $picture ) ) ;
    }

    public function testARecordWithoutItsFileIsALoss() :void
    {
        $sha256 = hash( 'sha256' , 'gone' ) ;

        $this->record( '1' , 'posters' , $sha256 , 4 ) ;
        $this->record( '2' , 'posters' , $sha256 , 4 , storage : 'cloud' ) ;

        $doctor    = $this->doctor() ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertFalse( $diagnosis->agrees() ) ;
        $this->assertEquals
        (
            [
                new FileIssue( '1' , 'posters' , 'disk'  , $sha256 ) ,
                new FileIssue( '2' , 'posters' , 'cloud' , $sha256 ) ,
            ] ,
            $diagnosis->missing ,
            'a storage no longer declared loses its files too'
        ) ;
        $this->assertSame( [ '2 record(s) without their file.' ] , $doctor->alerts( $diagnosis ) ) ;
    }

    public function testTheFilesKeptWithAMediaAreCheckedAsItsOwn() :void
    {
        $lost  = hash( 'sha256' , 'lost page' ) ;
        $heavy = $this->store( 'heavy page' ) ;
        $bad   = $this->store( 'bad page' ) ;

        chmod( $this->directory . '/storage/' . hashPath( $bad ) , 0640 ) ;
        file_put_contents( $this->directory . '/storage/' . hashPath( $bad ) , 'dab page' ) ;

        $this->record( '1' , 'posters' , $this->store( 'one'   ) , 3 ) ;
        $this->record( '2' , 'posters' , $this->store( 'two'   ) , 3 ) ;
        $this->record( '3' , 'posters' , $this->store( 'three' ) , 5 ) ;

        foreach ( [ [ $lost , 9 ] , [ $heavy , 12 ] , [ $bad , 8 ] ] as $index => [ $sha256 , $size ] )
        {
            $this->model->records[ $index ][ MediaProp::COMPANIONS ] = [ [ MediaCompanion::ROLE => MediaCompanionRole::THUMBNAIL , Schema::SHA256 => $sha256 , Schema::CONTENT_SIZE => $size ] ] ;
        }

        $doctor    = $this->doctor() ;
        $diagnosis = $doctor->diagnose( verify : true ) ;

        $this->assertEquals( [ new FileIssue( '1' , 'posters' , 'disk' , $lost , companion : MediaCompanionRole::THUMBNAIL ) ] , $diagnosis->missing ) ;
        $this->assertEquals( [ new FileIssue( '2' , 'posters' , 'disk' , $heavy , 12 , 10 , MediaCompanionRole::THUMBNAIL ) ] , $diagnosis->mismatched ) ;
        $this->assertEquals( [ new FileIssue( '3' , 'posters' , 'disk' , $bad , companion : MediaCompanionRole::THUMBNAIL ) ] , $diagnosis->corrupt ) ;
        $this->assertSame( [] , $diagnosis->orphans , 'a file kept with a media is no orphan' ) ;

        $this->assertSame
        (
            [
                '1 file(s) kept with a media are missing : its picture or its subtitles, not its content.' ,
                '1 file(s) that do not weigh what their record says.' ,
                '1 file(s) that no longer give their hash.' ,
            ] ,
            $doctor->alerts( $diagnosis )
        ) ;
    }

    public function testAFileThatDoesNotWeighWhatItsRecordSaysIsReported() :void
    {
        $sha256 = $this->store( 'spring fair' ) ;

        $this->record( '1' , 'posters' , $sha256 , 12 ) ;

        $doctor    = $this->doctor() ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertEquals( [ new FileIssue( '1' , 'posters' , 'disk' , $sha256 , 12 , 11 ) ] , $diagnosis->mismatched ) ;
        $this->assertSame( [ '1 file(s) that do not weigh what their record says.' ] , $doctor->alerts( $diagnosis ) ) ;
    }

    public function testAFileThatNoLongerGivesItsHashIsFoundOnlyWhenItIsReadAgain() :void
    {
        $sha256 = $this->store( 'spring fair' ) ;
        $file   = $this->directory . '/storage/' . hashPath( $sha256 ) ;

        chmod( $file , 0640 ) ;
        file_put_contents( $file , 'SPRING FAIR' ) ;

        $this->record( '1' , 'posters' , $sha256 , 11 ) ;

        $doctor = $this->doctor() ;

        $this->assertTrue( $doctor->diagnose()->agrees() , 'same weight : only the content tells' ) ;

        $diagnosis = $doctor->diagnose( verify : true ) ;

        $this->assertTrue( $diagnosis->verified ) ;
        $this->assertEquals( [ new FileIssue( '1' , 'posters' , 'disk' , $sha256 ) ] , $diagnosis->corrupt ) ;
        $this->assertSame( [ '1 file(s) that no longer give their hash.' ] , $doctor->alerts( $diagnosis ) ) ;
    }

    /**
     * On a disk, then on a storage that keeps no local file.
     */
    #[TestWith( [ true  ] )]
    #[TestWith( [ false ] )]
    public function testASvgThatIsNotSafeIsAnAlertAndStaysAsItIs( bool $local ) :void
    {
        $this->storage->local = $local ;

        $trapped = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script></svg>' ;

        $sha256 = $this->drawing( '1' , 'posters' , $trapped ) ;

        $this->drawing( '2' , 'notes' , $trapped ) ;
        $this->drawing( '3' , 'notes' , '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h4"/></svg>' ) ;

        $doctor    = $this->doctor() ;
        $diagnosis = $doctor->diagnose() ;
        $threats   = [ SvgThreat::EVENT , SvgThreat::SCRIPT ] ;

        $this->assertEquals
        (
            [
                new FileIssue( '1' , 'posters' , 'disk' , $sha256 , threats : $threats ) ,
                new FileIssue( '2' , 'notes'   , 'disk' , $sha256 , threats : $threats ) ,
            ] ,
            $diagnosis->unsafe ,
            'each record that holds it is named'
        ) ;
        $this->assertTrue( $diagnosis->agrees() , 'the file is the one its record says' ) ;
        $this->assertContains( '2 SVG(s) that are not safe : they carry code, load something from elsewhere, or cannot be read.' , $doctor->alerts( $diagnosis ) ) ;
        $this->assertTrue( $this->storage->has( $sha256 ) ) ;
    }

    public function testASvgOfTheTrashOrATextThatLooksLikeOneIsNoAlert() :void
    {
        $trapped = '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>' ;

        $this->drawing( '1' , 'notes' , $trapped , '2027-01-12T09:30:00Z' ) ;
        $this->record ( '2' , 'notes' , $this->store( $trapped ) , strlen( $trapped ) ) ;

        $doctor    = $this->doctor() ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertSame( [] , $diagnosis->unsafe ) ;
        $this->assertSame( [] , $doctor->alerts( $diagnosis ) ) ;
    }

    public function testAFileSeveralRecordsHoldIsNoOrphan() :void
    {
        $sha256 = $this->store( 'spring fair' ) ;

        $this->record( '1' , 'posters' , $sha256 , 11 ) ;
        $this->record( '2' , 'notes'   , $sha256 , 11 , '2027-01-12T09:30:00Z' ) ;

        $diagnosis = $this->doctor()->diagnose() ;

        $this->assertTrue( $diagnosis->agrees() ) ;
        $this->assertSame( [] , $diagnosis->orphans ) ;
        $this->assertSame( 1 , $diagnosis->storages[ 'disk' ]->files ) ;
    }

    public function testAFileNoRecordHoldsIsReportedWithoutAnAlert() :void
    {
        $sha256 = $this->store( 'lost' ) ;

        touch( $this->directory . '/storage/' . hashPath( $sha256 ) , 1_700_000_000 ) ;

        $doctor    = $this->doctor() ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertTrue( $diagnosis->agrees() ) ;
        $this->assertEquals( [ new OrphanFile( 'disk' , $sha256 , 4 , 1_700_000_000 ) ] , $diagnosis->orphans ) ;
        $this->assertSame( [] , $doctor->alerts( $diagnosis ) ) ;
    }

    public function testTheRoomOfEachCatalogueCountsItsTrash() :void
    {
        $this->record( '1' , 'posters' , $this->store( 'aaaa' ) , 40 ) ;
        $this->record( '2' , 'posters' , $this->store( 'bbbb' ) , 30 , '2027-01-12T09:30:00Z' ) ;
        $this->record( '3' , 'archives' , $this->store( 'cccc' ) , 4 ) ;

        $rooms = $this->doctor()->diagnose()->catalogues ;

        $this->assertEquals( new CatalogueRoom( 2 , 70 , 1 , 30 , 100 ) , $rooms[ 'posters'  ] ) ;
        $this->assertEquals( new CatalogueRoom( 0 , 0  , 0 , 0  , null ) , $rooms[ 'notes'    ] , 'a declared catalogue without records' ) ;
        $this->assertEquals( new CatalogueRoom( 1 , 4  , 0 , 0  , null ) , $rooms[ 'archives' ] , 'a catalogue no longer declared' ) ;
        $this->assertEqualsWithDelta( 0.7 , $rooms[ 'posters' ]->share() , 0.0001 ) ;
        $this->assertNull( $rooms[ 'notes' ]->share() ) ;
    }

    public function testACatalogueNearItsRoomAlerts() :void
    {
        $this->record( '1' , 'posters' , $this->store( str_repeat( 'a' , 44 ) ) , 44 ) ;
        $this->record( '2' , 'posters' , $this->store( str_repeat( 'b' , 45 ) ) , 45 ) ;

        $doctor = $this->doctor() ;

        $this->assertSame( [] , $doctor->alerts( $doctor->diagnose() ) , '89 % : not yet' ) ;

        $this->record( '3' , 'posters' , $this->store( 'c' ) , 1 ) ;

        $this->assertSame( [ 'The catalogue "posters" takes 90 B of its 100 B (90 %).' ] , $doctor->alerts( $doctor->diagnose() ) ) ;
    }

    public function testAStorageUnderTheRoomOfTheAlertAlerts() :void
    {
        $doctor = $this->doctor( alertFreeBytes : 6_000 ) ;

        $this->assertSame( [ 'The storage "disk" has 4.88 KB left, under the 5.86 KB of the alert.' ] , $doctor->alerts( $doctor->diagnose() ) ) ;

        $this->storage->free = 6_000 ;

        $this->assertSame( [] , $doctor->alerts( $doctor->diagnose() ) , 'exactly the room of the alert : no alert' ) ;
    }

    public function testEachStorageAlertsUnderItsOwnRoom() :void
    {
        mkdir( $this->directory . '/archive' ) ;

        $archive = new RoomStorage( new DiskStorage( $this->directory . '/archive' ) , free : 1_000 , total : 10_000 ) ;

        $doctor = new MediaDoctor
        (
            new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 50 ) ] ) ,
            new Storages( [ 'disk' => $this->storage , 'archive' => $archive ] , alertFreeBytes : [ 'archive' => 2_000 ] ) ,
            $this->model
        ) ;

        $this->assertSame( [ 'The storage "archive" has 1000 B left, under the 1.95 KB of the alert.' ] , $doctor->alerts( $doctor->diagnose() ) , 'the disk gives no room of alert' ) ;
    }

    public function testAStorageThatCannotBeReadAlerts() :void
    {
        $doctor = new MediaDoctor
        (
            new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 50 , storage : 'disk' ) ] ) ,
            new Storages( [ 'disk' => $this->storage ] , unreadable : [ 'archive' => 'The storage "archive" names a driver it does not know : "cloud".' ] ) ,
            $this->model
        ) ;

        $this->assertSame( [ 'The storage "archive" cannot be read : The storage "archive" names a driver it does not know : "cloud".' ] , $doctor->alerts( $doctor->diagnose() ) ) ;
    }

    public function testACatalogueThatCannotBeReadAlerts() :void
    {
        $doctor = new MediaDoctor
        (
            new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 50 , storage : 'disk' ) ] , [ 'posters' => 'The catalogue "posters" takes images : it needs its maxPixels.' ] ) ,
            new Storages( [ 'disk' => $this->storage ] ) ,
            $this->model
        ) ;

        $this->assertSame( [ 'The catalogue "posters" cannot be read : The catalogue "posters" takes images : it needs its maxPixels.' ] , $doctor->alerts( $doctor->diagnose() ) ) ;
    }

    public function testAPropertyWhoseCataloguesTakeNoFileAlerts() :void
    {
        $properties = new MediaPropertiesModel() ;

        $properties->documents =
        [
            'shops.logo'  => [ Schema::_KEY => 'shops.logo'  , MediaPropertyField::CATALOGUES => [ 'drafts' ] ] ,
            'shops.photo' => [ Schema::_KEY => 'shops.photo' , MediaPropertyField::CATALOGUES => [ 'notes' ] ] ,
            'shops.sheet' => [ Schema::_KEY => 'shops.sheet' , MediaPropertyField::CATALOGUES => [ 'invoices' ] ] ,
        ] ;

        $doctor = new MediaDoctor
        (
            new Catalogues
            ([
                new Catalogue( 'notes'  , 'Notes'  , [ 'text/plain' ] , 50 , storage : 'disk' ) ,
                new Catalogue( 'drafts' , 'Drafts' , [ 'text/plain' ] , 50 , storage : 'disk' , active : false ) ,
            ]) ,
            new Storages( [ 'disk' => $this->storage ] ) ,
            $this->model ,
            properties : $properties
        ) ;

        $this->assertSame
        (
            [
                'The property of media "shops.logo" : archivedCatalogues.' ,
                'The property of media "shops.sheet" : unknownCatalogue.' ,
            ] ,
            $doctor->alerts( $doctor->diagnose() )
        ) ;
    }

    public function testTheCopiesOfAStorageAreMeasuredAndAreNoOrphans() :void
    {
        mkdir( $this->directory . '/copies' ) ;
        mkdir( $this->directory . '/plain'  ) ;

        $copies = new RoomStorage( new DiskStorage( $this->directory . '/copies' ) , free : 3_000 , total : 10_000 ) ;
        $copy   = $this->directory . '/copy' ;

        file_put_contents( $copy , 'a copy' ) ;
        $copies->put( hash( 'sha256' , 'a copy' ) , $copy ) ;

        $doctor = new MediaDoctor
        (
            new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 50 ) ] ) ,
            new Storages
            (
                [ 'disk' => $this->storage , 'plain' => new DiskStorage( $this->directory . '/plain' ) ] ,
                [ 'disk' => $copies , 'plain' => new PlainStorage( new DiskStorage( $this->directory . '/plain' ) ) ]
            ) ,
            $this->model
        ) ;

        $diagnosis = $doctor->diagnose() ;

        $this->assertEquals( new StorageRoom( 3_000 , 10_000 , 1 , 6 ) , $diagnosis->copies[ 'disk' ] ) ;
        $this->assertEquals( new StorageRoom() , $diagnosis->copies[ 'plain' ] , 'a storage of copies that does not list itself' ) ;
        $this->assertSame( [] , $diagnosis->orphans , 'a copy is no file of the originals' ) ;
        $this->assertSame( [] , $doctor->diagnose()->missing ) ;
    }

    public function testAStorageThatDoesNotListItselfTellsNothing() :void
    {
        $doctor = new MediaDoctor
        (
            new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 50 ) ] ) ,
            new Storages( [ 'disk' => new PlainStorage( new DiskStorage( $this->directory . '/storage' ) ) ] , alertFreeBytes : [ 'disk' => PHP_INT_MAX ] ) ,
            $this->model
        ) ;

        $this->store( 'lost' ) ;

        $diagnosis = $doctor->diagnose() ;

        $this->assertEquals( new StorageRoom() , $diagnosis->storages[ 'disk' ] ) ;
        $this->assertSame( [] , $diagnosis->orphans , 'it cannot be searched' ) ;
        $this->assertSame( [] , $doctor->alerts( $diagnosis ) , 'nor measured' ) ;
    }

    public function testThePruneRemovesOnlyTheOldFilesStillHeldByNoRecord() :void
    {
        $old    = $this->store( 'old' ) ;
        $young  = $this->store( 'young' ) ;
        $taken  = $this->store( 'taken' ) ;

        $day = 86400 ;

        touch( $this->directory . '/storage/' . hashPath( $old   ) , self::NOW - 8 * $day ) ;
        touch( $this->directory . '/storage/' . hashPath( $young ) , self::NOW - 6 * $day ) ;
        touch( $this->directory . '/storage/' . hashPath( $taken ) , self::NOW - 8 * $day ) ;

        $doctor    = $this->doctor() ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertCount( 3 , $diagnosis->orphans ) ;

        $this->record( '1' , 'notes' , $taken , 5 ) ; // its record arrives after the diagnosis

        $listed = $doctor->prune( $diagnosis ) ;

        $this->assertSame( [ $old ] , array_map( fn( OrphanFile $orphan ) :string => $orphan->key , $listed ) ) ;
        $this->assertTrue( $this->storage->has( $old ) , 'listed only' ) ;

        $removed = $doctor->prune( $diagnosis , apply : true ) ;

        $this->assertEquals( $listed , $removed ) ;
        $this->assertFalse( $this->storage->has( $old ) ) ;
        $this->assertTrue( $this->storage->has( $young ) ) ;
        $this->assertTrue( $this->storage->has( $taken ) ) ;
    }

    public function testThePruneLeavesAFileAMediaHasTakenSinceTheDiagnosis() :void
    {
        $picture = $this->store( 'first page' ) ;

        touch( $this->directory . '/storage/' . hashPath( $picture ) , self::NOW - 8 * 86400 ) ;

        $doctor    = $this->doctor() ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertCount( 1 , $diagnosis->orphans ) ;

        $this->record( '1' , 'notes' , $this->store( 'notes' ) , 5 ) ;
        $this->model->records[ 0 ][ MediaProp::COMPANIONS ] = [ [ MediaCompanion::ROLE => MediaCompanionRole::THUMBNAIL , Schema::SHA256 => $picture ] ] ;

        $this->assertSame( [] , $doctor->prune( $diagnosis , apply : true ) ) ;
        $this->assertTrue( $this->storage->has( $picture ) ) ;
    }

    public function testAFileIsKeptAtLeastOneDay() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->doctor( pruneAfterDays : 0 ) ;
    }

    public function testWithoutTheLinksAndTheCopiesTheDiagnosisTellsNothingOfThem() :void
    {
        $doctor = $this->doctor() ;

        $this->assertNull( $doctor->diagnose()->links ) ;
        $this->assertNull( $doctor->pruneLinks( true ) ) ;
        $this->assertNull( $doctor->pruneCopies( true ) ) ;
    }

    public function testTheRecordsOfTheTrashWithoutTheirDayOfPurgeAreCountedAndNeverDisagree() :void
    {
        $this->record( '1' , 'posters' , $this->store( 'spring fair' ) , 11 , '2027-01-01T00:00:00Z' ) ;
        $this->record( '2' , 'notes'   , $this->store( 'autumn' )      , 6  , '2027-01-01T00:00:00Z' ) ;
        $this->record( '3' , 'notes'   , $this->store( 'winter' )      , 6  ) ;

        $this->model->records[ 1 ][ MediaProp::PURGE_DATE ] = '2027-01-31T00:00:00Z' ;

        $diagnosis = $this->doctor()->diagnose() ;

        $this->assertSame( [ '1' ] , $diagnosis->undated ) ;
        $this->assertTrue( $diagnosis->agrees() ) ;
    }

    public function testTheBrokenLinksAreCountedAndNeverAlert() :void
    {
        $links = new MediaLinksModel() ;

        $links->insert( [ Arango::DOC => [ Schema::_FROM => 'places/12' , Schema::ADDITIONAL_TYPE => 'shops' , Schema::_TO => 'medias/1' , 'property' => 'logo' , 'position' => 0 ] ] ) ;
        $links->insert( [ Arango::DOC => [ Schema::_FROM => 'places/13' , Schema::ADDITIONAL_TYPE => 'shops' , Schema::_TO => 'medias/2' , 'property' => 'logo' , 'position' => 0 ] ] ) ;

        $links->gone = [ 'places/13' ] ;

        $attacher = new MediaAttacher
        (
            $links ,
            $this->createStub( GetModel::class ) ,
            new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) , new Catalogues( [] ) ) ,
            'medias'
        ) ;

        $doctor    = new MediaDoctor( new Catalogues( [] ) , new Storages( [ 'disk' => $this->storage ] ) , $this->model , attacher : $attacher ) ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertCount( 1 , $diagnosis->links ?? [] ) ;
        $this->assertTrue( $diagnosis->agrees() ) ;
        $this->assertSame( [] , $doctor->alerts( $diagnosis ) ) ;

        $this->assertCount( 1 , $doctor->pruneLinks() ?? [] , 'a dry run' ) ;
        $this->assertCount( 2 , $links->edges ) ;
        $this->assertCount( 1 , $doctor->pruneLinks( true ) ?? [] ) ;
        $this->assertCount( 1 , $links->edges ) ;
    }

    public function testAWrongMarkOfAClosedFolderIsAnAlert() :void
    {
        $folders = new MediaFoldersModel() ;
        $records = new MediaRecordsModel() ;
        $key     = $folders->add( 'Contracts' , 'posters' ) ;

        $folders->update( [ 'value' => $key , 'doc' => [ MediaProp::CLOSED => true , MediaProp::CLOSED_IN => $key ] ] ) ;

        $records->records[] = [ Schema::_KEY => '1' , MediaProp::ANCESTORS => [ $key ] ] ;

        $doctor    = new MediaDoctor( new Catalogues( [] ) , new Storages( [ 'disk' => $this->storage ] ) , $this->model , folders : new MediaFolders( $folders , $records ) ) ;
        $diagnosis = $doctor->diagnose() ;

        $this->assertSame( [ '1' ] , array_column( $diagnosis->misplaced ?? [] , Schema::_KEY ) ) ;
        $this->assertSame( [ '1 media or folder(s) whose mark of a closed folder is wrong.' ] , $doctor->alerts( $diagnosis ) ) ;
        $this->assertNull( $this->doctor()->diagnose()->misplaced , 'without the folders, not looked for' ) ;
    }

    public function testTheSitesTheInstanceDoesNotKeepAreAlerts() :void
    {
        $doctor = new MediaDoctor
        (
            new Catalogues
            ([
                new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 50 , embeds : [ YouTube::NAME ] ) ,
                new Catalogue( 'notes'   , 'Notes'   , [ 'text/plain' ] , 50 , embeds : [ YouTube::NAME , Vimeo::NAME ] ) ,
            ]) ,
            new Storages( [ 'disk' => $this->storage ] ) ,
            $this->model ,
            clock  : fn() :int => self::NOW ,
            embeds : MediaEmbeds::fromConfig( [ MediaConfig::EMBEDS => [ MediaConfig::SERVICES => [ YouTube::NAME , 'elsewhere' ] ] ] )
        ) ;

        $alerts = $doctor->alerts( $doctor->diagnose() ) ;

        $this->assertCount( 2 , $alerts ) ;
        $this->assertStringContainsString( '"elsewhere"' , $alerts[ 0 ] ) ;
        $this->assertSame( 'The catalogue "notes" names sites whose media the media library does not take : vimeo — it admits none of them.' , $alerts[ 1 ] ) ;
    }

    /**
     * A resource removed while nothing listened leaves its links broken : its media leave when the links are pruned.
     */
    public function testThePruneOfTheLinksLetsGoTheMediaSentForAResourceThatIsGone() :void
    {
        $links      = new MediaLinksModel() ;
        $records    = new MediaRecordsModel() ;
        $shops      = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;
        $catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'application/pdf' ] , 1048576 ) ] ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $shops ] ) , $catalogues ) ;
        $storages   = new Storages( [ 'disk' => $this->storage ] ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] , 'max' => 5 , 'onRemove' => 'trash' ] ) ;

        foreach ( [ '1' , '2' ] as $key )
        {
            $records->records[] = [ Schema::_KEY => $key , MediaProp::CATALOGUE => 'posters' , Schema::ENCODING_FORMAT => 'application/pdf' , Schema::CONTENT_SIZE => 5 , MediaProp::TRASHED => null ] ;
        }

        $attacher = new MediaAttacher( $links , $records , $properties , 'medias' ) ;
        $releaser = new MediaReleaser( $attacher , $properties , $records , new MediaPurger( $catalogues , $storages , $records , attacher : $attacher ) , $catalogues ) ;
        $doctor   = new MediaDoctor( $catalogues , $storages , $this->model , attacher : $attacher , releaser : $releaser ) ;

        $attacher->attach( $shops , '13' , 'photos' , '1' , own : true ) ;
        $attacher->attach( $shops , '13' , 'photos' , '2' ) ;

        $links->gone = [ 'places/13' ] ;
        $released    = [] ;

        $this->assertCount( 2 , $doctor->pruneLinks( false , null , $released ) ?? [] ) ;
        $this->assertSame( [ 1 => 'trash' ] , $released , 'told' ) ;
        $this->assertNull( $records->find( '1' )[ MediaProp::TRASHED ] ?? null , 'not done' ) ;

        $this->assertCount( 2 , $doctor->pruneLinks( true , null , $released ) ?? [] ) ;
        $this->assertSame( [ 1 => 'trash' ] , $released ) ;
        $this->assertIsString( $records->find( '1' )[ MediaProp::TRASHED ] ?? null ) ;
        $this->assertNull( $records->find( '2' )[ MediaProp::TRASHED ] ?? null , 'chosen in the media library' ) ;
        $this->assertSame( [] , $links->edges ) ;
    }

    /**
     * The diagnosis of the properties tells more than the model of the properties, which is then not asked.
     */
    public function testTheDiagnosisOfThePropertiesIsToldWithTheRest() :void
    {
        $model = new MediaPropertiesModel() ;
        $links = new MediaLinksModel() ;

        $model->documents = [ 'shops.logo' => [ Schema::_KEY => 'shops.logo' , 'resource' => 'shops' , 'name' => 'logo' , MediaPropertyField::CATALOGUES => [ 'invoices' ] ] ] ;

        $links->insert( [ Arango::DOC => [ Schema::_FROM => 'places/12' , Schema::ADDITIONAL_TYPE => 'shops' , Schema::_TO => 'medias/1' , 'property' => 'plan' , 'position' => 0 ] ] ) ;

        $catalogues = new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 50 , storage : 'disk' ) ] ) ;
        $resources  = new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' , fields : [ 'logo' => false , 'photos' => true ] ) ] ) ;
        $properties = new MediaProperties( $model , $resources , $catalogues ) ;

        $doctor = new MediaDoctor
        (
            $catalogues ,
            new Storages( [ 'disk' => $this->storage ] ) ,
            $this->model ,
            properties     : $model ,
            propertyDoctor : new MediaPropertyDoctor
            (
                $properties ,
                $resources ,
                new MediaAttacher( $links , $this->createStub( GetModel::class ) , $properties , 'medias' ) ,
                new MediaPropertyReview( $links , 'models:medias' , $catalogues )
            )
        ) ;

        $diagnosis = $doctor->diagnose() ;

        $this->assertSame
        (
            [
                'The property of media "shops.photos" is missing : its type of resource shows it, make it.' ,
                'The property of media "shops.logo" : unknownCatalogue.' ,
                '1 link(s) to the property of media "shops.plan", which is no longer there : destroy removes them.' ,
            ] ,
            $doctor->alerts( $diagnosis )
        ) ;

        $this->assertSame( [ 'shops.logo' ] , array_keys( $diagnosis->measures ?? [] ) ) ;
    }
}
