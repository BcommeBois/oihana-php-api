<?php

namespace tests\oihana\api\commands\medias ;

use oihana\api\commands\medias\MediasPropertiesCommand ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaPropertiesModel ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasPropertiesCommand} : the export, printed or written ; the import, a dry run, then `--yes`.
 *
 * @package tests\oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasPropertiesCommand::class )]
final class MediasPropertiesCommandTest extends TestCase
{
    private string $directory ;

    private MediaPropertiesModel $model ;

    private MediaProperties $properties ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-properties-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory , 0700 , true ) ;

        $this->model      = new MediaPropertiesModel() ;
        $this->properties = new MediaProperties
        (
            $this->model ,
            new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) ,
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 2097152 , maxPixels : 1000000 ) ] )
        ) ;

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

        $this->assertSame( 0 , $this->tester()->execute( [ 'action' => 'export' , 'file' => $file ] ) ) ;
        $this->assertFileExists( $file ) ;

        $this->model->documents = [] ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'import' , 'file' => $file ] ) ) ;
        $this->assertStringContainsString( 'DRY-RUN' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 would be created, 0 updated, 0 unchanged.' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->documents ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'action' => 'import' , 'file' => $file , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '1 created, 0 updated, 0 unchanged.' , $tester->getDisplay() ) ;
        $this->assertSame( [ 'shops.photos' ] , array_keys( $this->model->documents ) ) ;
    }

    public function testAnImportThatCannotBeReadEndsOnAFailure() :void
    {
        $file = $this->directory . '/properties.json' ;

        file_put_contents( $file , '[ { "resource" : "customers" , "name" : "logo" , "catalogues" : [ "posters" ] } ]' ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'action' => 'import' , 'file' => $file , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'customers.logo' , $tester->getDisplay() ) ;

        file_put_contents( $file , '{ "resource" : "shops" }' ) ;

        $this->assertSame( 1 , $this->tester()->execute( [ 'action' => 'import' , 'file' => $file ] ) ) ;
        $this->assertSame( 1 , $this->tester()->execute( [ 'action' => 'import' , 'file' => $this->directory . '/none.json' ] ) ) ;
        $this->assertSame( 1 , $this->tester()->execute( [ 'action' => 'import' ] ) , 'no file' ) ;
        $this->assertSame( 1 , $this->tester()->execute( [ 'action' => 'remove' ] ) , 'an unknown action' ) ;
        $this->assertSame( 1 , $this->model->writes , 'only the property of the set-up' ) ;
    }
}
