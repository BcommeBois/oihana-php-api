<?php

namespace tests\oihana\api\medias ;

use Closure ;
use LogicException ;
use stdClass ;

use oihana\api\medias\MediaFolders ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareObject ;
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

    public function testAFolderIsFoundByTheNamesThatLeadToIt() :void
    {
        $tree = $this->tree() ;

        $this->assertSame( '100' , $tree->childOf( 'posters'  , null  , 'Decks' ) ) ;
        $this->assertSame( '101' , $tree->childOf( 'posters'  , '100' , ' PINE ' ) , 'as a name taken : case and edge spaces ignored' ) ;
        $this->assertSame( '104' , $tree->childOf( 'invoices' , null  , 'Pine' ) , 'the one of this catalogue' ) ;
        $this->assertNull( $tree->childOf( 'posters' , null  , 'Pine'  ) , 'it lies lower' ) ;
        $this->assertNull( $tree->childOf( 'posters' , '103' , 'Decks' ) ) ;
    }

    public function testAFolderIsMadeWithItsPathAndWhoMakesIt() :void
    {
        $folder = $this->tree()->make( [ Schema::NAME => 'New' , MediaProp::CATALOGUE => 'posters' ] , '101' , '7' , '9' ) ;

        $this->assertIsObject( $folder ) ;
        $this->assertEquals
        (
            [
                Schema::_KEY         => '105' ,
                Schema::NAME         => 'New' ,
                Schema::AUTHOR       => '7' ,
                Schema::IS_PART_OF   => '101' ,
                MediaProp::ANCESTORS => [ '100' , '101' ] ,
                MediaProp::CATALOGUE => 'posters' ,
                MediaProp::SERVICE   => '9' ,
            ] ,
            $this->folders->folders[ 5 ] ,
            'no mark of a closed folder'
        ) ;
    }

    public function testAFolderMadeAtTheRootHasNoPathAndMayHaveNoAuthor() :void
    {
        $this->tree()->make( [ Schema::NAME => 'New' , MediaProp::CATALOGUE => 'posters' ] ) ;

        $folder = $this->folders->folders[ 5 ] ;

        $this->assertSame( [ [] , null , null , null ] , [ $folder[ MediaProp::ANCESTORS ] , $folder[ Schema::IS_PART_OF ] , $folder[ Schema::AUTHOR ] , $folder[ MediaProp::SERVICE ] ] ) ;
    }

    public function testAFolderMadeInAClosedOneLiesInIt() :void
    {
        $this->folders->folders[ 0 ][ MediaProp::CLOSED_IN ] = '100' ;
        $this->folders->folders[ 1 ][ MediaProp::CLOSED_IN ] = '100' ;

        $this->tree()->make( [ Schema::NAME => 'New' , MediaProp::CATALOGUE => 'posters' ] , '101' ) ;

        $this->assertSame( '100' , $this->folders->folders[ 5 ][ MediaProp::CLOSED_IN ] ?? null ) ;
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

    // ------------------------------------------------------------------ the closed folders

    /**
     * Closes a folder as the controller does, and marks what it holds.
     */
    private function close( string $key , ?string $from = null ) :void
    {
        $this->folders->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::CLOSED => true , MediaProp::CLOSED_IN => $key ] ] ) ;

        $folder = $this->folders->get( [ Arango::VALUE => $key ] ) ;
        $path   = array_filter( (array) ( $folder->ancestors ?? [] ) , is_string( ... ) ) ;

        $this->tree()->carry( $key , array_values( $path ) , $from , $key ) ;
    }

    public function testClosingAFolderMarksAllItHoldsTheTrashIncluded() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , MediaProp::ANCESTORS => [ '100' , '101' , '102' ] ] ;
        $this->records->records[] = [ Schema::_KEY => '2' , MediaProp::ANCESTORS => [ '100' , '101' ] , MediaProp::TRASHED => '2027-01-12T09:30:00.000Z' ] ;
        $this->records->records[] = [ Schema::_KEY => '3' , MediaProp::ANCESTORS => [ '100' ] ] ;

        $this->close( '101' ) ;

        $this->assertSame( '101' , $this->folders->folders[ 2 ][ MediaProp::CLOSED_IN ] ?? null ) ;
        $this->assertSame( [ '101' , '101' , null ] , array_map( static fn( array $record ) :mixed => $record[ MediaProp::CLOSED_IN ] ?? null , $this->records->records ) ) ;
        $this->assertSame( [ '100' , '101' , '102' ] , $this->records->records[ 0 ][ MediaProp::ANCESTORS ] , 'the path stays' ) ;

        $this->assertSame( '101' , $this->tree()->closedInOf( '102' ) ) ;
        $this->assertSame( '101' , $this->tree()->closedInOf( '101' ) ) ;
        $this->assertNull( $this->tree()->closedInOf( '100' ) ) ;
        $this->assertNull( $this->tree()->closedInOf( null ) ) ;
        $this->assertNull( $this->tree()->closedInOf( '999' ) ) ;
        $this->assertTrue( $this->tree()->isTrashing( '101' ) ) ;
        $this->assertFalse( $this->tree()->isTrashing( '102' ) ) ;
        $this->assertSame( [] , $this->tree()->misplaced() ) ;
    }

    public function testAClosedFolderInAClosedFolderKeepsItsOwnMark() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , MediaProp::ANCESTORS => [ '100' , '101' , '102' ] ] ;
        $this->records->records[] = [ Schema::_KEY => '2' , MediaProp::ANCESTORS => [ '100' , '101' ] ] ;

        $this->close( '102' ) ;

        [ $medias , $folders ] = $this->tree()->enclosed( '100' ) ;

        $this->assertSame( [ '2' ]   , array_column( $medias  , Schema::_KEY ) , 'the media of the folder already closed is left out' ) ;
        $this->assertSame( [ '101' ] , array_column( $folders , Schema::_KEY ) ) ;

        $this->close( '100' ) ;

        $this->assertSame( [ '102' , '100' ] , array_column( $this->records->records , MediaProp::CLOSED_IN ) ) ;
        $this->assertSame( [] , $this->tree()->misplaced() ) ;

        $this->folders->update( [ Arango::VALUE => '100' , Arango::DOC => [ MediaProp::CLOSED => false , MediaProp::CLOSED_IN => null ] ] ) ;
        $this->tree()->carry( '100' , [] , '100' , null ) ;

        $this->assertSame( '102' , $this->records->records[ 0 ][ MediaProp::CLOSED_IN ] , 'still closed' ) ;
        $this->assertNull( $this->records->records[ 1 ][ MediaProp::CLOSED_IN ] ) ;
        $this->assertSame( [] , $this->tree()->misplaced() ) ;
    }

    public function testAMarkThatIsNotTheNearestClosedFolderIsMisplaced() :void
    {
        $this->close( '101' ) ;

        $this->records->records[] = [ Schema::_KEY => '1' , MediaProp::ANCESTORS => [ '100' , '101' ] ] ;
        $this->records->records[] = [ Schema::_KEY => '2' , MediaProp::ANCESTORS => [ '103' ] , MediaProp::CLOSED_IN => '101' ] ;
        $this->records->records[] = [ Schema::_KEY => '3' , MediaProp::ANCESTORS => [ '100' , '101' ] , MediaProp::CLOSED_IN => '101' ] ;

        $this->folders->update( [ Arango::VALUE => '102' , Arango::DOC => [ MediaProp::CLOSED_IN => null ] ] ) ;

        $keys = array_column( $this->tree()->misplaced() , Schema::_KEY ) ;
        sort( $keys ) ;

        $this->assertSame( [ '1' , '2' , '102' ] , $keys , 'one read by all, one hidden for nothing, a folder without its mark' ) ;
    }

    public function testAMediaWrittenWhileItsFolderWasClosedIsSettled() :void
    {
        $this->close( '101' ) ;

        $this->records->records[] = [ Schema::_KEY => '1' , MediaProp::ANCESTORS => [ '100' , '101' ] ] ;

        $this->assertSame( '101' , $this->tree()->settle( MediaShareObject::MEDIA , '1' , '101' , null ) ) ;
        $this->assertSame( '101' , $this->records->records[ 0 ][ MediaProp::CLOSED_IN ] ?? null ) ;

        $count = count( $this->records->manies ) ;

        $this->tree()->settle( MediaShareObject::MEDIA , '1' , '101' , '101' ) ;

        $this->assertCount( $count , $this->records->manies , 'already right : nothing is written' ) ;
    }

    public function testClosingNeedsATransaction() :void
    {
        $ran  = 0 ;
        $tree = new MediaFolders( $this->folders , $this->records , static function( callable $work ) use ( &$ran ) :mixed { $ran++ ; return $work() ; } ) ;

        $this->assertSame( 'done' , $tree->atomic( static fn() :string => 'done' , true ) ) ;
        $this->assertSame( 1 , $ran ) ;
        $this->assertSame( 'done' , $this->tree()->atomic( static fn() :string => 'done' ) , 'any other write goes without' ) ;

        $this->expectException( LogicException::class ) ;

        $this->tree()->atomic( static fn() :string => 'done' , true ) ;
    }

    // ------------------------------------------------------------------ the closed folders, from outside

    public function testTheClosedFoldersAndWhatTheyHoldAreRead() :void
    {
        $this->assertSame( [] , $this->tree()->closed() ) ;

        $this->folders->folders[ 1 ][ MediaProp::CLOSED_IN ] = '101' ;
        $this->folders->folders[ 2 ][ MediaProp::CLOSED_IN ] = '101' ;

        $this->assertSame( [ '101' , '102' ] , array_column( $this->tree()->closed() , Schema::_KEY ) ) ;
    }

    public function testAClosedFolderIsWeighedOutOfTheTrash() :void
    {
        $this->records->records =
        [
            [ Schema::_KEY => '1' , MediaProp::CLOSED_IN => '101' , Schema::CONTENT_SIZE => 100 ] ,
            [ Schema::_KEY => '2' , MediaProp::CLOSED_IN => '101' , Schema::CONTENT_SIZE => 50 ] ,
            [ Schema::_KEY => '3' , MediaProp::CLOSED_IN => '101' , Schema::CONTENT_SIZE => 7 , MediaProp::TRASHED => '2027-01-12T09:30:00.000Z' ] ,
            [ Schema::_KEY => '4' , Schema::CONTENT_SIZE => 9 ] ,
        ] ;

        $this->assertSame( [ 101 => [ 'bytes' => 150 , 'medias' => 2 , 'trash' => 1 ] ] , $this->tree()->weigh() ) ;
    }

    public function testAClosedFolderIsSweptIntoTheTrashAsOne() :void
    {
        $this->records->records =
        [
            [ Schema::_KEY => '1' , MediaProp::CLOSED_IN => '101' ] ,
            [ Schema::_KEY => '2' , MediaProp::CLOSED_IN => '102' ] ,
            [ Schema::_KEY => '3' , MediaProp::CLOSED_IN => '101' , MediaProp::TRASHED => 'before' ] ,
            [ Schema::_KEY => '4' ] ,
        ] ;

        $transactions = 0 ;

        $tree = new MediaFolders( $this->folders , $this->records , static function( Closure $work ) use ( &$transactions ) :mixed { $transactions++ ; return $work() ; } ) ;

        $this->assertSame( 1 , $tree->sweep( '101' , [ MediaProp::TRASHED => 'now' ] ) ) ;
        $this->assertSame( 1 , $transactions ) ;
        $this->assertSame( [ 'now' , null , 'before' , null ] , array_map( static fn( array $record ) :mixed => $record[ MediaProp::TRASHED ] ?? null , $this->records->records ) ) ;
        $this->assertSame( 0 , $tree->sweep( '101' , [ MediaProp::TRASHED => 'later' ] ) , 'nothing left' ) ;
    }

    public function testSweepingNeedsATransaction() :void
    {
        $this->expectException( LogicException::class ) ;

        $this->tree()->sweep( '101' , [] ) ;
    }

    public function testWeighingNeedsTheModelOfTheMedia() :void
    {
        $this->expectException( LogicException::class ) ;

        new MediaFolders( $this->folders )->weigh() ;
    }
}
