<?php

namespace tests\oihana\api\commands\medias ;

use InvalidArgumentException ;

use oihana\api\commands\medias\MediasCataloguesCommand ;
use oihana\api\enums\AuditResource ;
use oihana\api\enums\RoleName ;
use oihana\api\medias\MediaCatalogueRights ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\Storages ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\exceptions\http\Error409 ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\MockObject\Stub ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaCatalogueRecordsModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaRightsModel ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\enumerations\AuditActionType ;
use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasCataloguesCommand} : each action, the rights `create` gives, the trace it leaves.
 *
 * @package tests\oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasCataloguesCommand::class )]
final class MediasCataloguesCommandTest extends TestCase
{
    private MediaCatalogues $catalogues ;

    private string $directory ;

    private MediaPropertiesModel $model ;

    private MediaRightsModel $permissions ;

    /**
     * The edges written from a policy.
     *
     * @var list<string>
     */
    private array $policyEdges = [] ;

    /**
     * The edges written from a role.
     *
     * @var list<string>
     */
    private array $roleEdges = [] ;

    /**
     * The rows written in the audit.
     *
     * @var list<array<string, mixed>>
     */
    private array $traces = [] ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-catalogues-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory , 0700 , true ) ;

        $this->model       = new MediaPropertiesModel() ;
        $this->permissions = new MediaRightsModel() ;
        $this->catalogues  = new MediaCatalogues( $this->model , new MediaCatalogueRecordsModel() , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ) ;
        $this->traces      = [] ;
        $this->roleEdges   = [] ;
        $this->policyEdges = [] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Edges that keep what they write, and refuse an edge already written.
     *
     * @param list<string> $written
     */
    private function edges( array &$written ) :Edges&Stub
    {
        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' ] )->getStub() ;

        $edges->method( 'insertEdge' )->willReturnCallback( function( string $from , string $to ) use ( &$written ) :?object
        {
            $edge = $from . ' → ' . $to ;

            if ( in_array( $edge , $written , true ) )
            {
                throw new Error409( 'An edge already exists.' ) ;
            }

            $written[] = $edge ;

            return (object) [] ;
        }) ;

        return $edges ;
    }

    /**
     * Runs the command, its traces kept in {@see self::$traces}.
     *
     * @param array<string, mixed> $input
     */
    private function command( array $input ) :CommandTester
    {
        $audit = $this->createStub( Documents::class ) ;

        $audit->method( 'insert' )->willReturnCallback( function( array $init ) :object
        {
            $this->traces[] = $init[ Arango::DOC ] ;
            return (object) [ Schema::_KEY => (string) count( $this->traces ) ] ;
        }) ;

        $rights = new MediaCatalogueRights
        (
            $this->permissions ,
            new MediaRightsModel( [ [ Schema::_KEY => 'r1' , Schema::NAME => RoleName::SUPERADMIN ] ] ) ,
            new MediaRightsModel( [ [ Schema::_KEY => 'library_readers' , Schema::NAME => 'Library readers' ] ] ) ,
            $this->edges( $this->roleEdges ) ,
            $this->edges( $this->policyEdges ) ,
            '/medias' ,
            'medias'
        ) ;

        $tester = new CommandTester
        (
            new MediasCataloguesCommand
            (
                'command:medias:catalogues' ,
                ControllerContainer::create() ,
                [
                    MediasCataloguesCommand::CATALOGUES       => $this->catalogues ,
                    MediasCataloguesCommand::RIGHTS           => $rights ,
                    MediasCataloguesCommand::AUDIT_LOGS_MODEL => $audit ,
                ]
            )
        ) ;

        $tester->execute( $input ) ;

        return $tester ;
    }

    /**
     * Makes the catalogue `posters`, of images.
     */
    private function posters() :void
    {
        $this->catalogues->create( 'posters' , [ MediaCatalogue::MIME_TYPES => [ 'image/*' ] , MediaCatalogue::MAX_BYTES => 1024 , MediaCatalogue::MAX_PIXELS => 1000000 ] ) ;
    }

    public function testCreateMakesTheCatalogueAndGivesItsRights() :void
    {
        $tester = $this->command
        ([
            'action'           => 'create' ,
            'key'              => 'posters' ,
            '--types'          => [ 'image/webp,image/png' ] ,
            '--max-bytes'      => '1024' ,
            '--max-pixels'     => '1000000' ,
            '--public'         => 'true' ,
            '--alternate-name' => [ 'fr=Affiches' , 'en=Posters' ] ,
            '--size'           => [ 'thumb:160x160:cover' , 'medium:640' ] ,
            '--policy'         => [ 'library_readers' ] ,
        ]) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;

        $posters = $this->model->documents[ 'posters' ] ;

        $this->assertSame( [ 'image/webp' , 'image/png' ] , $posters[ MediaCatalogue::MIME_TYPES ] ) ;
        $this->assertSame( [ 'fr' => 'Affiches' , 'en' => 'Posters' ] , $posters[ Schema::ALTERNATE_NAME ] ) ;
        $this->assertTrue( $posters[ MediaCatalogue::PUBLIC ] ) ;
        $this->assertSame( [ 'thumb' , 'medium' ] , array_column( $posters[ MediaCatalogue::SIZES ] , 'name' ) ) ;
        $this->assertSame( 160 , $posters[ MediaCatalogue::SIZES ][ 0 ][ 'height' ] ) ;

        $this->assertSame( [ 'medias:catalogue.posters' , 'medias:upload.posters' , 'medias:manage.posters' , 'medias:publish.posters' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;
        $this->assertCount( 4 , $this->roleEdges ) ;
        $this->assertCount( 4 , $this->policyEdges ) ;

        $this->assertSame( [ 'medias.catalogues.create' , 'medias.catalogues.grant' ] , array_column( $this->traces , 'event' ) ) ;
        $this->assertSame( AuditActionType::CREATE , $this->traces[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( AuditResource::MEDIAS , $this->traces[ 0 ][ Oihana::RESOURCE ] ) ;
        $this->assertSame( 'posters' , $this->traces[ 0 ][ Oihana::RESOURCE_ID ] ) ;
    }

    public function testCreateRefusesAKeyAlreadyTakenOrAnUnknownPolicy() :void
    {
        $this->posters() ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'create' , 'key' => 'posters' , '--types' => [ 'text/plain' ] , '--max-bytes' => '100' ] )->getStatusCode() ) ;

        $tester = $this->command( [ 'action' => 'create' , 'key' => 'notes' , '--types' => [ 'text/plain' ] , '--max-bytes' => '100' , '--policy' => [ 'nobody' ] ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertArrayHasKey( 'notes' , $this->model->documents , 'the catalogue is made : grant gives its rights once the policy is there' ) ;
        $this->assertSame( [] , $this->permissions->documents ) ;
    }

    public function testGrantWritesTheMissingRightsOnly() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertCount( 4 , $this->permissions->documents ) ;
        $this->assertCount( 4 , $this->roleEdges ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'grant' , 'key' => 'notes' ] )->getStatusCode() ) ;
    }

    public function testChangeEmptiesAFieldWithAnEmptyValue() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--order' => '3' , '--max-total-bytes' => '4096' ] )->getStatusCode() ) ;
        $this->assertSame( 3 , $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--order' => '' ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ?? null ) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--max-bytes' => 'big' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--size' => [ 'thumb' ] ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'notes' , '--order' => '1' ] )->getStatusCode() ) ;
    }

    public function testTheFlagsAndTheState() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'protect' , 'key' => 'posters' , 'value' => 'true' ] )->getStatusCode() ) ;
        $this->assertTrue( $this->model->documents[ 'posters' ][ MediaCatalogue::PROTECTED ] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'archive' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertFalse( $this->model->documents[ 'posters' ][ Schema::ACTIVE ] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'restore' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertTrue( $this->model->documents[ 'posters' ][ Schema::ACTIVE ] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'system' , 'key' => 'posters' , 'value' => 'true' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'archive' , 'key' => 'posters' ] )->getStatusCode() , 'a system catalogue is never archived' ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'protect' , 'key' => 'posters' , 'value' => 'yes' ] )->getStatusCode() ) ;

        $this->assertSame( [ 'medias.catalogues.protect' , 'medias.catalogues.archive' , 'medias.catalogues.restore' , 'medias.catalogues.system' ] , array_column( $this->traces , 'event' ) ) ;
    }

    public function testListShowsEachCatalogue() :void
    {
        $this->posters() ;
        $this->catalogues->archive( 'posters' ) ;

        $tester = $this->command( [ 'action' => 'list' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'posters' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'archived' , $tester->getDisplay() ) ;
    }

    public function testExportThenImport() :void
    {
        $this->posters() ;

        $file = $this->directory . '/catalogues.json' ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'export' , 'key' => $file ] )->getStatusCode() ) ;

        $this->model->documents = [] ;

        $tester = $this->command( [ 'action' => 'import' , 'key' => $file ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'DRY-RUN' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->documents ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] )->getStatusCode() ) ;
        $this->assertArrayHasKey( 'posters' , $this->model->documents ) ;
        $this->assertSame( [ 'medias.catalogues.import' ] , array_column( $this->traces , 'event' ) ) ;
    }

    public function testImportReadsTheBlocksOfASeed() :void
    {
        $file = $this->directory . '/seed.toml' ;

        file_put_contents( $file , "[medias]\n\n[[medias.catalogues]]\nkey = \"notes\"\nname = \"Notes\"\nmimeTypes = [ \"text/plain\" ]\nmaxBytes = 100\n" ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] )->getStatusCode() ) ;
        $this->assertSame( 100 , $this->model->documents[ 'notes' ][ MediaCatalogue::MAX_BYTES ] ) ;
    }

    public function testAnUnknownActionFails() :void
    {
        $this->assertSame( 1 , $this->command( [ 'action' => 'destroy' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' ] )->getStatusCode() ) ;
    }

    public function testTheCommandNeedsItsCatalogues() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasCataloguesCommand( 'command:medias:catalogues' , ControllerContainer::create() , [] ) ;
    }
}
