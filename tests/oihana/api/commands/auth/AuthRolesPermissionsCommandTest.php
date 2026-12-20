<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthRolesPermissionsCommand;
use oihana\api\enums\AuditResource;
use oihana\api\middlewares\AuditLog;
use oihana\arango\auth\CasbinPolicySync;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\commands\enums\ExitCode;
use oihana\exceptions\http\Error409;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use Symfony\Component\Console\Tester\CommandTester;

use tests\oihana\api\controllers\ControllerContainer;

use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\enumerations\AuditActionType;

use function oihana\core\env\processUserName;

/**
 * The base of the rights the doubles of {@see AuthRolesPermissionsCommandTest} read and write : the roles, the
 * permissions, the edges from a role to a permission, the traces of the audit.
 */
final class AuthRolesPermissionsBase
{
    /**
     * The edges, as `<role key> → <permission key>`.
     *
     * @var list<string>
     */
    public array $edges = [] ;

    /**
     * The edge whose writing fails, as `<role key> → <permission key>`.
     */
    public ?string $failing = null ;

    /**
     * The permissions, by key : their subject.
     *
     * @var array<string, string>
     */
    public array $permissions = [] ;

    /**
     * The roles.
     *
     * @var list<array<string, mixed>>
     */
    public array $roles = [] ;

    /**
     * The traces written in the audit.
     *
     * @var list<array<string, mixed>>
     */
    public array $traces = [] ;
}

/**
 * Tests that `auth:roles:permissions` writes only what it shows, once asked to, by the edges, and traces it.
 *
 * The models are `Documents` / `Edges` subclasses that read and write {@see AuthRolesPermissionsBase} ; the Casbin sync
 * is a double the command only checks is there.
 */
#[CoversClass( AuthRolesPermissionsCommand::class )]
final class AuthRolesPermissionsCommandTest extends TestCase
{
    private AuthRolesPermissionsBase $base ;

    protected function setUp() :void
    {
        $this->base = new AuthRolesPermissionsBase() ;

        $this->base->roles =
        [
            [ Schema::_KEY => '1' , Schema::NAME => 'superadmin' , Schema::IDENTIFIER => 'superadmin' , Oihana::LEVEL => 1000 ] ,
            [ Schema::_KEY => '2' , Schema::NAME => 'guest'      , Schema::IDENTIFIER => 'guest'      , Oihana::LEVEL => 1    ] ,
            [ Schema::_KEY => '3' , Schema::NAME => 'editor'     , Schema::IDENTIFIER => 'role_3'     , Oihana::LEVEL => 40   ] ,
        ] ;

        $this->base->permissions =
        [
            'p1' => 'articles:list'   ,
            'p2' => 'articles:create' ,
            'p3' => 'articles:delete' ,
            'p4' => 'comments:list'   ,
        ] ;

        $this->base->edges = [ '2 → p1' , '3 → p2' ] ;
    }

    // =========================================================================
    // list
    // =========================================================================

    public function testListShowsTheOwnPermissionsAndWhatTheBaseRoleAdds() :void
    {
        $tester = $this->launch([ 'action' => 'list' , 'role' => 'editor' ]) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'articles:create' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 own permission(s).' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'Inherits from guest : 1 permission(s) more.' , $tester->getDisplay() ) ;
    }

    public function testTheRoleIsFoundByItsNameItsKeyOrItsIdentifier() :void
    {
        foreach( [ 'editor' , '3' , 'role_3' ] as $reference )
        {
            $tester = $this->launch([ 'action' => 'list' , 'role' => $reference ]) ;

            $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() , $reference ) ;
            $this->assertStringContainsString( 'Role editor (role_3, level 40)' , $tester->getDisplay() , $reference ) ;
        }
    }

    // =========================================================================
    // Refusals : nothing written
    // =========================================================================

    public function testAnUnknownActionIsRefused() :void
    {
        $tester = $this->launch([ 'action' => 'remove' , 'role' => 'editor' , 'permissions' => [ 'articles:list' ] , '--apply' => true , '--yes' => true ]) ;

        $this->assertRefusedAndUnwritten( $tester , 'Unknown action "remove"' ) ;
    }

    public function testAnUnknownRoleIsRefused() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'nobody' , 'permissions' => [ 'articles:list' ] , '--apply' => true , '--yes' => true ]) ;

        $this->assertRefusedAndUnwritten( $tester , 'No role answers to "nobody"' ) ;
    }

    public function testThePatternThatNamesEveryPermissionIsRefused() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'editor' , 'permissions' => [ '*' ] , '--apply' => true , '--yes' => true ]) ;

        $this->assertRefusedAndUnwritten( $tester , 'The pattern * alone would name every permission' ) ;
    }

    public function testAPatternThatNamesNoPermissionRefusesTheWholeRun() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'editor' , 'permissions' => [ 'comments:list' , 'pages:*' ] , '--apply' => true , '--yes' => true ]) ;

        $this->assertRefusedAndUnwritten( $tester , 'No permission answers to "pages:*"' ) ;
    }

    public function testNoPermissionNamedIsRefused() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'editor' , '--apply' => true , '--yes' => true ]) ;

        $this->assertRefusedAndUnwritten( $tester , 'Name the permissions to grant' ) ;
    }

    public function testTheSuperadminRoleIsNotChanged() :void
    {
        foreach( [ 'grant' , 'revoke' ] as $action )
        {
            $tester = $this->launch([ 'action' => $action , 'role' => 'superadmin' , 'permissions' => [ 'articles:list' ] , '--apply' => true , '--yes' => true ]) ;

            $this->assertRefusedAndUnwritten( $tester , 'The role superadmin is not changed by this command' ) ;
        }
    }

    public function testWithoutTheCasbinSyncNothingIsWritten() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'editor' , 'permissions' => [ 'comments:list' ] , '--apply' => true , '--yes' => true ] , sync : false ) ;

        $this->assertRefusedAndUnwritten( $tester , 'The Casbin sync is not given' ) ;
    }

    public function testOutOfATerminalApplyWithoutYesWritesNothing() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'editor' , 'permissions' => [ 'comments:list' ] , '--apply' => true ] , interactive : false ) ;

        $this->assertRefusedAndUnwritten( $tester , 'No terminal to confirm in : add --yes to write.' ) ;
    }

    // =========================================================================
    // grant
    // =========================================================================

    public function testWithoutApplyTheChangesAreShownAndNothingIsWritten() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'editor' , 'permissions' => [ 'articles:*' ] ]) ;

        $display = $tester->getDisplay() ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( '· articles:create   already given — nothing to do' , $display ) ;
        $this->assertStringContainsString( '+ articles:delete' , $display ) ;
        $this->assertStringContainsString( '+ articles:list   already received from guest' , $display ) ;
        $this->assertStringContainsString( '2 permission(s) to give. Nothing written : run again with --apply.' , $display ) ;
        $this->assertSame( [ '2 → p1' , '3 → p2' ] , $this->base->edges ) ;
        $this->assertSame( [] , $this->base->traces ) ;
    }

    public function testApplyConfirmedGivesThePermissionsAndTracesThem() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'editor' , 'permissions' => [ 'articles:*' , 'comments:list' ] , '--apply' => true ] , answers : [ 'yes' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'Give 3 permission(s) to editor?' , $tester->getDisplay() ) ;
        $this->assertSame( [ '2 → p1' , '3 → p2' , '3 → p3' , '3 → p1' , '3 → p4' ] , $this->base->edges ) ;

        $this->assertCount( 1 , $this->base->traces ) ;

        $trace = $this->base->traces[ 0 ] ;

        $this->assertSame( AuditActionType::ADD                                    , $trace[ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( 'roles.permissions.grant'                               , $trace[ AuthRolesPermissionsCommand::AUDIT_EVENT ] ) ;
        $this->assertSame( [ Schema::NAME => processUserName() ]                    , $trace[ AuthRolesPermissionsCommand::AUDIT_ACTOR ] ) ;
        $this->assertSame( 'CLI'                                                   , $trace[ Oihana::METHOD ] ) ;
        $this->assertSame( 'command:auth:roles:permissions grant'                  , $trace[ Oihana::PATH ] ) ;
        $this->assertSame( AuditResource::ROLES                                    , $trace[ Oihana::RESOURCE ] ) ;
        $this->assertSame( '3'                                                     , $trace[ Oihana::RESOURCE_ID ] ) ;
        $this->assertSame( [ 'articles:delete' , 'articles:list' , 'comments:list' ] , $trace[ Schema::OBJECT ] ) ;
        $this->assertArrayNotHasKey( AuditLog::PURGE_AT , $trace ) ;
    }

    public function testApplyDeclinedWritesNothing() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'editor' , 'permissions' => [ 'comments:list' ] , '--apply' => true ] , answers : [ 'no' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'Aborted : nothing is written.' , $tester->getDisplay() ) ;
        $this->assertSame( [ '2 → p1' , '3 → p2' ] , $this->base->edges ) ;
        $this->assertSame( [] , $this->base->traces ) ;
    }

    public function testYesWritesWithoutAskingAndTheTraceIsPurgedInTime() :void
    {
        $tester = $this->launch( [ 'action' => 'grant' , 'role' => 'editor' , 'permissions' => [ 'comments:list' ] , '--apply' => true , '--yes' => true ] , interactive : false , init : [ AuthRolesPermissionsCommand::PURGE_AFTER => 30 ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringNotContainsString( '?' , $tester->getDisplay() ) ;
        $this->assertContains( '3 → p4' , $this->base->edges ) ;

        $purgeAt = strtotime( (string) $this->base->traces[ 0 ][ AuditLog::PURGE_AT ] ) ;

        $this->assertEqualsWithDelta( time() + 30 * 86400 , $purgeAt , 60 ) ;
    }

    public function testNothingToGiveWritesNothing() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'editor' , 'permissions' => [ 'articles:create' ] , '--apply' => true , '--yes' => true ]) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'Nothing to do.' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->base->traces ) ;
    }

    public function testAChangeToTheBaseRoleIsSaidToReachEveryRole() :void
    {
        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'guest' , 'permissions' => [ 'comments:list' ] ]) ;

        $this->assertStringContainsString( 'guest is the role every role inherits from : the change reaches every role.' , preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ?? '' ) ;
    }

    public function testAnEdgeThatFailsStopsTheRunAndOnlyWhatWasWrittenIsTraced() :void
    {
        $this->base->failing = '3 → p3' ;

        $tester = $this->launch([ 'action' => 'grant' , 'role' => 'editor' , 'permissions' => [ 'articles:*' , 'comments:list' ] , '--apply' => true , '--yes' => true ]) ;

        $this->assertSame( ExitCode::FAILURE , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( '0 of 3 permission(s) written' , $tester->getDisplay() ) ;
        $this->assertSame( [ '2 → p1' , '3 → p2' ] , $this->base->edges ) ;
        $this->assertSame( [] , $this->base->traces ) ;
    }

    // =========================================================================
    // revoke
    // =========================================================================

    public function testRevokeTakesThePermissionAwayAndSaysWhatTheBaseRoleStillGives() :void
    {
        $this->base->edges[] = '3 → p1' ;

        $tester = $this->launch([ 'action' => 'revoke' , 'role' => 'editor' , 'permissions' => [ 'articles:*' ] , '--apply' => true , '--yes' => true ]) ;

        $display = $tester->getDisplay() ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( '- articles:list   still received from guest' , $display ) ;
        $this->assertStringContainsString( '· articles:delete   not given — nothing to do' , $display ) ;
        $this->assertSame( [ '2 → p1' ] , $this->base->edges ) ;
        $this->assertSame( AuditActionType::DELETE , $this->base->traces[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( [ 'articles:create' , 'articles:list' ] , $this->base->traces[ 0 ][ Schema::OBJECT ] ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Asserts a refusal : the exit code, the message, and nothing written nor traced.
     */
    private function assertRefusedAndUnwritten( CommandTester $tester , string $message ) :void
    {
        $this->assertSame( ExitCode::FAILURE , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( $message , preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ?? '' ) ;
        $this->assertSame( [ '2 → p1' , '3 → p2' ] , $this->base->edges ) ;
        $this->assertSame( [] , $this->base->traces ) ;
    }

    /**
     * The audit : keeps what it is given.
     */
    private function audit() :Documents
    {
        return new class( $this->base ) extends Documents
        {
            public function __construct( private readonly AuthRolesPermissionsBase $base ) {}

            public function insert( array $init = [] ) :?object
            {
                $this->base->traces[] = $init[ Arango::DOC ] ;
                return (object) [] ;
            }
        } ;
    }

    /**
     * The edges from a role to its permissions : read, written and removed in the base.
     */
    private function edges() :Edges
    {
        return new class( $this->base ) extends Edges
        {
            public function __construct( private readonly AuthRolesPermissionsBase $base ) {}

            public function deleteEdge( ?string $from = null , ?string $to = null , array $init = [] ) :null|array|object
            {
                $this->base->edges = array_values( array_diff( $this->base->edges , [ $from . ' → ' . $to ] ) ) ;
                return null ;
            }

            public function getOutboundVertices( ?string $from = null , array $init = [] ) :object|array|null
            {
                $vertices = [] ;

                foreach( $this->base->edges as $edge )
                {
                    [ $role , $permission ] = explode( ' → ' , $edge ) ;

                    if( $role === $from )
                    {
                        $vertices[] = (object) [ Schema::_KEY => $permission , Oihana::SUBJECT => $this->base->permissions[ $permission ] ] ;
                    }
                }

                return $vertices ;
            }

            public function insertEdge( string $from , string $to , array $doc = [] , array $init = [] ) :?object
            {
                $edge = $from . ' → ' . $to ;

                if( $edge === $this->base->failing )
                {
                    throw new RuntimeException( 'the base is down' ) ;
                }

                if( in_array( $edge , $this->base->edges , true ) )
                {
                    throw new Error409( 'An edge already exists.' ) ;
                }

                $this->base->edges[] = $edge ;

                return (object) [] ;
            }
        } ;
    }

    /**
     * The permissions : listed from the base.
     */
    private function permissions() :Documents
    {
        return new class( $this->base ) extends Documents
        {
            public function __construct( private readonly AuthRolesPermissionsBase $base ) {}

            public function list( array $init = [] ) :array
            {
                $rows = [] ;

                foreach( $this->base->permissions as $key => $subject )
                {
                    $rows[] = (object) [ Schema::_KEY => $key , Oihana::SUBJECT => $subject ] ;
                }

                return $rows ;
            }
        } ;
    }

    /**
     * The roles : one found by the value of a field.
     */
    private function roles() :Documents
    {
        return new class( $this->base ) extends Documents
        {
            public function __construct( private readonly AuthRolesPermissionsBase $base ) {}

            public function get( array $init = [] ) :?object
            {
                foreach( $this->base->roles as $role )
                {
                    if( ( $role[ $init[ Arango::KEY ] ] ?? null ) === $init[ Arango::VALUE ] )
                    {
                        return (object) $role ;
                    }
                }

                return null ;
            }
        } ;
    }

    /**
     * Runs the command on the base.
     *
     * @param array<string, mixed> $input       The arguments and the options.
     * @param list<string>         $answers     What is typed in the terminal.
     * @param bool                 $interactive Whether the command runs in a terminal.
     * @param bool                 $sync        Whether the Casbin sync is given.
     * @param array<string, mixed> $init        More options of the command.
     */
    private function launch( array $input , array $answers = [] , bool $interactive = true , bool $sync = true , array $init = [] ) :CommandTester
    {
        $tester = new CommandTester
        (
            new AuthRolesPermissionsCommand
            (
                'command:auth:roles:permissions' ,
                ControllerContainer::create() ,
                [
                    AuthRolesPermissionsCommand::AUDIT_LOGS_MODEL     => $this->audit() ,
                    AuthRolesPermissionsCommand::BASE_ROLE            => 'guest' ,
                    AuthRolesPermissionsCommand::CASBIN_SYNC          => $sync ? $this->createStub( CasbinPolicySync::class ) : null ,
                    AuthRolesPermissionsCommand::PERMISSIONS_MODEL    => $this->permissions() ,
                    AuthRolesPermissionsCommand::ROLE_HAS_PERMISSIONS => $this->edges() ,
                    AuthRolesPermissionsCommand::ROLES_MODEL          => $this->roles() ,
                    ...$init ,
                ]
            )
        ) ;

        $tester->setInputs( $answers ) ;
        $tester->execute( $input , [ 'interactive' => $interactive ] ) ;

        return $tester ;
    }
}
