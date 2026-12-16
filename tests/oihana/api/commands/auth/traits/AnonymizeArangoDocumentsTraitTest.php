<?php

namespace tests\oihana\api\commands\auth\traits;

use stdClass;

use oihana\api\commands\auth\traits\AnonymizeArangoDocumentsTrait;
use oihana\arango\models\Documents;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

/**
 * Locks the walk of {@see AnonymizeArangoDocumentsTrait::anonymizeArangoDocuments()}.
 *
 * The trait had **no test at all** before this file : it was covered only through the two
 * commands consuming it, and both need a live ArangoDB. So nothing said what the walk
 * reads, what it writes, or when it stops — and what it reads and when it stops is exactly
 * what the slice walk introduces.
 *
 * The model is a stub whose `getDocuments()` records every query and answers canned slices,
 * which is enough because the trait builds its own AQL : the read and the write are both
 * visible as strings and as bind variables.
 *
 * @package tests\oihana\api\commands\auth\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( AnonymizeArangoDocumentsTrait::class )]
final class AnonymizeArangoDocumentsTraitTest extends TestCase
{
    /**
     * Every read query the walk sent, in order.
     * @var array<int, array{ query: string , binds: array<string, mixed> , raw: bool }>
     */
    private array $reads = [] ;

    /**
     * Every write query the walk sent, in order.
     * @var array<int, array{ query: string , binds: array<string, mixed> }>
     */
    private array $writes = [] ;

    protected function setUp() :void
    {
        $this->reads  = [] ;
        $this->writes = [] ;
    }

    // -------------------------------------------------------------------
    // Counting, and the dry run
    // -------------------------------------------------------------------

    public function testNoEligibleDocumentReadsNothingAndWritesNothing() :void
    {
        $written = $this->walk( $this->model( 0 , [] ) ) ;

        $this->assertSame( 0  , $written       ) ;
        $this->assertSame( [] , $this->reads   ) ;
        $this->assertSame( [] , $this->writes  ) ;
    }

    public function testADryRunAnswersTheTallyAndTouchesNothing() :void
    {
        $written = $this->walk( $this->model( 7 , [ $this->rows( 7 ) ] ) , dryRun: true ) ;

        $this->assertSame( 7  , $written      , 'A dry run answers how many documents are eligible.' ) ;
        $this->assertSame( [] , $this->reads  , 'A dry run reads no document past the tally.' ) ;
        $this->assertSame( [] , $this->writes ) ;
    }

    // -------------------------------------------------------------------
    // What the read asks for
    // -------------------------------------------------------------------

    public function testTheReadIsCappedToTheSliceSize() :void
    {
        $this->walk( $this->model( 2 , [ $this->rows( 2 ) ] ) , sliceSize: 25 ) ;

        $this->assertStringContainsString( 'LIMIT' , $this->reads[ 0 ][ 'query' ] ) ;
        $this->assertContains( 25 , array_values( $this->reads[ 0 ][ 'binds' ] ) , 'The slice size must be bound as the LIMIT of the read.' ) ;
    }

    public function testASliceSizeOfZeroIsRaisedToOneInsteadOfReadingEverything() :void
    {
        // A 0 would ask the store for `LIMIT 0` : nothing read, nothing written, and a
        // command reporting success having anonymized nothing.
        $this->walk( $this->model( 1 , [ $this->rows( 1 ) ] ) , sliceSize: 0 ) ;

        $this->assertContains( 1 , array_values( $this->reads[ 0 ][ 'binds' ] ) , 'A slice size of 0 must be raised to 1, never bound as it stands.' ) ;
        $this->assertNotContains( 0 , array_values( $this->reads[ 0 ][ 'binds' ] ) ) ;
    }

    public function testTheReadCarriesTheCallerConditionsAndBinds() :void
    {
        $this->walk
        (
            $this->model( 1 , [ $this->rows( 1 ) ] ) ,
            conditions : [ 'doc.userAgent != null' , 'doc.active == false' ] ,
            binds      : [ 'days' => 30 ] ,
        ) ;

        $query = $this->reads[ 0 ][ 'query' ] ;

        $this->assertStringContainsString( 'FILTER'                , $query ) ;
        $this->assertStringContainsString( 'doc.userAgent != null' , $query ) ;
        $this->assertStringContainsString( 'doc.active == false'   , $query ) ;
        $this->assertSame( 30 , $this->reads[ 0 ][ 'binds' ][ 'days' ] ?? null , "The caller's own binds must reach the read." ) ;
    }

    public function testTheReadIsRawAndUnsorted() :void
    {
        // Raw : the transformers read plain attributes (`ip`, `identifier`, `_key`), and
        // neither model declares an alter. Unsorted : the order is irrelevant to a walk whose
        // filter sheds what it writes, and a SORT would be paid again on every pass.
        $this->walk( $this->model( 1 , [ $this->rows( 1 ) ] ) ) ;

        $this->assertTrue( $this->reads[ 0 ][ 'raw' ] , 'The slice is read raw — no schema, no alter.' ) ;
        $this->assertStringNotContainsString( 'SORT' , $this->reads[ 0 ][ 'query' ] ) ;
    }

    // -------------------------------------------------------------------
    // What the write sends
    // -------------------------------------------------------------------

    public function testOneSliceIsWrittenInOneQuery() :void
    {
        $this->walk( $this->model( 4 , [ $this->rows( 4 ) ] ) , sliceSize: 10 ) ;

        $this->assertCount( 1 , $this->writes , 'A slice must cost one write query, not one per document.' ) ;
        $this->assertCount( 4 , $this->patchesOf( $this->writes[ 0 ][ 'binds' ] ) ) ;
    }

    public function testThePatchCarriesTheKeyAndTheTransformedDocument() :void
    {
        $this->walk
        (
            $this->model( 1 , [ [ $this->row( 'abc' ) ] ] ) ,
            transformer : fn( object $row ) :array => [ 'ip' => '10.0.0.0' ] ,
        ) ;

        $patches = $this->patchesOf( $this->writes[ 0 ][ 'binds' ] ) ;

        // An ArangoDB `UPDATE <document>` reads the `_key` of its payload to know which row
        // it addresses, so the patch is the transformer's answer plus that key.
        $this->assertSame( 'abc'      , $patches[ 0 ][ Schema::_KEY ] ?? null ) ;
        $this->assertSame( '10.0.0.0' , $patches[ 0 ][ 'ip' ]         ?? null ) ;
    }

    public function testAnExplicitNullReachesTheStore() :void
    {
        // The whole point of the anonymisation : `userAgent` must become null rather than be
        // left alone. A null is kept by the write only because the query says so.
        $this->walk
        (
            $this->model( 1 , [ [ $this->row( 'abc' ) ] ] ) ,
            transformer : fn( object $row ) :array => [ 'userAgent' => null ] ,
        ) ;

        $patches = $this->patchesOf( $this->writes[ 0 ][ 'binds' ] ) ;

        $this->assertArrayHasKey( 'userAgent' , $patches[ 0 ] ) ;
        $this->assertNull( $patches[ 0 ][ 'userAgent' ] ) ;
        $this->assertStringContainsString( '"keepNull":true' , $this->writes[ 0 ][ 'query' ] , 'The write must state that it keeps the nulls the transformer produced.' ) ;
    }

    public function testAnEmptiedObjectReplacesTheStoredOneRatherThanMergingIntoIt() :void
    {
        // ArangoDB merges objects by default, and an empty object names no key : a
        // `metadata => {}` would leave every key already in place, so the intention « empty
        // the metadata » would be refused in silence.
        $this->walk
        (
            $this->model( 1 , [ [ $this->row( 'abc' ) ] ] ) ,
            transformer : fn( object $row ) :array => [ 'metadata' => (object) [] ] ,
        ) ;

        $patches = $this->patchesOf( $this->writes[ 0 ][ 'binds' ] ) ;

        $this->assertEquals( (object) [] , $patches[ 0 ][ 'metadata' ] ?? null ) ;
        $this->assertStringContainsString( '"mergeObjects":false' , $this->writes[ 0 ][ 'query' ] , 'An object the patch carries must replace the stored one, never be merged into it.' ) ;
    }

    // -------------------------------------------------------------------
    // When the walk stops
    // -------------------------------------------------------------------

    public function testAShortSliceEndsTheWalk() :void
    {
        // Three rows answered for a slice of ten : there is nothing left to read.
        $written = $this->walk( $this->model( 3 , [ $this->rows( 3 ) ] ) , sliceSize: 10 ) ;

        $this->assertSame( 3 , $written ) ;
        $this->assertCount( 1 , $this->reads , 'A pass shorter than its slice is the last one.' ) ;
    }

    public function testAFullSliceAsksForTheNextOne() :void
    {
        $written = $this->walk
        (
            $this->model( 5 , [ $this->rows( 2 ) , $this->rows( 2 ) , $this->rows( 1 ) ] ) ,
            sliceSize: 2 ,
        ) ;

        $this->assertSame( 5 , $written ) ;
        $this->assertCount( 3 , $this->reads  ) ;
        $this->assertCount( 3 , $this->writes ) ;
    }

    public function testAPassThatWritesNothingBreaksTheWalk() :void
    {
        // 🚨 The slices advance only because the transformer sheds the row out of the filter.
        // A row read without being written would come back for ever : an endless loop on a
        // command that writes in production is worse than the memory ceiling it removes.
        $stuck   = [ $this->row( 'a' ) , $this->row( 'b' ) ] ;
        $written = $this->walk
        (
            $this->model( 2 , [ $stuck , $stuck , $stuck , $stuck ] ) ,
            transformer : fn( object $row ) :array => [] ,
            sliceSize   : 2 ,
        ) ;

        $this->assertSame( 0 , $written ) ;
        $this->assertCount( 1 , $this->reads  , 'A pass that wrote nothing must end the walk.' ) ;
        $this->assertSame ( [] , $this->writes ) ;
    }

    public function testADocumentWithoutKeyIsSkipped() :void
    {
        $rows = [ $this->row( 'a' ) , new stdClass() , $this->row( 'b' ) ] ;

        $written = $this->walk( $this->model( 3 , [ $rows ] ) , sliceSize: 10 ) ;

        $this->assertSame( 2 , $written ) ;
        $this->assertCount( 2 , $this->patchesOf( $this->writes[ 0 ][ 'binds' ] ) ) ;
    }

    public function testItAnswersWhatWasWrittenRatherThanWhatWasCounted() :void
    {
        // The tally is taken before the first write ; a document skipped on the way must not
        // be reported as anonymized.
        $written = $this->walk( $this->model( 9 , [ [ $this->row( 'a' ) , new stdClass() ] ] ) , sliceSize: 10 ) ;

        $this->assertSame( 1 , $written , 'The answer is what the store confirmed, not the opening tally.' ) ;
    }

    // -------------------------------------------------------------------
    // Harness
    // -------------------------------------------------------------------

    /**
     * Runs the walk on a consumer of the trait.
     *
     * @param Documents                $model
     * @param array<int, string>       $conditions
     * @param array<string, mixed>     $binds
     * @param callable|null            $transformer
     * @param bool                     $dryRun
     * @param int|null                 $sliceSize
     *
     * @return int
     */
    private function walk
    (
        Documents $model ,
        array     $conditions  = [ 'doc.userAgent != null' ] ,
        array     $binds       = [] ,
        ?callable $transformer = null ,
        bool      $dryRun      = false ,
        ?int      $sliceSize   = null ,
    )
    :int
    {
        $consumer = new class
        {
            use AnonymizeArangoDocumentsTrait ;

            /**
             * @param array<int, string>   $conditions
             * @param array<string, mixed> $binds
             */
            public function walk( Documents $model , array $conditions , array $binds , callable $transformer , bool $dryRun , ?int $sliceSize ) :int
            {
                return $this->anonymizeArangoDocuments( $model , $conditions , $binds , $transformer , $dryRun , $sliceSize ) ;
            }
        } ;

        return $consumer->walk
        (
            $model ,
            $conditions ,
            $binds ,
            $transformer ?? fn( object $row ) :array => [ 'userAgent' => null ] ,
            $dryRun ,
            $sliceSize ,
        ) ;
    }

    /**
     * A model stub answering a tally and a canned list of slices, recording every query.
     *
     * @param int                            $count  What `count()` answers.
     * @param array<int, array<int, object>> $slices The successive answers of the read, in order.
     *
     * @return Documents
     */
    private function model( int $count , array $slices ) :Documents
    {
        $model = $this->createStub( Documents::class ) ;

        $model->collection = 'sessions' ;

        $model->method( 'count' )->willReturn( $count ) ;

        $model->method( 'getDocuments' )->willReturnCallback
        (
            function( string $query , array $binds = [] , array $options = [] , bool $raw = false ) use ( &$slices ) :array
            {
                if ( str_contains( $query , 'UPDATE' ) )
                {
                    $this->writes[] = [ 'query' => $query , 'binds' => $binds ] ;

                    // The real query answers `RETURN NEW._key`, one entry per written row.
                    return array_map
                    (
                        static fn( array $patch ) :string => (string) ( $patch[ Schema::_KEY ] ?? '' ) ,
                        $this->patchesOf( $binds ) ,
                    ) ;
                }

                $this->reads[] = [ 'query' => $query , 'binds' => $binds , 'raw' => $raw ] ;

                return array_shift( $slices ) ?? [] ;
            }
        ) ;

        return $model ;
    }

    /**
     * The patches the write bound, found without naming the bind.
     *
     * @param array<string, mixed> $binds
     *
     * @return array<int, array<string, mixed>>
     */
    private function patchesOf( array $binds ) :array
    {
        foreach ( $binds as $value )
        {
            if ( is_array( $value ) && array_is_list( $value ) && $value !== [] )
            {
                /** @var array<int, array<string, mixed>> $value */
                return $value ;
            }
        }

        return [] ;
    }

    /**
     * A raw document carrying a key, as the store answers it.
     */
    private function row( string $key ) :stdClass
    {
        $row             = new stdClass() ;
        $row->_key       = $key ;
        $row->ip         = '203.0.113.4' ;
        $row->identifier = 'user@example.com' ;
        $row->userAgent  = 'Fictional/1.0' ;
        return $row ;
    }

    /**
     * @return array<int, stdClass>
     */
    private function rows( int $howMany ) :array
    {
        return array_map( fn( int $index ) :stdClass => $this->row( 'k' . $index ) , range( 1 , $howMany ) ) ;
    }
}
