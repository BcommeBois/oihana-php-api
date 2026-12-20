<?php

namespace tests\oihana\api\medias ;

use LogicException ;
use stdClass ;

use oihana\api\medias\MediaFolders ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaFolders} : the tree of the folders, over the folders and the records in memory.
 *
 * The tree of the test, in the catalogue `posters` : « Decks » (100) holds « Pine » (101), which holds « Old » (102) ;
 * « Fences » (103) lies at the root. The catalogue `invoices` holds « Pine » (104). Each folder keeps its path.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaFolders::class )]
final class MediaFoldersTest extends TestCase
{
    private MediaFoldersModel $folders ;

    private MediaRecordsModel $records ;

    protected function setUp() :void
    {
        $this->folders = new MediaFoldersModel() ;
        $this->records = new MediaRecordsModel() ;

        $decks = $this->folders->add( 'Decks' , 'posters' ) ;
        $pine  = $this->folders->add( 'Pine'  , 'posters' , $decks ) ;

        $this->folders->add( 'Old'    , 'posters' , $pine ) ;
        $this->folders->add( 'Fences' , 'posters' ) ;
        $this->folders->add( 'Pine'   , 'invoices' ) ;
    }

    private function tree() :MediaFolders
    {
        return new MediaFolders( $this->folders , $this->records ) ;
    }

    public function testThePathOfAFolderIsItsPathThenItself() :void
    {
        $tree = $this->tree() ;

        $this->assertSame( [] , $tree->ancestorsOf( null ) , 'the root' ) ;
        $this->assertSame( [] , $tree->ancestorsOf( '' ) , 'the root' ) ;
        $this->assertSame( [ '100' ] , $tree->ancestorsOf( '100' ) ) ;
        $this->assertSame( [ '100' , '101' , '102' ] , $tree->ancestorsOf( '102' ) ) ;
        $this->assertSame( [ '999' ] , $tree->ancestorsOf( '999' ) , 'no folder : its key alone' ) ;
    }

    public function testAFolderWithoutItsPathClimbsToTheRoot() :void
    {
        foreach ( $this->folders->folders as $index => $folder )
        {
            unset( $this->folders->folders[ $index ][ MediaProp::ANCESTORS ] ) ;
        }

        $this->assertSame( [ '100' , '101' , '102' ] , $this->tree()->ancestorsOf( '102' ) ) ;
        $this->assertTrue( $this->tree()->isWithin( '102' , '100' ) ) ;
    }

    public function testAFolderMovedCarriesThePathOfWhatItHolds() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , Schema::IS_PART_OF => '102' , MediaProp::ANCESTORS => [ '100' , '101' , '102' ] ] ;
        $this->records->records[] = [ Schema::_KEY => '2' , Schema::IS_PART_OF => '101' , MediaProp::ANCESTORS => [ '100' , '101' ] , MediaProp::TRASHED => '2027-01-12T09:30:00.000Z' ] ;
        $this->records->records[] = [ Schema::_KEY => '3' , Schema::IS_PART_OF => '103' , MediaProp::ANCESTORS => [ '103' ] ] ;

        $this->folders->update( [ Arango::VALUE => '101' , Arango::DOC => [ Schema::IS_PART_OF => '103' , MediaProp::ANCESTORS => [ '103' ] ] ] ) ;

        $this->assertSame( 3 , $this->tree()->carry( '101' , [ '103' ] ) , 'one folder, two media' ) ;

        $this->assertSame( [ '103' , '101' ] , $this->folders->folders[ 2 ][ MediaProp::ANCESTORS ] , 'Old' ) ;
        $this->assertSame( [ '103' , '101' , '102' ] , $this->records->records[ 0 ][ MediaProp::ANCESTORS ] ) ;
        $this->assertSame( [ '103' , '101' ] , $this->records->records[ 1 ][ MediaProp::ANCESTORS ] , 'the trash too' ) ;
        $this->assertSame( [ '103' ] , $this->records->records[ 2 ][ MediaProp::ANCESTORS ] , 'out of the folder : untouched' ) ;
        $this->assertSame( [] , $this->folders->folders[ 0 ][ MediaProp::ANCESTORS ] , 'Decks : untouched' ) ;
        $this->assertFalse( $this->records->manies[ 0 ][ Arango::TOUCH ] , 'no content was edited' ) ;
    }

    public function testAFolderMovedToTheRootShortensThePath() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , Schema::IS_PART_OF => '102' , MediaProp::ANCESTORS => [ '100' , '101' , '102' ] ] ;

        $this->assertSame( 2 , $this->tree()->carry( '101' , [] ) ) ;

        $this->assertSame( [ '101' ] , $this->folders->folders[ 2 ][ MediaProp::ANCESTORS ] ) ;
        $this->assertSame( [ '101' , '102' ] , $this->records->records[ 0 ][ MediaProp::ANCESTORS ] ) ;
    }

    public function testAFolderThatHoldsNothingWritesNothing() :void
    {
        $this->assertSame( 0 , $this->tree()->carry( '103' , [ '100' ] ) ) ;
        $this->assertSame( [] , $this->records->manies ) ;
    }

    public function testCarryingNeedsTheModelOfTheMedia() :void
    {
        $this->expectException( LogicException::class ) ;

        new MediaFolders( $this->folders )->carry( '101' , [] ) ;
    }

    public function testAFolderIsFoundByItsKey() :void
    {
        $this->assertSame( 'Pine' , get_object_vars( $this->tree()->find( '101' ) ?? new stdClass() )[ Schema::NAME ] ?? null ) ;
        $this->assertNull( $this->tree()->find( '999' ) ) ;
        $this->assertNull( $this->tree()->find( '' ) ) ;
    }

    public function testAFolderBelongsToItsCatalogueAndTheRootToEvery() :void
    {
        $tree = $this->tree() ;

        $this->assertTrue( $tree->belongsTo( '101' , 'posters' ) ) ;
        $this->assertFalse( $tree->belongsTo( '104' , 'posters' ) , 'a folder of another catalogue' ) ;
        $this->assertFalse( $tree->belongsTo( '999' , 'posters' ) , 'no folder' ) ;
        $this->assertTrue( $tree->belongsTo( null , 'posters' ) , 'the root' ) ;
    }

    public function testAFolderLiesWithinItsAncestorsAndItself() :void
    {
        $tree = $this->tree() ;

        $this->assertTrue( $tree->isWithin( '102' , '100' ) ) ;
        $this->assertTrue( $tree->isWithin( '102' , '101' ) ) ;
        $this->assertTrue( $tree->isWithin( '100' , '100' ) ) ;
        $this->assertFalse( $tree->isWithin( '100' , '102' ) , 'a parent is not within its child' ) ;
        $this->assertFalse( $tree->isWithin( '103' , '100' ) ) ;
    }

    public function testALoopAlreadyInTheDataEnds() :void
    {
        foreach ( $this->folders->folders as $index => $folder )
        {
            unset( $this->folders->folders[ $index ][ MediaProp::ANCESTORS ] ) ;
        }

        $this->folders->folders[ 0 ][ Schema::IS_PART_OF ] = '102' ;

        $this->assertFalse( $this->tree()->isWithin( '102' , '103' ) ) ;
    }

    public function testANameIsTakenAmongItsBrothersWhateverItsCase() :void
    {
        $tree = $this->tree() ;

        $this->assertTrue( $tree->nameTaken( 'posters' , '100' , ' pine ' ) ) ;
        $this->assertTrue( $tree->nameTaken( 'posters' , null , 'FENCES' ) , 'at the root' ) ;
        $this->assertFalse( $tree->nameTaken( 'posters' , null , 'Pine' ) , 'Pine lies under Decks, not at the root' ) ;
        $this->assertFalse( $tree->nameTaken( 'posters' , '100' , 'Pine' , '101' ) , 'the folder renamed is left out' ) ;
        $this->assertFalse( $tree->nameTaken( 'invoices' , null , 'Fences' ) , 'another catalogue' ) ;
    }

    public function testAFolderWithAFolderIsNotEmpty() :void
    {
        $this->assertFalse( $this->tree()->isEmpty( '101' ) ) ;
        $this->assertTrue( $this->tree()->isEmpty( '102' ) ) ;
    }

    public function testAFolderWithAMediaIsNotEmptyButAMediaOfTheTrashDoesNotCount() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , Schema::IS_PART_OF => '103' , 'trashed' => '2027-01-12T09:30:00.000Z' ] ;

        $this->assertTrue( $this->tree()->isEmpty( '103' ) ) ;

        $this->records->records[] = [ Schema::_KEY => '2' , Schema::IS_PART_OF => '103' ] ;

        $this->assertFalse( $this->tree()->isEmpty( '103' ) ) ;
    }

    public function testEmptinessNeedsTheModelOfTheMedia() :void
    {
        $this->expectException( LogicException::class ) ;

        new MediaFolders( $this->folders )->isEmpty( '103' ) ;
    }
}
