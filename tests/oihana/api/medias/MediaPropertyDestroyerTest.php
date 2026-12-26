<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPropertyDestroyer ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaReleaser ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\Storages ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaPropertyDestroyer} : what would go, then the file, the links, the media sent for these resources alone,
 * and the property.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaPropertyDestroyer::class )]
final class MediaPropertyDestroyerTest extends TestCase
{
    private MediaPropertyDestroyer $destroyer ;

    private string $directory ;

    private MediaLinksModel $links ;

    private MediaRecordsModel $medias ;

    private MediaPropertiesModel $model ;

    private MediaProperties $properties ;

    /**
     * Two shops hold photos : the media 1 was sent for the shop 12, the media 2 for the shop 13 which shows it as its logo too,
     * the media 3 is one of the media library.
     */
    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/media-property-destroyer-' . bin2hex( random_bytes( 6 ) ) ;
        $this->links     = new MediaLinksModel() ;
        $this->medias    = new MediaRecordsModel() ;
        $this->model     = new MediaPropertiesModel() ;

        mkdir( $this->directory , 0700 , true ) ;

        $shops            = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;
        $catalogues       = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'application/pdf' ] , 1048576 , trashDays : 30 ) ] ) ;
        $this->properties = new MediaProperties( $this->model , new MediaResources( [ $shops ] ) , $catalogues ) ;

        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'logo'   , 'catalogues' => [ 'posters' ] ] ) ;
        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] , 'max' => 5 , 'onRemove' => 'purge' , 'required' => true ] ) ;

        foreach ( [ '1' , '2' , '3' ] as $key )
        {
            $this->medias->records[] = [ '_key' => $key , 'catalogue' => 'posters' , 'encodingFormat' => 'application/pdf' , 'contentSize' => 5 , 'trashed' => null ] ;
        }

        $attacher = new MediaAttacher( $this->links , $this->medias , $this->properties , 'medias' ) ;

        $attacher->attach( $shops , '13' , 'photos' , '2' , own : true ) ;
        $attacher->attach( $shops , '12' , 'photos' , '3' ) ;
        $attacher->attach( $shops , '12' , 'photos' , '1' , own : true ) ;
        $attacher->attach( $shops , '13' , 'photos' , '3' ) ;
        $attacher->attach( $shops , '13' , 'logo'   , '2' ) ;

        $purger = new MediaPurger( $catalogues , new Storages( [] ) , $this->medias , attacher : $attacher ) ;

        $this->destroyer = new MediaPropertyDestroyer( $this->properties , $this->model , $attacher , new MediaReleaser( $attacher , $this->properties , $this->medias , $purger , $catalogues ) ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * @return array<mixed>
     */
    private function written( string $file ) :array
    {
        $written = json_decode( (string) file_get_contents( $file ) , true ) ;

        $this->assertIsArray( $written ) ;

        return $written ;
    }

    public function testThePlanTellsWhatWouldGoAndWritesNothing() :void
    {
        $this->assertSame( [ 'property' => true , 'links' => 4 , 'medias' => 3 , 'released' => 1 ] , $this->destroyer->plan( 'shops.photos' ) ) ;

        $this->assertCount( 5 , $this->links->edges ) ;
        $this->assertArrayHasKey( 'shops.photos' , $this->model->documents ) ;
        $this->assertNull( $this->medias->find( '1' )[ 'trashed' ] ?? null ) ;
    }

    /**
     * The rule of the property erases : one gesture on many resources sends to the trash at most.
     */
    public function testThePropertyGoesWithItsLinksAndItsMediaGoToTheTrashAtMost() :void
    {
        $file = $this->directory . '/photos.json' ;

        $this->assertSame( [ 'property' => true , 'links' => 4 , 'medias' => 3 , 'released' => 1 ] , $this->destroyer->destroy( 'shops.photos' , $file ) ) ;

        $this->assertSame( [ 'shops.logo' ] , array_keys( $this->model->documents ) ) ;
        $this->assertSame( [ 'logo' ] , array_column( $this->links->edges , 'property' ) ) ;

        $this->assertIsString( $this->medias->find( '1' )[ 'trashed' ] ?? null , 'sent for the shop 12 alone' ) ;
        $this->assertNull( $this->medias->find( '2' )[ 'trashed' ] ?? null , 'the logo of the shop 13 still' ) ;
        $this->assertNull( $this->medias->find( '3' )[ 'trashed' ] ?? null , 'a media of the media library' ) ;
    }

    public function testTheFileHoldsThePropertyAndItsLinksInTheirOrder() :void
    {
        $file = $this->directory . '/photos.json' ;

        $this->destroyer->destroy( 'shops.photos' , $file ) ;

        $written = $this->written( $file ) ;

        $this->assertSame( [ 'property' , 'links' ] , array_keys( $written ) ) ;
        $this->assertIsArray( $written[ 'property' ] ) ;
        $this->assertIsArray( $written[ 'links' ] ) ;
        $this->assertSame( [ 'shops.photos' , 'purge' , true ] , [ $written[ 'property' ][ '_key' ] ?? null , $written[ 'property' ][ 'onRemove' ] ?? null , $written[ 'property' ][ 'required' ] ?? null ] ) ;

        $this->assertSame
        (
            [ [ 'places/12' , 'medias/3' , 0 ] , [ 'places/12' , 'medias/1' , 1 ] , [ 'places/13' , 'medias/2' , 0 ] , [ 'places/13' , 'medias/3' , 1 ] ] ,
            array_map( static fn( mixed $link ) :array => is_array( $link ) ? [ $link[ '_from' ] ?? null , $link[ '_to' ] ?? null , $link[ 'position' ] ?? null ] : [] , $written[ 'links' ] )
        ) ;
    }

    public function testNothingGoesWhenTheFileCannotBeWritten() :void
    {
        file_put_contents( $this->directory . '/file' , 'in the way' ) ;

        try
        {
            $this->destroyer->destroy( 'shops.photos' , $this->directory . '/file/photos.json' ) ;
            $this->fail( 'The file cannot be written.' ) ;
        }
        catch ( DirectoryException | FileException )
        {
            $this->assertCount( 5 , $this->links->edges ) ;
            $this->assertArrayHasKey( 'shops.photos' , $this->model->documents ) ;
        }
    }

    public function testAPropertyTheApplicationNeedsStays() :void
    {
        $this->properties->system( 'shops.photos' , true ) ;

        foreach ( [ fn() => $this->destroyer->plan( 'shops.photos' ) , fn() => $this->destroyer->destroy( 'shops.photos' , $this->directory . '/photos.json' ) ] as $call )
        {
            try
            {
                $call() ;
                $this->fail( 'The application needs it.' ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $this->assertStringContainsString( 'clear its flag first' , $exception->getMessage() ) ;
            }
        }

        $this->assertCount( 5 , $this->links->edges ) ;
        $this->assertFileDoesNotExist( $this->directory . '/photos.json' ) ;
    }

    /**
     * Its rule is gone with it : no media leaves.
     */
    public function testTheLinksOfAPropertyThatIsGoneAreCleaned() :void
    {
        unset( $this->model->documents[ 'shops.photos' ] ) ;

        $file = $this->directory . '/photos.json' ;

        $this->assertSame( [ 'property' => false , 'links' => 4 , 'medias' => 3 , 'released' => 0 ] , $this->destroyer->destroy( 'shops.photos' , $file ) ) ;
        $this->assertCount( 1 , $this->links->edges ) ;
        $this->assertNull( $this->written( $file )[ 'property' ] ) ;
    }

    public function testAPropertyWithoutALinkGoes() :void
    {
        $this->links->edges = [] ;

        $this->assertSame( [ 'property' => true , 'links' => 0 , 'medias' => 0 , 'released' => 0 ] , $this->destroyer->destroy( 'shops.logo' , $this->directory . '/logo.json' ) ) ;
        $this->assertSame( [ 'shops.photos' ] , array_keys( $this->model->documents ) ) ;
    }

    public function testNoPropertyAndNoLinkIsNothing() :void
    {
        foreach ( [ 'shops.plan' , 'shops' , '' ] as $key )
        {
            $this->assertNull( $this->destroyer->plan( $key ) ) ;
            $this->assertNull( $this->destroyer->destroy( $key , $this->directory . '/none.json' ) ) ;
        }

        $this->assertFileDoesNotExist( $this->directory . '/none.json' ) ;
    }
}
