<?php

namespace tests\oihana\api\help ;

use InvalidArgumentException ;

use oihana\api\commands\help\HelpExportCommand ;
use oihana\api\commands\help\HelpImportCommand ;
use oihana\api\exceptions\HelpMediaRefusedException ;
use oihana\api\help\HelpExporter ;
use oihana\api\help\HelpFolder ;
use oihana\api\help\HelpFolderGuide ;
use oihana\api\help\HelpImport ;
use oihana\api\help\HelpImporter ;
use oihana\api\help\HelpImportOutcome ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpMedias ;
use oihana\api\help\HelpRegister ;
use oihana\arango\models\Documents ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\enums\MediaDuplicates ;
use oihana\medias\enums\MediaProvenance ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\MediaAttacher ;
use oihana\medias\MediaProperties ;
use oihana\medias\MediaResource ;
use oihana\medias\MediaResources ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaPropertiesModel ;

/**
 * The icons among the words of a guide : linked to it, checked when they are added, written in a folder and brought in from it.
 *
 * The media 6 and 7 are icons of the catalogue `icons`, which uses again a file it holds. A guide shows three of them at most.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpExportCommand::class )]
#[CoversClass( HelpExporter::class )]
#[CoversClass( HelpFolder::class )]
#[CoversClass( HelpFolderGuide::class )]
#[CoversClass( HelpImportCommand::class )]
#[CoversClass( HelpImporter::class )]
#[CoversClass( HelpMedias::class )]
#[CoversClass( HelpRegister::class )]
final class HelpIconsTest extends HelpMediasTestCase
{
    private HelpFolder $folder ;

    private HelpModel $subjects ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'help'  , 'Help'  , [ 'image/*'                     ] , 1048576 , maxPixels : 1000000 , duplicates : MediaDuplicates::REUSE ) ,
            new Catalogue( 'icons' , 'Icons' , [ 'image/svg+xml' , 'image/png' ] , 2048    , maxPixels : 1000000 , duplicates : MediaDuplicates::REUSE ) ,
        ]) ;

        $this->recorder()->record( 'icons' , $this->svg()           , MediaProvenance::UPLOADED , [ 'name' => 'Flèche' ] ) ;
        $this->recorder()->record( 'icons' , $this->png( 'orange' ) , MediaProvenance::UPLOADED ) ;

        $this->folder   = new HelpFolder( $this->work . '/help' ) ;
        $this->subjects = new HelpModel( [ 'selling' => [ '_key' => 'selling' , 'name' => 'sales' ] ] ) ;

        $this->hold( icons : true ) ;
    }

    /**
     * Makes the media of the guides, and the register that uses them.
     *
     * @param bool $icons Whether the guides hold their icons.
     */
    private function hold( bool $icons ) :void
    {
        $guides     = new MediaResource( 'help_guides' , 'help_guides' , 'models:help' , '/help' , fields : [ 'medias' => true , ...( $icons ? [ 'icons' => true ] : [] ) ] ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $guides ] ) , $this->catalogues ) ;

        $properties->create( [ 'resource' => 'help_guides' , 'name' => 'medias' , 'catalogues' => [ 'help' ] , 'max' => 3 ] ) ;

        if( $icons )
        {
            $properties->create( [ 'resource' => 'help_guides' , 'name' => 'icons' , 'catalogues' => [ 'icons' ] , 'max' => 3 ] ) ;
        }

        $attacher = new MediaAttacher( $this->links , $this->records , $properties , 'medias' ) ;

        $this->medias   = new HelpMedias( $attacher , $guides , $this->records , $this->catalogues , self::URL , logger : $this->logger ) ;
        $this->register = new HelpRegister( $this->guides , $this->revisions , $this->subjects , [ 'fr' , 'en' ] , medias : $this->medias ) ;
    }

    /**
     * Creates the guide.
     */
    private function create( string $text , string $name = self::GUIDE ) :void
    {
        $this->register->create( $name , [ 'about' => 'selling' , ...self::says() , 'text' => [ 'fr' => $text ] ] , 'marie' ) ;
    }

    /**
     * Imports the folder.
     */
    private function import( bool $apply = true , bool $replace = false ) :HelpImport
    {
        return $this->importer()->import( $this->folder->directory , $apply , $replace ) ;
    }

    /**
     * Returns an importer.
     */
    private function importer() :HelpImporter
    {
        return new HelpImporter( $this->guides , $this->subjects , $this->register , new HelpInput( [ 'fr' , 'en' ] , medias : true ) , $this->recorder() , 'help' , 'icons' ) ;
    }

    /**
     * Returns the icons linked to the guide.
     *
     * @return list<string> `position:medias/key`.
     */
    private function icons() :array
    {
        return $this->links->order( 'help_guides/' . self::GUIDE , 'icons' ) ;
    }

    /**
     * Writes a guide in the folder.
     *
     * @param array<string, string> $icons The paths of its icons, by the names of their files.
     */
    private function put( string $text , array $icons = [] , string $name = self::GUIDE ) :void
    {
        $contents = array_map( static fn( string $file ) :array => [ (string) file_get_contents( $file ) ] , $icons ) ;

        $this->folder->write( new HelpFolderGuide( $name , [ 'about' => 'sales' , 'alternateName' => [ 'fr' => 'Un guide' ] , 'text' => [ 'fr' => $text ] ] ) , icons : $contents ) ;
    }

    public function testTheIconsOnlineAndInTheDraftAreHeldApartFromTheImages() :void
    {
        $this->create( 'Pressez [Panier](#icon-6) ![Rouge](/medias/1)' ) ;
        $this->publish() ;
        $this->write( [ 'text' => [ 'fr' => "> [Livraison](#note-123456-7)\n\n[Négocier](#button-6)" ] ] ) ;

        $this->assertSame( [ '0:medias/6' , '1:medias/7' ] , $this->icons() ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->linked() ) ;

        $this->publish() ;

        $this->assertSame( [ '0:medias/7' ] , $this->icons() ) ;
        $this->assertSame( [] , $this->linked() ) ;

        $this->write( [ 'text' => [ 'fr' => '> [Livraison](#note-123456)' ] ] ) ;
        $this->publish() ;

        $this->assertSame( [] , $this->icons() ) ;
    }

    public function testAnIconAddedIsCheckedBeforeTheGuideIsWritten() :void
    {
        $refusals =
        [
            '[Panier](#icon-99)'                    => [ MediaRejection::UNKNOWN_MEDIA , '99' ] ,
            '> [Livraison](#note-info-1)'           => [ null                          , '1'  ] , // an image of the guides
            '[Panier](#icon-6) [Panier](#icon-999)' => [ MediaRejection::UNKNOWN_MEDIA , '999' ] ,
        ] ;

        foreach( $refusals as $text => [ $reason , $media ] )
        {
            try
            {
                $this->create( $text ) ;
                $this->fail( $text ) ;
            }
            catch( HelpMediaRefusedException $exception )
            {
                $this->assertSame( [ 'icons' , $media ] , [ $exception->property , $exception->media ] ) ;
                $this->assertSame( $reason ?? $exception->reason , $exception->reason ) ;
            }
        }

        $this->assertSame( [] , $this->guides->rows ) ;
        $this->assertSame( [] , $this->icons() ) ;
    }

    public function testAnIconAlreadyThereNeverKeepsFromCorrectingTheRest() :void
    {
        $this->hold( icons : false ) ; // a guide written before the icons were held
        $this->create( '[Panier](#icon-6) [Disparue](#icon-99)' ) ;

        $this->assertSame( [] , $this->icons() ) ;

        $this->hold( icons : true ) ;
        $this->write( [ 'text' => [ 'fr' => 'Corrigé [Panier](#icon-6) [Disparue](#icon-99) [Flèche](#icon-7)' ] ] ) ;

        $this->assertSame( [ '0:medias/6' , '1:medias/7' ] , $this->icons() ) ; // held from its next writing

        $this->expectException( HelpMediaRefusedException::class ) ;

        $this->write( [ 'text' => [ 'fr' => '[Panier](#icon-6) [Autre](#icon-98)' ] ] ) ;
    }

    public function testAGuideWithItsIconsIsWrittenThenBroughtInWithOtherKeys() :void
    {
        $text = "Pressez [Panier](#icon-6).\n\n> [Livraison](#note-success-7)\n> [Bis](#note-123456-6)\n\n> [Couleur](#note-123456) ![Rouge](/medias/1)" ;

        $this->create( $text ) ;

        $export = new HelpExporter( $this->guides , $this->subjects , $this->medias , $this->storages )->export( $this->folder->directory ) ;
        $guide  = $this->folder->read( self::GUIDE ) ;

        $this->assertSame( [] , $export->refused ) ;
        $this->assertSame( [ [ self::GUIDE => 1 ] , [ self::GUIDE => 2 ] ] , [ $export->guides , $export->icons ] ) ;
        $this->assertSame( [ 'fleche.svg' , 'icon.png' ] , $guide->icons() ) ;
        $this->assertSame
        (
            "Pressez [Panier](#icon-fleche.svg).\n\n> [Livraison](#note-success-icon.png)\n> [Bis](#note-123456-fleche.svg)\n\n> [Couleur](#note-123456) ![Rouge](images/image-1.png)" ,
            str_replace( $guide->images()[ 0 ] , 'image-1.png' , $guide->texts()[ 'fr' ] )
        ) ;

        foreach( [ 'fleche.svg' => 5 , 'icon.png' => 6 ] as $file => $index )
        {
            $this->assertSame( $this->records->records[ $index ][ 'sha256' ] , hash_file( 'sha256' , $this->folder->icon( self::GUIDE , $file ) ) ) ;
        }

        // Another installation : 6 is no icon there, 7 is the first one, and the second one is missing.
        foreach( array_keys( $this->guides->rows ) as $name )
        {
            $this->medias->link( (string) $name , [] ) ;
        }

        $this->guides->rows = [] ;

        $this->records->records[ 6 ]                = [ ...$this->records->records[ 5 ] , '_key' => $this->records->records[ 6 ][ '_key' ] ] ;
        $this->records->records[ 5 ][ 'catalogue' ] = 'help' ;

        $import = $this->import() ;
        $media  = $this->records->records[ array_key_last( $this->records->records ) ] ;

        $this->assertSame( [ self::GUIDE ] , $import->named( HelpImportOutcome::CREATED ) ) ;
        $this->assertSame( 2 , $import->guides[ self::GUIDE ]->icons ) ;
        $this->assertSame( [ 'icon.png' , 'icons' ] , [ $media[ 'name' ] , $media[ 'catalogue' ] ] ) ;
        $this->assertSame
        (
            strtr( $text , [ '-6)' => '-7)' , '-7)' => '-' . $media[ '_key' ] . ')' ] ) ,
            $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'text' ][ 'fr' ]
        ) ;
        $this->assertSame( [ '0:medias/7' , '1:medias/' . $media[ '_key' ] ] , $this->icons() ) ;
    }

    public function testTheCommandsTellHowManyIconsAGuideShows() :void
    {
        $this->create( '[Panier](#icon-6) ![Rouge](/medias/1) [Flèche](#icon-7)' ) ;
        $this->create( 'Rien' , 'whole' ) ;

        $exporter = new HelpExporter( $this->guides , $this->subjects , $this->medias , $this->storages ) ;
        $export   = new CommandTester( new HelpExportCommand( 'command:help:export' , ControllerContainer::create() , [ HelpExportCommand::EXPORTER => $exporter ] ) ) ;

        $this->assertSame( 0 , $export->execute( [ 'folder' => $this->folder->directory ] ) ) ;
        $this->assertMatchesRegularExpression( '/ from-basket-to-quote : 1 image\(s\), 2 icon\(s\)\R whole : 0 image\(s\)\R/' , $export->getDisplay() ) ;

        $this->guides->rows = [] ;

        $import = new CommandTester( new HelpImportCommand( 'command:help:import' , ControllerContainer::create() ,
        [
            HelpImportCommand::AUDIT_LOGS_MODEL => $this->createStub( Documents::class ) ,
            HelpImportCommand::IMPORTER         => $this->importer() ,
            HelpImportCommand::PURGE_AFTER      => 10 ,
        ])) ;

        $this->assertSame( 0 , $import->execute( [ 'folder' => $this->folder->directory ] ) ) ;
        $this->assertStringContainsString( ' from-basket-to-quote : would enter as a draft (fr, 1 image(s), 2 icon(s))' , $import->getDisplay() ) ;
        $this->assertStringContainsString( ' whole : would enter as a draft (fr, 0 image(s))' , $import->getDisplay() ) ;
    }

    public function testAnIconThatIsGoneLeavesTheGuideOut() :void
    {
        $this->create( '[Panier](#icon-7)' ) ;
        $this->create( 'Rien' , 'whole' ) ;

        unset( $this->records->records[ 6 ] ) ;

        $export = new HelpExporter( $this->guides , $this->subjects , $this->medias , $this->storages )->export( $this->folder->directory ) ;

        $this->assertSame( [ self::GUIDE => 'The icon /medias/7 is gone.' ] , $export->refused ) ;
        $this->assertSame( [ 'whole' ] , $this->folder->names() ) ;
    }

    public function testAnIconRefusedLeavesTheGuideOutAndNothingBehind() :void
    {
        $large = $this->work . '/large.svg' ;

        file_put_contents( $large , '<svg xmlns="http://www.w3.org/2000/svg" width="8" height="4"><desc>' . str_repeat( 'large ' , 400 ) . '</desc></svg>' ) ;

        $this->put( '[Un](#icon-a.png) [Trop](#icon-large.svg)' , [ 'a.png' => $this->png( 'pink' ) , 'large.svg' => $large ] , 'large' ) ;
        $this->put
        (
            '[1](#icon-a.png) [2](#icon-b.png) [3](#icon-c.png) [4](#icon-d.png)' ,
            [ 'a.png' => $this->png( 'pink' ) , 'b.png' => $this->png( 'cyan' ) , 'c.png' => $this->png( 'gray' ) , 'd.png' => $this->png( 'yellow' ) ] ,
            'many'
        ) ;
        $this->put( 'Rien' , name : 'whole' ) ;

        $count = count( $this->records->records ) ;

        foreach( [ false , true ] as $apply )
        {
            $import = $this->import( $apply ) ;

            $this->assertSame( [ 'whole' ] , $import->named( HelpImportOutcome::CREATED ) ) ;
            $this->assertStringContainsString( 'The icon "large.svg" is refused' , (string) $import->guides[ 'large' ]->reason ) ;
            $this->assertStringContainsString( 'It would show 4 icons' , (string) $import->guides[ 'many' ]->reason ) ;
        }

        $this->assertCount( $count , $this->records->records ) ;
    }

    public function testWithoutBeingAppliedNoIconIsRecorded() :void
    {
        $this->put( '[Un](#icon-a.png)' , [ 'a.png' => $this->png( 'pink' ) ] ) ;

        $count = count( $this->records->records ) ;

        $this->assertSame( [ self::GUIDE ] , $this->import( apply : false )->named( HelpImportOutcome::CREATED ) ) ;
        $this->assertCount( $count , $this->records->records ) ;
        $this->assertSame( [] , $this->guides->rows ) ;
    }

    public function testTheGuidesMayHoldNoIcon() :void
    {
        $this->hold( icons : false ) ;
        $this->create( '[Panier](#icon-99)' ) ;

        $this->assertSame( [] , $this->icons() ) ;

        $export = new HelpExporter( $this->guides , $this->subjects , $this->medias , $this->storages )->export( $this->folder->directory ) ;

        $this->assertStringContainsString( 'shows the icon 99' , $export->refused[ self::GUIDE ] ) ;

        $this->put( '[Un](#icon-a.png)' , [ 'a.png' => $this->png( 'pink' ) ] , 'shown' ) ;

        $input    = new HelpInput( [ 'fr' , 'en' ] , medias : true ) ;
        $importer = new HelpImporter( $this->guides , $this->subjects , $this->register , $input , $this->recorder() , 'help' ) ;

        $this->assertSame( 'The guides take no icon here.' , $importer->import( $this->folder->directory , apply : true )->guides[ 'shown' ]->reason ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $this->import() ; // the icons could not be linked
    }
}
