<?php

namespace tests\oihana\api\commands\tests\traits;

use RuntimeException;
use Throwable;

use PHPUnit\Framework\TestCase;

use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Input\ArrayInput;

use oihana\api\commands\tests\traits\ArangoTestFixturesTrait;

/**
 * Covers the seeding and sweeping of throwaway ArangoDB fixtures.
 *
 * The trait is exercised through a host that records what it was asked to run
 * instead of reaching a store, so the queries and their bind variables are read
 * directly — which is the only way to assert the thing that matters here : the
 * prefix and its length are **bound**, never written into the query.
 *
 * @package tests\oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
final class ArangoTestFixturesTraitTest extends TestCase
{
    private function host( mixed $answer = [ '42' ] , ?Throwable $throws = null ) :object
    {
        return new class( $answer , $throws )
        {
            use ArangoTestFixturesTrait ;

            /** @var array<int, array{query: string, binds: array<string, mixed>}> */
            public array $ran = [] ;

            public function __construct( private mixed $answer , private ?Throwable $throws ) {}

            /**
             * @param array<string, mixed> $bindVars
             * @return array<array-key, mixed>
             */
            public function getDocuments( string $query , array $bindVars = [] , array $options = [] , bool $raw = false ) :array
            {
                $this->ran[] = [ 'query' => $query , 'binds' => $bindVars ] ;

                if( $this->throws !== null )
                {
                    throw $this->throws ;
                }

                return is_array( $this->answer ) ? $this->answer : [] ;
            }

            public function seed( ?string $collection , array $document ) :?string
            {
                return $this->insertTestDocument( $collection , $document ) ;
            }

            public function seedBool( ?string $collection , array $document ) :bool
            {
                return $this->seedTestDocument( $collection , $document ) ;
            }

            public function remove( ?string $collection , string $prefix , string $field = 'id' ) :void
            {
                $this->removeTestPrefixed( $collection , $prefix , $field ) ;
            }

            public function sweep( SymfonyStyle $io , ?string $collection , string $prefix , string $field = 'id' ) :bool
            {
                return $this->sweepTestPrefixed( $io , $collection , $prefix , $field ) ;
            }

            public function sweepEdges( SymfonyStyle $io , ?string $collection ) :bool
            {
                return $this->sweepDanglingEdges( $io , $collection ) ;
            }
        } ;
    }

    private function style( BufferedOutput $output ) :SymfonyStyle
    {
        return new SymfonyStyle( new ArrayInput( [] ) , $output ) ;
    }

    // ===================================================================== seeding

    public function testSeedingAnswersTheKeyOfTheRow() :void
    {
        $host = $this->host( [ '900000000001' ] ) ;

        $this->assertSame( '900000000001' , $host->seed( 'people' , [ 'id' => '__test_a' ] ) ) ;
    }

    public function testSeedingPassesTheDocumentAndTheCollectionAsBinds() :void
    {
        $host     = $this->host() ;
        $document = [ 'id' => '__test_a' , 'name' => 'Nemo' ] ;

        $host->seed( 'people' , $document ) ;

        $this->assertCount( 1 , $host->ran ) ;
        $this->assertSame( 'people'  , $host->ran[ 0 ][ 'binds' ][ '@collection' ] ) ;
        $this->assertSame( $document , $host->ran[ 0 ][ 'binds' ][ 'doc' ] ) ;
    }

    public function testSeedingAsksForTheKeyBack() :void
    {
        $host = $this->host() ;

        $host->seed( 'people' , [] ) ;

        // Without `RETURN NEW._key` the insert answers nothing and the key could
        // never be read — the one thing that separates this from a bare INSERT.
        $this->assertStringContainsString( 'RETURN NEW._key' , $host->ran[ 0 ][ 'query' ] ) ;
    }

    public function testSeedingRunsNothingWithoutACollection() :void
    {
        $host = $this->host() ;

        $this->assertNull( $host->seed( null , [ 'id' => '__test_a' ] ) ) ;
        $this->assertSame( [] , $host->ran ) ;
    }

    public function testSeedingSwallowsAFailureOnPurpose() :void
    {
        // A command re-run before its sweep ran meets a key already taken. That
        // is an expected outcome of the fixture dance, and the caller asserts on
        // the answer rather than losing the run.
        $host = $this->host( [] , new RuntimeException( 'unique constraint violated' ) ) ;

        $this->assertNull( $host->seed( 'people' , [ 'id' => '__test_a' ] ) ) ;
    }

    public function testSeedingAnswersNothingWhenTheRowIsNotAKey() :void
    {
        $this->assertNull( $this->host( [] )->seed( 'people' , [] ) ) ;
        $this->assertNull( $this->host( [ 42 ] )->seed( 'people' , [] ) ) ;
        $this->assertNull( $this->host( 'not a list' )->seed( 'people' , [] ) ) ;
    }

    public function testTheBooleanSeedSaysWhetherTheRowLanded() :void
    {
        $this->assertTrue ( $this->host( [ '900000000001' ] )->seedBool( 'people' , [] ) ) ;
        $this->assertFalse( $this->host( [] )->seedBool( 'people' , [] ) ) ;
        $this->assertFalse( $this->host()->seedBool( null , [] ) ) ;
    }

    public function testTheBooleanSeedIsNotTheTruthinessOfTheKey() :void
    {
        // 🚨 `'0'` is false in PHP. A chain of seeds reading the key's truthiness
        // would call a landed row a failure, and the command would report a red
        // on a fixture that is perfectly there.
        $this->assertTrue( $this->host( [ '0' ] )->seedBool( 'people' , [] ) ) ;
    }

    // ===================================================================== sweeping

    public function testSweepingBindsThePrefixAndItsLength() :void
    {
        $host = $this->host() ;

        $host->remove( 'people' , '__test_apt_' ) ;

        $binds = $host->ran[ 0 ][ 'binds' ] ;

        $this->assertSame( '__test_apt_' , $binds[ 'prefix' ] ) ;
        $this->assertSame( 11            , $binds[ 'length' ] ) ;
    }

    public function testTheQueryCarriesNeitherThePrefixNorItsLength() :void
    {
        // 🚨 The defect this trait closes : nine hand-written sweeps had
        // `LEFT( d.id, 7 ) == "__test_"` frozen in the AQL, so a command that
        // changed its prefix kept sweeping the former one, in silence.
        $host = $this->host() ;

        $host->remove( 'people' , '__test_apt_' ) ;

        $query = $host->ran[ 0 ][ 'query' ] ;

        $this->assertStringNotContainsString( '__test_' , $query ) ;
        $this->assertDoesNotMatchRegularExpression( '/LEFT\(\s*d\.\w+\s*,\s*\d+\s*\)/' , $query ) ;
    }

    public function testSweepingNamesTheFieldItMatchesOn() :void
    {
        $host = $this->host() ;

        $host->remove( 'appointment_has_type' , 'appointments/__test_' , '_from' ) ;

        $this->assertStringContainsString( 'd._from' , $host->ran[ 0 ][ 'query' ] ) ;
    }

    public function testSweepingRunsNothingWithoutACollection() :void
    {
        $host = $this->host() ;

        $host->remove( null , '__test_' ) ;

        $this->assertSame( [] , $host->ran ) ;
    }

    public function testAnEmptyPrefixSweepsNothingAtAll() :void
    {
        // 🚨 The guard the whole method hangs on. `LEFT( d.id , 0 )` answers `''`,
        // which equals an empty prefix for EVERY row : the sweep would empty the
        // collection — real data included — and report a clean run. Freezing the
        // prefix in the query made the case unreachable ; passing it as an
        // argument is what opens it.
        $host = $this->host() ;

        $host->remove( 'people' , '' ) ;

        $this->assertSame( [] , $host->ran ) ;
    }

    public function testSweepingLetsAFailureRise() :void
    {
        $host = $this->host( [] , new RuntimeException( 'collection not found' ) ) ;

        $this->expectException( RuntimeException::class ) ;

        $host->remove( 'people' , '__test_' ) ;
    }

    // =================================================== sweeping, reported

    public function testTheReportingSweepSaysSoAndCarriesOn() :void
    {
        $host   = $this->host( [] , new RuntimeException( 'collection not found' ) ) ;
        $output = new BufferedOutput() ;

        $this->assertFalse( $host->sweep( $this->style( $output ) , 'people' , '__test_' ) ) ;
        $this->assertStringContainsString( 'collection not found' , $output->fetch() ) ;
    }

    public function testTheReportingSweepAnswersTrueWhenItRan() :void
    {
        $host = $this->host() ;

        $this->assertTrue( $host->sweep( $this->style( new BufferedOutput() ) , 'people' , '__test_' ) ) ;
        $this->assertCount( 1 , $host->ran ) ;
    }

    public function testTheReportingSweepAlsoRefusesAnEmptyPrefix() :void
    {
        $host = $this->host() ;

        $this->assertTrue( $host->sweep( $this->style( new BufferedOutput() ) , 'people' , '' ) ) ;
        $this->assertSame( [] , $host->ran ) ;
    }

    // =================================================== dangling edges

    public function testTheDanglingSweepRemovesOnlyTheEdgesWithAMissingEnd() :void
    {
        $host = $this->host() ;

        $this->assertTrue( $host->sweepEdges( $this->style( new BufferedOutput() ) , 'document_has_publisher' ) ) ;
        $this->assertCount( 1 , $host->ran ) ;
        $this->assertSame( [ '@collection' => 'document_has_publisher' ] , $host->ran[ 0 ][ 'binds' ] ) ;
        $this->assertStringContainsString( 'DOCUMENT( e._from ) == null OR DOCUMENT( e._to ) == null' , $host->ran[ 0 ][ 'query' ] ) ;
        $this->assertStringContainsString( 'REMOVE e IN @@collection' , $host->ran[ 0 ][ 'query' ] ) ;
    }

    public function testTheDanglingSweepRunsNothingWithoutACollection() :void
    {
        $host = $this->host() ;

        $this->assertTrue( $host->sweepEdges( $this->style( new BufferedOutput() ) , null ) ) ;
        $this->assertSame( [] , $host->ran ) ;
    }

    public function testTheDanglingSweepSaysSoAndCarriesOn() :void
    {
        $host   = $this->host( [] , new RuntimeException( 'collection not found' ) ) ;
        $output = new BufferedOutput() ;

        $this->assertFalse( $host->sweepEdges( $this->style( $output ) , 'document_has_publisher' ) ) ;
        $this->assertStringContainsString( 'collection not found' , $output->fetch() ) ;
    }
}
