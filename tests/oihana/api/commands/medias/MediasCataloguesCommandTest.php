<?php

namespace tests\oihana\api\commands\medias ;

use InvalidArgumentException ;

use oihana\api\commands\medias\MediasCataloguesCommand ;
use oihana\api\enums\AuditResource ;
use oihana\api\enums\RoleName ;
use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\embeds\Vimeo ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaCatalogueDestroyer ;
use oihana\api\medias\MediaCatalogueProperties ;
use oihana\api\medias\MediaCatalogueRights ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\MediaMover ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\MediaTypes ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\exceptions\http\Error409 ;
use oihana\files\storage\DiskStorage ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\MockObject\Stub ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaCatalogueRecordsModel ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaMoverModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaRecordsModel ;
use tests\oihana\api\medias\MediaRightsModel ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\enumerations\AuditActionType ;
use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\files\deleteDirectory ;
use function oihana\files\formatFileSize ;

/**
 * Tests of {@see MediasCataloguesCommand} : each action, the rights `create` gives, the trace it leaves ; a catalogue
 * emptied, destroyed, destroyed now ; the properties of media narrowed by a change.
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

    private MediaPropertiesModel $properties ;

    private MediaCatalogueRecordsModel $records ;

    private MediaRecordsModel $media ;

    private MediaRecordsModel $folders ;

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

        $this->model       = new MediaPropertiesModel( MediaCatalogue::class ) ;
        $this->permissions = new MediaRightsModel() ;
        $this->properties  = new MediaPropertiesModel() ;
        $this->records     = new MediaCatalogueRecordsModel() ;
        $this->media       = new MediaRecordsModel() ;
        $this->folders     = new MediaRecordsModel() ;
        $this->catalogues  = new MediaCatalogues
        (
            $this->model ,
            $this->records ,
            new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ,
            new MediaCatalogueProperties( $this->properties , new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) )
        ) ;
        $this->traces      = [] ;
        $this->roleEdges   = [] ;
        $this->policyEdges = [] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Edges that keep what they write, refuse an edge already written, and lead back to the vertices they were written
     * from.
     *
     * @param list<string> $written
     */
    private function edges( array &$written ) :Edges&Stub
    {
        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' , 'deleteEdgeTo' , 'getInboundVertices' ] )->getStub() ;

        $edges->method( 'getInboundVertices' )->willReturnCallback( function( string $to ) use ( &$written ) :array
        {
            $vertices = [] ;

            foreach ( $written as $edge )
            {
                [ $from , $vertex ] = explode( ' → ' , $edge ) ;

                if ( $vertex === $to )
                {
                    $vertices[] = (object) [ Schema::_KEY => $from ] ;
                }
            }

            return $vertices ;
        }) ;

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
     * @param array<string, mixed> $input       The arguments and the options.
     * @param list<string>         $answers     What is typed in the terminal.
     * @param bool                 $interactive Whether the command runs in a terminal.
     * @param array<string, mixed> $init        More options of the command.
     */
    private function command( array $input , array $answers = [] , bool $interactive = true , array $init = [] ) :CommandTester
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
                    ...$init ,
                ]
            )
        ) ;

        $tester->setInputs( $answers ) ;
        $tester->execute( $input , [ 'interactive' => $interactive ] ) ;

        return $tester ;
    }

    /**
     * Makes the catalogue `posters`, of images.
     */
    private function posters() :void
    {
        $this->catalogues->create( 'posters' , [ MediaCatalogue::MIME_TYPES => [ 'image/*' ] , MediaCatalogue::MAX_BYTES => 1024 , MediaCatalogue::MAX_PIXELS => 1000000 , MediaCatalogue::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 320 ] ] ] ) ;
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
        $this->assertNull( $posters[ Schema::AUTHOR ] ?? null , 'the console names no account : its trace keeps who ran it' ) ;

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

        $again = $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] ) ;

        $this->assertSame( 0 , $again->getStatusCode() ) ;
        $this->assertStringNotContainsString( 'medias:publish.posters' , $again->getDisplay() , 'the rights it holds, not those it could' ) ;
        $this->assertCount( 3 , $this->permissions->documents , 'not public : no capability to publish' ) ;
        $this->assertCount( 3 , $this->roleEdges ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'grant' , 'key' => 'notes' ] )->getStatusCode() ) ;
    }

    public function testACatalogueMadePublicReceivesTheCapabilityToPublishOnly() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] )->getStatusCode() ) ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'The capability that publishes is given to : superadmin.' , $tester->getDisplay() ) ;
        $this->assertContains( 'medias:publish.posters' , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;
        $this->assertCount( 4 , $this->roleEdges ) ;
        $this->assertContains( 'medias.catalogues.rights.publish' , array_column( $this->traces , 'event' ) ) ;

        $this->roleEdges = array_slice( $this->roleEdges , 0 , 3 ) ;

        $again = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] ) ;

        $this->assertSame( 0 , $again->getStatusCode() ) ;
        $this->assertStringContainsString( 'was public : no right changes' , $again->getDisplay() ) ;
        $this->assertCount( 3 , $this->roleEdges , 'the capability taken from the role by hand is not given back' ) ;
    }

    public function testACatalogueMadePublicGivesNothingToARoleThatDoesNotReadIt() :void
    {
        $this->posters() ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'the capability that publishes is given to none' , $tester->getDisplay() ) ;
        $this->assertSame( [ 'medias:publish.posters' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) , 'neither read, nor sent, nor managed : given back by none' ) ;
        $this->assertSame( [] , $this->roleEdges ) ;
    }

    public function testACatalogueMadeNotPublicLosesTheCapabilityToPublish() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] )->getStatusCode() ) ;
        $this->assertCount( 4 , $this->permissions->documents ) ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'false' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'medias:publish.posters' , $tester->getDisplay() ) ;
        $this->assertNotContains( 'medias:publish.posters' , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;
        $this->assertContains( 'medias.catalogues.rights.withdraw' , array_column( $this->traces , 'event' ) ) ;

        $again = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'false' ] ) ;

        $this->assertSame( 0 , $again->getStatusCode() ) ;
        $this->assertStringNotContainsString( 'withdrawn' , $again->getDisplay() , 'nothing left to take away : nothing said' ) ;
    }

    public function testAnImportThatMakesACatalogueNotPublicTakesAwayTheCapabilityToPublish() :void
    {
        $this->posters() ;

        $file = $this->directory . '/catalogues.json' ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'export' , 'key' => $file ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->command( [ 'action' => 'grant' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--public' => 'true' ] )->getStatusCode() ) ;
        $this->assertCount( 4 , $this->permissions->documents ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'import' , 'key' => $file ] )->getStatusCode() ) ;
        $this->assertCount( 4 , $this->permissions->documents , 'without --yes : nothing' ) ;

        $tester = $this->command( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'posters · updated' , $tester->getDisplay() ) ;
        $this->assertNotContains( 'medias:publish.posters' , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;
        $this->assertCount( 3 , $this->permissions->documents , 'the other capabilities stay' ) ;
    }

    public function testChangeEmptiesAFieldWithAnEmptyValue() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--order' => '3' , '--max-total-bytes' => '4096' ] )->getStatusCode() ) ;
        $this->assertSame( 3 , $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--order' => '' ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ?? null ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--color' => '#F59E0B' ] )->getStatusCode() ) ;
        $this->assertSame( '#F59E0B' , $this->model->documents[ 'posters' ][ MediaCatalogue::COLOR ] ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--color' => 'orange' ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--color' => '' ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::COLOR ] ?? null ) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--max-bytes' => 'big' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--size' => [ 'thumb' ] ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'notes' , '--order' => '1' ] )->getStatusCode() ) ;
    }

    public function testChangeReadsWhatIsMadeOnTheSpot() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--capture' => [ 'voice:120' , 'video' , 'photo' ] ] )->getStatusCode() ) ;
        $this->assertSame
        (
            [ [ 'additionalType' => 'voice' , 'maxDuration' => 120 ] , [ 'additionalType' => 'video' , 'maxDuration' => 60 ] , [ 'additionalType' => 'photo' ] ] ,
            $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ]
        ) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--capture' => [ 'voice:long' ] ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--capture' => [ 'screen' ] ] )->getStatusCode() ) ;
        $this->assertCount( 3 , $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ] , 'a value refused changes nothing' ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--capture' => [ '' ] ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ] ) ;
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

    public function testTypesShowsTheTypesOfFileAndWhatTheInstanceKeeps() :void
    {
        $tester = $this->command( [ 'action' => 'types' ] , init :
        [
            MediasCataloguesCommand::TYPES => MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'image/*' , 'text/html' ] ] , [ 'JPEG' ] ) ,
        ]) ;

        $display = preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertMatchesRegularExpression( '# image/jpeg image jpeg, jpg yes yes yes #' , $display ) ;
        $this->assertMatchesRegularExpression( '# image/heic image heic yes NO yes #' , $display ) ;
        $this->assertMatchesRegularExpression( '# application/pdf document pdf no yes no #' , $display ) ;
        $this->assertStringContainsString( 'image/* covers' , $display ) ;
        $this->assertStringContainsString( 'text/html' , $display , 'what the configuration could not give' ) ;
    }

    public function testCreateRefusesATypeTheMediaLibraryDoesNotTake() :void
    {
        $tester = $this->command( [ 'action' => 'create' , 'key' => 'notes' , '--types' => [ 'text/html' ] , '--max-bytes' => '100' ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'text/html' , $tester->getDisplay() ) ;
        $this->assertNull( $this->catalogues->find( 'notes' ) ) ;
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

    public function testListCountsTheMediaApartFromTheTrash() :void
    {
        $this->posters() ;

        $this->records->counts     = [ 'posters' => 7 ] ;
        $this->records->trash      = [ 'posters' => 3 ] ;
        $this->records->bytes      = [ 'posters' => 31457280 ] ;
        $this->records->trashBytes = [ 'posters' => 9437184 ] ;

        $display = $this->command( [ 'action' => 'list' ] )->getDisplay() ;

        $this->assertStringContainsString( 'Media' , $display ) ;
        $this->assertStringContainsString( 'Trash' , $display ) ;
        $this->assertStringNotContainsString( 'Records' , $display ) ;
        $this->assertMatchesRegularExpression( '/posters .*\s7\s+.*\s3 \(' . preg_quote( formatFileSize( 9437184 ) , '/' ) . '\)/' , $display ) ;
    }

    public function testListCountsTheMediaItsTypesNoLongerTake() :void
    {
        $this->posters() ;

        $this->records->formats =
        [
            [ 'posters' , 'image/webp' , false , 2 ] ,
            [ 'posters' , 'video/mp4'  , false , 7 ] ,
        ] ;

        $display = $this->command( [ 'action' => 'list' ] )->getDisplay() ;

        $this->assertStringContainsString( 'Unadmitted' , $display ) ;
        $this->assertMatchesRegularExpression( '/posters .*\s7\s/' , $display ) ;
    }

    public function testListNamesACatalogueOfImagesWithoutTheSizesOfItsCopies() :void
    {
        $this->posters() ;

        $display = $this->command( [ 'action' => 'list' ] )->getDisplay() ;

        $this->assertStringNotContainsString( MediasCataloguesCommand::NO_COPIES , $display , 'posters names its sizes' ) ;

        $this->model->documents[ 'posters' ][ MediaCatalogue::SIZES ] = [] ;

        $display = preg_replace( '/\s+/' , ' ' , $this->command( [ 'action' => 'list' ] )->getDisplay() ) ;

        $this->assertStringContainsString( MediasCataloguesCommand::NO_COPIES , $display ) ;
        $this->assertStringContainsString( 'posters takes images without the sizes of their copies' , $display ) ;
        $this->assertStringContainsString( '--copies none' , $display ) ;
    }

    public function testCreateRefusesACatalogueOfImagesWithoutTheSizesOfItsCopies() :void
    {
        $tester = $this->command
        ([
            'action'       => 'create' ,
            'key'          => 'logos' ,
            '--types'      => [ 'image/png' ] ,
            '--max-bytes'  => '1024' ,
            '--max-pixels' => '1000000' ,
        ]) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'sizes of their copies' , preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ) ;
        $this->assertArrayNotHasKey( 'logos' , $this->model->documents ) ;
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
        $this->assertSame( 1 , $this->command( [ 'action' => 'explode' , 'key' => 'posters' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'change' ] )->getStatusCode() ) ;
    }

    public function testTheCommandNeedsItsCatalogues() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasCataloguesCommand( 'command:medias:catalogues' , ControllerContainer::create() , [] ) ;
    }

    /**
     * The options that empty and destroy a catalogue : the destroyer, the directory of the backups.
     *
     * @return array<string, mixed>
     */
    private function destroying( ?MediaAttacher $attacher = null ) :array
    {
        $rights = new MediaCatalogueRights
        (
            $this->permissions ,
            new MediaRightsModel( [ [ Schema::_KEY => 'r1' , Schema::NAME => RoleName::SUPERADMIN ] ] ) ,
            new MediaRightsModel() ,
            $this->edges( $this->roleEdges ) ,
            $this->edges( $this->policyEdges ) ,
            '/medias' ,
            'medias'
        ) ;

        return
        [
            MediasCataloguesCommand::BACKUPS   => $this->directory . '/backups' ,
            MediasCataloguesCommand::DESTROYER => new MediaCatalogueDestroyer
            (
                $this->catalogues ,
                $this->model ,
                $this->media ,
                $this->folders ,
                $rights ,
                null ,
                new MediaPurger( new Catalogues( [] ) , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) , $this->media ) ,
                $attacher
            ) ,
        ] ;
    }

    /**
     * Makes the catalogue `notes`, holding two media, one of them in the trash.
     */
    private function notes() :void
    {
        $this->catalogues->create( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;

        $this->media->records =
        [
            [ Schema::_KEY => 'm1' , MediaProp::CATALOGUE => 'notes' , Schema::NAME => 'a.txt' ] ,
            [ Schema::_KEY => 'm2' , MediaProp::CATALOGUE => 'notes' , Schema::NAME => 'b.txt' , MediaProp::TRASHED => '2026-12-01T10:00:00+01:00' ] ,
        ] ;

        $this->records->counts = [ 'notes' => 1 ] ;
        $this->records->trash  = [ 'notes' => 1 ] ;
    }

    public function testTrashTellsThenSendsTheMediaOnceTheKeyIsTypedAgain() :void
    {
        $this->notes() ;

        $tester = $this->command( [ 'action' => 'trash' , 'key' => 'notes' ] , init : $this->destroying() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 media of the catalogue "notes" would go to the trash' , $tester->getDisplay() ) ;
        $this->assertArrayNotHasKey( MediaProp::TRASHED , $this->media->find( 'm1' ) ?? [] ) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'trash' , 'key' => 'notes' , '--yes' => true ] , [ 'posters' ] , init : $this->destroying() )->getStatusCode() , 'another key typed' ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'trash' , 'key' => 'notes' , '--yes' => true ] , interactive : false , init : $this->destroying() )->getStatusCode() , 'no terminal' ) ;
        $this->assertArrayNotHasKey( MediaProp::TRASHED , $this->media->find( 'm1' ) ?? [] ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'trash' , 'key' => 'notes' , '--yes' => true ] , [ 'notes' ] , init : $this->destroying() )->getStatusCode() ) ;
        $this->assertNotNull( $this->media->find( 'm1' )[ MediaProp::TRASHED ] ?? null ) ;
        $this->assertNull( $this->media->find( 'm1' )[ MediaProp::TRASHED_BY ] ?? null , 'the console names no account' ) ;
        $this->assertFalse( $this->model->documents[ 'notes' ][ Schema::ACTIVE ] ) ;
        $this->assertSame( [ 'medias.catalogues.trash' ] , array_column( $this->traces , 'event' ) ) ;
        $this->assertSame( 1 , $this->traces[ 0 ][ Schema::RESULT ]->media ) ;
    }

    public function testMoveTellsThenMovesTheMediaTheTargetTakes() :void
    {
        $this->notes() ;

        $this->media->records[] = [ Schema::_KEY => 'm3' , MediaProp::CATALOGUE => 'notes' , Schema::NAME => 'c.png' , Schema::ENCODING_FORMAT => 'image/png' , Schema::CONTENT_SIZE => 10 , Schema::SHA256 => 'c3' ] ;
        $this->media->records[ 0 ] += [ Schema::ENCODING_FORMAT => 'text/plain' , Schema::CONTENT_SIZE => 10 , Schema::SHA256 => 'a1' ] ;

        $init =
        [
            MediasCataloguesCommand::MOVER => new MediaMover
            (
                new Catalogues
                ([
                    new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 100 ) ,
                    new Catalogue( 'memos' , 'Memos' , [ 'text/plain' ] , 100 ) ,
                ]) ,
                new MediaMoverModel( $this->media )
            ) ,
        ] ;

        $tester = $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' ] , init : $init ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 media of the catalogue "notes" would move to "memos" ; 1 would be refused.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( MediaRejection::TYPE_NOT_ALLOWED , $tester->getDisplay() ) ;
        $this->assertSame( 'notes' , $this->media->find( 'm1' )[ MediaProp::CATALOGUE ] ?? null ) ;

        $tester = $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' , '--types' => [ 'text/plain' ] , '--yes' => true ] , init : $init ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertSame( 'memos' , $this->media->find( 'm1' )[ MediaProp::CATALOGUE ] ?? null ) ;
        $this->assertSame( 'notes' , $this->media->find( 'm2' )[ MediaProp::CATALOGUE ] ?? null , 'the trash stays' ) ;
        $this->assertSame( 'notes' , $this->media->find( 'm3' )[ MediaProp::CATALOGUE ] ?? null , 'another type' ) ;
        $this->assertSame( [ 'medias.catalogues.move' ] , array_column( $this->traces , 'event' ) ) ;
        $this->assertSame( 'm1' , $this->traces[ 0 ][ Oihana::RESOURCE_ID ] ) ;
    }

    public function testMoveNeedsTheMoverAndTheTarget() :void
    {
        $this->notes() ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' ] )->getStatusCode() , 'no mover' ) ;

        $init = [ MediasCataloguesCommand::MOVER => new MediaMover( new Catalogues( [] ) , new MediaMoverModel( $this->media ) ) ] ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'move' , 'key' => 'notes' ] , init : $init )->getStatusCode() , 'no target' ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'move' , 'key' => 'drafts' , '--to' => 'memos' ] , init : $init )->getStatusCode() , 'no source' ) ;
    }

    public function testDestroyRemovesAnEmptyCatalogueOnly() :void
    {
        $this->notes() ;

        $tester = $this->command( [ 'action' => 'destroy' , 'key' => 'notes' ] , init : $this->destroying() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'holds 2 media' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'is not destroyed' , $tester->getDisplay() ) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--yes' => true ] , [ 'notes' ] , init : $this->destroying() )->getStatusCode() , 'it holds media' ) ;
        $this->assertArrayHasKey( 'notes' , $this->model->documents ) ;

        $this->media->records = [] ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--yes' => true ] , [ 'notes' ] , init : $this->destroying() )->getStatusCode() ) ;
        $this->assertArrayNotHasKey( 'notes' , $this->model->documents ) ;
        $this->assertSame( [ 'medias.catalogues.destroy' ] , array_column( $this->traces , 'event' ) ) ;
        $this->assertSame( AuditActionType::DELETE , $this->traces[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
    }

    public function testDestroyNowExportsInTheBackupsThenPurges() :void
    {
        $this->notes() ;

        $tester = $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--now' => true , '--yes' => true ] , [ 'notes' ] , init : $this->destroying() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertArrayNotHasKey( 'notes' , $this->model->documents ) ;
        $this->assertSame( [] , $this->media->records ) ;

        $files = glob( $this->directory . '/backups/medias-catalogue-notes-*.json' ) ;

        $this->assertCount( 1 , (array) $files ) ;
        $this->assertSame( 2 , $this->traces[ 0 ][ Schema::RESULT ]->media ) ;
    }

    public function testDestroyNowNeedsAFileToWriteIn() :void
    {
        $this->notes() ;

        $init = [ ...$this->destroying() , MediasCataloguesCommand::BACKUPS => null ] ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--now' => true , '--yes' => true ] , [ 'notes' ] , init : $init )->getStatusCode() ) ;
        $this->assertArrayHasKey( 'notes' , $this->model->documents ) ;

        $file = $this->directory . '/notes.json' ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'destroy' , 'key' => 'notes' , '--now' => true , '--backup' => $file , '--yes' => true ] , [ 'notes' ] , init : $init )->getStatusCode() ) ;
        $this->assertFileExists( $file ) ;
    }

    public function testTrashAndDestroyNeedTheDestroyer() :void
    {
        $this->notes() ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'trash' , 'key' => 'notes' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'destroy' , 'key' => 'notes' ] )->getStatusCode() ) ;
    }

    public function testChangeNarrowsThePropertiesWhenAsked() :void
    {
        $this->notes() ;

        $this->properties->insert
        ([
            'doc' =>
            [
                Schema::_KEY                   => 'shops.note' ,
                MediaPropertyField::RESOURCE   => 'shops' ,
                MediaPropertyField::NAME       => 'note' ,
                MediaPropertyField::CATALOGUES => [ 'notes' ] ,
                MediaPropertyField::MAX_BYTES  => 100 ,
            ] ,
        ]) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'change' , 'key' => 'notes' , '--max-bytes' => '50' ] )->getStatusCode() , 'refused' ) ;
        $this->assertSame( 100 , $this->model->documents[ 'notes' ][ MediaCatalogue::MAX_BYTES ] ) ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'notes' , '--max-bytes' => '50' , '--narrow-properties' => true ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '"shops.note" is narrowed' , $tester->getDisplay() ) ;
        $this->assertSame( 50 , $this->properties->documents[ 'shops.note' ][ MediaPropertyField::MAX_BYTES ] ) ;
        $this->assertSame( [ 'medias.catalogues.change' , 'medias.catalogues.properties.narrow' ] , array_column( $this->traces , 'event' ) ) ;
        $this->assertSame( 'shops.note' , $this->traces[ 1 ][ Oihana::RESOURCE_ID ] ) ;
    }

    /**
     * The catalogues of an instance, as its definition gives them : `notes`, a system catalogue, and `posters`.
     *
     * @return array<string, mixed>
     */
    private static function defaults() :array
    {
        return
        [
            MediasCataloguesCommand::DEFAULT_CATALOGUES =>
            [
                [ Schema::_KEY => 'notes'   , Schema::ALTERNATE_NAME => [ 'fr' => 'Notes' , 'en' => 'Notes' ] , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , MediaCatalogue::SYSTEM => true ] ,
                [ Schema::_KEY => 'posters' , MediaCatalogue::MIME_TYPES => [ 'image/*' ] , MediaCatalogue::MAX_BYTES => 1024 , MediaCatalogue::MAX_PIXELS => 1000000 , MediaCatalogue::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 320 ] ] ] ,
            ] ,
        ] ;
    }

    public function testInitMakesTheCataloguesOfTheInstanceWithTheirFlagsAndTheirRights() :void
    {
        $tester = $this->command( [ 'action' => 'init' ] , init : self::defaults() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;

        $notes = $this->model->documents[ 'notes' ] ;

        $this->assertSame( 'notes' , $notes[ Schema::NAME ] , 'its name : its key' ) ;
        $this->assertSame( [ 'fr' => 'Notes' , 'en' => 'Notes' ] , $notes[ Schema::ALTERNATE_NAME ] ) ;
        $this->assertTrue( $notes[ MediaCatalogue::SYSTEM ] ) ;
        $this->assertFalse( $this->model->documents[ 'posters' ][ MediaCatalogue::SYSTEM ] ) ;
        $this->assertCount( 6 , $this->permissions->documents , 'three capabilities each : neither is public' ) ;
        $this->assertSame( [ 'medias.catalogues.init' , 'medias.catalogues.grant' , 'medias.catalogues.init' , 'medias.catalogues.grant' ] , array_column( $this->traces , 'event' ) ) ;
    }

    public function testInitNeverTouchesACatalogueAlreadyThere() :void
    {
        $this->catalogues->create( 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 50 ] ) ;

        $tester = $this->command( [ 'action' => 'init' ] , init : self::defaults() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( '"notes" is already there' , $tester->getDisplay() ) ;
        $this->assertSame( 50 , $this->model->documents[ 'notes' ][ MediaCatalogue::MAX_BYTES ] ) ;
        $this->assertFalse( $this->model->documents[ 'notes' ][ MediaCatalogue::SYSTEM ] ) ;
        $this->assertArrayHasKey( 'posters' , $this->model->documents ) ;

        $this->traces = [] ;

        $tester = $this->command( [ 'action' => 'init' ] , init : self::defaults() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'nothing changes' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->traces , 'a second pass writes nothing' ) ;
    }

    public function testInitWritesNothingWhenACatalogueCannotBeUsed() :void
    {
        $defaults = self::defaults() ;

        $defaults[ MediasCataloguesCommand::DEFAULT_CATALOGUES ][ 1 ][ MediaCatalogue::MAX_PIXELS ] = null ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'init' ] , init : $defaults )->getStatusCode() ) ;
        $this->assertSame( [] , $this->model->documents , 'posters takes images without maxPixels : neither is written' ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'init' ] )->getStatusCode() , 'no catalogue declared' ) ;
    }

    public function testChangeReadsTheSitesAndListShowsThem() :void
    {
        $this->posters() ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--embeds' => [ 'youtube,vimeo' ] ] )->getStatusCode() ) ;
        $this->assertSame( [ YouTube::NAME , Vimeo::NAME ] , $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] ) ;
        $this->assertStringContainsString( 'youtube, vimeo' , $this->command( [ 'action' => 'list' ] )->getDisplay() ) ;

        $tester = $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--embeds' => [ 'elsewhere' ] ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'elsewhere' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] , 'a value refused changes nothing' ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'change' , 'key' => 'posters' , '--embeds' => [ '' ] ] )->getStatusCode() ) ;
        $this->assertNull( $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] ) ;
    }

    public function testTypesShowsTheSitesAndWhatTheInstanceKeeps() :void
    {
        $tester = $this->command( [ 'action' => 'types' ] , init :
        [
            MediasCataloguesCommand::EMBEDS => new MediaEmbeds( [ YouTube::NAME , 'elsewhere' ] ) ,
        ]) ;

        $display = preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( ' YouTube youtube yes ' , $display ) ;
        $this->assertStringContainsString( ' Vimeo vimeo no ' , $display ) ;
        $this->assertStringContainsString( '"elsewhere"' , $display , 'what the configuration could not give' ) ;
    }

    public function testChangePublishesTheFilesAtOnceInAPublicCatalogueOnly() :void
    {
        $this->posters() ;

        $change = fn( array $options ) :CommandTester => $this->command( [ 'action' => 'change' , 'key' => 'posters' , ...$options ] ) ;

        $refused = $change( [ '--auto-publish' => 'true' ] ) ;

        $this->assertSame( 1 , $refused->getStatusCode() ) ;
        $this->assertStringContainsString( 'must be public' , $refused->getDisplay() ) ;

        $this->assertSame( 0 , $change( [ '--auto-publish' => 'true' , '--public' => 'true' ] )->getStatusCode() ) ;
        $this->assertTrue( $this->model->documents[ 'posters' ][ MediaCatalogue::AUTO_PUBLISH ] ) ;
        $this->assertStringContainsString( MediaCatalogue::AUTO_PUBLISH , $this->command( [ 'action' => 'list' ] )->getDisplay() ) ;

        $this->assertSame( 1 , $change( [ '--auto-publish' => 'yes' ] )->getStatusCode() , 'true or false' ) ;
        $this->assertSame( 0 , $change( [ '--auto-publish' => 'false' ] )->getStatusCode() ) ;
        $this->assertFalse( $this->model->documents[ 'posters' ][ MediaCatalogue::AUTO_PUBLISH ] ) ;
    }

    /**
     * Nobody checks a right in the console : it says so before it writes.
     */
    public function testMoveWarnsThatTheTargetPublishesAtOnce() :void
    {
        $this->notes() ;
        $this->catalogues->create( 'memos' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , MediaCatalogue::PUBLIC => true , MediaCatalogue::AUTO_PUBLISH => true ] ) ;

        $init = [ MediasCataloguesCommand::MOVER => new MediaMover( new Catalogues( [ new Catalogue( 'memos' , 'Memos' , [ 'text/plain' ] , 100 , public : true , autoPublish : true ) ] ) , new MediaMoverModel( $this->media ) ) ] ;

        $tester = $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' ] , init : $init ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'would be read without a token' , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ) ;
    }

    /**
     * The links between the media and the shops : the first media is a logo.
     */
    private function attacher( bool $required = false ) :MediaAttacher
    {
        $links      = new MediaLinksModel() ;
        $catalogues = new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 100 ) , new Catalogue( 'memos' , 'Memos' , [ 'text/plain' ] , 100 ) ] ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) , $catalogues ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'notes' , 'memos' ] , 'required' => $required ] ) ;

        $links->edges[ 'e1' ] = [ Schema::_KEY => 'e1' , Schema::_FROM => 'places/7' , Schema::_TO => 'medias/m1' , Schema::ADDITIONAL_TYPE => 'shops' , 'property' => 'logo' ] ;

        return new MediaAttacher( $links , $this->createStub( GetModel::class ) , $properties , 'medias' ) ;
    }

    /**
     * What a command displays, on one line.
     */
    private static function display( CommandTester $tester ) :string
    {
        return (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ;
    }

    public function testTrashTellsHowManyMediaAreUsed() :void
    {
        $this->notes() ;

        $tester = $this->command( [ 'action' => 'trash' , 'key' => 'notes' ] , init : $this->destroying( $this->attacher() ) ) ;

        $this->assertSame( 0 , $tester->getStatusCode() , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 of them are used' , self::display( $tester ) ) ;

        $tester = $this->command( [ 'action' => 'trash' , 'key' => 'notes' ] , init : $this->destroying( $this->attacher( required : true ) ) ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'shops.logo' , self::display( $tester ) , 'the property that needs it' ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'trash' , 'key' => 'notes' , '--yes' => true ] , [ 'notes' ] , init : $this->destroying( $this->attacher() ) )->getStatusCode() , '--yes confirms' ) ;
        $this->assertNotNull( $this->media->find( 'm1' )[ MediaProp::TRASHED ] ?? null ) ;
    }

    public function testMoveTellsHowManyMediaWouldNoLongerBeShown() :void
    {
        $this->notes() ;

        $this->media->records[ 0 ] += [ Schema::ENCODING_FORMAT => 'text/plain' , Schema::CONTENT_SIZE => 10 , Schema::SHA256 => 'a1' , Schema::DATE_PUBLISHED => '2027-03-04T10:00:00Z' ] ;

        $catalogues = new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 100 , public : true ) , new Catalogue( 'memos' , 'Memos' , [ 'text/plain' ] , 100 ) ] ) ;

        $init   = [ MediasCataloguesCommand::MOVER => new MediaMover( $catalogues , new MediaMoverModel( $this->media ) , attacher : $this->attacher() ) ] ;
        $tester = $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' ] , init : $init ) ;

        $this->assertStringContainsString( '1 media of the catalogue "notes" would move to "memos" ; 0 would be refused.' , self::display( $tester ) ) ;
        $this->assertStringContainsString( '1 of them are used' , self::display( $tester ) ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'move' , 'key' => 'notes' , '--to' => 'memos' , '--yes' => true ] , init : $init )->getStatusCode() , '--yes confirms' ) ;
        $this->assertSame( 'memos' , $this->media->find( 'm1' )[ MediaProp::CATALOGUE ] ?? null ) ;
    }
}
