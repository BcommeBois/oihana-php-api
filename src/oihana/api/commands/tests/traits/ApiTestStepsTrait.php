<?php

namespace oihana\api\commands\tests\traits ;

use InvalidArgumentException ;
use LogicException ;
use Throwable ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Style\SymfonyStyle ;

use oihana\commands\enums\ExitCode ;

use function oihana\core\strings\parseSteps ;

/**
 * Choosing which steps of a live test command to run.
 *
 * A command of this base walks a numbered series of steps, and `--step` narrows
 * it : `--step=2` to look at one case, `--step=6-8` to read one phase. The option,
 * the parsing, the refusal of a value nobody can read and the line that says what
 * will run were written out in each of the fourteen commands that offer it.
 *
 * 🔑 **The help text is built from the real ceiling**, so a command cannot
 * advertise a range it does not have — four of the fourteen named examples that
 * their own series did not reach.
 *
 * The running of the series lives here too : {@see self::runRequestedSteps()} walks
 * the table the command hands it, names the step that raised, says which steps were
 * left unplayed, and refuses a run that played none of them.
 *
 * Consumes `oihana\commands\traits\...` through the host's `Kernel` for
 * `addOption()` — the host is a Symfony command.
 *
 * @package oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
trait ApiTestStepsTrait
{
    /**
     * The `--step` option name.
     *
     * Carried here rather than in each command : all fourteen declared it with the
     * same value, and PHP only refuses a host that redeclares a trait constant with
     * a **different** one.
     */
    public const string OPTION_STEP = 'step' ;

    /**
     * Steps that actually ran, counted by {@see self::runRequestedSteps()}.
     *
     * A step that stood down — its precondition absent, its phase not asked for —
     * is not counted : it did not try anything, so it proves nothing.
     */
    private int $stepsRan = 0 ;

    /**
     * Declares `--step`, with a help text that names the series it narrows.
     *
     * @param int         $maxStep The last step this command publishes.
     * @param string|null $help    A command's own wording, when the plain one is not enough.
     */
    protected function configureStepOption( int $maxStep , ?string $help = null ) :void
    {
        $this->addOption
        (
            self::OPTION_STEP ,
            's' ,
            InputOption::VALUE_OPTIONAL ,
            $help ?? "Steps to run — this command publishes $maxStep. Examples : 1-$maxStep, 1,3, 2, all." ,
            'all'
        ) ;
    }

    /**
     * Reads `--step` and answers the steps to run, or `null` when the value cannot
     * be read.
     *
     * 🚨 **A value nobody can read stops the run, it does not fall back on « all ».**
     * A typo in a range would otherwise run the whole series — and on a command that
     * seeds and sweeps, « everything » is not a safe reading of « I asked for one
     * step ». The caller answers {@see ExitCode::FAILURE} on `null`.
     *
     * @param int $maxStep The last step this command publishes ; the parser clamps to it.
     *
     * @return int[]|null The steps to run, in order, or `null` when `--step` was unusable.
     */
    protected function resolveRequestedSteps( InputInterface $input , SymfonyStyle $io , int $maxStep ) :?array
    {
        $asked = $input->getOption( self::OPTION_STEP ) ;

        try
        {
            $steps = parseSteps( is_string( $asked ) ? $asked : null , $maxStep ) ;
        }
        catch( InvalidArgumentException $e )
        {
            $io->error( 'Invalid --step value: ' . $e->getMessage() ) ;

            return null ;
        }

        $io->writeln( '  Steps to run: <comment>' . implode( ',' , $steps ) . '</comment>' ) ;

        return $steps ;
    }

    /**
     * Runs the steps asked for, through the table the command hands over.
     *
     * 🚨 **The dispatch is the command's own table, never a method name built at
     * run time.** `sprintf( 'runStep%d' , $step )` behind a bare `method_exists()`
     * skipped an announced step **in silence** when the method was missing, and left
     * the analyser unable to type what a step answers.
     *
     * 🚨 **A step that raises stops the series, and the report names what was left.**
     * The eleven commands of this base wrapped the whole loop in one `try`, so an
     * exception on step 3 of 13 swallowed steps 4 to 13 and the tally still read
     * « 24 passed, 1 failed ». Carrying on instead would turn one outage into ten
     * reds, where red has to mean « this API is broken » and nothing else.
     *
     * @param int[]                                       $steps   The steps to run, in order.
     * @param callable(int, int, int): ?array{0:int, 1:int} $runStep Answers the tally, or `null` when the step stood down.
     *
     * @return array{0: int, 1: int} The tally — checks passed, failures.
     */
    protected function runRequestedSteps( SymfonyStyle $io , array $steps , callable $runStep , int $passed , int $errors ) :array
    {
        $asked = array_values( $steps ) ;

        foreach( $asked as $index => $step )
        {
            try
            {
                $tally = $runStep( $step , $passed , $errors ) ;
            }
            catch( Throwable $exception )
            {
                $io->error( sprintf( 'Step %d raised an unexpected error : %s' , $step , $exception->getMessage() ) ) ;

                $this->announceStepsNotPlayed( $io , array_slice( $asked , $index + 1 ) ) ;

                return [ $passed , $errors + 1 ] ;
            }

            if( $tally === null )
            {
                continue ;
            }

            [ $passed , $errors ] = $tally ;

            ++$this->stepsRan ;
        }

        return [ $passed , $errors ] ;
    }

    /**
     * Says how much of the series ran, or refuses a run that played nothing.
     *
     * 🚨 **A run that played none of the steps asked for is not a success.** A green
     * that proves nothing is the same broken signal as a red that means nothing.
     *
     * @param int    $asked How many steps the caller asked for.
     * @param string $hint  What the caller is missing, when a phase needs more than a token.
     *
     * @return string|null The opening of the closing report, or `null` once the refusal
     *                     has been printed — the caller answers {@see ExitCode::FAILURE}.
     */
    protected function reportStepsRun( SymfonyStyle $io , int $asked , string $hint = '' ) :?string
    {
        if( $this->stepsRan === 0 )
        {
            $refusal = "No step ran : $asked asked for, all skipped." ;

            $io->warning( $hint === '' ? $refusal : "$refusal $hint" ) ;

            return null ;
        }

        return "$this->stepsRan step(s) ran of $asked asked for" ;
    }

    /**
     * Refuses a step the dispatch table does not name.
     *
     * 🚨 **The former runner skipped it in silence.** `method_exists()` without an
     * `else` let a command publish a ceiling one step above the methods it owns, and
     * the series came back green on a step that never ran. The table closes on this
     * instead : the step raises, {@see self::runRequestedSteps()} names it, and the
     * guard that holds `MAX_STEP` equal to the steps actually reachable catches the
     * mismatch long before a run does.
     *
     * @throws LogicException Always.
     */
    protected function refuseStepWithoutABranch( int $step ) :never
    {
        throw new LogicException( sprintf( '%s was asked for step %d, which its dispatch table does not name.' , static::class , $step ) ) ;
    }

    /**
     * Names the steps the series never reached, and the `--step` value that replays them.
     *
     * @param list<int> $steps The steps left unplayed, in order.
     */
    private function announceStepsNotPlayed( SymfonyStyle $io , array $steps ) :void
    {
        if( $steps === [] )
        {
            return ;
        }

        $io->writeln( sprintf
        (
            '  <comment>·</comment> step(s) %s were not played — re-run with --%s=%s' ,
            implode( ',' , $steps ) ,
            self::OPTION_STEP ,
            self::asStepValue( $steps )
        ) ) ;
    }

    /**
     * The shortest `--step` value that asks for exactly these steps.
     *
     * @param non-empty-list<int> $steps The steps, in order.
     */
    private static function asStepValue( array $steps ) :string
    {
        $first = $steps[ 0 ] ;
        $last  = $steps[ count( $steps ) - 1 ] ;

        if( $steps !== range( $first , $last ) )
        {
            return implode( ',' , $steps ) ;
        }

        return $first === $last ? (string) $first : "$first-$last" ;
    }
}
