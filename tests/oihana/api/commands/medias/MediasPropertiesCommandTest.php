<?php

namespace tests\oihana\api\commands\medias ;

use InvalidArgumentException ;
use RuntimeException ;

use oihana\api\commands\medias\MediasPropertiesCommand ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPropertyDestroyer ;
use oihana\api\medias\MediaPropertyDoctor ;
use oihana\api\medias\MediaPropertyReview ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaReleaser ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\Storages ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaRecordsModel ;

use xyz\oihana\schema\enumerations\AuditActionType ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasPropertiesCommand} : the export, printed or written ; the import, a dry run, then `--yes` ; the
 * properties shown, installed, flagged, destroyed, and the trace of each change.
 *
 * @package tests\oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasPropertiesCommand::class )]
final class MediasPropertiesCommandTest extends TestCase
{
    private MediaAttacher $attacher ;

    private Catalogues $catalogues ;

    private string $directory ;

    private MediaLinksModel $links ;

    private MediaRecordsModel $medias ;

    private MediaPropertiesModel $model ;

    private MediaProperties $properties ;

    private MediaResources $resources ;

    /**
     * The rows written in the audit.
     *
     * @var list<mixed>
     */
    private array $traces = [] ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-properties-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory , 0700 , true ) ;

        $this->links      = new MediaLinksModel() ;
        $this->medias     = new MediaRecordsModel() ;
        $this->model      = new MediaPropertiesModel() ;
        $this->catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 2097152 , maxPixels : 1000000 ) ] ) ;
        $this->resources  = new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' , fields : [ 'photos' => true ] ) ] ) ;
        $this->properties = new MediaProperties( $this->model , $this->resources , $this->catalogues ) ;
        $this->attacher   = new MediaAttacher( $this->links , $this->medias , $this->properties , 'medias' ) ;

        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'max' => 12 , 'catalogues' => [ 'posters' ] ] ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    private function tester() :CommandTester
    {
        return new CommandTester
        (
            new MediasPropertiesCommand
            (
                'command:medias:properties' ,
                ControllerContainer::create( [ MediaProperties::class => $this->properties ] ) ,
                [ MediasPropertiesCommand::PROPERTIES => MediaProperties::class ]
            )
        ) ;
    }

    public function testTheExportIsPrintedWithoutAFile() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'export' ] ) ) ;

        $printed = json_decode( $tester->getDisplay() , true ) ;

        $this->assertIsArray( $printed ) ;
        $this->assertSame( [ 'shops.photos' ] , array_column( $printed , '_key' ) ) ;
    }

    public function testTheExportIsWrittenThenImportedBack() :void
    {
        $file = $this->directory . '/properties.json' ;

        $this->assertSame( 0 , $this->tester()->execute( [ 'action' => 'export' , 'key' => $file ] ) ) ;
        $this->assertFileExists( $file ) ;

        $this->model->documents = [] ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'import' , 'key' => $file ] ) ) ;
        $this->assertStringContainsString( 'DRY-RUN' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 would be created, 0 updated, 0 unchanged.' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->documents ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '1 created, 0 updated, 0 unchanged.' , $tester->getDisplay() ) ;
        $this->assertSame( [ 'shops.photos' ] , array_keys( $this->model->documents ) ) ;
    }

    public function testAnImportThatCannotBeReadEndsOnAFailure() :void
    {
        $file = $this->directory . '/properties.json' ;

        file_put_contents( $file , '[ { "resource" : "customers" , "name" : "logo" , "catalogues" : [ "posters" ] } ]' ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'import' , 'key' => $file , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'customers.logo' , $tester->getDisplay() ) ;

        file_put_contents( $file , '{ "resource" : "shops" }' ) ;

        $this->assertSame( 1 , $this->tester()->execute( [ 'action' => 'import' , 'key' => $file ] ) ) ;
        $this->assertSame( 1 , $this->tester()->execute( [ 'action' => 'import' , 'key' => $this->directory . '/none.json' ] ) ) ;
        $this->assertSame( 1 , $this->tester()->execute( [ 'action' => 'import' ] ) , 'no file' ) ;
        $this->assertSame( 1 , $this->tester()->execute( [ 'action' => 'remove' ] ) , 'an unknown action' ) ;
        $this->assertSame( 1 , $this->model->writes , 'only the property of the set-up' ) ;
    }

    /**
     * Runs the command with all it may be given.
     *
     * @param array<string, mixed> $input       The arguments and the options.
     * @param array<string, mixed> $init        More options of the command, or others.
     * @param list<string>         $answers     What is typed in the terminal.
     * @param bool                 $interactive Whether the command runs in a terminal.
     */
    private function command( array $input , array $init = [] , array $answers = [] , bool $interactive = true ) :CommandTester
    {
        $audit = $this->createStub( Documents::class ) ;

        $audit->method( 'insert' )->willReturnCallback( function( array $init ) :object
        {
            $this->traces[] = $init[ Arango::DOC ] ?? null ;
            return (object) [ '_key' => (string) count( $this->traces ) ] ;
        }) ;

        $purger   = new MediaPurger( $this->catalogues , new Storages( [] ) , $this->medias , attacher : $this->attacher ) ;
        $releaser = new MediaReleaser( $this->attacher , $this->properties , $this->medias , $purger , $this->catalogues ) ;
        $review   = new MediaPropertyReview( $this->links , 'models:medias' , $this->catalogues ) ;

        $tester = new CommandTester
        (
            new MediasPropertiesCommand
            (
                'command:medias:properties' ,
                ControllerContainer::create() ,
                [
                    MediasPropertiesCommand::AUDIT_LOGS_MODEL => $audit ,
                    MediasPropertiesCommand::BACKUPS          => $this->directory ,
                    MediasPropertiesCommand::DESTROYER        => new MediaPropertyDestroyer( $this->properties , $this->model , $this->attacher , $releaser ) ,
                    MediasPropertiesCommand::DOCTOR           => new MediaPropertyDoctor( $this->properties , $this->resources , $this->attacher , $review ) ,
                    MediasPropertiesCommand::PROPERTIES       => $this->properties ,
                    ...$init ,
                ]
            )
        ) ;

        $tester->setInputs( $answers ) ;
        $tester->execute( $input , [ 'interactive' => $interactive ] ) ;

        return $tester ;
    }

    /**
     * What a command shows, on one line.
     */
    private static function shown( CommandTester $tester ) :string
    {
        return (string) preg_replace( '/\s+/' , ' ' , str_replace( '!' , '' , $tester->getDisplay() ) ) ;
    }

    /**
     * The events of the audit : the event, what it does, the key.
     *
     * @return list<array{mixed, mixed, mixed}>
     */
    private function told() :array
    {
        return array_map( static fn( mixed $trace ) :array => is_array( $trace ) ? [ $trace[ 'event' ] ?? null , $trace[ 'additionalType' ] ?? null , $trace[ 'resourceId' ] ?? null ] : [ null , null , null ] , $this->traces ) ;
    }

    /**
     * Links the media 1 to the shop 12, sent for it, and gives it to the review.
     */
    private function photo() :void
    {
        $record = [ '_key' => '1' , 'catalogue' => 'posters' , 'nature' => 'hosted' , 'encodingFormat' => 'image/png' , 'contentSize' => 1000 , 'width' => 640 , 'height' => 480 , 'trashed' => null ] ;

        $this->links->medias     = [ '1' => $record ] ;
        $this->medias->records[] = $record ;

        $this->links->insert( [ Arango::DOC => [ '_from' => 'places/12' , '_to' => 'medias/1' , 'additionalType' => 'shops' , 'property' => 'photos' , 'position' => 0 , 'origin' => 'manual' , 'own' => true ] ] ) ;
    }

    public function testTheListShowsWhatEachPropertyHoldsAndWhatMustBeLookedAt() :void
    {
        $this->photo() ;

        $this->properties->change( 'shops.photos' , [ 'minWidth' => 800 , 'required' => true ] ) ;
        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'plan' , 'active' => false , 'catalogues' => [ 'posters' ] ] ) ;
        $this->properties->system( 'shops.plan' , true ) ;

        $tester = $this->command( [ 'action' => 'list' ] ) ;
        $shown  = self::shown( $tester ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'shops.photos 1 0 1 active, required —' , $shown ) ;
        $this->assertStringContainsString( 'shops.plan 0 0 0 closed, system, shown nowhere —' , $shown ) ;
        $this->assertStringNotContainsString( 'WARNING' , $shown ) ;

        $this->model->documents[ 'shops.photos' ][ 'catalogues' ] = [ 'drafts' ] ;

        $shown = self::shown( $this->command( [ 'action' => 'list' ] ) ) ;

        $this->assertStringContainsString( 'active, required unknownCatalogue' , $shown ) ;
        $this->assertStringContainsString( '[WARNING] The property of media "shops.photos" : unknownCatalogue.' , $shown ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testTheListWithoutTheDiagnosisCountsNothing() :void
    {
        $this->assertStringContainsString( 'shops.photos — — — active —' , self::shown( $this->command( [ 'action' => 'list' ] , [ MediasPropertiesCommand::DOCTOR => null ] ) ) ) ;

        $this->model->documents = [] ;

        $this->assertStringContainsString( 'No property.' , self::shown( $this->command( [ 'action' => 'list' ] , [ MediasPropertiesCommand::DOCTOR => null ] ) ) ) ;
    }

    public function testInitMakesWhatIsMissingAndTouchesNothingElse() :void
    {
        $init =
        [
            MediasPropertiesCommand::DEFAULT_PROPERTIES =>
            [
                [ 'resource' => 'shops' , 'name' => 'photos' , 'max' => 3 , 'catalogues' => [ 'posters' ] ] ,
                [ 'resource' => 'shops' , 'name' => 'logo' , 'alternateName' => [ 'en' => 'Logo' ] , 'system' => true , 'catalogues' => [ 'posters' ] ] ,
            ] ,
        ] ;

        $before = $this->model->documents[ 'shops.photos' ] ;
        $tester = $this->command( [ 'action' => 'init' ] , $init ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'The property "shops.photos" is already there : nothing changes.' , self::shown( $tester ) ) ;
        $this->assertStringContainsString( 'The property "shops.logo" is made. [OK] 1 properties made.' , self::shown( $tester ) ) ;
        $this->assertSame( $before , $this->model->documents[ 'shops.photos' ] ) ;
        $this->assertTrue( $this->model->documents[ 'shops.logo' ][ 'system' ] ?? null ) ;
        $this->assertSame( [ 'en' => 'Logo' ] , $this->model->documents[ 'shops.logo' ][ 'alternateName' ] ?? null ) ;
        $this->assertSame( [ [ 'medias.properties.init' , AuditActionType::CREATE , 'shops.logo' ] ] , $this->told() ) ;

        $again = $this->command( [ 'action' => 'init' ] , $init ) ;

        $this->assertSame( 0 , $again->getStatusCode() ) ;
        $this->assertStringContainsString( 'Every property of the instance is there : nothing changes.' , self::shown( $again ) ) ;
        $this->assertCount( 1 , $this->traces ) ;
    }

    /**
     * The second names a catalogue that is not there : the first is not made either.
     */
    public function testInitMakesNothingWhenACatalogueIsMissing() :void
    {
        $tester = $this->command( [ 'action' => 'init' ] ,
        [
            MediasPropertiesCommand::DEFAULT_PROPERTIES =>
            [
                [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] ] ,
                [ 'resource' => 'shops' , 'name' => 'icon' , 'catalogues' => [ 'icons' ] ] ,
            ] ,
        ]) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'The property "shops.icon" names a catalogue that is not declared : "icons".' , self::shown( $tester ) ) ;
        $this->assertSame( [ 'shops.photos' ] , array_keys( $this->model->documents ) ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testInitWithoutAPropertyDeclaredEndsWell() :void
    {
        $tester = $this->command( [ 'action' => 'init' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'This instance declares no property of its own : nothing changes.' , self::shown( $tester ) ) ;
    }

    public function testThePropertiesOfTheInstanceMustBeTables() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'must be a list of tables' ) ;

        $this->command( [ 'action' => 'init' ] , [ MediasPropertiesCommand::DEFAULT_PROPERTIES => [ 'shops.logo' ] ] ) ;
    }

    public function testSystemSetsTheFlagAndClearsIt() :void
    {
        $this->assertSame( 0 , $this->command( [ 'action' => 'system' , 'key' => 'shops.photos' , 'value' => 'true' ] )->getStatusCode() ) ;
        $this->assertTrue( $this->model->documents[ 'shops.photos' ][ 'system' ] ?? null ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'system' , 'key' => 'shops.photos' , 'value' => 'false' ] )->getStatusCode() ) ;
        $this->assertFalse( $this->model->documents[ 'shops.photos' ][ 'system' ] ?? null ) ;

        $this->assertSame( 1 , $this->command( [ 'action' => 'system' , 'key' => 'shops.photos' , 'value' => 'yes' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'system' , 'key' => 'shops.photos' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'system' , 'key' => 'shops.plan' , 'value' => 'true' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'system' ] )->getStatusCode() , 'no key' ) ;

        $this->assertSame( array_fill( 0 , 2 , [ 'medias.properties.system' , AuditActionType::UPDATE , 'shops.photos' ] ) , $this->told() ) ;
    }

    public function testDestroyTellsFirstAndRemovesNothing() :void
    {
        $this->photo() ;

        $tester = $this->command( [ 'action' => 'destroy' , 'key' => 'shops.photos' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( '1 links to 1 media would be removed' , self::shown( $tester ) ) ;
        $this->assertStringContainsString( 'Nothing is destroyed : run it again with --yes.' , self::shown( $tester ) ) ;
        $this->assertArrayHasKey( 'shops.photos' , $this->model->documents ) ;
        $this->assertCount( 1 , $this->links->edges ) ;
        $this->assertSame( [] , glob( $this->directory . '/*' ) ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testDestroyAsksForTheKeyAgain() :void
    {
        $input = [ 'action' => 'destroy' , 'key' => 'shops.photos' , '--yes' => true ] ;

        $this->assertSame( 1 , $this->command( $input , answers : [ 'shops.photo' ] )->getStatusCode() , 'another key' ) ;

        $tester = $this->command( $input , interactive : false ) ;

        $this->assertSame( 1 , $tester->getStatusCode() , 'no terminal' ) ;
        $this->assertStringContainsString( 'run it in a terminal' , self::shown( $tester ) ) ;
        $this->assertArrayHasKey( 'shops.photos' , $this->model->documents ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testDestroyWritesTheFileThenRemovesThePropertyAndItsLinks() :void
    {
        $this->photo() ;

        $this->properties->change( 'shops.photos' , [ 'onRemove' => 'trash' ] ) ;

        $tester = $this->command( [ 'action' => 'destroy' , 'key' => 'shops.photos' , '--yes' => true ] , answers : [ 'shops.photos' ] ) ;
        $files  = glob( $this->directory . '/medias-property-shops.photos-*.json' ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertCount( 1 , $files === false ? [] : $files ) ;
        $this->assertStringContainsString( 'is destroyed : 1 links removed, 1 media in the trash.' , self::shown( $tester ) ) ;
        $this->assertSame( [] , $this->model->documents ) ;
        $this->assertSame( [] , $this->links->edges ) ;
        $this->assertSame( [ [ 'medias.properties.destroy' , AuditActionType::DELETE , 'shops.photos' ] ] , $this->told() ) ;

        $trace = $this->traces[ 0 ] ;

        $this->assertIsArray( $trace ) ;
        $this->assertIsObject( $trace[ 'object' ] , 'the property as it was' ) ;
        $this->assertSame( [ 'property' => true , 'links' => 1 , 'medias' => 1 , 'released' => 1 , 'backup' => $files[ 0 ] ?? null ] , (array) ( $trace[ 'result' ] ?? [] ) ) ;
    }

    public function testDestroyWritesInTheFileAskedAndCleansTheLinksOfAPropertyThatIsGone() :void
    {
        $this->photo() ;

        $this->model->documents = [] ;

        $file   = $this->directory . '/mine.json' ;
        $tester = $this->command( [ 'action' => 'destroy' , 'key' => 'shops.photos' , '--backup' => $file , '--yes' => true ] , [ MediasPropertiesCommand::BACKUPS => null ] , [ 'shops.photos' ] ) ;

        $this->assertSame( 0 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'is no longer there : only its links are left.' , self::shown( $tester ) ) ;
        $this->assertFileExists( $file ) ;
        $this->assertSame( [] , $this->links->edges ) ;
    }

    public function testDestroyIsRefused() :void
    {
        $input = [ 'action' => 'destroy' , 'key' => 'shops.photos' , '--yes' => true ] ;

        $this->assertStringContainsString( 'give the file with --backup' , self::shown( $this->command( $input , [ MediasPropertiesCommand::BACKUPS => null ] , [ 'shops.photos' ] ) ) ) ;
        $this->assertStringContainsString( 'it is not given the way a property goes' , self::shown( $this->command( $input , [ MediasPropertiesCommand::DESTROYER => null ] , [ 'shops.photos' ] ) ) ) ;
        $this->assertSame( 1 , $this->command( [ 'action' => 'destroy' , 'key' => 'shops.plan' ] )->getStatusCode() , 'no property' ) ;

        $this->properties->system( 'shops.photos' , true ) ;

        $tester = $this->command( $input , answers : [ 'shops.photos' ] ) ;

        $this->assertSame( 1 , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'The application needs the property "shops.photos" : clear its flag first.' , self::shown( $tester ) ) ;
        $this->assertArrayHasKey( 'shops.photos' , $this->model->documents ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    /**
     * The journal is down : the change is done, and told, all the same.
     */
    public function testATraceThatCannotBeWrittenStopsNothing() :void
    {
        $audit = $this->createStub( Documents::class ) ;

        $audit->method( 'insert' )->willThrowException( new RuntimeException( 'down' ) ) ;

        $this->assertSame( 0 , $this->command( [ 'action' => 'system' , 'key' => 'shops.photos' , 'value' => 'true' ] , [ MediasPropertiesCommand::AUDIT_LOGS_MODEL => $audit ] )->getStatusCode() ) ;
        $this->assertTrue( $this->model->documents[ 'shops.photos' ][ 'system' ] ?? null ) ;
    }
}
