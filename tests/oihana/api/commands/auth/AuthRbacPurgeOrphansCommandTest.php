<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthRbacPurgeOrphansCommand;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\commands\enums\ExitCode;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionMethod;

use stdClass;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * What the `rbac` double of {@see AuthRbacPurgeOrphansCommandTest} records : the keys `delete()` received.
 */
final class AuthRbacPurgeOrphansJournal
{
    /** @var array<int, mixed>|null */
    public ?array $deleted = null ;
}

/**
 * Tests that `auth:rbac:purge:orphans` never takes a live rule for an orphan.
 *
 * One fixture carries every subject shape, live and gone : a system role keyed on its name, a role
 * keyed on `role_<key>`, a user, a service, groupings, the inheritance of a role, and a subject of no
 * known shape. The command is built without its DI-heavy constructor ; its models are `Documents` /
 * `Edges` subclasses that list the fixture, and the `rbac` model records the keys it is asked to delete — the pattern of `AuditLogTest`.
 */
#[CoversClass( AuthRbacPurgeOrphansCommand::class )]
class AuthRbacPurgeOrphansCommandTest extends TestCase
{
    /**
     * The rows of the fixture that are orphans, by key.
     */
    private const array ORPHANS =
    [
        'dead-role' ,
        'dead-service' ,
        'dead-user' ,
        'grouping-dead-role' ,
        'grouping-dead-user' ,
        'grouping-no-edge' ,
        'inheritance-dead-base' ,
        'inheritance-dead-role' ,
    ] ;

    public function testForceDeletesOnlyTheOrphans() :void
    {
        $journal = new AuthRbacPurgeOrphansJournal() ;

        [ $status ] = $this->purge( $this->command( $journal , filler : 160 ) , force : true ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertIsArray( $journal->deleted ) ;

        $deleted = $journal->deleted ;
        sort( $deleted ) ;

        $this->assertSame( self::ORPHANS , $deleted ) ;
    }

    public function testForceRefusesWhenTheOrphansExceedTheRatio() :void
    {
        $journal = new AuthRbacPurgeOrphansJournal() ;

        [ $status , $output ] = $this->purge( $this->command( $journal ) , force : true ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertNull( $journal->deleted ) ;
        $this->assertStringContainsString( '8 of 16 rows look orphan' , $output ) ;
        $this->assertStringContainsString( 'Nothing deleted.' , $output ) ;
    }

    public function testTheDryRunSortsEverySubjectAndDeletesNothing() :void
    {
        $journal = new AuthRbacPurgeOrphansJournal() ;

        [ $status , $output ] = $this->purge( $this->command( $journal , filler : 160 ) ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertNull( $journal->deleted ) ;

        foreach( self::ORPHANS as $key )
        {
            $this->assertStringContainsString( "_key=$key " , $output ) ;
        }

        foreach( [ 'live-admin' , 'live-role' , 'live-user' , 'live-service' , 'grouping-live' , 'inheritance-key' , 'inheritance-name' ] as $key )
        {
            $this->assertStringNotContainsString( "_key=$key " , $output ) ;
        }

        $this->assertStringContainsString( 'Groupings (g) — holder missing, a user or a role — 2' , $output ) ;
        $this->assertStringContainsString( 'Groupings (g) — role vertex missing — 2' , $output ) ;
        $this->assertStringContainsString( 'Policies (p) — role vertex missing — 1' , $output ) ;
        $this->assertStringContainsString( 'Policies (p) — service vertex missing — 1' , $output ) ;
        $this->assertStringContainsString( 'Policies (p) — user vertex missing — 1' , $output ) ;
        $this->assertStringContainsString( 'Unrecognised rows (kept as-is, never deleted) — 1' , $output ) ;
        $this->assertStringContainsString( '_key=unknown-subject ' , $output ) ;
        $this->assertStringContainsString( 'Dry-run. Re-run with --force to delete the 8 orphan row(s).' , $output ) ;
    }

    /**
     * Builds the command over the fixture, without its constructor.
     *
     * @param AuthRbacPurgeOrphansJournal $journal The journal the `rbac` double records into.
     * @param int                         $filler  Extra live rules, to bring the orphans under the ratio.
     */
    private function command( AuthRbacPurgeOrphansJournal $journal , int $filler = 0 ) :AuthRbacPurgeOrphansCommand
    {
        $rules =
        [
            $this->rule( 'live-admin'            , 'p' , 'admin'      ) ,
            $this->rule( 'live-role'             , 'p' , 'role_7'     ) ,
            $this->rule( 'dead-role'             , 'p' , 'role_9'     ) ,
            $this->rule( 'live-user'             , 'p' , 'n_111'      ) ,
            $this->rule( 'dead-user'             , 'p' , 'n_999'      ) ,
            $this->rule( 'live-service'          , 'p' , 'service:42' ) ,
            $this->rule( 'dead-service'          , 'p' , 'service:99' ) ,
            $this->rule( 'unknown-subject'       , 'p' , 'unknown'    ) ,
            $this->rule( 'grouping-live'         , 'g' , 'n_111'  , 'admin'  ) ,
            $this->rule( 'grouping-dead-user'    , 'g' , 'n_999'  , 'admin'  ) ,
            $this->rule( 'grouping-dead-role'    , 'g' , 'n_111'  , 'role_9' ) ,
            $this->rule( 'grouping-no-edge'      , 'g' , 'n_111'  , 'role_7' ) ,
            $this->rule( 'inheritance-key'       , 'g' , 'role_7' , 'admin'  ) ,
            $this->rule( 'inheritance-name'      , 'g' , 'admin'  , 'role_7' ) ,
            $this->rule( 'inheritance-dead-role' , 'g' , 'role_9' , 'admin'  ) ,
            $this->rule( 'inheritance-dead-base' , 'g' , 'role_7' , 'role_9' ) ,
        ] ;

        for( $i = 0 ; $i < $filler ; $i++ )
        {
            $rules[] = $this->rule( "filler-$i" , 'p' , 'admin' ) ;
        }

        $properties =
        [
            'rbacModel'     => $this->rbac( $rules , $journal ) ,
            'rolesModel'    => $this->documents([ $this->document( 'a1' , [ 'name' => 'admin' ] ) , $this->document( '7' , [ 'identifier' => 'role_7' ] ) ]) ,
            'servicesModel' => $this->documents([ $this->document( '42' ) ]) ,
            'userHasRoles'  => $this->edges([ $this->edge( 'users/u1' , 'roles/a1' ) ]) ,
            'usersModel'    => $this->documents([ $this->document( 'u1' , [ 'identifier' => '111' ] ) ]) ,
        ] ;

        $reflection = new ReflectionClass( AuthRbacPurgeOrphansCommand::class ) ;
        $command    = $reflection->newInstanceWithoutConstructor() ;

        foreach( $properties as $name => $value )
        {
            $reflection->getProperty( $name )->setValue( $command , $value ) ;
        }

        return $command ;
    }

    /**
     * @param array<string, string> $fields
     */
    private function document( string $key , array $fields = [] ) :stdClass
    {
        $document       = new stdClass() ;
        $document->_key = $key ;

        foreach( $fields as $name => $value )
        {
            $document->{ $name } = $value ;
        }

        return $document ;
    }

    /**
     * A documents model that lists the given rows.
     *
     * @param array<int, object> $rows What `list()` answers.
     */
    private function documents( array $rows ) :Documents
    {
        return new class( $rows ) extends Documents
        {
            /**
             * @param array<int, object> $fixtureRows
             */
            public function __construct( private readonly array $fixtureRows )
            {
                // no-op : the Documents parent constructor would require DI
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

    private function edge( string $from , string $to ) :stdClass
    {
        $edge        = new stdClass() ;
        $edge->_from = $from ;
        $edge->_to   = $to ;

        return $edge ;
    }

    /**
     * An edges model that lists the given edges.
     *
     * @param array<int, object> $rows What `list()` answers.
     */
    private function edges( array $rows ) :Edges
    {
        return new class( $rows ) extends Edges
        {
            /**
             * @param array<int, object> $fixtureRows
             */
            public function __construct( private readonly array $fixtureRows )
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
                return $this->fixtureRows ;
            }
        } ;
    }

    /**
     * Runs `execute()` and returns the exit status with the output, its whitespace collapsed so a
     * message the console wrapped still reads on one line.
     *
     * @return array{ 0: mixed, 1: string }
     */
    private function purge( AuthRbacPurgeOrphansCommand $command , bool $force = false ) :array
    {
        $definition = new InputDefinition([ new InputOption( AuthRbacPurgeOrphansCommand::OPTION_FORCE , null , InputOption::VALUE_NONE ) ]) ;
        $input      = new ArrayInput( $force ? [ '--' . AuthRbacPurgeOrphansCommand::OPTION_FORCE => true ] : [] , $definition ) ;
        $output     = new BufferedOutput() ;
        $status     = new ReflectionMethod( $command , 'execute' )->invoke( $command , $input , $output ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $output->fetch() ) ] ;
    }

    /**
     * The `rbac` model : lists the rules, and records the keys `delete()` receives.
     *
     * @param array<int, object>          $rules   What `list()` answers.
     * @param AuthRbacPurgeOrphansJournal $journal The journal to record into.
     */
    private function rbac( array $rules , AuthRbacPurgeOrphansJournal $journal ) :Documents
    {
        return new class( $rules , $journal ) extends Documents
        {
            /**
             * @param array<int, object> $fixtureRows
             */
            public function __construct( private readonly array $fixtureRows , private readonly AuthRbacPurgeOrphansJournal $journal )
            {
                // no-op : the Documents parent constructor would require DI
            }

            /**
             * @param array<string, mixed> $init
             * @return array<mixed>|object|null
             */
            public function delete( array $init = [] ) :null|array|object
            {
                $keys = $init[ Arango::VALUE ] ?? [] ;

                $this->journal->deleted = is_array( $keys ) ? array_values( $keys ) : [ $keys ] ;

                return null ;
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

    private function rule( string $key , string $ptype , string $v0 , ?string $v1 = null ) :stdClass
    {
        $rule        = new stdClass() ;
        $rule->_key  = $key ;
        $rule->ptype = $ptype ;
        $rule->v0    = $v0 ;

        if( $ptype === 'g' )
        {
            $rule->v1 = $v1 ;
            $rule->v2 = 'default-api' ;
        }
        else
        {
            $rule->v1 = 'default-api' ;
            $rule->v2 = '/things' ;
            $rule->v3 = 'GET' ;
            $rule->v4 = 'allow' ;
        }

        return $rule ;
    }
}
