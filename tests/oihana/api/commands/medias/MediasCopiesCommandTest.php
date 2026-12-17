<?php

namespace tests\oihana\api\commands\medias ;

use Imagick ;
use ImagickPixel ;
use InvalidArgumentException ;

use oihana\api\commands\medias\MediasCopiesCommand ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaCopies ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaCopiesModel ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasCopiesCommand} : the missing copies made, one catalogue, and the prune — a dry run, then `--yes`.
 *
 * @package tests\oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasCopiesCommand::class )]
final class MediasCopiesCommandTest extends TestCase
{
    private DiskStorage $copies ;

    private string $directory ;

    private MediaCopiesModel $model ;

    private DiskStorage $originals ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-copies-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;
        mkdir( $this->directory . '/copies'  , 0700 , true ) ;

        $this->model     = new MediaCopiesModel() ;
        $this->originals = new DiskStorage( $this->directory . '/storage' ) ;
        $this->copies    = new DiskStorage( $this->directory . '/copies' ) ;

        $this->record( '7' , 'photos' , $this->store( 'white' ) ) ;
        $this->record( '8' , 'drawings' , $this->store( 'red' ) ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    private function store( string $color ) :string
    {
        $image = new Imagick() ;
        $image->newImage( 40 , 20 , new ImagickPixel( $color ) ) ;
        $image->setImageFormat( 'jpeg' ) ;

        $file = $this->directory . '/' . $color . '.jpg' ;
        file_put_contents( $file , $image->getImageBlob() ) ;

        $sha256 = (string) hash_file( 'sha256' , $file ) ;
        $this->originals->put( $sha256 , $file ) ;

        return $sha256 ;
    }

    private function record( string $key , string $catalogue , string $sha256 ) :void
    {
        $this->model->records[] =
        [
            Schema::_KEY            => $key ,
            Schema::ENCODING_FORMAT => 'image/jpeg' ,
            Schema::SHA256          => $sha256 ,
            MediaProp::CATALOGUE    => $catalogue ,
            MediaProp::NATURE       => MediaNature::HOSTED ,
            MediaProp::STORAGE      => 'disk' ,
        ] ;
    }

    private function tester() :CommandTester
    {
        $sizes = [ new MediaSize( 'thumb' , 10 , 10 ) , new MediaSize( 'medium' , 20 ) ] ;

        $copier = new MediaCopier
        (
            new Catalogues
            ([
                new Catalogue( 'photos'   , 'Photos'   , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , sizes : $sizes , copies : MediaCopies::UPLOAD ) ,
                new Catalogue( 'drawings' , 'Drawings' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , sizes : $sizes ) ,
                new Catalogue( 'posters'  , 'Posters'  , [ 'image/*' ] , 1048576 , maxPixels : 1000000 ) ,
            ]) ,
            new Storages( [ 'disk' => $this->originals ] , [ 'disk' => $this->copies ] ) ,
            $this->model ,
            temporary : $this->directory
        ) ;

        return new CommandTester
        (
            new MediasCopiesCommand
            (
                'command:medias:copies' ,
                ControllerContainer::create( [ MediaCopier::class => $copier ] ) ,
                [ MediasCopiesCommand::COPIER => MediaCopier::class ]
            )
        ) ;
    }

    /**
     * @return list<string>
     */
    private function copyKeys() :array
    {
        return array_values( [ ...$this->copies->keys() ] ) ;
    }

    public function testTheMissingCopiesOfTheCataloguesUploadAreMade() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( '2 copies made, 0 already there.' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $this->copyKeys() , 'not the drawings, whose copies wait for their readers' ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( '0 copies made, 2 already there.' , $tester->getDisplay() ) ;
    }

    public function testOneCatalogueWhateverItsMoment() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--catalogue' => 'drawings' ] ) ) ;
        $this->assertStringContainsString( '2 copies made' , $tester->getDisplay() ) ;
    }

    public function testACatalogueWithoutCopiesIsAFailure() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ '--catalogue' => 'posters' ] ) ) ;
        $this->assertStringContainsString( 'makes no copies' , $tester->getDisplay() ) ;
    }

    public function testACopyThatCannotBeMadeIsAFailure() :void
    {
        $this->record( '9' , 'photos' , str_repeat( 'e' , 64 ) ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( '9 · photos · thumb · webp' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '2 could not be made' , $tester->getDisplay() ) ;
    }

    public function testThePruneListsThenRemoves() :void
    {
        $this->tester()->execute( [] ) ;

        array_shift( $this->model->records ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true ] ) ) ;
        $this->assertStringContainsString( 'DRY-RUN' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '2 copies would be removed' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $this->copyKeys() ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '2 copies removed' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->copyKeys() ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true ] ) ) ;
        $this->assertStringContainsString( 'No copy to remove.' , $tester->getDisplay() ) ;
    }

    public function testTheCommandNeedsTheCopier() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasCopiesCommand( 'command:medias:copies' , ControllerContainer::create() , [] ) ;
    }
}
