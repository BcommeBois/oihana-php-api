<?php

namespace tests\oihana\api\commands\auth ;

use Memcached;
use ReflectionMethod;

use DI\Container;

use oihana\api\commands\auth\AuthSetupCommand;
use oihana\commands\enums\ExitCode;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * An `auth:setup` built without its DI-heavy constructor.
 */
final class AuthSetupBareCommand extends AuthSetupCommand
{
    public function __construct()
    {
        // no-op : the parent constructor would require DI and a Memcached connection
    }
}

/**
 * What the step commands of {@see AuthSetupCommandTest} record : the options each step received, by
 * command name, in the order the steps ran.
 */
final class AuthSetupStepJournal
{
    /**
     * @var array<string, array{ reset: bool, force: bool }>
     */
    public array $runs = [] ;
}

/**
 * A step of `auth:setup` that accepts the options the setup may forward, records them, and answers the
 * exit code it is given.
 */
final class AuthSetupStepCommand extends Command
{
    /**
     * Creates the step.
     *
     * @param string               $name    The name of the command.
     * @param AuthSetupStepJournal $journal The journal the step records into.
     * @param int                  $code    The exit code the step answers.
     */
    public function __construct( string $name , private readonly AuthSetupStepJournal $journal , private readonly int $code = 0 )
    {
        parent::__construct( $name ) ;
    }

    protected function configure() :void
    {
        $this->addOption( AuthSetupCommand::OPTION_RESET , null , InputOption::VALUE_NONE ) ;
        $this->addOption( AuthSetupCommand::OPTION_FORCE , null , InputOption::VALUE_NONE ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        $this->journal->runs[ (string) $this->getName() ] =
        [
            'reset' => (bool) $input->getOption( AuthSetupCommand::OPTION_RESET ) ,
            'force' => (bool) $input->getOption( AuthSetupCommand::OPTION_FORCE ) ,
        ] ;

        return $this->code ;
    }
}

/**
 * Tests that `auth:setup` stops at the first step that fails, and never announces a setup it did not
 * complete.
 *
 * The sub-commands are console commands of a real Symfony application, each answering the exit code it
 * is given and recording that it ran.
 */
#[CoversClass( AuthSetupCommand::class )]
class AuthSetupCommandTest extends TestCase
{
    /**
     * The names of the sub-commands that ran, in their order.
     *
     * @var array<int, string>
     */
    private array $ran = [] ;

    public function testEveryStepSucceedingCompletesTheSetup() :void
    {
        [ $status , $output ] = $this->runSetup([ 'collections' => 0 , 'import' => 0 , 'superadmin' => 0 ]) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'fake:collections' , 'fake:import' , 'fake:superadmin' ] , $this->ran ) ;
        $this->assertStringContainsString( 'Auth setup complete!' , $output ) ;
    }

    /**
     * 🚨 The guard itself : the failing step is named, and the steps after it never run.
     */
    public function testAFailingStepStopsTheSetup() :void
    {
        [ $status , $output ] = $this->runSetup([ 'collections' => 0 , 'import' => 1 , 'superadmin' => 0 ]) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [ 'fake:collections' , 'fake:import' ] , $this->ran , 'the superadmin is not created on a failed import' ) ;
        $this->assertStringContainsString( '[2/3] Importing seed file failed (exit code 1)' , $output ) ;
        $this->assertStringContainsString( 'Step 3 did not run' , $output ) ;
        $this->assertStringNotContainsString( 'Auth setup complete!' , $output ) ;
    }

    public function testTheStepsLeftAreNamed() :void
    {
        [ $status , $output ] = $this->runSetup([ 'collections' => 1 , 'import' => 0 , 'superadmin' => 0 ]) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [ 'fake:collections' ] , $this->ran ) ;
        $this->assertStringContainsString( 'Steps 2 to 3 did not run' , $output ) ;
    }

    public function testAFailingLastStepFailsTheSetup() :void
    {
        [ $status , $output ] = $this->runSetup([ 'collections' => 0 , 'import' => 0 , 'superadmin' => 1 ]) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'It was the last step' , $output ) ;
        $this->assertStringNotContainsString( 'Auth setup complete!' , $output ) ;
    }

    public function testAStepWithoutAnApplicationFails() :void
    {
        $command              = new AuthSetupBareCommand() ;
        $command->subCommands = [ AuthSetupCommand::STEP_COLLECTIONS => 'fake:collections' ] ;

        $status = new ReflectionMethod( $command , 'runStep' )->invoke( $command , new BufferedOutput() , AuthSetupCommand::STEP_COLLECTIONS ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
    }

    public function testAStepAbsentFromTheMapSucceeds() :void
    {
        $command = new AuthSetupBareCommand() ;

        $status = new ReflectionMethod( $command , 'runStep' )->invoke( $command , new BufferedOutput() , AuthSetupCommand::STEP_INDEXES ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
    }

    /**
     * Runs `execute()` over one fake sub-command per step, each answering the exit code given, and returns
     * the exit status with the output, its whitespace collapsed so a wrapped line still reads as one.
     *
     * @param array<string, int> $codes The exit code of each step, by semantic step key.
     *
     * @return array{ 0: mixed, 1: string }
     */
    private function runSetup( array $codes ) :array
    {
        $application = new Application() ;
        $command     = new AuthSetupBareCommand() ;

        foreach( $codes as $step => $code )
        {
            $name = 'fake:' . $step ;

            $application->addCommand
            (
                new Command( $name )->setCode( function( InputInterface $input , OutputInterface $output ) use ( $name , $code ) :int
                {
                    $this->ran[] = $name ;
                    return $code ;
                })
            ) ;

            $command->subCommands[ $step ] = $name ;
        }

        $command->setApplication( $application ) ;

        $definition = new InputDefinition
        ([
            new InputOption( AuthSetupCommand::OPTION_RESET , null , InputOption::VALUE_NONE ) ,
            new InputOption( AuthSetupCommand::OPTION_FORCE , null , InputOption::VALUE_NONE ) ,
        ]) ;

        $output = new BufferedOutput() ;
        $status = new ReflectionMethod( $command , 'execute' )->invoke( $command , new ArrayInput( [] , $definition ) , $output ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $output->fetch() ) ] ;
    }

    /**
     * A confirmed reset flushes Memcached before the first step, forwards `--reset` to the collections
     * step only, and `--force` to the superadmin step only.
     */
    public function testAConfirmedResetFlushesTheCacheAndForwardsTheOptions() :void
    {
        $memcached = $this->createMock( Memcached::class ) ;
        $memcached->expects( $this->once() )->method( 'flush' )->willReturn( true ) ;

        $journal = new AuthSetupStepJournal() ;

        [ $status , $output ] = $this->runRealSetup
        (
            $journal ,
            [ AuthSetupCommand::API_IDENTIFIER => 'fictional-api' , AuthSetupCommand::MEMCACHED => $memcached ] ,
            [ '--' . AuthSetupCommand::OPTION_RESET => true , '--' . AuthSetupCommand::OPTION_FORCE => true ] ,
            [ 'fictional-api' ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame
        (
            [
                'fake:collections' => [ 'reset' => true  , 'force' => false ] ,
                'fake:import'      => [ 'reset' => false , 'force' => false ] ,
                'fake:superadmin'  => [ 'reset' => false , 'force' => true  ] ,
                'fake:custom'      => [ 'reset' => false , 'force' => false ] ,
            ] ,
            $journal->runs
        ) ;
        $this->assertStringContainsString( 'This will DELETE all auth data' , $output ) ;
        $this->assertStringContainsString( 'type the API identifier: fictional-api' , $output ) ;
        $this->assertStringContainsString( 'Memcached flushed.' , $output ) ;
        $this->assertStringContainsString( '[4/4] custom' , $output , 'a step without a label shows its key' ) ;
        $this->assertStringContainsString( 'Auth setup complete!' , $output ) ;
    }

    /**
     * A reset whose identifier does not match runs no step and flushes nothing.
     */
    public function testARefusedResetRunsNothing() :void
    {
        $memcached = $this->createMock( Memcached::class ) ;
        $memcached->expects( $this->never() )->method( 'flush' ) ;

        $journal = new AuthSetupStepJournal() ;

        [ $status , $output ] = $this->runRealSetup
        (
            $journal ,
            [ AuthSetupCommand::API_IDENTIFIER => 'fictional-api' , AuthSetupCommand::MEMCACHED => $memcached ] ,
            [ '--' . AuthSetupCommand::OPTION_RESET => true ] ,
            [ 'other-api' ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [] , $journal->runs ) ;
        $this->assertStringContainsString( 'Reset cancelled. Identifier does not match.' , $output ) ;
        $this->assertStringNotContainsString( 'Auth setup complete!' , $output ) ;
    }

    /**
     * Without a Memcached client, a reset reminds to flush the cache by hand ; without an identifier,
     * the reset is confirmed by the default one.
     */
    public function testAResetWithoutMemcachedAsksForAManualFlush() :void
    {
        $journal = new AuthSetupStepJournal() ;

        [ $status , $output ] = $this->runRealSetup
        (
            $journal ,
            [] ,
            [ '--' . AuthSetupCommand::OPTION_RESET => true ] ,
            [ 'default-api' ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertCount( 4 , $journal->runs ) ;
        $this->assertStringContainsString( 'Memcached client not available — remember to flush the cache manually.' , $output ) ;
    }

    /**
     * Without the reset option, nothing is asked and nothing is forwarded.
     */
    public function testWithoutResetNothingIsAsked() :void
    {
        $journal = new AuthSetupStepJournal() ;

        [ $status , $output ] = $this->runRealSetup( $journal , [] , [] , [] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'reset' => false , 'force' => false ] , $journal->runs[ 'fake:collections' ] ) ;
        $this->assertStringNotContainsString( 'Confirm reset' , $output ) ;
        $this->assertStringNotContainsString( 'Memcached' , $output ) ;
    }

    /**
     * Builds the setup through its constructor in a console application holding four step commands
     * — three known steps and one the setup has no label for —, runs it with the given options and
     * answers, and returns the exit status with the output, its whitespace collapsed.
     *
     * @param AuthSetupStepJournal $journal The journal the steps record into.
     * @param array<string, mixed> $init    The init array of the setup, beside its sub-commands.
     * @param array<string, mixed> $options The options of the run.
     * @param array<int, string>   $inputs  The answers to the prompts ; the run is interactive when there are some.
     *
     * @return array{ 0: int, 1: string }
     */
    private function runRealSetup( AuthSetupStepJournal $journal , array $init , array $options , array $inputs ) :array
    {
        $steps =
        [
            AuthSetupCommand::STEP_COLLECTIONS => 'fake:collections' ,
            AuthSetupCommand::STEP_IMPORT      => 'fake:import'      ,
            AuthSetupCommand::STEP_SUPERADMIN  => 'fake:superadmin'  ,
            'custom'                           => 'fake:custom'      ,
        ] ;

        $application = new Application() ;

        foreach( $steps as $name )
        {
            $application->addCommand( new AuthSetupStepCommand( $name , $journal ) ) ;
        }

        $application->addCommand( new AuthSetupCommand( 'auth:setup' , new Container() , [ AuthSetupCommand::SUB_COMMANDS => $steps , ...$init ] ) ) ;

        $tester = new CommandTester( $application->find( 'auth:setup' ) ) ;
        $tester->setInputs( $inputs ) ;

        $status = $tester->execute( $options , [ 'interactive' => $inputs !== [] ] ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }
}
