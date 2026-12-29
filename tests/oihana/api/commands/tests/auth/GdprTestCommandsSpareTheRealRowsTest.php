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
     * The three test commands : the class, the init key that takes the name of the real command, the method that runs it, and the
     * constant that gives the age of the fixtures, by option of the real command.
     *
     * @return iterable<string, array{class-string<Command>, string, string, array<string, string>}>
     */
    public static function commands() :iterable
    {
        yield 'the audit logs, anonymized' =>
        [
            AuthTestAuditAnonymizeCommand::class ,
            AuthTestAuditAnonymizeCommand::ANONYMIZE_COMMAND ,
            'invokeAnonymize' ,
            [
                AuthAuditAnonymizeCommand::OPTION_DAYS        => 'FIXTURE_AGE_DAYS' ,
                AuthAuditAnonymizeCommand::OPTION_OBJECT_DAYS => 'BODY_AGE_DAYS'    ,
            ] ,
        ] ;

        yield 'the sessions, anonymized' =>
        [
            AuthTestSessionsAnonymizeCommand::class ,
            AuthTestSessionsAnonymizeCommand::ANONYMIZE_COMMAND ,
            'invokeAnonymize' ,
            [ AuthSessionsAnonymizeCommand::OPTION_DAYS => 'FIXTURE_AGE_DAYS' ] ,
        ] ;

        yield 'the sessions, purged' =>
        [
            AuthTestSessionsPurgeCommand::class ,
            AuthTestSessionsPurgeCommand::PURGE_COMMAND ,
            'invokePurge' ,
            [ AuthSessionsPurgeCommand::OPTION_OLDER_THAN => 'FIXTURE_AGE_DAYS' ] ,
        ] ;
    }

    /**
     * Each threshold falls between the age of the real rows and the one of the fixtures.
     *
     * @param class-string<Command> $class  The test command.
     * @param string                $key    The init key that takes the name of the real command.
     * @param string                $invoke The method that runs the real command.
     * @param array<string, string> $ages   The constant that gives the age of the fixtures, by option of the real command.
     *
     * @return void
     *
     * @throws ReflectionException
     */
    #[DataProvider( 'commands' )]
    public function testTheRealCommandTakesTheFixturesAndNoRealRow( string $class , string $key , string $invoke , array $ages ) :void
    {
        $real        = $this->realCommand( array_keys( $ages ) ) ;
        $application = new Application() ;
        $command     = new $class( 'test:command' , new Container() , [ $key => self::REAL_COMMAND ] ) ;

        $application->addCommand( $real    ) ;
        $application->addCommand( $command ) ;

        $reflection = new ReflectionClass( $class ) ;

        $this->assertSame( Command::SUCCESS , $reflection->getMethod( $invoke )->invoke( $command , new NullOutput() ) ) ;

        foreach( $ages as $option => $age )
        {
            $this->assertNotNull( $real->given[ $option ] ?? null , "the real command takes its own threshold when it is given none : --$option" ) ;

            $threshold = (int) $real->given[ $option ] ;

            $this->assertGreaterThan( self::NO_REAL_ROW , $threshold , "a real row would be taken : --$option" ) ;
            $this->assertGreaterThan( $threshold , $reflection->getConstant( $age ) , "the fixtures would not be taken : --$option" ) ;
        }
    }

    /**
     * A command that keeps the thresholds it is given, and does nothing.
     *
     * @param list<string> $options The options that take a threshold.
     *
     * @return Command
     */
    private function realCommand( array $options ) :Command
    {
        return new class( self::REAL_COMMAND , $options ) extends Command
        {
            public function __construct( string $name , private readonly array $options )
            {
                parent::__construct( $name ) ;
            }

            /**
             * The thresholds it was given, by option.
             *
             * @var array<string, string|null>
             */
            public array $given = [] ;

            protected function configure() :void
            {
                foreach( $this->options as $option )
                {
                    $this->addOption( $option , mode : InputOption::VALUE_REQUIRED ) ;
                }

                $this->addOption( AuthSessionsPurgeCommand::OPTION_YES , mode : InputOption::VALUE_NONE ) ;
            }

            protected function execute( InputInterface $input , OutputInterface $output ) :int
            {
                $this->given = array_intersect_key( $input->getOptions() , array_flip( $this->options ) ) ;

                return self::SUCCESS ;
            }
        } ;
    }
}
