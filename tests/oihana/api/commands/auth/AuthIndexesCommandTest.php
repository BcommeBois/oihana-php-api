<?php

namespace tests\oihana\api\commands\auth ;

use ReflectionMethod;
use ReflectionProperty;

use oihana\api\commands\auth\AuthIndexesCommand;
use oihana\api\middlewares\AuditLog;
use oihana\arango\clients\collection\Collection;
use oihana\arango\clients\collection\indexes\IndexDefinition;
use oihana\arango\db\options\indexes\IndexOptions;
use oihana\arango\db\options\indexes\PersistentIndexOptions;
use oihana\arango\db\options\indexes\TTLIndexOptions;
use oihana\commands\enums\ExitCode;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use org\schema\constants\Schema;

/**
 * An `auth:indexes` whose ArangoDB refuses the indexes of the collections it is told to.
 */
final class AuthIndexesRefusingCommand extends AuthIndexesCommand
{
    /**
     * The indexes asked, in order : their collection, their fields, and whether they remove what they date.
     *
     * @var list<array{ string, array<int, string>, bool }>
     */
    public array $asked = [] ;

    /**
     * @param array<int, string> $refused The collections whose indexes ArangoDB refuses.
     */
    public function __construct( private readonly array $refused = [] )
    {
        // no-op : the parent constructor would require DI and an ArangoDB connection
    }

    /**
     * @param string|Collection                         $collection
     * @param IndexDefinition|IndexOptions|array<mixed>  $indexOptions
     *
     * @return array<string, mixed>|null
     */
    public function createIndex( string|Collection $collection , IndexDefinition|IndexOptions|array $indexOptions ) :?array
    {
        if( $indexOptions instanceof PersistentIndexOptions || $indexOptions instanceof TTLIndexOptions )
        {
            $this->asked[] = [ (string) $collection , $indexOptions->fields , $indexOptions instanceof TTLIndexOptions ] ;
        }

        return in_array( $collection , $this->refused , true ) ? null : [ 'id' => 'index/1' ] ;
    }
}

/**
 * Tests that `auth:indexes` never announces an index it could not create.
 *
 * The library catches a refusal of ArangoDB — a unique index over duplicated values, a definition
 * clashing with an existing one — logs it and answers `null`. The command used to print nothing for it
 * and end on « Indexes ready. » with exit code 0, which also let `bun auth:materialize` go on.
 */
#[CoversClass( AuthIndexesCommand::class )]
class AuthIndexesCommandTest extends TestCase
{
    /**
     * Nothing is refused : the command says so, and ends well.
     */
    public function testEveryIndexCreatedEndsReady() :void
    {
        [ $status , $output ] = $this->index( new AuthIndexesRefusingCommand() ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Indexes ready.' , $output ) ;
        $this->assertStringNotContainsString( '✗' , $output ) ;
    }

    /**
     * The audit logs are read by account, or all together : each reading has its index, on top of the one that removes them.
     */
    public function testTheAuditLogsAreIndexedByAccountAndByDate() :void
    {
        $command = new AuthIndexesRefusingCommand() ;

        $this->index( $command ) ;

        $this->assertSame
        (
            [
                [ 'audit_logs' , [ AuditLog::PURGE_AT ]              , true  ] ,
                [ 'audit_logs' , [ Schema::AGENT , Schema::CREATED ] , false ] ,
                [ 'audit_logs' , [ Schema::CREATED ]                 , false ] ,
            ] ,
            array_values( array_filter( $command->asked , static fn( array $index ) :bool => $index[ 0 ] === 'audit_logs' ) )
        ) ;
    }

    /**
     * 🚨 The guard itself : a refused index is shown, counted, and fails the command.
     */
    public function testARefusedIndexFailsTheCommand() :void
    {
        [ $status , $output ] = $this->index( new AuthIndexesRefusingCommand( [ 'users' ] ) ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( '✗ Persistent unique index on users.email' , $output ) ;
        $this->assertStringContainsString( '2 index(es) failed' , $output , 'users carries two indexes' ) ;
        $this->assertStringNotContainsString( 'Indexes ready.' , $output ) ;
        $this->assertStringContainsString( '✓ TTL index on sessions' , $output , 'the other collections still get theirs' ) ;
    }

    /**
     * The command keeps its console style from its first run, so the count is read on the command itself.
     */
    public function testASecondRunCountsItsOwnFailuresOnly() :void
    {
        $command = new AuthIndexesRefusingCommand( [ 'users' ] ) ;

        $this->index( $command ) ;
        [ $status ] = $this->index( $command ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( 2 , new ReflectionProperty( AuthIndexesCommand::class , 'failedIndexes' )->getValue( $command ) ) ;
    }

    /**
     * Runs `execute()` on the eight auth collections, and returns the exit status with the output, its
     * whitespace collapsed so a line the console wrapped still reads as one.
     *
     * @param AuthIndexesCommand $command The command to run.
     *
     * @return array{ 0: mixed, 1: string }
     */
    private function index( AuthIndexesCommand $command ) :array
    {
        $command->collections =
        [
            AuthIndexesCommand::AUDIT_LOGS      => 'audit_logs'      ,
            AuthIndexesCommand::INVITATIONS     => 'invitations'     ,
            AuthIndexesCommand::OAUTH_CLIENTS   => 'oauth_clients'   ,
            AuthIndexesCommand::PASSWORD_RESETS => 'password_resets' ,
            AuthIndexesCommand::ROLES           => 'roles'           ,
            AuthIndexesCommand::SERVICES        => 'services'        ,
            AuthIndexesCommand::SESSIONS        => 'sessions'        ,
            AuthIndexesCommand::USERS           => 'users'           ,
        ] ;

        $output = new BufferedOutput() ;
        $status = new ReflectionMethod( $command , 'execute' )->invoke( $command , new ArrayInput( [] ) , $output ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $output->fetch() ) ] ;
    }
}
