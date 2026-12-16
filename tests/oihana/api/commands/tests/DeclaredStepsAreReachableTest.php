<?php

namespace tests\oihana\api\commands\tests ;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;

/**
 * Holds every step-driven end-to-end command to the steps it can actually run.
 *
 * A command of this base publishes a ceiling — `MAX_STEP`, or the two phase
 * ceilings — and `parseSteps()` clamps `--step` to it. The steps themselves are
 * either `runStep<N>()` methods, dispatched by a name built at run time, or
 * `in_array( <N> , $steps , true )` branches kept inline.
 *
 * 🚨 **Nothing held the two together.** The dispatch reads
 *
 * ```php
 * $method = sprintf( 'runStep%d' , $step ) ;
 *
 * if( method_exists( $this , $method ) )
 * {
 *     [ $passed , $errors ] = $this->{$method}( $io , $client , $passed , $errors ) ;
 * }
 * ```
 *
 * — with no `else`. A ceiling one above the last method, or a gap in the middle
 * of the series, makes that step **vanish in silence** : the run reports every
 * other assertion and comes out green, and the step nobody notices missing is
 * the one that was supposed to catch the regression. These are live commands
 * that only answer against a real server, so no local run would ever show it.
 *
 * The assertion is on the series, not on its length : the reachable steps must
 * be exactly `1 … MAX_STEP`, so a hole is caught even when the count agrees.
 *
 * 🔑 The inline shape is read from the **source**, since its branches are not
 * methods. A guard that reads source has to be taught when the code moves —
 * {@see inlineSteps()} is the single place to teach.
 */
final class DeclaredStepsAreReachableTest extends TestCase
{
    /**
     * The scanned directories, relative to `api/src`.
     *
     * @var string[]
     */
    private const array PERIMETERS =
    [
        'oihana/api/commands/tests/api' ,
        'oihana/api/commands/tests/auth' ,
    ] ;

    /**
     * How many commands of the base drive their run with `--step`.
     *
     * Pinned for the same reason as the perimeters of
     * {@see \tests\oihana\api\commands\CommandsLoadingTest} : a scanner that
     * quietly found none would leave the guard green and empty.
     */
    private const int EXPECTED_STEP_DRIVEN_COMMANDS = 10 ;

    /**
     * How many of them dispatch through an explicit table.
     *
     * The other two keep their steps inline, in one long method that threads local
     * variables from one block to the next — giving them a table means splitting the
     * class, which is another lot. Pinned so a factorisation that drops a table, or
     * one that converts the last two, is read here rather than on a staging run.
     */
    private const int EXPECTED_TABLE_DRIVEN_COMMANDS = 10 ;

    /**
     * The two ceilings of a command that runs its steps in two phases.
     *
     * @var array<string, string>
     */
    private const array PHASE_CEILINGS =
    [
        'MAX_STEP_PHASE_A' => 'A' ,
        'MAX_STEP_PHASE_B' => 'B' ,
    ] ;

    /**
     * @return array<string, array{0: string}>
     */
    public static function stepDrivenCommandProvider() :array
    {
        $cases = [] ;

        foreach( self::PERIMETERS as $perimeter )
        {
            foreach( glob( self::sourceRoot() . '/' . $perimeter . '/*Command.php' ) ?: [] as $file )
            {
                if( !self::drivesItsRunWithSteps( (string) file_get_contents( $file ) ) )
                {
                    continue ;
                }

                $fqn = str_replace( '/' , '\\' , $perimeter ) . '\\' . basename( $file , '.php' ) ;

                $cases[ $fqn ] = [ $fqn ] ;
            }
        }

        ksort( $cases ) ;

        return $cases ;
    }

    /**
     * Whether a command narrows its run with `--step`.
     *
     * 🚨 **This is the single place to teach, and it has had to be taught.** The
     * detection first read `parseSteps(` — then the parsing moved into
     * `ApiTestStepsTrait` and every command stopped calling it by name, so the
     * guard found **one** command instead of fourteen and said the base had
     * shrunk. A guard that reads source cannot follow a factorisation on its own.
     *
     * Both traces count : the call to the shared reader, and a command that
     * parses on its own — which is exactly the regression worth catching.
     */
    private static function drivesItsRunWithSteps( string $source ) :bool
    {
        foreach( [ 'resolveRequestedSteps(' , 'parseSteps(' ] as $trace )
        {
            if( str_contains( $source , $trace ) )
            {
                return true ;
            }
        }

        return false ;
    }

    public function testTheGuardCoversEveryStepDrivenCommand() :void
    {
        $covered = self::stepDrivenCommandProvider() ;

        $this->assertCount
        (
            self::EXPECTED_STEP_DRIVEN_COMMANDS ,
            $covered ,
            'The number of step-driven commands changed. Bump EXPECTED_STEP_DRIVEN_COMMANDS once ' .
            'the new ones are checked : ' . implode( ', ' , array_keys( $covered ) )
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    #[DataProvider( 'stepDrivenCommandProvider' )]
    public function testEveryCommandPublishesACeiling( string $fqn ) :void
    {
        $class = new ReflectionClass( $fqn ) ;

        $this->assertTrue
        (
            $class->hasConstant( 'MAX_STEP' ) || $class->hasConstant( 'MAX_STEP_PHASE_A' ) ,
            "$fqn clamps `--step` but publishes no ceiling. Declare `MAX_STEP` (or the two phase " .
            'ceilings) rather than passing a number to parseSteps() : a literal cannot be held ' .
            'against the steps the command actually runs.'
        ) ;
    }

    /**
     * A published ceiling only guards anything if the command clamps on IT.
     *
     * Declaring `MAX_STEP = 10` and then passing `12` to `parseSteps()` would
     * leave the two tests around this one green while `--step=12` ran nothing :
     * the ceiling the command honours and the one it publishes would be two
     * different numbers. The ban is on the literal, which is the drift that
     * actually happened — a command passing some OTHER constant is not caught
     * here, and the ceiling test below would then be the one to fail.
     *
     * @throws ReflectionException
     */
    #[DataProvider( 'stepDrivenCommandProvider' )]
    public function testEveryCommandClampsOnThePublishedCeiling( string $fqn ) :void
    {
        $source = (string) file_get_contents( (string) new ReflectionClass( $fqn )->getFileName() ) ;

        $calls = self::stepReadingCalls( $source ) ;

        // 🚨 Asserted, not merely looped over : when the parsing moved into the
        // shared trait this loop found nothing and the test went « risky » — no
        // assertion performed — which reads almost like a pass. A guard has to
        // fail when it can no longer find what it guards.
        $this->assertNotEmpty
        (
            $calls ,
            "$fqn is listed as step-driven but no call reads its steps. Either it stopped " .
            'narrowing its run, or the reader was renamed and stepReadingCalls() has to be taught.'
        ) ;

        foreach( $calls as $call )
        {
            $this->assertDoesNotMatchRegularExpression
            (
                '/,\s*\d+\s*\)$/' ,
                $call ,
                "$fqn clamps `--step` on a number written in place : `$call`. Pass the published " .
                'ceiling instead — a literal drifts away from it in silence, and the step beyond ' .
                'the real series is then dropped without a word.'
            ) ;
        }
    }

    /**
     * @throws ReflectionException
     */
    #[DataProvider( 'stepDrivenCommandProvider' )]
    public function testTheCeilingMatchesTheStepsThatCanRun( string $fqn ) :void
    {
        $class = new ReflectionClass( $fqn ) ;

        if( $class->hasConstant( 'MAX_STEP_PHASE_A' ) )
        {
            foreach( self::PHASE_CEILINGS as $constant => $suffix )
            {
                $this->assertSeriesIsWhole
                (
                    $fqn . " phase $suffix" ,
                    (int) $class->getConstant( $constant ) ,
                    self::methodSteps( $class , $suffix )
                ) ;
            }

            return ;
        }

        $this->assertSeriesIsWhole
        (
            $fqn ,
            (int) $class->getConstant( 'MAX_STEP' ) ,
            self::reachableSteps( $class )
        ) ;
    }

    /**
     * @param int[] $steps
     */
    private function assertSeriesIsWhole( string $subject , int $ceiling , array $steps ) :void
    {
        $this->assertGreaterThan( 0 , $ceiling , "$subject publishes a ceiling of $ceiling — no step would ever run." ) ;

        $expected = range( 1 , $ceiling ) ;

        $this->assertSame
        (
            $expected ,
            $steps ,
            "$subject announces steps 1 to $ceiling but can run [" . implode( ', ' , $steps ) . ']. ' .
            'Missing : [' . implode( ', ' , array_diff( $expected , $steps ) ) . '] — each one is ' .
            'skipped in silence by the dispatch, so the run still comes out green. Extra : [' .
            implode( ', ' , array_diff( $steps , $expected ) ) . '] — each one is unreachable because ' .
            'parseSteps() clamps to the ceiling.'
        ) ;
    }

    /**
     * The steps a dispatch table names.
     *
     * 🚨 **Reflection is not enough here.** A `runStep7()` method the table forgets
     * to name is a method like any other : it exists, it is public enough, and
     * {@see methodSteps()} counts it reachable — while no run can ever select it. Only
     * the table says what the dispatch can actually reach.
     *
     * @return int[]
     */
    private static function tableSteps( string $source ) :array
    {
        preg_match_all( '/^\s*(\d+) => \$this->runStep\d+[AB]?\(/m' , $source , $matched ) ;

        return self::ordered( array_map( 'intval' , $matched[ 1 ] ) ) ;
    }

    /**
     * The steps a command can run : its `runStep<N>()` methods, or — for a
     * command that keeps them inline — the branches its source selects on.
     *
     * @return int[]
     */
    private static function reachableSteps( ReflectionClass $class ) :array
    {
        $numbers = self::methodSteps( $class ) ;

        return $numbers !== [] ? $numbers : self::inlineSteps( (string) $class->getFileName() ) ;
    }

    /**
     * @return int[]
     */
    private static function methodSteps( ReflectionClass $class , string $suffix = '' ) :array
    {
        $numbers = [] ;

        foreach( $class->getMethods() as $method )
        {
            if( preg_match( '/^runStep(\d+)' . $suffix . '$/' , $method->getName() , $matched ) === 1 )
            {
                $numbers[] = (int) $matched[ 1 ] ;
            }
        }

        return self::ordered( $numbers ) ;
    }

    /**
     * @return int[]
     */
    private static function inlineSteps( string $file ) :array
    {
        preg_match_all
        (
            '/in_array\(\s*(\d+)\s*,\s*\$steps\s*,\s*true\s*\)/' ,
            (string) file_get_contents( $file ) ,
            $matched
        ) ;

        return self::ordered( array_map( 'intval' , $matched[ 1 ] ) ) ;
    }

    /**
     * Returns the text of every call that reads which steps to run,
     * parentheses balanced — the ceiling is the last argument, and the call is
     * written over one line or several.
     *
     * @return string[]
     */
    private static function stepReadingCalls( string $source ) :array
    {
        $length = strlen( $source ) ;
        $calls  = [] ;

        // Both the shared reader and a command that parses on its own : the second
        // is the regression this test exists for.
        foreach( [ 'resolveRequestedSteps(' , 'parseSteps(' ] as $needle )
        {
            $offset = 0 ;

            while( ( $start = strpos( $source , $needle , $offset ) ) !== false )
            {
                $cursor = $start + strlen( $needle ) ;
                $depth  = 1 ;

                while( $depth > 0 && $cursor < $length )
                {
                    $depth += match( $source[ $cursor ] )
                    {
                        '(' => 1 ,
                        ')' => -1 ,
                        default => 0 ,
                    } ;

                    ++$cursor ;
                }

                $calls[] = trim( substr( $source , $start , $cursor - $start ) ) ;
                $offset  = $cursor ;
            }
        }

        return $calls ;
    }

    /**
     * @param int[] $numbers
     * @return int[]
     */
    private static function ordered( array $numbers ) :array
    {
        $unique = array_values( array_unique( $numbers ) ) ;

        sort( $unique ) ;

        return $unique ;
    }

    private static function sourceRoot() :string
    {
        return dirname( __DIR__ , 5 ) . '/src' ;
    }

    /**
     * The dispatch tables, and only them.
     *
     * @return array<string, array{0: string}>
     */
    public static function tableDrivenCommandProvider() :array
    {
        $cases = [] ;

        foreach( self::stepDrivenCommandProvider() as $fqn => $case )
        {
            if( self::tableSteps( self::sourceOf( $fqn ) ) !== [] )
            {
                $cases[ $fqn ] = $case ;
            }
        }

        return $cases ;
    }

    public function testTheGuardCoversEveryDispatchTable() :void
    {
        $this->assertCount( self::EXPECTED_TABLE_DRIVEN_COMMANDS , self::tableDrivenCommandProvider() ) ;
    }

    /**
     * 🚨 **A method the table forgets is unreachable, and nothing says so.**
     * {@see testTheCeilingMatchesTheStepsThatCanRun()} reads the methods by
     * reflection and would call such a step reachable — it exists. This one reads
     * the table, which is what the run actually selects on.
     *
     * @throws ReflectionException
     */
    #[DataProvider( 'tableDrivenCommandProvider' )]
    public function testEveryPublishedStepHasABranchInTheDispatchTable( string $fqn ) :void
    {
        $class   = new ReflectionClass( $fqn ) ;
        $ceiling = $class->hasConstant( 'MAX_STEP_PHASE_A' )
            ? (int) $class->getConstant( 'MAX_STEP_PHASE_A' ) + (int) $class->getConstant( 'MAX_STEP_PHASE_B' )
            : (int) $class->getConstant( 'MAX_STEP' ) ;

        $named    = self::tableSteps( self::sourceOf( $fqn ) ) ;
        $expected = range( 1 , $ceiling ) ;

        $this->assertSame
        (
            $expected ,
            $named ,
            "$fqn publishes steps 1 to $ceiling but its dispatch table names [" . implode( ', ' , $named ) . ']. ' .
            'Missing : [' . implode( ', ' , array_diff( $expected , $named ) ) . '] — each one owns a method ' .
            'nothing can reach. Extra : [' . implode( ', ' , array_diff( $named , $expected ) ) . '] — each one ' .
            'is beyond the ceiling parseSteps() clamps to, so no run ever asks for it.'
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    #[DataProvider( 'tableDrivenCommandProvider' )]
    public function testEveryDispatchTableRefusesAStepItDoesNotName( string $fqn ) :void
    {
        $this->assertStringContainsString
        (
            'default => $this->refuseStepWithoutABranch( $step )' ,
            self::sourceOf( $fqn ) ,
            "$fqn closes its dispatch table on nothing. A step with no branch would then be an " .
            'UnhandledMatchError with no name, or — worse, as it was — swallowed by a default that ' .
            'hands the tally straight back and lets the run come out green.'
        ) ;
    }

    public function testNoCommandBuildsAStepMethodNameAtRunTime() :void
    {
        // 🚨 `sprintf( 'runStep%d' , $step )` behind a bare `method_exists()` skipped
        // an announced step in silence, and left the analyser unable to type what a
        // step answers. The dispatch is a table now, in all of them.
        $guilty = [] ;

        foreach( self::stepDrivenCommandProvider() as $fqn => $case )
        {
            if( str_contains( self::sourceOf( $fqn ) , "sprintf( 'runStep" ) )
            {
                $guilty[] = $fqn ;
            }
        }

        $this->assertSame( [] , $guilty , 'Dispatched by a name built at run time : ' . implode( ', ' , $guilty ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    private static function sourceOf( string $fqn ) :string
    {
        return (string) file_get_contents( (string) ( new ReflectionClass( $fqn ) )->getFileName() ) ;
    }
}
