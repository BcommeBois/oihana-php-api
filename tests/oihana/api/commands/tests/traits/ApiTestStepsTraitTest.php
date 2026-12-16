<?php

namespace tests\oihana\api\commands\tests\traits;

use LogicException;
use RuntimeException;

use PHPUnit\Framework\TestCase;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

use oihana\api\commands\tests\traits\ApiTestStepsTrait;

/**
 * Choosing which steps of a live test command to run.
 *
 * 🚨 **A `--step` nobody can read stops the run, it never falls back on « all ».**
 * On a command that seeds and sweeps, « everything » is not a safe reading of « I
 * asked for one step » — so a typo in a range answers nothing rather than the whole
 * series.
 *
 * 🚨 **A step that raises stops the series, and the report names what was left.**
 * Eleven commands wrapped the whole loop in one `try` : an exception on step 3 of 13
 * swallowed steps 4 to 13 while the tally still read « 24 passed, 1 failed ».
 *
 * 🚨 **A run that played nothing is not a success**, and a step the dispatch table
 * does not name raises instead of being skipped in silence.
 *
 * @package tests\oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
final class ApiTestStepsTraitTest extends TestCase
{
    private function host() :object
    {
        return new class
        {
            use ApiTestStepsTrait ;

            /** @var array<int, array{0: string, 1: string|null, 2: int, 3: string, 4: mixed}> */
            public array $declared = [] ;

            public function addOption( string $name , ?string $shortcut = null , ?int $mode = null , string $description = '' , mixed $default = null ) :void
            {
                $this->declared[] = [ $name , $shortcut , (int) $mode , $description , $default ] ;
            }

            /**
             * 🚨 A trait constant cannot be read on the trait — « Cannot access trait
             * constant … directly ». It is reachable only through a composing class,
             * which is exactly what this host is for.
             */
            public function optionName() :string
            {
                return self::OPTION_STEP ;
            }

            public function declareIt( int $maxStep , ?string $help = null ) :void
            {
                $this->configureStepOption( $maxStep , $help ) ;
            }

            /**
             * @return int[]|null
             */
            public function resolve( ArrayInput $input , SymfonyStyle $io , int $maxStep ) :?array
            {
                return $this->resolveRequestedSteps( $input , $io , $maxStep ) ;
            }

            /**
             * @param int[] $steps
             *
             * @return array{0: int, 1: int}
             */
            public function run( SymfonyStyle $io , array $steps , callable $runStep , int $passed = 0 , int $errors = 0 ) :array
            {
                return $this->runRequestedSteps( $io , $steps , $runStep , $passed , $errors ) ;
            }

            public function ran() :int
            {
                return $this->stepsRan ;
            }

            public function report( SymfonyStyle $io , int $asked , string $hint = '' ) :?string
            {
                return $this->reportStepsRun( $io , $asked , $hint ) ;
            }

            public function refuse( int $step ) :never
            {
                $this->refuseStepWithoutABranch( $step ) ;
            }
        } ;
    }

    private function input( ?string $step ) :ArrayInput
    {
        $name = $this->host()->optionName() ;

        $definition = new InputDefinition
        ([
            new InputOption( $name , 's' , InputOption::VALUE_OPTIONAL , '' , 'all' ) ,
        ]) ;

        return new ArrayInput( $step === null ? [] : [ '--' . $name => $step ] , $definition ) ;
    }

    private function style( BufferedOutput $output ) :SymfonyStyle
    {
        return new SymfonyStyle( new ArrayInput( [] ) , $output ) ;
    }

    // ============================================================== the option

    public function testTheHelpNamesTheSeriesItNarrows() :void
    {
        // 🔑 Four of the fourteen commands advertised ranges their own series did
        // not reach. Built from the ceiling, the help cannot lie.
        $host = $this->host() ;

        $host->declareIt( 13 ) ;

        $this->assertStringContainsString( '13' , $host->declared[ 0 ][ 3 ] ) ;
    }

    public function testACommandMayStillSayItItsOwnWay() :void
    {
        $host = $this->host() ;

        $host->declareIt( 8 , '1-5 watch the provider ; 6-8 read this API.' ) ;

        $this->assertSame( '1-5 watch the provider ; 6-8 read this API.' , $host->declared[ 0 ][ 3 ] ) ;
    }

    public function testTheOptionKeepsItsNameAndItsDefault() :void
    {
        $host = $this->host() ;

        $host->declareIt( 5 ) ;

        [ $name , $shortcut , , , $default ] = $host->declared[ 0 ] ;

        $this->assertSame( 'step' , $name ) ;
        $this->assertSame( 's'    , $shortcut ) ;
        $this->assertSame( 'all'  , $default ) ;
    }

    // ============================================================= the reading

    public function testTheWholeSeriesIsRunByDefault() :void
    {
        $steps = $this->host()->resolve( $this->input( null ) , $this->style( new BufferedOutput() ) , 4 ) ;

        $this->assertSame( [ 1 , 2 , 3 , 4 ] , $steps ) ;
    }

    public function testOneStepIsOneStep() :void
    {
        $this->assertSame( [ 2 ] , $this->host()->resolve( $this->input( '2' ) , $this->style( new BufferedOutput() ) , 8 ) ) ;
    }

    public function testARangeIsRead() :void
    {
        $this->assertSame( [ 6 , 7 , 8 ] , $this->host()->resolve( $this->input( '6-8' ) , $this->style( new BufferedOutput() ) , 8 ) ) ;
    }

    public function testAListIsRead() :void
    {
        $this->assertSame( [ 1 , 3 , 5 ] , $this->host()->resolve( $this->input( '1,3,5' ) , $this->style( new BufferedOutput() ) , 8 ) ) ;
    }

    public function testTheRunSaysWhatItWillRun() :void
    {
        $output = new BufferedOutput() ;

        $this->host()->resolve( $this->input( '1,3' ) , $this->style( $output ) , 8 ) ;

        $this->assertStringContainsString( '1,3' , $output->fetch() ) ;
    }

    /**
     * 🚨 The reason this answers `null` rather than « all ».
     */
    public function testAnUnreadableValueStopsTheRunInsteadOfRunningEverything() :void
    {
        $output = new BufferedOutput() ;

        $steps = $this->host()->resolve( $this->input( 'deux-a-quatre' ) , $this->style( $output ) , 8 ) ;

        $this->assertNull( $steps ) ;
        $this->assertStringContainsString( 'Invalid --step' , $output->fetch() ) ;
    }

    public function testAnUnreadableValueIsNotAnnouncedAsASeries() :void
    {
        $output = new BufferedOutput() ;

        $this->host()->resolve( $this->input( '1,,3' ) , $this->style( $output ) , 8 ) ;

        $this->assertStringNotContainsString( 'Steps to run' , $output->fetch() ) ;
    }

    /**
     * 🚨 **A step beyond the series is refused, not clamped** — and that is the
     * better answer. Asking for step 99 of a four-step command is a mistake, and
     * silently running the four would hide it ; the next reader would believe
     * step 99 had passed.
     */
    public function testAStepBeyondTheSeriesIsRefused() :void
    {
        $output = new BufferedOutput() ;

        $this->assertNull( $this->host()->resolve( $this->input( '1-99' ) , $this->style( $output ) , 4 ) ) ;
        $this->assertStringContainsString( 'Invalid --step' , $output->fetch() ) ;
    }

    /**
     * An open range reads to the end of the series — « from step 5 onwards ».
     */
    public function testAnOpenRangeReachesTheEndOfTheSeries() :void
    {
        $this->assertSame( [ 5 , 6 ] , $this->host()->resolve( $this->input( '5-' ) , $this->style( new BufferedOutput() ) , 6 ) ) ;
    }

    /**
     * And the other way round — « up to step 4 ».
     */
    public function testAnOpenRangeAlsoReadsFromTheStart() :void
    {
        $this->assertSame( [ 1 , 2 , 3 , 4 ] , $this->host()->resolve( $this->input( '-4' ) , $this->style( new BufferedOutput() ) , 6 ) ) ;
    }

    /**
     * An inverted range is a mistake, not an empty set.
     */
    public function testAnInvertedRangeIsRefused() :void
    {
        $this->assertNull( $this->host()->resolve( $this->input( '6-4' ) , $this->style( new BufferedOutput() ) , 8 ) ) ;
    }

    // ============================================================== the running

    public function testEveryStepAskedForIsPlayedInOrder() :void
    {
        $host   = $this->host() ;
        $played = [] ;

        $host->run( $this->style( new BufferedOutput() ) , [ 2 , 3 , 5 ] , function( int $step , int $passed , int $errors ) use ( &$played ) :array
        {
            $played[] = $step ;

            return [ $passed + 1 , $errors ] ;
        }) ;

        $this->assertSame( [ 2 , 3 , 5 ] , $played ) ;
        $this->assertSame( 3 , $host->ran() ) ;
    }

    public function testTheTallyIsThreadedThroughTheSeries() :void
    {
        $host = $this->host() ;

        [ $passed , $errors ] = $host->run
        (
            $this->style( new BufferedOutput() ) ,
            [ 1 , 2 , 3 ] ,
            fn( int $step , int $passed , int $errors ) :array => [ $passed + 2 , $errors ] ,
            4 ,
            1
        ) ;

        $this->assertSame( 10 , $passed ) ;
        $this->assertSame(  1 , $errors ) ;
    }

    public function testAStepThatRaisesStopsTheSeries() :void
    {
        // 🚨 Carrying on would turn one outage into ten reds, where red has to mean
        // « this API is broken » and nothing else.
        $host   = $this->host() ;
        $played = [] ;

        [ , $errors ] = $host->run( $this->style( new BufferedOutput() ) , range( 1 , 13 ) , function( int $step , int $passed , int $errors ) use ( &$played ) :array
        {
            $played[] = $step ;

            if( $step === 3 )
            {
                throw new RuntimeException( 'cURL error 28' ) ;
            }

            return [ $passed + 1 , $errors ] ;
        }) ;

        $this->assertSame( [ 1 , 2 , 3 ] , $played ) ;
        $this->assertSame( 2 , $host->ran() , 'The step that raised did not run to its end.' ) ;
        $this->assertSame( 1 , $errors ) ;
    }

    public function testTheStepThatRaisedIsNamed() :void
    {
        // Before, the message was a bare « Unexpected error: … » and the reader had
        // to guess which of the thirteen steps had stopped.
        $output = new BufferedOutput() ;

        $this->host()->run( $this->style( $output ) , range( 1 , 13 ) , function( int $step ) :array
        {
            throw new RuntimeException( 'cURL error 28' ) ;
        }) ;

        $this->assertStringContainsString( 'Step 1 raised' , $output->fetch() ) ;
    }

    public function testTheStepsLeftUnplayedAreNamedWithTheirReplay() :void
    {
        $output = new BufferedOutput() ;

        $this->host()->run( $this->style( $output ) , range( 1 , 13 ) , function( int $step , int $passed , int $errors ) :array
        {
            if( $step === 3 )
            {
                throw new RuntimeException( 'boom' ) ;
            }

            return [ $passed , $errors ] ;
        }) ;

        $printed = $output->fetch() ;

        $this->assertStringContainsString( '4,5,6,7,8,9,10,11,12,13 were not played' , $printed ) ;
        $this->assertStringContainsString( '--step=4-13' , $printed , 'The replay is printed as a range the caller can paste.' ) ;
    }

    public function testAnUnplayedSeriesThatIsNotContiguousIsNamedAsAList() :void
    {
        $output = new BufferedOutput() ;

        $this->host()->run( $this->style( $output ) , [ 1 , 4 , 7 , 9 ] , function( int $step , int $passed , int $errors ) :array
        {
            if( $step === 4 )
            {
                throw new RuntimeException( 'boom' ) ;
            }

            return [ $passed , $errors ] ;
        }) ;

        $this->assertStringContainsString( '--step=7,9' , $output->fetch() ) ;
    }

    public function testTheLastStepRaisingLeavesNothingToReplay() :void
    {
        $output = new BufferedOutput() ;

        $this->host()->run( $this->style( $output ) , [ 1 , 2 ] , function( int $step , int $passed , int $errors ) :array
        {
            if( $step === 2 )
            {
                throw new RuntimeException( 'boom' ) ;
            }

            return [ $passed , $errors ] ;
        }) ;

        $this->assertStringNotContainsString( 'were not played' , $output->fetch() ) ;
    }

    public function testAStepThatStandsDownIsNotCountedAsHavingRun() :void
    {
        // 🔑 Phase B needs a second token : without it the step cannot pass, so it
        // stands down rather than fail — and it proves nothing, so it is not counted.
        $host = $this->host() ;

        $host->run( $this->style( new BufferedOutput() ) , [ 1 , 2 , 3 ] , fn( int $step , int $passed , int $errors ) :?array
            => $step === 1 ? [ $passed , $errors ] : null ) ;

        $this->assertSame( 1 , $host->ran() ) ;
    }

    public function testAStepThatStandsDownDoesNotStopTheOnesAfterIt() :void
    {
        $host   = $this->host() ;
        $played = [] ;

        $host->run( $this->style( new BufferedOutput() ) , [ 1 , 2 , 3 ] , function( int $step , int $passed , int $errors ) use ( &$played ) :?array
        {
            $played[] = $step ;

            return $step === 2 ? null : [ $passed , $errors ] ;
        }) ;

        $this->assertSame( [ 1 , 2 , 3 ] , $played ) ;
        $this->assertSame( 2 , $host->ran() ) ;
    }

    public function testAStepTheTableDoesNotNameRaisesInsteadOfBeingSkipped() :void
    {
        // 🚨 `method_exists()` without an `else` let a command publish a ceiling one
        // step above the methods it owns, and the series came back green.
        $this->expectException( LogicException::class ) ;
        $this->expectExceptionMessageMatches( '/step 7/' ) ;

        $this->host()->refuse( 7 ) ;
    }

    public function testTheRefusalIsCaughtAndNamedByTheRunner() :void
    {
        $host   = $this->host() ;
        $output = new BufferedOutput() ;

        [ , $errors ] = $host->run( $this->style( $output ) , [ 7 ] , fn( int $step ) :array => $host->refuse( $step ) ) ;

        $this->assertSame( 1 , $errors ) ;
        $this->assertSame( 0 , $host->ran() ) ;
        $this->assertStringContainsString( 'Step 7 raised' , $output->fetch() ) ;
    }

    // ============================================================== the report

    public function testTheReportSaysHowMuchOfTheSeriesRan() :void
    {
        $host = $this->host() ;

        $host->run( $this->style( new BufferedOutput() ) , [ 1 , 2 , 3 ] , fn( int $step , int $passed , int $errors ) :array => [ $passed , $errors ] ) ;

        $this->assertSame( '3 step(s) ran of 13 asked for' , $host->report( $this->style( new BufferedOutput() ) , 13 ) ) ;
    }

    public function testARunThatPlayedNothingIsRefused() :void
    {
        // 🚨 `--step=6-8` without a target token answered « All 4 tests passed! » —
        // the four being the setup — and exited green while the three steps the
        // caller wanted had all been skipped.
        $host   = $this->host() ;
        $output = new BufferedOutput() ;

        $host->run( $this->style( new BufferedOutput() ) , [ 6 , 7 , 8 ] , fn() :?array => null ) ;

        $this->assertNull( $host->report( $this->style( $output ) , 3 ) ) ;
        $this->assertStringContainsString( 'No step ran : 3 asked for' , $output->fetch() ) ;
    }

    public function testTheRefusalCarriesWhatTheCallerIsMissing() :void
    {
        $output = new BufferedOutput() ;

        $this->host()->report( $this->style( $output ) , 3 , 'Steps 6-8 read this API over HTTP and need --target-token.' ) ;

        $this->assertStringContainsString( 'need --target-token' , $output->fetch() ) ;
    }
}
