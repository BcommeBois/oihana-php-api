<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthPoliciesDoctorCommand;
use oihana\api\commands\auth\AuthSyncPoliciesCommand;
use oihana\arango\clients\Database;
use oihana\arango\clients\transaction\Transaction;
use oihana\arango\db\ArangoDB;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;
use oihana\interfaces\Invalidable;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Log\AbstractLogger;

use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

use stdClass;
use Stringable;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * What the doubles of {@see AuthPoliciesDoctorCommandTest} record : the rows written to `rbac`,
 * the truncates, the raises of the policy version, the emails sent and the lines logged.
 */
final class AuthPoliciesDoctorJournal
{
    /** @var array<int, Email> */
    public array $emails = [] ;

    /** @var array<int, mixed> */
    public array $inserted = [] ;

    /** @var array<int, string> */
    public array $logged = [] ;

    public int $truncated = 0 ;

    public int $versionRaises = 0 ;
}

/**
 * Tests that `auth:policies:doctor` sees every drift of `rbac` from the graph, repairs it only
 * with `--apply`, and never "repairs" a right changed while it compares.
 *
 * The command is built without its DI-heavy constructor, as in {@see AuthSyncPoliciesCommandTest} :
 * its models are `Documents` subclasses answering from fixtures, and `rbac` records what it is asked
 * to write. The graph gives one rule (`sales` may `GET /things`) and one grouping (`u1` is `sales`).
 */
#[CoversClass( AuthPoliciesDoctorCommand::class )]
class AuthPoliciesDoctorCommandTest extends TestCase
{
    private const array RULE     = [ 'ptype' => 'p' , 'v0' => 'sales' , 'v1' => 'default-api' , 'v2' => '/things' , 'v3' => 'GET' , 'v4' => 'allow' ] ;
    private const array GROUPING = [ 'ptype' => 'g' , 'v0' => 'u1'    , 'v1' => 'sales'       , 'v2' => 'default-api' ] ;

    public function testADriftIsNotRepairedWithoutApply() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;

        [ $status , $output ] = $this->check( $this->doctor( $journal , [ self::GROUPING ] ) , apply : false ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( 0  , $journal->truncated ) ;
        $this->assertSame( 0  , $journal->versionRaises ) ;
        $this->assertSame( [] , $journal->emails ) ;
        $this->assertStringContainsString( '1 row(s) missing from rbac' , $output ) ;
        $this->assertStringContainsString( 'p, sales, default-api, /things, GET, allow' , $output ) ;
        $this->assertStringContainsString( 'Run again with --apply' , $output ) ;
    }

    public function testADuplicatedRowOfRbacCountsAsOneRowTooMany() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;

        [ $status , $output ] = $this->check( $this->doctor( $journal , [ self::RULE , self::RULE , self::GROUPING ] ) , apply : false ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( '0 row(s) missing from rbac' , $output ) ;
        $this->assertStringContainsString( '1 row(s) too many in rbac' , $output ) ;
    }

    public function testAMissingGroupingIsSeen() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;

        [ $status , $output ] = $this->check( $this->doctor( $journal , [ self::RULE ] ) , apply : false ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'g, u1, sales, default-api' , $output ) ;
    }

    public function testARepairRewritesRbacRaisesTheVersionLogsAndEmails() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;

        [ $status , $output ] = $this->check( $this->doctor( $journal , [ self::GROUPING ] ) , apply : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( 1 , $journal->truncated ) ;
        $this->assertSame( [ self::RULE , self::GROUPING ] , $journal->inserted ) ;
        $this->assertSame( 1 , $journal->versionRaises ) ;
        $this->assertCount( 1 , $journal->logged ) ;
        $this->assertStringContainsString( '1 row(s) put back, 0 taken out' , $journal->logged[ 0 ] ) ;
        $this->assertCount( 1 , $journal->emails ) ;
        $this->assertSame( '[STAGING] Droits Casbin réparés : 1 remise(s), 0 retirée(s)' , $journal->emails[ 0 ]->getSubject() ) ;
        $this->assertStringContainsString( '+ p, sales, default-api, /things, GET, allow' , (string) $journal->emails[ 0 ]->getTextBody() ) ;
        $this->assertStringContainsString( 'The Casbin copy is repaired' , $output ) ;
    }

    public function testTheEmailOpensOnTheEnvironmentTheMachineAndTheInstance() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;

        $this->check( $this->doctor( $journal , [ self::GROUPING ] ) , apply : true ) ;

        $this->assertSame( 'STAGING — ' . gethostname() . ' — /srv/example/api' , explode( "\n" , (string) $journal->emails[ 0 ]->getTextBody() )[ 0 ] ) ;
    }

    public function testTheNameOfTheMachineComesBeforeItsSystemName() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;
        $doctor  = $this->doctor( $journal , [ self::GROUPING ] ) ;

        $this->set( $doctor , 'alerts' , [ 'enabled' => true , 'emails' => [ 'ops@example.com' ] , 'environment' => 'staging' , 'machine' => 'example-vm' ] ) ;

        $this->check( $doctor , apply : true ) ;

        $this->assertSame( 'STAGING — example-vm (' . gethostname() . ') — /srv/example/api' , explode( "\n" , (string) $journal->emails[ 0 ]->getTextBody() )[ 0 ] ) ;
    }

    public function testARowTooManyIsTakenOut() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;
        $stale   = [ 'ptype' => 'p' , 'v0' => 'gone' , 'v1' => 'default-api' , 'v2' => '/things' , 'v3' => 'DELETE' , 'v4' => 'allow' ] ;

        [ $status ] = $this->check( $this->doctor( $journal , [ self::RULE , self::GROUPING , $stale ] ) , apply : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ self::RULE , self::GROUPING ] , $journal->inserted ) ;
        $this->assertStringContainsString( '- p, gone, default-api, /things, DELETE, allow' , (string) $journal->emails[ 0 ]->getTextBody() ) ;
    }

    public function testARightChangedDuringTheComparisonIsNeverRepaired() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;
        $doctor  = $this->doctor( $journal , [ self::RULE , self::GROUPING ] ) ;

        // The administrator gives `sales` a second permission between the two readings of the graph.
        $this->set( $doctor , 'rolesModel' , $this->documents
        (
            [ $this->role( 'sales' , [ $this->permission( '/things' , 'GET' ) ] ) ] ,
            [ $this->role( 'sales' , [ $this->permission( '/things' , 'GET' ) , $this->permission( '/things' , 'POST' ) ] ) ] ,
        )) ;

        [ $status , $output ] = $this->check( $doctor , apply : true ) ;

        // First reading : rbac is right. The drift seen comes from a reading made after the change.
        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'The Casbin copy is right' , $output ) ;

        $journal = new AuthPoliciesDoctorJournal() ;
        $doctor  = $this->doctor( $journal , [ self::GROUPING ] ) ;

        $this->set( $doctor , 'rolesModel' , $this->documents
        (
            [ $this->role( 'sales' , [ $this->permission( '/things' , 'GET' ) ] ) ] ,
            [ $this->role( 'sales' , [ $this->permission( '/things' , 'GET' ) , $this->permission( '/things' , 'POST' ) ] ) ] ,
        )) ;

        [ $status , $output ] = $this->check( $doctor , apply : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( 0  , $journal->truncated , 'nothing is repaired : the graph moved' ) ;
        $this->assertSame( 0  , $journal->versionRaises ) ;
        $this->assertSame( [] , $journal->emails ) ;
        $this->assertStringContainsString( 'The graph changed during the comparison' , $output ) ;
    }

    public function testARightCopyWritesNothing() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;

        [ $status , $output ] = $this->check( $this->doctor( $journal , [ self::GROUPING , self::RULE ] ) , apply : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( 0  , $journal->truncated ) ;
        $this->assertSame( 0  , $journal->versionRaises , 'the decision cache is kept' ) ;
        $this->assertSame( [] , $journal->emails ) ;
        $this->assertSame( [] , $journal->logged ) ;
        $this->assertStringContainsString( 'The Casbin copy is right : 2 rows' , $output ) ;
    }

    public function testAnUnreadableRbacWritesNothingAndFails() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;

        [ $status , $output ] = $this->check( $this->doctor( $journal , null ) , apply : true ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( 0 , $journal->truncated ) ;
        $this->assertStringContainsString( 'nothing checked : connection lost' , $output ) ;
    }

    public function testSameTotalsButWrongRowsAreBothSeen() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;
        $wrong   = [ 'ptype' => 'p' , 'v0' => 'sales' , 'v1' => 'default-api' , 'v2' => '/things' , 'v3' => 'POST' , 'v4' => 'allow' ] ;

        [ $status , $output ] = $this->check( $this->doctor( $journal , [ $wrong , self::GROUPING ] ) , apply : false ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( '1 row(s) missing from rbac' , $output ) ;
        $this->assertStringContainsString( '1 row(s) too many in rbac'  , $output ) ;
    }

    public function testTheDoctorStopsInSuccessWhenTheLockIsTaken() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;
        $doctor  = $this->doctor( $journal , [ self::GROUPING ] ) ;
        $factory = new LockFactory( new InMemoryStore() ) ;

        new ReflectionProperty( AuthSyncPoliciesCommand::class , 'lockFactory' )->setValue( $doctor , $factory ) ;

        $taken = $factory->createLock( AuthSyncPoliciesCommand::LOCK ) ;
        $taken->acquire() ;

        $input  = new ArrayInput( [ '--apply' => true ] , new InputDefinition([ new InputOption( AuthPoliciesDoctorCommand::OPTION_APPLY , null , InputOption::VALUE_NONE ) ]) ) ;
        $output = new BufferedOutput() ;
        $status = new ReflectionMethod( $doctor , 'execute' )->invoke( $doctor , $input , $output ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( 0 , $journal->truncated , 'nothing is checked nor written while a rebuild runs' ) ;
        $this->assertStringContainsString( 'A rebuild or another doctor of the Casbin rules is running' , (string) preg_replace( '/\s+/' , ' ' , $output->fetch() ) ) ;

        $taken->release() ;
    }

    public function testWithoutAlertsTheRepairStillHappens() :void
    {
        $journal = new AuthPoliciesDoctorJournal() ;
        $doctor  = $this->doctor( $journal , [ self::GROUPING ] ) ;

        $this->set( $doctor , 'alerts' , [ 'enabled' => false , 'emails' => [ 'ops@example.com' ] ] ) ;

        [ $status , $output ] = $this->check( $doctor , apply : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( 1  , $journal->truncated ) ;
        $this->assertSame( [] , $journal->emails ) ;
        $this->assertStringContainsString( 'No alert sent' , $output ) ;
    }

    /**
     * Runs the comparison and returns the exit code with the output, its whitespace collapsed.
     *
     * @return array{ 0: int, 1: string }
     */
    private function check( AuthPoliciesDoctorCommand $doctor , bool $apply ) :array
    {
        $output = new BufferedOutput() ;
        $status = new ReflectionMethod( $doctor , 'check' )->invoke( $doctor , new SymfonyStyle( new ArrayInput( [] ) , $output ) , $apply ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $output->fetch() ) ] ;
    }

    /**
     * A doctor over a graph that gives {@see self::RULE} and {@see self::GROUPING}, and a `rbac` that
     * holds `$rbac` (null : rbac cannot be read).
     *
     * @param array<int, array<string, string>>|null $rbac
     */
    private function doctor( AuthPoliciesDoctorJournal $journal , ?array $rbac ) :AuthPoliciesDoctorCommand
    {
        $doctor = new ReflectionClass( AuthPoliciesDoctorCommand::class )->newInstanceWithoutConstructor() ;

        $user           = new stdClass() ;
        $user->identifier = 'u1' ;
        $user->roles      = [ $this->role( 'sales' ) ] ;

        $this->set( $doctor , 'rolesModel'    , $this->documents( [ $this->role( 'sales' , [ $this->permission( '/things' , 'GET' ) ] ) ] ) ) ;
        $this->set( $doctor , 'usersModel'    , $this->documents( [ $user ] ) ) ;
        $this->set( $doctor , 'rbacModel'     , $this->rbac( $journal , $rbac ) ) ;
        $this->set( $doctor , 'policyVersion' , $this->version( $journal ) ) ;
        $this->set( $doctor , 'mailer'        , $this->mailer( $journal ) ) ;
        $this->set( $doctor , 'journal'       , $this->logger( $journal ) ) ;
        $this->set( $doctor , 'alerts'        , [ 'enabled' => true , 'emails' => [ 'ops@example.com' ] , 'environment' => 'staging' ] ) ;
        $this->set( $doctor , 'sender'        , [ 'from' => 'api@example.com' , 'fromName' => 'API' ] ) ;
        $this->set( $doctor , 'instance'      , '/srv/example/api' ) ;

        return $doctor ;
    }

    /**
     * A documents model whose `list()` answers each given list in turn, the last one again once exhausted.
     *
     * @param array<int, object> ...$answers
     */
    private function documents( array ...$answers ) :Documents
    {
        return new class( $answers ) extends Documents
        {
            private int $call = 0 ;

            /**
             * @param array<int, array<int, object>> $answers
             */
            public function __construct( private readonly array $answers )
            {
                // no-op : the Documents parent constructor would require DI
            }

            /**
             * @param array<string, mixed> $init
             * @return array<int, object>
             */
            public function list( array $init = [] ) :array
            {
                $answer = $this->answers[ min( $this->call , count( $this->answers ) - 1 ) ] ?? [] ;
                $this->call++ ;

                return $answer ;
            }
        } ;
    }

    private function logger( AuthPoliciesDoctorJournal $journal ) :AbstractLogger
    {
        return new class( $journal ) extends AbstractLogger
        {
            public function __construct( private readonly AuthPoliciesDoctorJournal $journal ) {}

            /**
             * @param mixed        $level
             * @param array<mixed> $context
             */
            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->journal->logged[] = (string) $message ;
            }
        } ;
    }

    private function mailer( AuthPoliciesDoctorJournal $journal ) :MailerInterface
    {
        return new readonly class( $journal ) implements MailerInterface
        {
            public function __construct( private AuthPoliciesDoctorJournal $journal ) {}

            public function send( RawMessage $message , ?Envelope $envelope = null ) :void
            {
                if( $message instanceof Email )
                {
                    $this->journal->emails[] = $message ;
                }
            }
        } ;
    }

    private function permission( string $object , string $action ) :stdClass
    {
        $permission         = new stdClass() ;
        $permission->object = $object ;
        $permission->action = $action ;
        $permission->effect = 'allow' ;

        return $permission ;
    }

    /**
     * The `rbac` model : lists `$rows` (or fails when null), and records the rewrite.
     *
     * @param array<int, array<string, string>>|null $rows
     */
    private function rbac( AuthPoliciesDoctorJournal $journal , ?array $rows ) :Documents
    {
        $database = new readonly class( $journal ) extends Database
        {
            public function __construct( private AuthPoliciesDoctorJournal $journal )
            {
                // no-op : no client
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
                return $callback( new Transaction( $this , 'test' ) ) ;
            }
        } ;

        $arangodb = new class( $database ) extends ArangoDB
        {
            public function __construct( private readonly Database $fixtureDatabase )
            {
                // no-op : no client
            }

            public function database() :Database
            {
                return $this->fixtureDatabase ;
            }
        } ;

        return new class( $arangodb , $journal , $rows ) extends Documents
        {
            /**
             * @param array<int, array<string, string>>|null $rows
             */
            public function __construct( private readonly ArangoDB $fixtureArangoDB , private readonly AuthPoliciesDoctorJournal $journal , private readonly ?array $rows )
            {
                $this->collection = 'rbac' ;
                $this->initializeQueryID( null ) ;
            }

            public function getDatabase() :ArangoDB
            {
                return $this->fixtureArangoDB ;
            }

            /**
             * @param array<string, mixed> $init
             * @return array<int, mixed>
             */
            public function list( array $init = [] ) :array
            {
                if( $this->rows === null )
                {
                    throw new RuntimeException( 'connection lost' ) ;
                }

                return $this->rows ;
            }

            /**
             * @param array<string, mixed>    $bindVars
             * @param array<string, mixed>    $options
             * @param array<int, string>|null $optionalBinds
             */
            public function prepareAndExecute( string $query , array $bindVars = [] , array $options = [] , ?array $optionalBinds = null ) :static
            {
                foreach( $bindVars as $value )
                {
                    if( is_array( $value ) && array_is_list( $value ) )
                    {
                        $this->journal->inserted = $value ;
                    }
                }

                return $this ;
            }

            /**
             * @param array<string, mixed> $init
             */
            public function truncate( array $init = [] ) :bool
            {
                $this->journal->truncated++ ;

                return true ;
            }
        } ;
    }

    /**
     * @param array<int, object> $permissions
     */
    private function role( string $identifier , array $permissions = [] ) :stdClass
    {
        $role              = new stdClass() ;
        $role->_key        = $identifier ;
        $role->identifier  = $identifier ;
        $role->permissions = $permissions ;

        return $role ;
    }

    private function set( object $object , string $property , mixed $value ) :void
    {
        new ReflectionProperty( $object , $property )->setValue( $object , $value ) ;
    }

    private function version( AuthPoliciesDoctorJournal $journal ) :Invalidable
    {
        return new readonly class( $journal ) implements Invalidable
        {
            public function __construct( private AuthPoliciesDoctorJournal $journal ) {}

            public function invalidate() :void
            {
                $this->journal->versionRaises++ ;
            }
        } ;
    }
}
