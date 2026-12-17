<?php

namespace tests\oihana\api\commands\auth ;

use Closure;
use RuntimeException;
use Throwable;

use DI\Container;

use oihana\api\commands\auth\AuthUsersBackfillMaxLevelCommand;
use oihana\arango\auth\UserMaxLevelResolver;
use oihana\commands\enums\ExitCode;

use org\schema\helpers\SchemaResolver;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Symfony\Component\Console\Tester\CommandTester;

/**
 * An `auth:users:backfill-max-level` over an ArangoDB double : the count answers the rows it is given.
 */
final class AuthUsersBackfillMaxLevelDoubleCommand extends AuthUsersBackfillMaxLevelCommand
{
    /**
     * Creates the command over its database double.
     *
     * @param Container                   $container The container holding the resolver, if any.
     * @param array<string, mixed>        $init      The init array of the command.
     * @param array<int, mixed>|Throwable $counting  The answer of the count of the users to backfill.
     */
    public function __construct
    (
        Container                        $container ,
        array                            $init      = [] ,
        private readonly array|Throwable $counting  = [] ,
    )
    {
        parent::__construct( 'auth:users:backfill-max-level' , $container , $init ) ;
    }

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
}

/**
 * Tests that `auth:users:backfill-max-level` recomputes the levels only once confirmed, and never on a dry
 * run, a refusal, or a count of zero.
 */
#[CoversClass( AuthUsersBackfillMaxLevelCommand::class )]
final class AuthUsersBackfillMaxLevelCommandTest extends TestCase
{
    private const string COLLECTION = 'users' ;

    private const string RESOLVER = 'fictional.userMaxLevelResolver' ;

    public function testYesRecomputesTheLevels() :void
    {
        $resolver = $this->createMock( UserMaxLevelResolver::class ) ;
        $resolver->expects( $this->once() )->method( 'backfillAll' )->willReturn( 2 ) ;

        [ $status , $output ] = $this->backfill( $this->command( $resolver , [ 2 ] ) , [ AuthUsersBackfillMaxLevelCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Found 2 user(s) with a stale or missing maxLevel.' , $output ) ;
        $this->assertStringContainsString( '2 user(s) backfilled.' , $output ) ;
    }

    public function testAnAcceptedPromptRecomputesTheLevels() :void
    {
        $resolver = $this->createMock( UserMaxLevelResolver::class ) ;
        $resolver->expects( $this->once() )->method( 'backfillAll' )->willReturn( 2 ) ;

        [ $status , $output ] = $this->backfill( $this->command( $resolver , [ 2 ] ) , inputs : [ 'yes' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Recompute maxLevel for 2 user(s)?' , $output ) ;
    }

    public function testARefusedPromptWritesNothing() :void
    {
        $resolver = $this->createMock( UserMaxLevelResolver::class ) ;
        $resolver->expects( $this->never() )->method( 'backfillAll' ) ;

        [ $status , $output ] = $this->backfill( $this->command( $resolver , [ 2 ] ) , inputs : [ 'no' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Aborted.' , $output ) ;
    }

    public function testTheDryRunWritesNothing() :void
    {
        $resolver = $this->createMock( UserMaxLevelResolver::class ) ;
        $resolver->expects( $this->never() )->method( 'backfillAll' ) ;

        [ $status , $output ] = $this->backfill
        (
            $this->command( $resolver , [ 2 ] ) ,
            [ AuthUsersBackfillMaxLevelCommand::OPTION_DRY_RUN , AuthUsersBackfillMaxLevelCommand::OPTION_YES ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'DRY RUN — no changes will be made.' , $output ) ;
        $this->assertStringContainsString( 'Dry run complete. 2 user(s) would be backfilled.' , $output ) ;
    }

    /**
     * A count answering no row at all reads as zero : nothing to recompute.
     */
    public function testNoUserToBackfillWritesNothing() :void
    {
        $resolver = $this->createMock( UserMaxLevelResolver::class ) ;
        $resolver->expects( $this->never() )->method( 'backfillAll' ) ;

        [ $status , $output ] = $this->backfill( $this->command( $resolver , [] ) , [ AuthUsersBackfillMaxLevelCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'No users require backfill' , $output ) ;
    }

    /**
     * Without a resolver, the command fails before reading anything.
     */
    public function testAMissingResolverFailsTheCommand() :void
    {
        $command = new AuthUsersBackfillMaxLevelDoubleCommand
        (
            new Container() ,
            [ AuthUsersBackfillMaxLevelCommand::COLLECTION => self::COLLECTION ] ,
            new RuntimeException( 'must not be read' )
        ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthUsersBackfillMaxLevelCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'UserMaxLevelResolver is not available' , $output ) ;
    }

    /**
     * Without a collection, the command warns and succeeds without reading anything.
     */
    public function testAMissingCollectionWarns() :void
    {
        $resolver = $this->createMock( UserMaxLevelResolver::class ) ;
        $resolver->expects( $this->never() )->method( 'backfillAll' ) ;

        $container = new Container() ;
        $container->set( self::RESOLVER , $resolver ) ;

        $command = new AuthUsersBackfillMaxLevelDoubleCommand
        (
            $container ,
            [ AuthUsersBackfillMaxLevelCommand::USER_MAX_LEVEL_RESOLVER => self::RESOLVER ] ,
            new RuntimeException( 'must not be read' )
        ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthUsersBackfillMaxLevelCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'No users collection configured' , $output ) ;
        $this->assertStringContainsString( '`' . AuthUsersBackfillMaxLevelCommand::COLLECTION . '` init key' , $output ) ;
    }

    public function testAFailingReadFailsTheCommand() :void
    {
        $resolver = $this->createMock( UserMaxLevelResolver::class ) ;
        $resolver->expects( $this->never() )->method( 'backfillAll' ) ;

        [ $status , $output ] = $this->backfill
        (
            $this->command( $resolver , new RuntimeException( 'connection refused' ) ) ,
            [ AuthUsersBackfillMaxLevelCommand::OPTION_YES ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Backfill failed: connection refused' , $output ) ;
    }

    public function testAFailingRecomputeFailsTheCommand() :void
    {
        $resolver = $this->createMock( UserMaxLevelResolver::class ) ;
        $resolver->expects( $this->once() )->method( 'backfillAll' )->willThrowException( new RuntimeException( 'write refused' ) ) ;

        [ $status , $output ] = $this->backfill( $this->command( $resolver , [ 2 ] ) , [ AuthUsersBackfillMaxLevelCommand::OPTION_YES ] ) ;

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
    private function backfill( AuthUsersBackfillMaxLevelCommand $command , array $options = [] , array $inputs = [] ) :array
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
     * The command on the users collection, with the given resolver, whose count answers the given rows.
     *
     * @param UserMaxLevelResolver        $resolver
     * @param array<int, mixed>|Throwable $counting
     */
    private function command( UserMaxLevelResolver $resolver , array|Throwable $counting ) :AuthUsersBackfillMaxLevelDoubleCommand
    {
        $container = new Container() ;
        $container->set( self::RESOLVER , $resolver ) ;

        return new AuthUsersBackfillMaxLevelDoubleCommand
        (
            $container ,
            [
                AuthUsersBackfillMaxLevelCommand::COLLECTION              => self::COLLECTION ,
                AuthUsersBackfillMaxLevelCommand::USER_MAX_LEVEL_RESOLVER => self::RESOLVER ,
            ] ,
            $counting
        ) ;
    }
}
