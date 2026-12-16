<?php

namespace tests\oihana\api\commands\auth ;

use ReflectionMethod;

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
}
