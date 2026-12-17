<?php

namespace tests\oihana\api\commands\auth ;

use Closure;
use RuntimeException;
use Throwable;

use DI\Container;

use oihana\api\commands\auth\AuthUsersBackfillLifecycleCommand;
use oihana\commands\enums\ExitCode;

use org\schema\helpers\SchemaResolver;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Symfony\Component\Console\Tester\CommandTester;

/**
 * An `auth:users:backfill-lifecycle` over an ArangoDB double : the count answers the rows it is given, and
 * every write is recorded instead of being run.
 */
final class AuthUsersBackfillLifecycleDoubleCommand extends AuthUsersBackfillLifecycleCommand
{
    /**
     * Creates the command over its database double.
     *
     * @param array<string, mixed>        $init         The init array of the command.
     * @param array<int, mixed>|Throwable $counting     The answer of the count of the users to backfill.
     * @param Throwable|null              $writeFailure What a write throws, or null when writes go through.
     */
    public function __construct
    (
        array                            $init         = [] ,
        private readonly array|Throwable $counting     = [] ,
        private readonly ?Throwable      $writeFailure = null ,
    )
    {
        parent::__construct( 'auth:users:backfill-lifecycle' , new Container() , $init ) ;
    }

    /**
     * The binds of every write, in their order.
     *
     * @var array<int, array<mixed>>
     */
    public array $writes = [] ;

    /**
     * Answers the count of the users to backfill.
     *
     * @return array<int, mixed>
     */
    public function getDocuments
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :array
    {
        if( $this->counting instanceof Throwable )
        {
            throw $this->counting ;
        }

        return $this->counting ;
    }

    /**
     * Records the write, or refuses it.
     */
    public function prepareAndExecute( string $query , array $bindVars = [] , array $options = [] , ?array $optionalBinds = null ) :static
    {
        if( $this->writeFailure !== null )
        {
            throw $this->writeFailure ;
        }

        $this->writes[] = $bindVars ;

        return $this ;
    }
}

/**
 * Tests that `auth:users:backfill-lifecycle` writes only once confirmed, on the users and invitations
 * collections it is given, and writes nothing on a dry run, a refusal, or a count of zero.
 */
#[CoversClass( AuthUsersBackfillLifecycleCommand::class )]
final class AuthUsersBackfillLifecycleCommandTest extends TestCase
{
    private const string INVITATIONS = 'invitations' ;

    private const string USERS = 'users' ;

    public function testYesWritesOnBothCollections() :void
    {
        $command = $this->command( [ 2 ] ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthUsersBackfillLifecycleCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ [ '@collection' => self::USERS , '@invitations' => self::INVITATIONS ] ] , $command->writes ) ;
        $this->assertStringContainsString( 'Found 2 user(s) with at least one missing lifecycle field.' , $output ) ;
        $this->assertStringContainsString( '2 user(s) backfilled.' , $output ) ;
    }

    public function testAnAcceptedPromptWrites() :void
    {
        $command = $this->command( [ 2 ] ) ;

        [ $status , $output ] = $this->backfill( $command , inputs : [ 'yes' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertCount( 1 , $command->writes ) ;
        $this->assertStringContainsString( 'Backfill 2 user(s)' , $output ) ;
    }

    public function testARefusedPromptWritesNothing() :void
    {
        $command = $this->command( [ 2 ] ) ;

        [ $status , $output ] = $this->backfill( $command , inputs : [ 'no' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'Aborted.' , $output ) ;
        $this->assertStringNotContainsString( 'backfilled.' , $output ) ;
    }

    public function testTheDryRunWritesNothing() :void
    {
        $command = $this->command( [ 2 ] ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthUsersBackfillLifecycleCommand::OPTION_DRY_RUN , AuthUsersBackfillLifecycleCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'DRY RUN — no changes will be made.' , $output ) ;
        $this->assertStringContainsString( 'Dry run complete. 2 user(s) would be backfilled.' , $output ) ;
    }

    public function testACountOfZeroWritesNothing() :void
    {
        $command = $this->command( [ 0 ] ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthUsersBackfillLifecycleCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'No users require backfill.' , $output ) ;
    }

    /**
     * A count answering no row at all reads as zero.
     */
    public function testAnEmptyCountWritesNothing() :void
    {
        $command = $this->command( [] ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthUsersBackfillLifecycleCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'No users require backfill.' , $output ) ;
    }

    /**
     * Without both collections, the command warns and succeeds without reading anything.
     */
    public function testAMissingCollectionWarns() :void
    {
        $command = new AuthUsersBackfillLifecycleDoubleCommand
        (
            [ AuthUsersBackfillLifecycleCommand::USERS_COLLECTION => self::USERS ] ,
            new RuntimeException( 'must not be read' )
        ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthUsersBackfillLifecycleCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'Collections not configured' , $output ) ;
        $this->assertStringContainsString( '`' . AuthUsersBackfillLifecycleCommand::INVITATIONS_COLLECTION . '` init keys' , $output ) ;
    }

    public function testAFailingReadFailsTheCommand() :void
    {
        $command = $this->command( new RuntimeException( 'connection refused' ) ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthUsersBackfillLifecycleCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'Backfill failed: connection refused' , $output ) ;
    }

    public function testAFailingWriteFailsTheCommand() :void
    {
        $command = $this->command( [ 2 ] , new RuntimeException( 'write refused' ) ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthUsersBackfillLifecycleCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Backfill failed: write refused' , $output ) ;
        $this->assertStringNotContainsString( 'backfilled.' , $output ) ;
    }

    /**
     * Runs the command, and returns the exit status with the output, its whitespace collapsed so a
     * wrapped line still reads as one. With inputs, the command runs interactively and reads them.
     *
     * @param array<int, string> $options The options switched on, by their name.
     * @param array<int, string> $inputs  The answers to the prompts.
     *
     * @return array{ 0: int, 1: string }
     */
    private function backfill( AuthUsersBackfillLifecycleCommand $command , array $options = [] , array $inputs = [] ) :array
    {
        $tester = new CommandTester( $command ) ;
        $tester->setInputs( $inputs ) ;

        $status = $tester->execute
        (
            array_fill_keys( array_map( fn( string $option ) :string => '--' . $option , $options ) , true ) ,
            [ 'interactive' => $inputs !== [] ]
        ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    /**
     * The command on the users and invitations collections, whose count answers the given rows.
     *
     * @param array<int, mixed>|Throwable $counting
     * @param Throwable|null              $writeFailure
     */
    private function command( array|Throwable $counting , ?Throwable $writeFailure = null ) :AuthUsersBackfillLifecycleDoubleCommand
    {
        return new AuthUsersBackfillLifecycleDoubleCommand
        (
            [
                AuthUsersBackfillLifecycleCommand::INVITATIONS_COLLECTION => self::INVITATIONS ,
                AuthUsersBackfillLifecycleCommand::USERS_COLLECTION       => self::USERS ,
            ] ,
            $counting ,
            $writeFailure
        ) ;
    }
}
