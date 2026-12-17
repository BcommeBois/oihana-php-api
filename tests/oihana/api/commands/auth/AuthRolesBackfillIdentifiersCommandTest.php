<?php

namespace tests\oihana\api\commands\auth ;

use Closure;
use RuntimeException;
use Throwable;

use DI\Container;

use oihana\api\commands\auth\AuthRolesBackfillIdentifiersCommand;
use oihana\commands\enums\ExitCode;

use org\schema\constants\Schema;
use org\schema\helpers\SchemaResolver;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use stdClass;

use Symfony\Component\Console\Tester\CommandTester;

/**
 * An `auth:roles:backfill-identifiers` over an ArangoDB double : the listing answers the rows it is given,
 * and every write is recorded instead of being run.
 */
final class AuthRolesBackfillIdentifiersDoubleCommand extends AuthRolesBackfillIdentifiersCommand
{
    /**
     * Creates the command over its database double.
     *
     * @param array<string, mixed>        $init         The init array of the command.
     * @param array<int, mixed>|Throwable $listing      The answer of the listing of the roles.
     * @param Throwable|null              $writeFailure What a write throws, or null when writes go through.
     */
    public function __construct
    (
        array                            $init         = [] ,
        private readonly array|Throwable $listing      = [] ,
        private readonly ?Throwable      $writeFailure = null ,
    )
    {
        parent::__construct( 'auth:roles:backfill-identifiers' , new Container() , $init ) ;
    }

    /**
     * The binds of every write, in their order.
     *
     * @var array<int, array<mixed>>
     */
    public array $writes = [] ;

    /**
     * Answers the listing of the roles without an identifier.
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
        if( $this->listing instanceof Throwable )
        {
            throw $this->listing ;
        }

        return $this->listing ;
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
 * Tests that `auth:roles:backfill-identifiers` writes only once confirmed, on the configured collection, and
 * writes nothing on a dry run, a refusal, or an empty list.
 */
#[CoversClass( AuthRolesBackfillIdentifiersCommand::class )]
final class AuthRolesBackfillIdentifiersCommandTest extends TestCase
{
    private const string COLLECTION = 'roles' ;

    public function testYesWritesOnTheConfiguredCollection() :void
    {
        $command = $this->command( $this->roles() ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthRolesBackfillIdentifiersCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ [ '@collection' => self::COLLECTION ] ] , $command->writes ) ;
        $this->assertStringContainsString( 'Found 3 role(s) without identifier' , $output ) ;
        $this->assertStringContainsString( 'fictional-role (_key=100001) → identifier will be set to "fictional-role"' , $output ) ;
        $this->assertStringContainsString( 'other-role (_key=100002)' , $output ) ;
        $this->assertStringContainsString( '? (_key=?)' , $output , 'a row without key nor name is still listed' ) ;
        $this->assertStringContainsString( '3 role(s) backfilled.' , $output ) ;
    }

    public function testAnAcceptedPromptWrites() :void
    {
        $command = $this->command( $this->roles() ) ;

        [ $status , $output ] = $this->backfill( $command , inputs : [ 'yes' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertCount( 1 , $command->writes ) ;
        $this->assertStringContainsString( 'Update 3 role(s) with identifier=name?' , $output ) ;
    }

    public function testARefusedPromptWritesNothing() :void
    {
        $command = $this->command( $this->roles() ) ;

        [ $status , $output ] = $this->backfill( $command , inputs : [ 'no' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'Aborted.' , $output ) ;
        $this->assertStringNotContainsString( 'backfilled' , $output ) ;
    }

    public function testTheDryRunWritesNothing() :void
    {
        $command = $this->command( $this->roles() ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthRolesBackfillIdentifiersCommand::OPTION_DRY_RUN , AuthRolesBackfillIdentifiersCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'DRY RUN — no changes will be made.' , $output ) ;
        $this->assertStringContainsString( 'Dry run complete. 3 role(s) would be updated.' , $output ) ;
    }

    public function testNoRoleToBackfillWritesNothing() :void
    {
        $command = $this->command( [] ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthRolesBackfillIdentifiersCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'No roles require backfill.' , $output ) ;
    }

    /**
     * Without a collection, the command warns and succeeds without reading anything.
     */
    public function testAMissingCollectionWarns() :void
    {
        $command = new AuthRolesBackfillIdentifiersDoubleCommand( [] , new RuntimeException( 'must not be read' ) ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthRolesBackfillIdentifiersCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'No roles collection configured' , $output ) ;
        $this->assertStringContainsString( '`' . AuthRolesBackfillIdentifiersCommand::COLLECTION . '` init key' , $output ) ;
    }

    public function testAFailingReadFailsTheCommand() :void
    {
        $command = $this->command( new RuntimeException( 'connection refused' ) ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthRolesBackfillIdentifiersCommand::OPTION_YES ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [] , $command->writes ) ;
        $this->assertStringContainsString( 'Backfill failed: connection refused' , $output ) ;
    }

    public function testAFailingWriteFailsTheCommand() :void
    {
        $command = new AuthRolesBackfillIdentifiersDoubleCommand
        (
            [ AuthRolesBackfillIdentifiersCommand::COLLECTION => self::COLLECTION ] ,
            $this->roles() ,
            new RuntimeException( 'write refused' )
        ) ;

        [ $status , $output ] = $this->backfill( $command , [ AuthRolesBackfillIdentifiersCommand::OPTION_YES ] ) ;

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
    private function backfill( AuthRolesBackfillIdentifiersCommand $command , array $options = [] , array $inputs = [] ) :array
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
     * The command on the roles collection, whose listing answers the given rows.
     *
     * @param array<int, mixed>|Throwable $listing
     */
    private function command( array|Throwable $listing ) :AuthRolesBackfillIdentifiersDoubleCommand
    {
        return new AuthRolesBackfillIdentifiersDoubleCommand( [ AuthRolesBackfillIdentifiersCommand::COLLECTION => self::COLLECTION ] , $listing ) ;
    }

    /**
     * Three roles without identifier : an array row, an object row, and a row without key nor name.
     *
     * @return array<int, mixed>
     */
    private function roles() :array
    {
        $role       = new stdClass() ;
        $role->_key = '100002' ;
        $role->name = 'other-role' ;

        return
        [
            [ Schema::_KEY => '100001' , Schema::NAME => 'fictional-role' ] ,
            $role ,
            [] ,
        ] ;
    }
}
