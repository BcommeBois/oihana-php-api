<?php

namespace tests\oihana\api\commands\auth ;

use ReflectionMethod;
use ReflectionProperty;

use oihana\api\commands\auth\AuthIndexesCommand;
use oihana\api\middlewares\AuditLog;
use oihana\arango\clients\collection\Collection;
use oihana\arango\clients\collection\indexes\IndexDefinition;
use oihana\arango\clients\exceptions\ArangoException;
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
     * The seconds each TTL index asked waits before it removes a document, by collection.
     *
     * @var array<string, int|float>
     */
    public array $delays = [] ;

    /**
     * The indexes dropped, in order.
     *
     * @var list<string>
     */
    public array $dropped = [] ;

    /**
     * Whether ArangoDB refuses to drop an index.
     */
    public bool $keepsIndexes = false ;

    /**
     * The TTL indexes ArangoDB already has : the seconds each one waits, by identifier, by collection. `null` : it cannot
     * be asked.
     *
     * @var array<string, array<string, int>>|null
     */
    public ?array $stored = [] ;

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

        if( $indexOptions instanceof TTLIndexOptions )
        {
            $this->delays[ (string) $collection ] = $indexOptions->expireAfter ;
        }

        return in_array( $collection , $this->refused , true ) ? null : [ 'id' => 'index/1' ] ;
    }

    /**
     * @param string $id The identifier of the index.
     *
     * @return bool Whether it is dropped.
     */
    protected function dropTtlIndex( string $id ) :bool
    {
        if( $this->keepsIndexes )
        {
            return false ;
        }

        $this->dropped[] = $id ;

        return true ;
    }

    /**
     * @param string $collection The name of the collection.
     *
     * @return array<string, int>
     *
     * @throws ArangoException When {@see self::$stored} is null.
     */
    protected function ttlIndexes( string $collection ) :array
    {
        return $this->stored === null ? throw new ArangoException( 'connection refused' ) : $this->stored[ $collection ] ?? [] ;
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
     * Without a number of days, an ended invitation is never removed, nor a password reset.
     */
    public function testNothingIsRemovedWithoutANumberOfDays() :void
    {
        $command = new AuthIndexesRefusingCommand() ;

        [ $status , $output ] = $this->index( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'audit_logs' => 0 , 'sessions' => 0 ] , $command->delays , 'those carry the date of their removal' ) ;
        $this->assertSame( [] , $command->dropped ) ;
        $this->assertStringContainsString( 'No TTL index on invitations.endTime : an ended document is never removed' , $output ) ;
    }

    /**
     * Each of the two waits for its own number of days after the end.
     */
    public function testAnEndedInvitationIsRemovedAfterItsDays() :void
    {
        $command = new AuthIndexesRefusingCommand() ;
        $command->purgeAfter = [ AuthIndexesCommand::INVITATIONS => 30 , AuthIndexesCommand::PASSWORD_RESETS => 7 ] ;

        [ $status , $output ] = $this->index( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( 2592000 , $command->delays[ 'invitations'     ] ) ;
        $this->assertSame( 604800  , $command->delays[ 'password_resets' ] ) ;
        $this->assertContains( [ 'invitations' , [ Schema::END_TIME ] , true ] , $command->asked ) ;
        $this->assertStringContainsString( '✓ TTL index on invitations.endTime, 30 day(s) after' , $output ) ;
    }

    /**
     * ArangoDB refuses a second TTL index : the former one goes first, and stays when it already waits for the right time.
     */
    public function testAnIndexIsReplacedOnlyWhenTheDaysChange() :void
    {
        $command = new AuthIndexesRefusingCommand() ;
        $command->purgeAfter = [ AuthIndexesCommand::INVITATIONS => 30 , AuthIndexesCommand::PASSWORD_RESETS => 30 ] ;
        $command->stored     = [ 'invitations' => [ 'invitations/1' => 2592000 ] , 'password_resets' => [ 'password_resets/2' => 604800 ] ] ;

        [ $status ] = $this->index( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'password_resets/2' ] , $command->dropped ) ;
        $this->assertSame( 2592000 , $command->delays[ 'password_resets' ] ) ;
    }

    /**
     * 🚨 An index left behind would go on removing what the configuration now says to keep.
     */
    public function testAnIndexIsDroppedWhenNothingIsToBeRemovedAnyMore() :void
    {
        $command = new AuthIndexesRefusingCommand() ;
        $command->purgeAfter = [ AuthIndexesCommand::INVITATIONS => 0 ] ;
        $command->stored     = [ 'invitations' => [ 'invitations/1' => 2592000 ] , 'password_resets' => [ 'password_resets/2' => 0 ] ] ;

        $this->index( $command ) ;

        $this->assertSame( [ 'invitations/1' , 'password_resets/2' ] , $command->dropped ) ;
        $this->assertArrayNotHasKey( 'invitations'     , $command->delays ) ;
        $this->assertArrayNotHasKey( 'password_resets' , $command->delays ) ;
    }

    /**
     * An index that cannot be dropped, or indexes that cannot be read : the command says so, and fails.
     */
    public function testAnIndexThatCannotBeReplacedFailsTheCommand() :void
    {
        $command = new AuthIndexesRefusingCommand() ;
        $command->keepsIndexes = true ;
        $command->purgeAfter   = [ AuthIndexesCommand::INVITATIONS => 30 ] ;
        $command->stored       = [ 'invitations' => [ 'invitations/1' => 604800 ] ] ;

        [ $status , $output ] = $this->index( $command ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( '✗ TTL index on invitations.endTime, the former one cannot be dropped' , $output ) ;
        $this->assertArrayNotHasKey( 'invitations' , $command->delays , 'no second index is asked' ) ;

        $command = new AuthIndexesRefusingCommand() ;
        $command->stored = null ;

        [ $status , $output ] = $this->index( $command ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'the indexes cannot be read : connection refused' , $output ) ;
        $this->assertStringContainsString( '2 index(es) failed' , $output ) ;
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
