<?php

namespace tests\oihana\api\help ;

use InvalidArgumentException ;
use RuntimeException ;

use oihana\api\help\HelpExport ;
use oihana\api\help\HelpExporter ;
use oihana\api\help\HelpFolder ;
use oihana\files\storage\Storage ;
use oihana\medias\Storages ;

use PHPUnit\Framework\Attributes\CoversClass ;

/**
 * The help guides written in a folder : what is online, or the draft of a guide that is not, with their images.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpExport::class )]
#[CoversClass( HelpExporter::class )]
final class HelpExporterTest extends HelpMediasTestCase
{
    private HelpExporter $exporter ;

    private HelpModel $subjects ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->subjects = new HelpModel( [ 'selling' => [ '_key' => 'selling' , 'name' => 'sales' ] ] ) ;
        $this->exporter = new HelpExporter( $this->guides , $this->subjects , $this->medias , $this->storages ) ;

        $this->register->create( self::GUIDE , [ 'about' => 'selling' , 'color' => '#22C55E' , 'places' => [ 'quotes' ] ] , 'marie' ) ;
    }

    /**
     * Returns the path of the folder to write.
     */
    private function folder() :string
    {
        return $this->work . '/help' ;
    }

    /**
     * Names the first images.
     */
    private function rename( string ...$names ) :void
    {
        foreach( $names as $index => $name )
        {
            $this->records->records[ $index ][ 'name' ] = $name ;
        }
    }

    public function testAGuideIsWrittenWithItsSubjectAndItsImages() :void
    {
        $this->rename( 'Le Panier été.PNG' , 'le panier ete.png' ) ;
        $this->write( [ ...self::says( '1' , '2' ) , 'keywords' => [ 'fr' => [ 'offre' ] , 'en' => [] ] ] ) ;

        $export = $this->exporter->export( $this->folder() ) ;
        $folder = new HelpFolder( $export->directory ) ;

        $this->assertSame( [ self::GUIDE => 2 ] , $export->guides ) ;
        $this->assertSame( [] , [ ...$export->drafts , ...$export->refused ] ) ;
        $this->assertSame
        (
            [
                'about'         => 'sales' ,
                'color'         => '#22C55E' ,
                'position'      => 1 ,
                'places'        => [ 'quotes' ] ,
                'alternateName' => [ 'fr' => 'Du panier au devis' ] ,
                'description'   => [ 'fr' => 'Transformer un panier' ] ,
                'keywords'      => [ 'fr' => [ 'offre' ] ] ,
                'text'          => [ 'fr' => 'Ouvrez le panier. ![Image 1](images/le-panier-ete.png) ![Image 2](images/le-panier-ete-2.png)' ] ,
            ] ,
            $folder->read( self::GUIDE )->fields
        ) ;

        foreach( [ 'le-panier-ete.png' , 'le-panier-ete-2.png' ] as $index => $file )
        {
            $this->assertSame( $this->records->records[ $index ][ 'sha256' ] , hash_file( 'sha256' , $folder->image( self::GUIDE , $file ) ) ) ;
        }
    }

    public function testAnImageWithoutANameTakesItsDescription() :void
    {
        $this->write( [ ...self::says() , 'text' => [ 'fr' => '![Étape 1 : « Le panier »](/medias/1) ![…](/medias/2) ![Étape 1 : le panier](/medias/3)' ] ] ) ;

        $export = $this->exporter->export( $this->folder() ) ;

        $this->assertSame( [ 'etape-1-le-panier.png' , '2.png' , 'etape-1-le-panier-2.png' ] , new HelpFolder( $export->directory )->read( self::GUIDE )->images() ) ;
    }

    public function testAGuideOnlineLeavesItsDraftBehind() :void
    {
        $this->write( self::says() ) ;
        $this->publish() ;

        $this->assertSame( [] , $this->exporter->export( $this->folder() )->drafts ) ;

        $this->write( [ ...self::says( '1' ) , 'alternateName' => [ 'fr' => 'Corrigé' ] ] ) ;

        $export = $this->exporter->export( $this->folder() . '-2' ) ;

        $this->assertSame( [ self::GUIDE ] , $export->drafts ) ;
        $this->assertSame( [ self::GUIDE => 0 ] , $export->guides ) ;
        $this->assertSame( [ 'fr' => 'Du panier au devis' ] , new HelpFolder( $export->directory )->read( self::GUIDE )->fields[ 'alternateName' ] ) ;
    }

    public function testAGuideTakenOfflineIsWrittenAsItWasOnline() :void
    {
        $this->write( self::says() ) ;
        $this->publish() ;
        $this->register->unpublish( self::GUIDE , 'marie' ) ;

        $export = $this->exporter->export( $this->folder() ) ;

        $this->assertSame( [] , $export->drafts ) ;
        $this->assertSame( [ 'fr' => 'Ouvrez le panier. ' ] , new HelpFolder( $export->directory )->read( self::GUIDE )->texts() ) ;
    }

    public function testAnImageShownTwiceIsWrittenOnce() :void
    {
        $this->write( [ ...self::says( '1' ) , 'text' => [ 'fr' => '![Un](/medias/1) ![Bis](/medias/1)' , 'en' => '![One](/medias/1)' ] ] ) ;

        $this->assertSame( [ self::GUIDE => 1 ] , $this->exporter->export( $this->folder() )->guides ) ;
        $this->assertCount( 1 , (array) glob( $this->folder() . '/*/images/*' ) ) ;
    }

    public function testAGuideThatCannotBeWholeIsLeftOutAndTheOthersAreWritten() :void
    {
        $this->write( self::says( '3' ) ) ;
        $this->register->create( 'lost'   , [ 'about' => 'selling' , ...self::says() ] , 'marie' ) ;
        $this->register->create( 'linked' , [ 'about' => 'selling' , ...self::says() , 'text' => [ 'fr' => '[Voir](/medias/1)' ] ] , 'marie' ) ;
        $this->register->create( 'whole'  , [ 'about' => 'selling' , ...self::says() ] , 'marie' ) ;

        $this->guides->rows[ 'lost' ][ 'about' ] = 'gone' ;

        unset( $this->records->records[ 2 ] ) ;

        $export = $this->exporter->export( $this->folder() ) ;

        $this->assertSame( [ 'whole' => 0 ] , $export->guides ) ;
        $this->assertSame( [ self::GUIDE , 'linked' , 'lost' ] , array_keys( $export->refused ) ) ;
        $this->assertSame( 'The image /medias/3 is gone.' , $export->refused[ self::GUIDE ] ) ;
        $this->assertSame( 'Its subject is gone.' , $export->refused[ 'lost' ] ) ;
        $this->assertStringContainsString( '/medias/1 otherwise than by an image' , $export->refused[ 'linked' ] ) ;
        $this->assertSame( [ 'whole' ] , new HelpFolder( $this->folder() )->names() ) ;
    }

    public function testAMissingFileLeavesTheGuideOutAndMakesNoFolder() :void
    {
        $this->write( self::says( '1' ) ) ;
        $this->storages->get( 'disk' )?->delete( $this->records->records[ 0 ][ 'sha256' ] ) ;

        $export = $this->exporter->export( $this->folder() ) ;

        $this->assertSame( [ self::GUIDE => 'The file of the image /medias/1 is missing.' ] , $export->refused ) ;
        $this->assertDirectoryDoesNotExist( $this->folder() ) ;
    }

    public function testSomeGuidesCanBeWrittenAlone() :void
    {
        $this->register->create( 'other' , [ 'about' => 'selling' ] , 'marie' ) ;

        $this->assertSame( [ 'other' => 0 ] , $this->exporter->export( $this->folder() , [ 'other' ] )->guides ) ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'There is no guide "gone".' ) ;

        $this->exporter->export( $this->folder() . '-2' , [ 'other' , 'gone' ] ) ;
    }

    public function testNothingAlreadyThereIsTouched() :void
    {
        mkdir( $this->folder() ) ;
        file_put_contents( $this->folder() . '/mine' , 'mine' ) ;

        try
        {
            $this->exporter->export( $this->folder() ) ;
            $this->fail() ;
        }
        catch( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( 'already there' , $exception->getMessage() ) ;
        }

        $this->assertSame( [ '.' , '..' , 'mine' ] , scandir( $this->folder() ) ) ;
    }

    public function testAFolderThatCannotBeFinishedIsRemoved() :void
    {
        $this->register->create( 'a-first' , [ 'about' => 'selling' ] , 'marie' ) ;
        $this->write( self::says( '1' ) ) ;

        $broken = $this->createStub( Storage::class ) ;
        $broken->method( 'has'  )->willReturn( true ) ;
        $broken->method( 'open' )->willThrowException( new RuntimeException( 'The disk is gone.' ) ) ;

        $exporter = new HelpExporter( $this->guides , $this->subjects , $this->medias , new Storages( [ 'disk' => $broken ] ) ) ;

        try
        {
            $exporter->export( $this->folder() ) ;
            $this->fail() ;
        }
        catch( RuntimeException $exception )
        {
            $this->assertSame( 'The disk is gone.' , $exception->getMessage() ) ;
        }

        $this->assertDirectoryDoesNotExist( $this->folder() ) ;
    }

    public function testTheGuidesMayHaveNoMedia() :void
    {
        $this->assertSame( [ self::GUIDE => 0 ] , new HelpExporter( $this->guides , $this->subjects )->export( $this->folder() )->guides ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        new HelpExporter( $this->guides , $this->subjects , $this->medias ) ;
    }
}
