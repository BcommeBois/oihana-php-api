<?php

namespace tests\oihana\api\commands\tests\auth ;

use DI\Container;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

use oihana\api\commands\auth\AuthAuditAnonymizeCommand;
use oihana\api\commands\auth\AuthSessionsAnonymizeCommand;
use oihana\api\commands\auth\AuthSessionsPurgeCommand;
use oihana\api\commands\tests\auth\AuthTestAuditAnonymizeCommand;
use oihana\api\commands\tests\auth\AuthTestSessionsAnonymizeCommand;
use oihana\api\commands\tests\auth\AuthTestSessionsPurgeCommand;

/**
 * The three test commands of the GDPR run the real command, on the collection that holds the real rows.
 *
 * 🚨 They once gave it a threshold of one day, or sixty : every real row older than that was anonymized or purged with the
 * fixtures, for good. What they give is read here where it arrives, in the options of the real command.
 *
 * @package tests\oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
#[CoversNothing]
final class GdprTestCommandsSpareTheRealRowsTest extends TestCase
{
    /**
     * An age no real row reaches, in days : twenty years.
     */
    private const int NO_REAL_ROW = 7300 ;

    /**
     * The name of the real command, as the test command knows it.
     */
    private const string REAL_COMMAND = 'real:command' ;

    /**
     * @return iterable<string, array{class-string<Command>, string, string, string}>
     */
    public static function commands() :iterable
    {
        yield 'the audit logs, anonymized' =>
        [
            AuthTestAuditAnonymizeCommand::class ,
            AuthTestAuditAnonymizeCommand::ANONYMIZE_COMMAND ,
            'invokeAnonymize' ,
            AuthAuditAnonymizeCommand::OPTION_DAYS ,
        ] ;

        yield 'the sessions, anonymized' =>
        [
            AuthTestSessionsAnonymizeCommand::class ,
            AuthTestSessionsAnonymizeCommand::ANONYMIZE_COMMAND ,
            'invokeAnonymize' ,
            AuthSessionsAnonymizeCommand::OPTION_DAYS ,
        ] ;

        yield 'the sessions, purged' =>
        [
            AuthTestSessionsPurgeCommand::class ,
            AuthTestSessionsPurgeCommand::PURGE_COMMAND ,
            'invokePurge' ,
            AuthSessionsPurgeCommand::OPTION_OLDER_THAN ,
        ] ;
    }

    /**
     * @param class-string<Command> $class
     *
     * @throws ReflectionException
     */
    #[DataProvider( 'commands' )]
    public function testTheRealCommandTakesTheFixturesAndNoRealRow( string $class , string $key , string $invoke , string $option ) :void
    {
        $real        = $this->realCommand( $option ) ;
        $application = new Application() ;
        $command     = new $class( 'test:command' , new Container() , [ $key => self::REAL_COMMAND ] ) ;

        $application->addCommand( $real    ) ;
        $application->addCommand( $command ) ;

        $reflection = new ReflectionClass( $class ) ;

        $this->assertSame( Command::SUCCESS , $reflection->getMethod( $invoke )->invoke( $command , new NullOutput() ) ) ;

        $this->assertNotNull( $real->given , 'the real command takes its own threshold when it is given none' ) ;

        $threshold = (int) $real->given ;

        $this->assertGreaterThan( self::NO_REAL_ROW , $threshold , 'a real row would be taken' ) ;
        $this->assertGreaterThan( $threshold , $reflection->getConstant( 'FIXTURE_AGE_DAYS' ) , 'the fixtures would not be taken' ) ;
    }

    /**
     * A command that keeps the threshold it is given, and does nothing.
     */
    private function realCommand( string $option ) :Command
    {
        return new class( self::REAL_COMMAND , $option ) extends Command
        {
            public function __construct( string $name , private readonly string $option )
            {
                parent::__construct( $name ) ;
            }

            public ?string $given = null ;

            protected function configure() :void
            {
                $this->addOption( $this->option , mode : InputOption::VALUE_REQUIRED ) ;
                $this->addOption( AuthSessionsPurgeCommand::OPTION_YES , mode : InputOption::VALUE_NONE ) ;
            }

            protected function execute( InputInterface $input , OutputInterface $output ) :int
            {
                $this->given = $input->getOption( $this->option ) ;

                return self::SUCCESS ;
            }
        } ;
    }
}
