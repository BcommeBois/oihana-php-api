<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthSyncPoliciesCommand;
use oihana\arango\clients\Database;
use oihana\arango\clients\transaction\Transaction;
use oihana\arango\db\ArangoDB;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\commands\enums\ExitCode;
use oihana\interfaces\Invalidable;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

use stdClass;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

use Throwable;

/**
 * What the `rbac` double of {@see AuthSyncPoliciesCommandTest} records : the transaction scope, the
 * truncates, the queries run, the rows and the collection an insert query binds, the commit.
 */
final class AuthSyncPoliciesJournal
{
    public ?string $collection = null ;

    public bool $committed = false ;

    /** @var array<int, string>|null */
    public ?array $exclusive = null ;

    /** @var array<int, mixed> */
    public array $inserted = [] ;

    /** @var array<int, string> */
    public array $queries = [] ;

    /** @var array<int, bool> Whether the write was committed, at each raise of the policy version. */
    public array $versionRaises = [] ;

    public int $truncated = 0 ;
}

/**
 * Tests that `auth:sync:policies` never loses a rule on its way to `rbac`.
 *
 * The command is built without its DI-heavy constructor. Its models are `Documents` / `Edges`
 * subclasses that answer from fixtures, and the `rbac` model records what it is asked to write —
 * the pattern of `AuditLogTest`. The transaction is a `Database` subclass that records its scope,
 * runs the callback, and marks the commit only when the callback returns.
 */
#[CoversClass( AuthSyncPoliciesCommand::class )]
class AuthSyncPoliciesCommandTest extends TestCase
{
    public function testABaseRoleHeldByNoRoleStopsTheSyncBeforeRbacIsTouched() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $command = $this->command
        ([
            'baseRole'        => 'nobody' ,
            'rbacModel'       => $this->rbac( $journal ) ,
            'roleHasPolicies' => $this->edges() ,
            'rolesModel'      => $this->documents([ $this->role( 'r1' , 'role_r1' , name : 'seller' ) ]) ,
            'usersModel'      => $this->documents() ,
        ]) ;

        [ $status , $output ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( 0  , $journal->truncated ) ;
        $this->assertSame( [] , $journal->queries ) ;
        $this->assertStringContainsString( 'No role is named "nobody", the base role' , $output ) ;
    }

    public function testAFailedEdgeReadStopsTheSyncBeforeRbacIsTouched() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $command = $this->command
        ([
            'rbacModel'       => $this->rbac( $journal ) ,
            'roleHasPolicies' => $this->edges( failure : new RuntimeException( 'connection lost' ) ) ,
            'rolesModel'      => $this->documents([ $this->role( 'r1' , 'sales' ) ]) ,
            'usersModel'      => $this->documents() ,
        ]) ;

        [ $status , $output ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertNull( $journal->exclusive ) ;
        $this->assertSame( 0  , $journal->truncated ) ;
        $this->assertSame( [] , $journal->queries ) ;
        $this->assertStringContainsString( 'The policies of the role r1 could not be read: connection lost' , $output ) ;
    }

    public function testAFailedSyncLeavesThePolicyVersionAlone() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $command = $this->command
        ([
            'policyVersion' => $this->version( $journal ) ,
            'rbacModel'     => $this->rbac( $journal , truncates : false ) ,
            'rolesModel'    => $this->documents([ $this->role( 'r1' , 'sales' , [ $this->permission( '/things' , 'GET' , 'allow' ) ] ) ]) ,
            'usersModel'    => $this->documents() ,
        ]) ;

        [ $status ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [] , $journal->versionRaises , 'rbac keeps its previous rules : so do the cached decisions' ) ;
    }

    public function testAFailedTruncateAbortsTheWriteBeforeAnyInsert() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $command = $this->command
        ([
            'rbacModel'  => $this->rbac( $journal , truncates : false ) ,
            'rolesModel' => $this->documents([ $this->role( 'r1' , 'sales' , [ $this->permission( '/things' , 'GET' , 'allow' ) ] ) ]) ,
            'usersModel' => $this->documents() ,
        ]) ;

        [ $status , $output ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( 1  , $journal->truncated ) ;
        $this->assertSame( [] , $journal->queries ) ;
        $this->assertFalse( $journal->committed ) ;
        $this->assertStringContainsString( 'The rbac collection could not be truncated.' , $output ) ;
    }

    public function testAPermissionGrantedDirectlyAndThroughAPolicyIsWrittenOnce() :void
    {
        $journal    = new AuthSyncPoliciesJournal() ;
        $permission = $this->permission( '/things' , 'GET' , 'allow' ) ;

        $command = $this->command
        ([
            'permissionsModel'     => $this->documents( byKey : [ 'p1' => $permission ] ) ,
            'policyHasPermissions' => $this->edges([ 'policies/pol1' => [ 'permissions/p1' ] ]) ,
            'rbacModel'            => $this->rbac( $journal ) ,
            'roleHasPolicies'      => $this->edges([ 'roles/r1' => [ 'policies/pol1' ] ]) ,
            'rolesModel'           => $this->documents([ $this->role( 'r1' , 'sales' , [ $permission ] ) ]) ,
            'usersModel'           => $this->documents() ,
        ]) ;

        [ $status ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame
        (
            [ [ 'ptype' => 'p' , 'v0' => 'sales' , 'v1' => 'default-api' , 'v2' => '/things' , 'v3' => 'GET' , 'v4' => 'allow' ] ] ,
            $journal->inserted
        ) ;
    }

    public function testARolePolicyIsExpandedIntoTheRulesOfItsPermissions() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $command = $this->command
        ([
            'permissionsModel'     => $this->documents( byKey :
            [
                'k1' => $this->permission( '/things' , 'GET'  , 'allow' ) ,
                'k2' => $this->permission( '/things' , 'POST' , 'allow' ) ,
            ]) ,
            'policyHasPermissions' => $this->edges([ 'policies/p1' => [ 'permissions/k1' , 'permissions/k2' , 'permissions/k1' ] ]) ,
            'rbacModel'            => $this->rbac( $journal ) ,
            'roleHasPolicies'      => $this->edges([ 'roles/r1' => [ 'policies/p1' , 'policies/p1' ] ]) ,
            'rolesModel'           => $this->documents([ $this->role( 'r1' , 'sales' ) ]) ,
            'usersModel'           => $this->documents() ,
        ]) ;

        [ $status ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame
        (
            [
                [ 'ptype' => 'p' , 'v0' => 'sales' , 'v1' => 'default-api' , 'v2' => '/things' , 'v3' => 'GET'  , 'v4' => 'allow' ] ,
                [ 'ptype' => 'p' , 'v0' => 'sales' , 'v1' => 'default-api' , 'v2' => '/things' , 'v3' => 'POST' , 'v4' => 'allow' ] ,
            ] ,
            $journal->inserted ,
            'one rule per permission of the policy, a permission or a policy listed twice written once'
        ) ;
    }

    public function testAServicePolicyIsExpandedUnderTheServiceSubject() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;
        $service = new stdClass() ;

        $service->_key = 's1' ;

        $command = $this->command
        ([
            'permissionsModel'     => $this->documents( byKey : [ 'k1' => $this->permission( '/things' , 'GET' , 'allow' ) ] ) ,
            'policyHasPermissions' => $this->edges([ 'policies/p1' => [ 'permissions/k1' ] ]) ,
            'rbacModel'            => $this->rbac( $journal ) ,
            'rolesModel'           => $this->documents() ,
            'serviceHasPolicies'   => $this->edges([ 'services/s1' => [ 'policies/p1' ] ]) ,
            'servicesModel'        => $this->documents([ $service ]) ,
            'usersModel'           => $this->documents() ,
        ]) ;

        [ $status ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame
        (
            [ [ 'ptype' => 'p' , 'v0' => 'service:s1' , 'v1' => 'default-api' , 'v2' => '/things' , 'v3' => 'GET' , 'v4' => 'allow' ] ] ,
            $journal->inserted
        ) ;
    }

    public function testARebuildFailsWithoutWritingWhenTheLockIsTaken() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;
        $factory = new LockFactory( new InMemoryStore() ) ;

        $command = $this->command
        ([
            'rbacModel'  => $this->rbac( $journal ) ,
            'rolesModel' => $this->documents([ $this->role( 'r1' , 'sales' , [ $this->permission( '/things' , 'GET' , 'allow' ) ] ) ]) ,
            'usersModel' => $this->documents() ,
        ]) ;

        new ReflectionProperty( AuthSyncPoliciesCommand::class , 'lockFactory' )->setValue( $command , $factory ) ;

        $taken = $factory->createLock( AuthSyncPoliciesCommand::LOCK ) ;
        $taken->acquire() ;

        [ $status , $output ] = $this->sync( $command ) ;

        $taken->release() ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( 0 , $journal->truncated ) ;
        $this->assertStringContainsString( 'A doctor or another rebuild of the Casbin rules is running' , $output ) ;
    }

    public function testASuccessfulSyncRaisesThePolicyVersionOnceTheRulesAreCommitted() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $command = $this->command
        ([
            'policyVersion' => $this->version( $journal ) ,
            'rbacModel'     => $this->rbac( $journal ) ,
            'rolesModel'    => $this->documents([ $this->role( 'r1' , 'sales' , [ $this->permission( '/things' , 'GET' , 'allow' ) ] ) ]) ,
            'usersModel'    => $this->documents() ,
        ]) ;

        [ $status , $output ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ true ] , $journal->versionRaises , 'raised once, after the commit' ) ;
        $this->assertStringNotContainsString( 'The decision cache was not invalidated' , $output ) ;
    }

    public function testTheRulesAreWrittenByOneQueryInOneTransactionHoldingRbac() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $command = $this->command
        ([
            'rbacModel'  => $this->rbac( $journal ) ,
            'rolesModel' => $this->documents
            ([
                $this->role( 'r1' , 'sales' , [ $this->permission( '/things' , 'GET' , 'allow' ) , $this->permission( '/things' , 'POST' , 'allow' ) ] ) ,
            ]) ,
            'usersModel' => $this->documents() ,
        ]) ;

        [ $status ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'rbac' ] , $journal->exclusive ) ;
        $this->assertSame( 1 , $journal->truncated ) ;
        $this->assertCount( 1 , $journal->queries ) ;
        $this->assertSame( 'rbac' , $journal->collection ) ;
        $this->assertCount( 2 , $journal->inserted ) ;
        $this->assertTrue( $journal->committed ) ;
    }

    public function testTwoPermissionsOnTheSameRouteWithDifferentEffectsAreBothWritten() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $command = $this->command
        ([
            'rbacModel'  => $this->rbac( $journal ) ,
            'rolesModel' => $this->documents
            ([
                $this->role( 'r1' , 'sales' , [ $this->permission( '/things' , 'GET' , 'allow' ) , $this->permission( '/things' , 'GET' , 'deny' ) ] ) ,
            ]) ,
            'usersModel' => $this->documents() ,
        ]) ;

        [ $status ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'allow' , 'deny' ] , array_column( $journal->inserted , 'v4' ) ) ;
    }

    public function testEveryRoleButTheBaseRoleInheritsFromIt() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $legacy       = new stdClass() ;
        $legacy->_key = 'r2' ;
        $legacy->name = 'editor' ;

        $command = $this->command
        ([
            'baseRole'        => 'guest' ,
            'domain'          => 'my-api' ,
            'rbacModel'       => $this->rbac( $journal ) ,
            'roleHasPolicies' => $this->edges() ,
            'rolesModel'      => $this->documents
            ([
                $this->role( 'g1' , 'guest'   , name : 'guest'  ) ,
                $this->role( 'r1' , 'role_r1' , name : 'seller' ) ,
                $legacy ,
            ]) ,
            'usersModel'      => $this->documents() ,
        ]) ;

        [ $status , $output ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame
        (
            [
                [ 'ptype' => 'g' , 'v0' => 'role_r1' , 'v1' => 'guest' , 'v2' => 'my-api' ] ,
                [ 'ptype' => 'g' , 'v0' => 'editor'  , 'v1' => 'guest' , 'v2' => 'my-api' ] ,
            ] ,
            $journal->inserted
        ) ;
        $this->assertStringContainsString( '2 role(s) inherit from guest' , $output ) ;
    }

    public function testWithoutABaseRoleNoRoleInherits() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $command = $this->command
        ([
            'rbacModel'       => $this->rbac( $journal ) ,
            'roleHasPolicies' => $this->edges() ,
            'rolesModel'      => $this->documents([ $this->role( 'g1' , 'guest' , name : 'guest' ) , $this->role( 'r1' , 'role_r1' , name : 'seller' ) ]) ,
            'usersModel'      => $this->documents() ,
        ]) ;

        [ $status , $output ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $journal->inserted ) ;
        $this->assertStringContainsString( 'no base role : no role inherits' , $output ) ;
    }

    public function testWithoutAPolicyVersionTheSyncWarnsAndStillSucceeds() :void
    {
        $journal = new AuthSyncPoliciesJournal() ;

        $command = $this->command
        ([
            'rbacModel'  => $this->rbac( $journal ) ,
            'rolesModel' => $this->documents([ $this->role( 'r1' , 'sales' , [ $this->permission( '/things' , 'GET' , 'allow' ) ] ) ]) ,
            'usersModel' => $this->documents() ,
        ]) ;

        [ $status , $output ] = $this->sync( $command ) ;

        $this->assertSame( ExitCode::SUCCESS , $status , 'the rules are written : only the cache lags' ) ;
        $this->assertTrue( $journal->committed ) ;
        $this->assertStringContainsString( 'The decision cache was not invalidated: the API may serve the previous rules until the cache lifetime ends.' , $output ) ;
    }

    /**
     * Builds the command without its constructor and sets the given properties.
     *
     * @param array<string, mixed> $properties The command properties, by name.
     */
    private function command( array $properties ) :AuthSyncPoliciesCommand
    {
        $reflection = new ReflectionClass( AuthSyncPoliciesCommand::class ) ;
        $command    = $reflection->newInstanceWithoutConstructor() ;

        foreach( $properties as $name => $value )
        {
            $reflection->getProperty( $name )->setValue( $command , $value ) ;
        }

        return $command ;
    }

    /**
     * A documents model that lists the given rows and gets a document by its key.
     *
     * @param array<int, object>    $rows  What `list()` answers.
     * @param array<string, object> $byKey What `get()` answers, by `Arango::VALUE`.
     */
    private function documents( array $rows = [] , array $byKey = [] ) :Documents
    {
        return new class( $rows , $byKey ) extends Documents
        {
            /**
             * @param array<int, object>    $fixtureRows
             * @param array<string, object> $fixtureByKey
             */
            public function __construct( private readonly array $fixtureRows , private readonly array $fixtureByKey )
            {
                // no-op : the Documents parent constructor would require DI
            }

            /**
             * @param array<string, mixed> $init
             */
            public function get( array $init = [] ) :?object
            {
                $key = $init[ Arango::VALUE ] ?? null ;

                return is_string( $key ) ? $this->fixtureByKey[ $key ] ?? null : null ;
            }

            /**
             * @param array<string, mixed> $init
             * @return array<int, object>
             */
            public function list( array $init = [] ) :array
            {
                return $this->fixtureRows ;
            }
        } ;
    }

    /**
     * An edges model that lists the `_to` ends of the edges leaving the bound `_from`, or fails.
     *
     * @param array<string, array<int, string>> $targets The `_to` ids, by `_from` id.
     * @param Throwable|null                    $failure Thrown by `list()` when set.
     */
    private function edges( array $targets = [] , ?Throwable $failure = null ) :Edges
    {
        return new class( $targets , $failure ) extends Edges
        {
            /**
             * @param array<string, array<int, string>> $fixtureTargets
             */
            public function __construct( private readonly array $fixtureTargets , private readonly ?Throwable $fixtureFailure )
            {
                // no-op : the Edges parent constructor would require DI
            }

            public function __destruct()
            {
                // no-op : the parent releases vertex signals this double never connected
            }

            /**
             * @param array<string, mixed> $init
             * @return array<int, object>
             */
            public function list( array $init = [] ) :array
            {
                if( $this->fixtureFailure !== null )
                {
                    throw $this->fixtureFailure ;
                }

                $binds = $init[ Arango::BINDS ] ?? [] ;
                $from  = is_array( $binds ) ? current( $binds ) : null ;
                $edges = [] ;

                foreach( is_string( $from ) ? $this->fixtureTargets[ $from ] ?? [] : [] as $to )
                {
                    $edge        = new stdClass() ;
                    $edge->_from = $from ;
                    $edge->_to   = $to ;
                    $edges[]     = $edge ;
                }

                return $edges ;
            }
        } ;
    }

    private function permission( string $object , string $action , string $effect ) :stdClass
    {
        $permission         = new stdClass() ;
        $permission->object = $object ;
        $permission->action = $action ;
        $permission->effect = $effect ;

        return $permission ;
    }

    /**
     * The `rbac` model, whose database runs the transaction callback and records into the journal.
     *
     * @param AuthSyncPoliciesJournal $journal   The journal to record into.
     * @param bool                    $truncates What `truncate()` answers.
     */
    private function rbac( AuthSyncPoliciesJournal $journal , bool $truncates = true ) :Documents
    {
        $database = new readonly class( $journal ) extends Database
        {
            public function __construct( private AuthSyncPoliciesJournal $journal )
            {
                // no-op : no client, the transaction never leaves the test
            }

            /**
             * @param callable(Transaction): mixed $callback
             * @param array<int, string>           $write
             * @param array<int, string>           $read
             * @param array<int, string>           $exclusive
             * @param array<string, mixed>         $options
             */
            public function withTransaction( callable $callback , array $write = [] , array $read = [] , array $exclusive = [] , array $options = [] ) :mixed
            {
                $this->journal->exclusive = $exclusive ;

                $result = $callback( new Transaction( $this , 'test' ) ) ;

                $this->journal->committed = true ;

                return $result ;
            }
        } ;

        $arangodb = new class( $database ) extends ArangoDB
        {
            public function __construct( private readonly Database $fixtureDatabase )
            {
                // no-op : no client, the transaction never leaves the test
            }

            public function database() :Database
            {
                return $this->fixtureDatabase ;
            }
        } ;

        return new class( $arangodb , $journal , $truncates ) extends Documents
        {
            public function __construct( private readonly ArangoDB $fixtureArangoDB , private readonly AuthSyncPoliciesJournal $journal , private readonly bool $truncates )
            {
                $this->collection = 'rbac' ;
                $this->initializeQueryID( null ) ;
            }

            public function getDatabase() :ArangoDB
            {
                return $this->fixtureArangoDB ;
            }

            /**
             * Records the query, and — when it has the shape `FOR x IN @rows INSERT x INTO @@collection` —
             * the rows and the collection it binds.
             *
             * @param array<string, mixed>    $bindVars
             * @param array<string, mixed>    $options
             * @param array<int, string>|null $optionalBinds
             */
            public function prepareAndExecute( string $query , array $bindVars = [] , array $options = [] , ?array $optionalBinds = null ) :static
            {
                $this->journal->queries[] = $query ;

                if( preg_match( '/^FOR (\w+) IN @(\w+) INSERT \1 INTO @(@\w+)$/' , $query , $matches ) === 1 )
                {
                    $rows       = $bindVars[ $matches[ 2 ] ] ?? [] ;
                    $collection = $bindVars[ $matches[ 3 ] ] ?? null ;

                    $this->journal->inserted   = is_array( $rows ) ? array_values( $rows ) : [] ;
                    $this->journal->collection = is_string( $collection ) ? $collection : null ;
                }

                return $this ;
            }

            /**
             * @param array<string, mixed> $init
             */
            public function truncate( array $init = [] ) :bool
            {
                $this->journal->truncated++ ;

                return $this->truncates ;
            }
        } ;
    }

    /**
     * @param array<int, object> $permissions
     * @param string|null        $name        The name of the role, when the test reads it.
     */
    private function role( string $key , string $identifier , array $permissions = [] , ?string $name = null ) :stdClass
    {
        $role              = new stdClass() ;
        $role->_key        = $key ;
        $role->identifier  = $identifier ;
        $role->permissions = $permissions ;

        if( $name !== null )
        {
            $role->name = $name ;
        }

        return $role ;
    }

    /**
     * A policy version that records, at each raise, whether the write was already committed.
     *
     * @param AuthSyncPoliciesJournal $journal The journal to record into.
     */
    private function version( AuthSyncPoliciesJournal $journal ) :Invalidable
    {
        return new readonly class( $journal ) implements Invalidable
        {
            public function __construct( private AuthSyncPoliciesJournal $journal ) {}

            public function invalidate() :void
            {
                $this->journal->versionRaises[] = $this->journal->committed ;
            }
        } ;
    }

    /**
     * Runs `execute()` and returns the exit status with the output, its whitespace collapsed so a
     * message the console wrapped still reads on one line.
     *
     * @return array{ 0: mixed, 1: string }
     */
    private function sync( AuthSyncPoliciesCommand $command ) :array
    {
        $output = new BufferedOutput() ;
        $status = new ReflectionMethod( $command , 'execute' )->invoke( $command , new ArrayInput([]) , $output ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $output->fetch() ) ] ;
    }
}
