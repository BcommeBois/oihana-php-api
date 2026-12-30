<?php

namespace tests\oihana\api\help ;

use Imagick ;
use InvalidArgumentException ;

use oihana\api\help\HelpExporter ;
use oihana\api\help\HelpFolder ;
use oihana\api\help\HelpFolderGuide ;
use oihana\api\help\HelpImport ;
use oihana\api\help\HelpImporter ;
use oihana\api\help\HelpImportGuide ;
use oihana\api\help\HelpImportOutcome ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpMedias ;
use oihana\api\help\HelpRegister ;
use oihana\files\exceptions\DirectoryException ;
use oihana\medias\Catalogue ;
use oihana\medias\Catalogues ;
use oihana\medias\enums\MediaDuplicates ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;

/**
 * The help guides of a folder brought in : what enters, what stays as it is, what is refused.
 *
 * The catalogue `help` uses again a file it holds. A guide shows three images at most.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpImport::class )]
#[CoversClass( HelpImportGuide::class )]
#[CoversClass( HelpImporter::class )]
#[CoversClass( HelpMedias::class )]
final class HelpImporterTest extends HelpMediasTestCase
{
    private HelpFolder $folder ;

    private HelpImporter $importer ;

    private HelpModel $subjects ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->catalogues = new Catalogues( [ new Catalogue( 'help' , 'Help' , [ 'image/*' ] , 4096 , maxPixels : 1000 , duplicates : MediaDuplicates::REUSE ) ] ) ;
        $this->folder     = new HelpFolder( $this->work . '/help' ) ;
        $this->subjects   = new HelpModel( [ 'k1' => [ '_key' => 'k1' , 'name' => 'selling' ] , 'k2' => [ '_key' => 'k2' , 'name' => 'files' ] ] ) ;
        $this->register   = new HelpRegister( $this->guides , $this->revisions , $this->subjects , [ 'fr' , 'en' ] , medias : $this->medias ) ;
        $this->importer   = $this->importer() ;
    }

    /**
     * Returns an importer.
     */
    private function importer() :HelpImporter
    {
        return new HelpImporter( $this->guides , $this->subjects , $this->register , new HelpInput( [ 'fr' , 'en' ] , medias : true ) , $this->recorder() , 'help' ) ;
    }

    /**
     * Writes a guide in the folder.
     *
     * @param array<string, mixed>  $fields What it tells, besides its subject and its title.
     * @param array<string, string> $images The paths of its images, by the names of their files.
     */
    private function put( string $name = self::GUIDE , array $fields = [] , array $images = [] ) :void
    {
        $contents = array_map( static fn( string $file ) :array => [ (string) file_get_contents( $file ) ] , $images ) ;

        $this->folder->write( new HelpFolderGuide( $name , [ 'about' => 'selling' , 'alternateName' => [ 'fr' => 'Un guide' ] , ...$fields ] ) , $contents ) ;
    }

    /**
     * Imports the folder.
     */
    private function import( bool $apply = true , bool $replace = false ) :HelpImport
    {
        return $this->importer->import( $this->folder->directory , $apply , $replace ) ;
    }

    public function testAGuideEntersAsADraftWithItsImages() :void
    {
        $text = [ 'en' => '![One](images/a.png)' , 'fr' => '![Un](images/a.png) ![Rouge](images/red.png)' ] ;

        $this->put( fields : [ 'color' => '#22C55E' , 'places' => [ 'quotes' ] , 'position' => 7 , 'text' => $text ] , images : [ 'a.png' => $this->png( 'yellow' ) , 'red.png' => $this->png( 'red' ) ] ) ;

        $import = $this->import() ;
        $guide  = $this->guides->rows[ self::GUIDE ] ;

        $this->assertTrue( $import->applied ) ;
        $this->assertEquals( [ self::GUIDE => new HelpImportGuide( HelpImportOutcome::CREATED , [ 'en' , 'fr' ] , 2 ) ] , $import->guides ) ;
        $this->assertSame( [ 'k1' , '#22C55E' , [ 'quotes' ] , 1 ] , [ $guide[ 'about' ] , $guide[ 'color' ] , $guide[ 'places' ] , $guide[ 'position' ] ] ) ;
        $this->assertStringEndsWith( '#Draft' , $guide[ 'status' ] ) ;
        $this->assertArrayNotHasKey( 'text' , $guide ) ;
        $this->assertNull( $guide[ 'draft' ][ 'author' ] ) ;
        $this->assertSame( [ 'en' => '![One](/medias/6)' , 'fr' => '![Un](/medias/6) ![Rouge](/medias/1)' ] , $guide[ 'draft' ][ 'text' ] ) ; // the red one was there
        $this->assertSame( [ 'a.png' , 'help' ] , [ $this->records->records[ 5 ][ 'name' ] , $this->records->records[ 5 ][ 'catalogue' ] ] ) ;
        $this->assertCount( 6 , $this->records->records ) ;
        $this->assertCount( 2 , $this->linked() ) ;
    }

    public function testWithoutBeingAppliedNothingIsWritten() :void
    {
        $this->put( fields : [ 'text' => [ 'fr' => '![Un](images/a.png)' ] ] , images : [ 'a.png' => $this->png( 'yellow' ) ] ) ;

        $told = false ;

        $import = $this->importer->import( $this->folder->directory , starts : static function() use ( &$told ) :void { $told = true ; } ) ;

        $this->assertFalse( $told ) ;
        $this->assertFalse( $import->applied ) ;
        $this->assertSame( [ self::GUIDE ] , $import->named( HelpImportOutcome::CREATED ) ) ;
        $this->assertSame( [] , $this->guides->rows ) ;
        $this->assertCount( 5 , $this->records->records ) ;
        $this->assertCount( 5 , iterator_to_array( $this->storages->get( 'disk' )->keys() , false ) ) ;
    }

    public function testWhoWaitsIsToldBeforeTheFirstGuideIsWritten() :void
    {
        $this->put() ;

        $before = null ;

        $this->importer->import( $this->folder->directory , apply : true , starts : function() use ( &$before ) :void { $before = $this->guides->rows ; } ) ;

        $this->assertSame( [] , $before ) ;
        $this->assertCount( 1 , $this->guides->rows ) ;
    }

    public function testAGuideAlreadyHereStaysAsItIs() :void
    {
        $this->put() ;
        $this->import() ;

        $before = $this->guides->rows ;

        $this->put( fields : [ 'text' => [ 'fr' => 'Autre' ] ] ) ;

        $this->assertSame( [ self::GUIDE ] , $this->import()->named( HelpImportOutcome::PRESENT ) ) ;
        $this->assertSame( [ self::GUIDE ] , $this->import( replace : true )->named( HelpImportOutcome::DRAFTED ) ) ; // it is still a draft
        $this->assertSame( $before , $this->guides->rows ) ;
    }

    public function testAGuideReplacedReceivesADraftAndNothingElse() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'k2' , 'color' => '#EF4444' , 'places' => [ 'quotes' ] , ...self::says( '1' ) , 'keywords' => [ 'fr' => [ 'offre' ] ] ] , 'marie' ) ;
        $this->publish() ;

        $online = $this->guides->rows[ self::GUIDE ] ;

        $this->put( fields : [ 'color' => '#22C55E' , 'places' => [ 'quotes' ] , 'text' => [ 'fr' => 'Corrigé' ] ] ) ;

        $this->assertSame( [ self::GUIDE ] , $this->import( apply : false , replace : true )->named( HelpImportOutcome::REPLACED ) ) ;
        $this->assertSame( $online , $this->guides->rows[ self::GUIDE ] ) ;

        $import = $this->import( replace : true ) ;
        $guide  = $this->guides->rows[ self::GUIDE ] ;
        $kept   = [ 'about' => 0 , 'alternateName' => 0 , 'color' => 0 , 'places' => 0 , 'position' => 0 , 'status' => 0 , 'text' => 0 ] ;

        $this->assertSame( [ 'about' , 'color' ] , $import->guides[ self::GUIDE ]->different ) ;
        $this->assertSame( array_intersect_key( $online , $kept ) , array_intersect_key( $guide , $kept ) ) ;
        $this->assertSame( [ 'fr' => 'Corrigé' ] , $guide[ 'draft' ][ 'text' ] ) ;
        $this->assertNull( $guide[ 'draft' ][ 'keywords' ] ) ; // the folder has none
        $this->assertSame( [ '0:medias/1' ] , $this->linked() ) ;
    }

    public function testTheGuidesFollowThoseOfTheirSubjectInTheirOrder() :void
    {
        $this->register->create( 'old' , [ 'about' => 'k1' ] , 'marie' ) ;

        $this->put( 'a-last'  , [ 'position' => 9 ] ) ;
        $this->put( 'b-none' ) ;
        $this->put( 'c-first' , [ 'position' => 2 ] ) ;
        $this->put( 'd-files' , [ 'position' => 5 , 'about' => 'files' ] ) ;

        $this->assertSame( [ 'a-last' , 'b-none' , 'c-first' , 'd-files' ] , array_keys( $this->import()->guides ) ) ;
        $this->assertSame
        (
            [ 'old' => 1 , 'd-files' => 1 , 'c-first' => 2 , 'a-last' => 3 , 'b-none' => 4 ] ,
            array_map( static fn( array $guide ) :int => $guide[ 'position' ] , $this->guides->rows )
        ) ;
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, string}>
     */
    public static function refusals() :iterable
    {
        yield 'a subject that is not here' => [ [ 'about' => 'charts' ]                              , [] , 'The subject "charts" is not here.' ] ;
        yield 'no subject'                 => [ [ 'about' => null ]                                  , [] , 'about' ] ;
        yield 'a color that is not one'    => [ [ 'color' => 'green' ]                               , [] , 'color' ] ;
        yield 'a place that is not one'    => [ [ 'position' => 0 ]                                  , [] , 'position must be' ] ;
        yield 'HTML'                       => [ [ 'text' => [ 'fr' => '<b>Non</b>' ] ]               , [] , 'HTML' ] ;
        yield 'a language not taken'       => [ [ 'text' => [ 'de' => 'Nein' ] ]                     , [] , 'text must only have the following keys' ] ;
        yield 'an image from elsewhere'    => [ [ 'text' => [ 'fr' => '![x](https://example.org)' ] ] , [] , 'image' ] ;
        yield 'an image too large'         => [ [ 'text' => [ 'fr' => '![Un](images/a.png) ![Trop](images/big.png)' ] ] , [ 'a.png' , 'big.png' ] , 'The image "big.png" is refused' ] ;
        yield 'too many images'            => [ [ 'text' => [ 'fr' => '![1](images/a.png) ![2](images/b.png) ![3](images/c.png) ![4](images/d.png)' ] ] , [ 'a.png' , 'b.png' , 'c.png' , 'd.png' ] , 'a guide shows 3 at most' ] ;
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string>         $images
     */
    #[DataProvider( 'refusals' )]
    public function testAGuideRefusedIsToldLeavesNoImageAndTheOthersEnter( array $fields , array $images , string $reason ) :void
    {
        $files = [] ;

        foreach( $images as $index => $image )
        {
            $files[ $image ] = $image === 'big.png' ? $this->large() : $this->png( [ 'yellow' , 'pink' , 'cyan' , 'gray' ][ $index ] ) ;
        }

        $this->put( 'refused' , $fields , $files ) ;
        $this->put( 'whole' ) ;

        foreach( [ false , true ] as $apply )
        {
            $import = $this->import( $apply ) ;

            $this->assertSame( [ 'whole' ] , $import->named( HelpImportOutcome::CREATED ) ) ;
            $this->assertStringContainsString( $reason , (string) $import->guides[ 'refused' ]->reason ) ;
        }

        $this->assertSame( [ 'whole' ] , array_keys( $this->guides->rows ) ) ;
        $this->assertCount( 5 , $this->records->records ) ;
    }

    public function testTheImagesThatAreOnlineCountWithTheOthers() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'k1' , ...self::says( '1' , '2' ) ] , 'marie' ) ;
        $this->publish() ;

        $this->put( fields : [ 'text' => [ 'fr' => '![Rouge](images/a.png) ![2](images/b.png)' ] ] , images : [ 'a.png' => $this->png( 'red' ) , 'b.png' => $this->png( 'pink' ) ] ) ;

        $this->assertSame( [ self::GUIDE ] , $this->import( false , true )->named( HelpImportOutcome::REPLACED ) ) ;

        $this->put( fields : [ 'text' => [ 'fr' => '![2](images/b.png) ![3](images/c.png)' ] ] , images : [ 'b.png' => $this->png( 'pink' ) , 'c.png' => $this->png( 'cyan' ) ] ) ;

        $this->assertStringContainsString( 'It would show 4 images' , (string) $this->import( false , true )->guides[ self::GUIDE ]->reason ) ;
    }

    public function testAFolderThatIsNotMadeAsItShouldIsToldGuideByGuide() :void
    {
        $this->put( 'linked' , [ 'text' => [ 'fr' => '![Un](/medias/1)' ] ] ) ;
        $this->put( 'whole' ) ;

        mkdir( $this->folder->directory . '/Not a guide' ) ;

        $import = $this->import() ;

        $this->assertSame( [ 'Not a guide' , 'linked' ] , $import->named( HelpImportOutcome::REFUSED ) ) ;
        $this->assertStringContainsString( 'names "/medias/1"' , (string) $import->guides[ 'linked' ]->reason ) ;
        $this->assertSame( [ 'whole' ] , $import->named( HelpImportOutcome::CREATED ) ) ;
    }

    public function testSomebodyWhoCreatesTheGuideMeanwhileIsNotOverwritten() :void
    {
        $this->put() ;

        $this->guides->before = function() :void
        {
            $this->guides->rows[ self::GUIDE ] = [ '_key' => self::GUIDE , 'about' => 'k1' ] ;
        } ;

        $this->assertSame( 'A guide already has this name' , $this->import()->guides[ self::GUIDE ]->reason ) ;
        $this->assertArrayNotHasKey( 'draft' , $this->guides->rows[ self::GUIDE ] ) ;
    }

    public function testWhatIsBroughtInIsExportedAsItWas() :void
    {
        $text = [ 'fr' => "## Ouvrez\n\n![Un](images/a.png)" ] ;

        $this->put( fields : [ 'color' => '#22C55E' , 'position' => 1 , 'places' => [ 'quotes' ] , 'text' => $text ] , images : [ 'a.png' => $this->png( 'yellow' ) ] ) ;
        $this->import() ;

        $export = new HelpExporter( $this->guides , $this->subjects , $this->medias , $this->storages )->export( $this->work . '/again' ) ;

        foreach( [ 'guide.toml' , 'fr.md' , 'images/a.png' ] as $file )
        {
            $this->assertFileEquals( $this->folder->directory . '/' . self::GUIDE . '/' . $file , $export->directory . '/' . self::GUIDE . '/' . $file ) ;
        }
    }

    public function testTheGuidesMayHaveNoImage() :void
    {
        $this->register = new HelpRegister( $this->guides , $this->revisions , $this->subjects , [ 'fr' , 'en' ] ) ;
        $this->importer = new HelpImporter( $this->guides , $this->subjects , $this->register , new HelpInput( [ 'fr' , 'en' ] , medias : true ) ) ;

        $this->put( 'plain' , [ 'text' => [ 'fr' => 'Ouvrez' ] ] ) ;
        $this->put( 'shown' , [ 'text' => [ 'fr' => '![Un](images/a.png)' ] ] , [ 'a.png' => $this->png() ] ) ;

        $import = $this->import() ;

        $this->assertSame( [ 'plain' ] , $import->named( HelpImportOutcome::CREATED ) ) ;
        $this->assertSame( 'The guides take no image here.' , $import->guides[ 'shown' ]->reason ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $this->importer() ; // the images could not be linked
    }

    public function testAFolderWithoutAGuideIsRefused() :void
    {
        mkdir( $this->folder->directory ) ;

        try
        {
            $this->import() ;
            $this->fail() ;
        }
        catch( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( 'holds no guide' , $exception->getMessage() ) ;
        }

        $this->expectException( DirectoryException::class ) ;

        $this->importer->import( $this->work . '/gone' ) ;
    }

    /**
     * Writes an image that has more pixels than the catalogue takes.
     */
    private function large() :string
    {
        $file  = $this->work . '/large.png' ;
        $image = new Imagick() ;

        $image->newImage( 40 , 40 , 'white' ) ;
        $image->setImageFormat( 'png' ) ;
        $image->writeImage( $file ) ;

        return $file ;
    }
}
