<?php

namespace tests\oihana\api\commands\auth ;

use DI\Container;

use oihana\api\commands\auth\AuthSuperadminDeleteCommand;
use oihana\api\middlewares\AuditLog;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\commands\enums\ExitCode;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use stdClass;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

use xyz\oihana\schema\constants\JwtClaim;
use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\enumerations\AuditActionType;

/**
 * Tests the `auth:superadmin:delete` break-glass command end to end.
 *
 * Every refusal that protects is proven to write nothing : missing options, a missing or malformed actor
 * token, an actor unknown or not superadmin, the superadmin role missing, a target unknown or not
 * superadmin, deleting oneself. On the way through, the audit row is written before the cascade, and its
 * outcome is corrected when the cascade fails.
 *
 * The actor token is read from the environment, or asked for, and decoded without verifying its signature, on
 * purpose : the command runs on the API host. The tests give a fictional unsigned token.
 */
#[CoversClass( AuthSuperadminDeleteCommand::class )]
final class AuthSuperadminDeleteCommandTest extends TestCase
{
    private const string ACTOR_KEY         = '100001' ;
    private const string ACTOR_ZITADEL_ID  = '310000000000000101' ;
    private const string AUDIT_KEY         = '300001' ;
    private const string EAGER_SERVICE     = 'listenersProbe' ;
    private const string QUESTION          = 'Token of the superadmin who deletes' ;
    private const string REASON            = 'Account duplicated during a migration' ;
    private const string ROLE_ID           = 'roles/200001' ;
    private const string TARGET_KEY        = '100002' ;
    private const string TARGET_ZITADEL_ID = '310000000000000102' ;

    protected function tearDown() :void
    {
        putenv( AuthSuperadminDeleteCommand::ENV_ACTOR_TOKEN ) ;
    }

    // =========================================================================
    // Refusals before any lookup
    // =========================================================================

    public function testAMissingUserKeyFails() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        [ $status , $output ] = $this->deleteSuperadmin( $this->wiring() , [ '--' . AuthSuperadminDeleteCommand::OPTION_REASON => self::REASON ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Missing required --user-key <_key>.' , $output ) ;
    }

    public function testAMissingReasonFails() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        [ $status , $output ] = $this->deleteSuperadmin( $this->wiring() , [ '--' . AuthSuperadminDeleteCommand::OPTION_USER_KEY => self::TARGET_KEY ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Missing required --reason' , $output ) ;
    }

    /**
     * @return array<string, array{ 0: array<int, string>|null , 1: bool }>
     */
    public static function missingActorTokens() :array
    {
        return
        [
            'without interaction' => [ null   , false ] ,
            'an empty answer'     => [ [ '' ] , true  ] ,
        ] ;
    }

    /**
     * Without the environment variable and without an answer, the command refuses before any user is looked up.
     *
     * @param array<int, string>|null $inputs
     */
    #[DataProvider( 'missingActorTokens' )]
    public function testAMissingActorTokenFails( ?array $inputs , bool $asked ) :void
    {
        $users = $this->mock( Documents::class , [ 'get' , 'delete' ] ) ;
        $users->expects( $this->never() )->method( 'get' ) ;
        $users->expects( $this->never() )->method( 'delete' ) ;

        [ $status , $output ] = $this->deleteSuperadmin( $this->wiring( users : $users ) , $this->options() , $inputs ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Missing actor token.' , $output ) ;
        $this->assertSame( 1 , substr_count( $output , '[ERROR]' ) , 'The command stops there.' ) ;
        $this->assertSame( $asked , str_contains( $output , self::QUESTION ) ) ;
    }

    /**
     * The answer gives the actor, is never written, and leaves the confirmation its own answer.
     */
    public function testTheActorTokenIsAskedForAndNeverWritten() :void
    {
        $token = self::token( [ JwtClaim::SUBJECT => self::ACTOR_ZITADEL_ID ] ) ;

        [ $users , $auditLogs , $zitadel ] = $this->untouched() ;

        [ $status , $output ] = $this->deleteSuperadmin( $this->wiring( users : $users , auditLogs : $auditLogs , zitadel : $zitadel ) , $this->options() , [ $token , 'no' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( self::QUESTION , $output ) ;
        $this->assertStringContainsString( '_key : ' . self::ACTOR_KEY , $output ) ;
        $this->assertStringContainsString( 'Aborted.' , $output ) ;
        $this->assertStringNotContainsString( $token , $output ) ;
    }

    public function testTheActorTokenOfTheEnvironmentIsUsedWithoutAQuestion() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        [ $users , $auditLogs , $zitadel ] = $this->untouched() ;

        [ , $output ] = $this->deleteSuperadmin( $this->wiring( users : $users , auditLogs : $auditLogs , zitadel : $zitadel ) , $this->options() , [ 'no' ] ) ;

        $this->assertStringContainsString( 'Aborted.' , $output ) ;
        $this->assertStringNotContainsString( self::QUESTION , $output ) ;
    }

    public function testATerminalThatCannotHideIsRefused() :void
    {
        [ $users , $auditLogs , $zitadel ] = $this->untouched() ;

        $terminal = proc_open( [ 'cat' ] , [ [ 'pty' ] , [ 'pty' ] , [ 'pty' ] ] , $pipes ) ;
        $path     = (string) getenv( 'PATH' ) ;
        $command  = new AuthSuperadminDeleteCommand( 'command:auth:superadmin:delete' , new Container() , $this->wiring( users : $users , auditLogs : $auditLogs , zitadel : $zitadel ) ) ;
        $input    = new ArrayInput( $this->options() ) ;
        $output   = new BufferedOutput() ;

        $input->setStream( $pipes[ 0 ] ) ;

        try
        {
            putenv( 'PATH=/nonexistent' ) ; // `stty`, which hides what is typed, is not found

            $status = $command->run( $input , $output ) ;
        }
        finally
        {
            putenv( "PATH=$path" ) ;
            proc_terminate( $terminal ) ;
            array_map( 'fclose' , $pipes ) ;
            proc_close( $terminal ) ;
        }

        $written = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'The terminal cannot hide what is typed' , $written ) ;
        $this->assertStringNotContainsString( self::QUESTION , $written ) ;
    }

    public function testUnwiredModelsFail() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        [ $status , $output ] = $this->deleteSuperadmin( [] , $this->options() ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'One or more required models are not wired' , $output ) ;
    }

    /**
     * @return array<string, array{ 0: string }>
     */
    public static function malformedTokens() :array
    {
        return
        [
            'not a token'       => [ 'not-a-token' ] ,
            'no subject'        => [ self::token( [ JwtClaim::ISSUER  => 'https://id.example.com' ] ) ] ,
            'an empty subject'  => [ self::token( [ JwtClaim::SUBJECT => '' ] ) ] ,
            'a numeric subject' => [ self::token( [ JwtClaim::SUBJECT => 42 ] ) ] ,
        ] ;
    }

    /**
     * A token whose `sub` cannot be read is refused before any user is looked up.
     */
    #[DataProvider( 'malformedTokens' )]
    public function testAMalformedTokenFails( string $token ) :void
    {
        putenv( AuthSuperadminDeleteCommand::ENV_ACTOR_TOKEN . '=' . $token ) ;

        $users = $this->mock( Documents::class , [ 'get' , 'delete' ] ) ;
        $users->expects( $this->never() )->method( 'get' ) ;

        [ $status , $output ] = $this->deleteSuperadmin( $this->wiring( users : $users ) , $this->options() ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Actor token is malformed — could not extract a `sub` claim.' , $output ) ;
    }

    // =========================================================================
    // Actor and target checks
    // =========================================================================

    public function testAnUnknownActorFails() :void
    {
        $this->actAs( '310000000000000999' ) ;

        [ $status , $output ] = $this->deleteSuperadmin( $this->wiring() , $this->options() ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Actor token does not match any user in Arango (sub=310000000000000999).' , $output ) ;
    }

    /**
     * @return array<string, array{ 0: ?stdClass }>
     */
    public static function missingRoles() :array
    {
        $withoutId       = new stdClass() ;
        $withoutId->name = 'owner' ;

        return
        [
            'no role'           => [ null       ] ,
            'a role without id' => [ $withoutId ] ,
        ] ;
    }

    /**
     * Without the superadmin role — looked up under the name given in `$init` — the actor cannot be
     * checked, and the command refuses.
     */
    #[DataProvider( 'missingRoles' )]
    public function testAMissingSuperadminRoleFails( ?stdClass $role ) :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $roles = $this->mock( Documents::class , [ 'get' ] ) ;
        $roles->expects( $this->once() )
              ->method( 'get' )
              ->with( [ Arango::KEY => Schema::NAME , Arango::VALUE => 'owner' ] )
              ->willReturn( $role ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( roles : $roles ) + [ AuthSuperadminDeleteCommand::SUPERADMIN_ROLE_NAME => 'owner' ] ,
            $this->options()
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'The `owner` role is missing from the roles collection — cannot validate the actor.' , $output ) ;
    }

    public function testAnActorWhoIsNotSuperadminFails() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        [ $status , $output ] = $this->deleteSuperadmin( $this->wiring( userHasRoles : $this->userHasRoles( [ self::TARGET_KEY ] ) ) , $this->options() ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Actor token belongs to a non-superadmin user.' , $output ) ;
    }

    /**
     * An actor document without `_key` cannot hold a role : the edges are not even counted.
     */
    public function testAnActorWithoutKeyIsNotSuperadmin() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $actor       = $this->actor() ;
        $actor->_key = null ;

        $userHasRoles = $this->mock( Edges::class , [ 'count' ] ) ;
        $userHasRoles->expects( $this->never() )->method( 'count' ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $this->usersStub( [ $actor ] ) , userHasRoles : $userHasRoles ) ,
            $this->options()
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Actor token belongs to a non-superadmin user.' , $output ) ;
    }

    /**
     * A failing edge count reads as « not superadmin » : the doubt refuses.
     */
    public function testAFailingRoleCheckRefuses() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $userHasRoles = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'count' ] )->getStub() ;
        $userHasRoles->method( 'count' )->willThrowException( new RuntimeException( 'database unreachable' ) ) ;

        [ $status , $output ] = $this->deleteSuperadmin( $this->wiring( userHasRoles : $userHasRoles ) , $this->options() ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Actor token belongs to a non-superadmin user.' , $output ) ;
    }

    public function testAnUnknownTargetFails() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        [ $status , $output ] = $this->deleteSuperadmin( $this->wiring() , $this->options( '100009' ) ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'No user found with _key=100009.' , $output ) ;
    }

    /**
     * A regular user is sent to the force-delete command : this one only removes superadmins.
     */
    public function testATargetWhoIsNotSuperadminFails() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $users = $this->usersMock() ;
        $users->expects( $this->never() )->method( 'delete' ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $users , userHasRoles : $this->userHasRoles( [ self::ACTOR_KEY ] ) ) ,
            $this->options()
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'User ' . self::TARGET_KEY . ' is not a superadmin.' , $output ) ;
    }

    /**
     * Even break-glass refuses to delete the actor's own account.
     */
    public function testDeletingOneselfIsRefused() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $users = $this->usersMock() ;
        $users->expects( $this->never() )->method( 'delete' ) ;

        $auditLogs = $this->mock( Documents::class , [ 'insert' , 'update' ] ) ;
        $auditLogs->expects( $this->never() )->method( 'insert' ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $users , auditLogs : $auditLogs ) ,
            $this->options( self::ACTOR_KEY ) + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Refusing to break-glass-delete your own account.' , $output ) ;
    }

    /**
     * A failure while resolving the actor or the target fails the command and says why.
     */
    public function testAFailedLookupFails() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;
        $users->method( 'get' )->willThrowException( new RuntimeException( 'database unreachable' ) ) ;

        [ $status , $output ] = $this->deleteSuperadmin( $this->wiring( users : $users ) , $this->options() ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Break-glass setup failed : database unreachable' , $output ) ;
    }

    // =========================================================================
    // Dry run and confirmation
    // =========================================================================

    /**
     * A dry run shows the recap, and writes nothing : no audit row, no Zitadel call, no deletion.
     */
    public function testADryRunWritesNothing() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        [ $users , $auditLogs , $zitadel ] = $this->untouched() ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $users , auditLogs : $auditLogs , zitadel : $zitadel ) ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_DRY_RUN => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'email : alice@example.com' , $output ) ;
        $this->assertStringContainsString( 'name : Bob Example' , $output ) ;
        $this->assertStringContainsString( 'identifier : ' . self::TARGET_ZITADEL_ID , $output ) ;
        $this->assertStringContainsString( 'Reason ' . self::REASON , $output ) ;
        $this->assertStringContainsString( 'DRY RUN' , $output ) ;
        $this->assertStringContainsString( 'Would break-glass-delete superadmin ' . self::TARGET_KEY . '.' , $output ) ;
    }

    public function testARefusedConfirmationWritesNothing() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        [ $users , $auditLogs , $zitadel ] = $this->untouched() ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $users , auditLogs : $auditLogs , zitadel : $zitadel ) ,
            $this->options() ,
            [ 'no' ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Break-glass-delete superadmin ' . self::TARGET_KEY . ' ?' , $output ) ;
        $this->assertStringContainsString( 'Aborted.' , $output ) ;
    }

    // =========================================================================
    // Cascade
    // =========================================================================

    /**
     * With `--yes`, the audit row is written first, then the invitations are cancelled, the sessions
     * revoked, the Zitadel account and the ArangoDB document deleted — and the audit row keeps its outcome.
     */
    public function testTheCascadeRunsAfterTheAuditRow() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $calls = [] ;
        $audit = null ;

        $auditLogs = $this->mock( Documents::class , [ 'insert' , 'update' ] ) ;
        $auditLogs->expects( $this->once() )
                  ->method( 'insert' )
                  ->willReturnCallback( function( array $init ) use ( &$calls , &$audit ) :stdClass
                  {
                      $calls[] = 'audit' ;
                      $audit   = $init[ Arango::DOC ] ;
                      return $this->document( self::AUDIT_KEY ) ;
                  }) ;
        $auditLogs->expects( $this->never() )->method( 'update' ) ;

        $invitations = $this->mock( Documents::class , [ 'list' , 'update' ] ) ;
        $invitations->method( 'list' )->willReturn( [ $this->document( '400001' ) ] ) ;
        $invitations->expects( $this->once() )
                    ->method( 'update' )
                    ->willReturnCallback( function() use ( &$calls ) { $calls[] = 'invitation' ; return null ; } ) ;

        $sessions = $this->mock( Documents::class , [ 'list' , 'update' ] ) ;
        $sessions->method( 'list' )->willReturn( [ $this->document( '500001' ) ] ) ;
        $sessions->expects( $this->once() )
                 ->method( 'update' )
                 ->willReturnCallback( function() use ( &$calls ) { $calls[] = 'session' ; return null ; } ) ;

        $zitadel = $this->mock( ZitadelClient::class , [ 'deleteUser' ] ) ;
        $zitadel->expects( $this->once() )
                ->method( 'deleteUser' )
                ->with( self::TARGET_ZITADEL_ID )
                ->willReturnCallback( function() use ( &$calls ) { $calls[] = 'zitadel' ; return new stdClass() ; } ) ;

        $users = $this->usersMock() ;
        $users->expects( $this->once() )
              ->method( 'delete' )
              ->with( [ Arango::KEY => Schema::_KEY , Arango::VALUE => self::TARGET_KEY ] )
              ->willReturnCallback( function() use ( &$calls ) { $calls[] = 'user' ; return null ; } ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring
            (
                users       : $users ,
                auditLogs   : $auditLogs ,
                invitations : $invitations ,
                sessions    : $sessions ,
                zitadel     : $zitadel
            ) + [ AuthSuperadminDeleteCommand::PURGE_AFTER => 10 ] ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'audit' , 'invitation' , 'session' , 'zitadel' , 'user' ] , $calls ) ;

        $this->assertSame( AuditActionType::DELETE , $audit[ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( self::TARGET_ZITADEL_ID , $audit[ Schema::IDENTIFIER ] ) ;
        $this->assertSame( AuthSuperadminDeleteCommand::AUDIT_EVENT , $audit[ 'event' ] ) ;
        $this->assertSame( 'success' , $audit[ 'outcome' ] ) ;
        $this->assertSame( self::REASON , $audit[ 'reason' ] ) ;
        $this->assertSame( self::ACTOR_KEY , $audit[ 'actor' ][ '_key' ] ) ;
        $this->assertSame( self::TARGET_KEY , $audit[ 'target' ][ '_key' ] ) ;
        $this->assertSame( [ 'superadmin' ] , $audit[ 'target' ][ 'roles' ] ) ;
        $this->assertSame( self::TARGET_KEY , $audit[ Oihana::RESOURCE_ID ] ) ;
        $this->assertEqualsWithDelta( time() + 864000 , strtotime( (string) ( $audit[ AuditLog::PURGE_AT ] ?? '' ) ) , 60 ) ;

        $this->assertStringContainsString( 'Pending invitations cancelled.' , $output ) ;
        $this->assertStringContainsString( 'Sessions revoked + anonymised.' , $output ) ;
        $this->assertStringContainsString( 'Zitadel user ' . self::TARGET_ZITADEL_ID . ' deleted.' , $output ) ;
        $this->assertStringContainsString( 'Arango user row ' . self::TARGET_KEY . ' deleted' , $output ) ;
        $this->assertStringContainsString( 'Superadmin ' . self::TARGET_KEY . ' deleted ( reason: ' . self::REASON . ' ).' , $output ) ;
    }

    /**
     * The services of the `eagers` init key are resolved just before the document is deleted : their factories
     * wire the listeners that cascade the deletion to the edges and to the Casbin rows.
     */
    public function testTheEagerServicesAreResolvedBeforeTheDeletion() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $calls = [] ;

        $container = new Container() ;
        $container->set( self::EAGER_SERVICE , function() use ( &$calls ) :stdClass
        {
            $calls[] = 'eagers' ;
            return new stdClass() ;
        }) ;

        $users = $this->usersMock() ;
        $users->expects( $this->once() )
              ->method( 'delete' )
              ->willReturnCallback( function() use ( &$calls ) { $calls[] = 'user' ; return null ; } ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $users ) + [ AuthSuperadminDeleteCommand::EAGERS => [ self::EAGER_SERVICE ] ] ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ] ,
            null ,
            $container
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'eagers' , 'user' ] , $calls ) ;
        $this->assertStringContainsString( 'Arango user row ' . self::TARGET_KEY . ' deleted (edges + Casbin policies cascaded).' , $output ) ;
    }

    /**
     * Without the `eagers` init key, the console wires no listener : the line of the deletion says its edges
     * and Casbin rows may stay.
     */
    public function testWithoutEagerServicesTheDeletionSaysWhatMayStay() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring() ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Arango user row ' . self::TARGET_KEY . ' deleted — no eager service given (`eagers`) : its edges and Casbin rows may stay.' , $output ) ;
    }

    /**
     * With `--no-zitadel`, Zitadel is never called — the question says so — and the document is deleted.
     */
    public function testNoZitadelNeverCallsZitadel() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $zitadel = $this->mock( ZitadelClient::class , [ 'deleteUser' ] ) ;
        $zitadel->expects( $this->never() )->method( 'deleteUser' ) ;

        $users = $this->usersMock() ;
        $users->expects( $this->once() )->method( 'delete' ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $users , zitadel : $zitadel ) ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_NO_ZITADEL => true ] ,
            [ 'yes' ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel (skipped) + Arango doc.' , $output ) ;
        $this->assertStringContainsString( 'Zitadel deletion skipped (--no-zitadel).' , $output ) ;
    }

    /**
     * A Zitadel failure is best-effort : the ArangoDB document is still deleted and the run succeeds.
     */
    public function testAZitadelFailureIsBestEffort() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $zitadel = $this->mock( ZitadelClient::class , [ 'deleteUser' ] ) ;
        $zitadel->expects( $this->once() )->method( 'deleteUser' )->willThrowException( new RuntimeException( 'Zitadel unreachable' ) ) ;

        $users = $this->usersMock() ;
        $users->expects( $this->once() )->method( 'delete' ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $users , zitadel : $zitadel ) ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel deletion failed (best-effort) : Zitadel unreachable' , $output ) ;
        $this->assertStringContainsString( 'Superadmin ' . self::TARGET_KEY . ' deleted' , $output ) ;
    }

    /**
     * A deletion Zitadel refuses is not announced as done ; the ArangoDB document is still deleted.
     */
    public function testAZitadelRefusalIsNotAnnouncedAsDone() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $zitadel = $this->mock( ZitadelClient::class , [ 'deleteUser' ] ) ;
        $zitadel->expects( $this->once() )->method( 'deleteUser' )->willReturn( null ) ;

        $users = $this->usersMock() ;
        $users->expects( $this->once() )->method( 'delete' ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $users , zitadel : $zitadel ) ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel deletion failed (best-effort) : refused by Zitadel (see the log) — the account ' . self::TARGET_ZITADEL_ID . ' may stay on Zitadel.' , $output ) ;
        $this->assertStringNotContainsString( 'Zitadel user ' . self::TARGET_ZITADEL_ID . ' deleted.' , $output ) ;
        $this->assertStringContainsString( 'Superadmin ' . self::TARGET_KEY . ' deleted' , $output ) ;
    }

    /**
     * Without a Zitadel client, the command says the account stays on Zitadel.
     */
    public function testWithoutZitadelClientTheAccountIsSaidToStay() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $init = $this->wiring() ;
        unset( $init[ AuthSuperadminDeleteCommand::ZITADEL_CLIENT ] ) ;

        [ $status , $output ] = $this->deleteSuperadmin( $init , $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel client not configured — the account ' . self::TARGET_ZITADEL_ID . ' stays on Zitadel.' , $output ) ;
    }

    /**
     * A target without a Zitadel identifier has nothing to delete on the OIDC side.
     */
    public function testATargetWithoutIdentifierSkipsZitadel() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $target            = $this->user( self::TARGET_KEY , '' , 'bob@example.com' , 'Bob' ) ;
        $target->protected = true ;

        $zitadel = $this->mock( ZitadelClient::class , [ 'deleteUser' ] ) ;
        $zitadel->expects( $this->never() )->method( 'deleteUser' ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $this->usersStub( [ $this->actor() , $target ] ) , zitadel : $zitadel ) ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'identifier : (none)' , $output ) ;
        $this->assertStringContainsString( 'protected : true' , $output ) ;
        $this->assertStringContainsString( 'No Zitadel identifier on the target — nothing to delete on the OIDC side.' , $output ) ;
    }

    /**
     * A failure in the middle of the cascade corrects the audit row to `failure`, with its message,
     * and fails the command.
     */
    public function testAFailureMidCascadeCorrectsTheAuditRow() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $auditLogs = $this->mock( Documents::class , [ 'insert' , 'update' ] ) ;
        $auditLogs->expects( $this->once() )->method( 'insert' )->willReturn( $this->document( self::AUDIT_KEY ) ) ;
        $auditLogs->expects( $this->once() )
                  ->method( 'update' )
                  ->with
                  ([
                      Arango::KEY   => Schema::_KEY ,
                      Arango::VALUE => self::AUDIT_KEY ,
                      Arango::DOC   => [ 'outcome' => 'failure' , 'errorMessage' => 'document locked' ] ,
                  ]) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $this->failingUsers( 'document locked' ) , auditLogs : $auditLogs ) ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Break-glass deletion failed mid-cascade : document locked' , $output ) ;
        $this->assertStringNotContainsString( 'Superadmin ' . self::TARGET_KEY . ' deleted' , $output ) ;
    }

    /**
     * A failure without a message corrects the outcome only.
     */
    public function testAFailureWithoutMessageCorrectsTheOutcomeOnly() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $auditLogs = $this->mock( Documents::class , [ 'insert' , 'update' ] ) ;
        $auditLogs->expects( $this->once() )->method( 'insert' )->willReturn( $this->document( self::AUDIT_KEY ) ) ;
        $auditLogs->expects( $this->once() )
                  ->method( 'update' )
                  ->with
                  ([
                      Arango::KEY   => Schema::_KEY ,
                      Arango::VALUE => self::AUDIT_KEY ,
                      Arango::DOC   => [ 'outcome' => 'failure' ] ,
                  ]) ;

        [ $status ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $this->failingUsers( '' ) , auditLogs : $auditLogs ) ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
    }

    /**
     * @return array<string, array{ 0: bool }>
     */
    public static function auditRowsNeverWritten() :array
    {
        return
        [
            'the insert throws'          => [ true  ] ,
            'the insert answers no _key' => [ false ] ,
        ] ;
    }

    /**
     * When the audit row could not be written, the cascade still runs, and there is no row to correct.
     */
    #[DataProvider( 'auditRowsNeverWritten' )]
    public function testAnAuditRowNeverWrittenIsNeverCorrected( bool $throws ) :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $auditLogs = $this->mock( Documents::class , [ 'insert' , 'update' ] ) ;
        $insert    = $auditLogs->expects( $this->once() )->method( 'insert' ) ;
        $auditLogs->expects( $this->never() )->method( 'update' ) ;

        $throws ? $insert->willThrowException( new RuntimeException( 'audit unreachable' ) ) : $insert->willReturn( new stdClass() ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $this->failingUsers( 'document locked' ) , auditLogs : $auditLogs ) ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Sessions revoked + anonymised.' , $output , 'the cascade ran without its audit row' ) ;
    }

    /**
     * A failure to correct the audit row does not hide the failure of the cascade.
     */
    public function testAFailedAuditCorrectionStillReportsTheFailure() :void
    {
        $this->actAs( self::ACTOR_ZITADEL_ID ) ;

        $auditLogs = $this->mock( Documents::class , [ 'insert' , 'update' ] ) ;
        $auditLogs->expects( $this->once() )->method( 'insert' )->willReturn( $this->document( self::AUDIT_KEY ) ) ;
        $auditLogs->expects( $this->once() )->method( 'update' )->willThrowException( new RuntimeException( 'audit unreachable' ) ) ;

        [ $status , $output ] = $this->deleteSuperadmin
        (
            $this->wiring( users : $this->failingUsers( 'document locked' ) , auditLogs : $auditLogs ) ,
            $this->options() + [ '--' . AuthSuperadminDeleteCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Break-glass deletion failed mid-cascade : document locked' , $output ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Puts in the environment an unsigned actor token carrying the given subject.
     */
    private function actAs( string $subject ) :void
    {
        putenv( AuthSuperadminDeleteCommand::ENV_ACTOR_TOKEN . '=' . self::token( [ JwtClaim::SUBJECT => $subject ] ) ) ;
    }

    /**
     * The actor : Alice, a superadmin.
     */
    private function actor() :stdClass
    {
        return $this->user( self::ACTOR_KEY , self::ACTOR_ZITADEL_ID , 'alice@example.com' , 'Alice' ) ;
    }

    /**
     * Runs the command, and returns its exit status with its output, whitespace collapsed so a line
     * the console wrapped still reads as one.
     *
     * @param array<string, mixed>    $init      The dependencies of the command.
     * @param array<string, mixed>    $options   The command line options.
     * @param array<int, string>|null $inputs    The answers to the questions, or null to run non-interactively.
     * @param Container|null          $container The DI container, or null for an empty one.
     *
     * @return array{ 0: int, 1: string }
     */
    private function deleteSuperadmin( array $init , array $options , ?array $inputs = null , ?Container $container = null ) :array
    {
        $tester = new CommandTester( new AuthSuperadminDeleteCommand( 'command:auth:superadmin:delete' , $container ?? new Container() , $init ) ) ;

        if( $inputs !== null )
        {
            $tester->setInputs( $inputs ) ;
        }

        $status = $tester->execute( $options , [ 'interactive' => $inputs !== null ] ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    /**
     * Builds a document carrying only its `_key`.
     */
    private function document( string $key ) :stdClass
    {
        $document       = new stdClass() ;
        $document->_key = $key ;

        return $document ;
    }

    /**
     * A users model that finds the actor and the target, and fails to delete the target.
     */
    private function failingUsers( string $message ) :Documents&Stub
    {
        $users = $this->usersStub( [ $this->actor() , $this->target() ] ) ;
        $users->method( 'delete' )->willThrowException( new RuntimeException( $message ) ) ;

        return $users ;
    }

    /**
     * Builds a mock of the given class, whose given methods can be expected.
     *
     * @template T of object
     *
     * @param class-string<T>   $class
     * @param array<int, string> $methods
     *
     * @return T&MockObject
     */
    private function mock( string $class , array $methods ) :MockObject
    {
        return $this->getMockBuilder( $class )->disableOriginalConstructor()->onlyMethods( $methods )->getMock() ;
    }

    /**
     * The default command line : the target, and the reason.
     *
     * @return array<string, string>
     */
    private function options( string $userKey = self::TARGET_KEY ) :array
    {
        return
        [
            '--' . AuthSuperadminDeleteCommand::OPTION_USER_KEY => $userKey ,
            '--' . AuthSuperadminDeleteCommand::OPTION_REASON   => self::REASON ,
        ] ;
    }

    /**
     * Builds a stub of the given class, whose given methods answer nothing.
     *
     * @template T of object
     *
     * @param class-string<T>    $class
     * @param array<int, string> $methods
     *
     * @return T&Stub
     */
    private static function stub( string $class , array $methods ) :Stub
    {
        return static::getStubBuilder( $class )->disableOriginalConstructor()->onlyMethods( $methods )->getStub() ;
    }

    /**
     * The target : Bob, a superadmin.
     */
    private function target() :stdClass
    {
        return $this->user( self::TARGET_KEY , self::TARGET_ZITADEL_ID , 'bob@example.com' , 'Bob' ) ;
    }

    /**
     * Builds an unsigned JWT carrying the given claims : the command decodes it without verifying it.
     *
     * @param array<string, mixed> $claims
     */
    private static function token( array $claims ) :string
    {
        $encode = fn( array $part ) :string => rtrim( strtr( base64_encode( (string) json_encode( $part ) ) , '+/' , '-_' ) , '=' ) ;

        return $encode( [ 'alg' => 'none' , 'typ' => 'JWT' ] ) . '.' . $encode( $claims ) . '.signature' ;
    }

    /**
     * Returns the users model, the audit model and the Zitadel client of a run that must write nothing.
     *
     * @return array{ 0: Documents&MockObject, 1: Documents&MockObject, 2: ZitadelClient&MockObject }
     */
    private function untouched() :array
    {
        $users = $this->usersMock() ;
        $users->expects( $this->never() )->method( 'delete' ) ;

        $auditLogs = $this->mock( Documents::class , [ 'insert' , 'update' ] ) ;
        $auditLogs->expects( $this->never() )->method( 'insert' ) ;

        $zitadel = $this->mock( ZitadelClient::class , [ 'deleteUser' ] ) ;
        $zitadel->expects( $this->never() )->method( 'deleteUser' ) ;

        return [ $users , $auditLogs , $zitadel ] ;
    }

    /**
     * Builds a fictional user document.
     */
    private function user( string $key , string $identifier , string $email , string $givenName = 'Alice' ) :stdClass
    {
        $user             = new stdClass() ;
        $user->_key       = $key ;
        $user->identifier = $identifier ;
        $user->email      = $email ;
        $user->givenName  = $givenName ;
        $user->familyName = 'Example' ;

        return $user ;
    }

    /**
     * Builds a `user_has_roles` model in which only the given users hold the superadmin role.
     *
     * @param array<int, string> $superadmins The `_key`s of the superadmins.
     */
    private function userHasRoles( array $superadmins = [ self::ACTOR_KEY , self::TARGET_KEY ] ) :Edges&Stub
    {
        $userHasRoles = self::stub( Edges::class , [ 'count' ] ) ;

        $userHasRoles->method( 'count' )->willReturnCallback
        (
            fn( array $init ) :int => in_array( $init[ Arango::BINDS ][ 'userId' ] , array_map( fn( string $key ) :string => 'users/' . $key , $superadmins ) , true )
                                   && $init[ Arango::BINDS ][ 'roleId' ] === self::ROLE_ID ? 1 : 0
        ) ;

        return $userHasRoles ;
    }

    /**
     * Builds a users model that finds the given users by their Zitadel identifier or by their `_key`,
     * on which a deletion can be expected.
     *
     * @param array<int, stdClass>|null $users The users, the actor and the target by default.
     */
    private function usersMock( ?array $users = null ) :Documents&MockObject
    {
        $model = $this->mock( Documents::class , [ 'get' , 'delete' ] ) ;
        $model->method( 'get' )->willReturnCallback( $this->finder( $users ?? [ $this->actor() , $this->target() ] ) ) ;

        return $model ;
    }

    /**
     * Builds a users model that finds the given users by their Zitadel identifier or by their `_key`,
     * without any expectation.
     *
     * @param array<int, stdClass> $users
     */
    private function usersStub( array $users ) :Documents&Stub
    {
        $model = self::stub( Documents::class , [ 'get' , 'delete' ] ) ;
        $model->method( 'get' )->willReturnCallback( $this->finder( $users ) ) ;

        return $model ;
    }

    /**
     * Answers the user whose property named by `Arango::KEY` holds `Arango::VALUE`.
     *
     * @param array<int, stdClass> $users
     */
    private function finder( array $users ) :callable
    {
        return fn( array $init ) :?stdClass => array_find
        (
            $users ,
            fn( stdClass $user ) :bool => ( $user->{ $init[ Arango::KEY ] } ?? null ) === $init[ Arango::VALUE ]
        ) ;
    }

    /**
     * Wires the command : every model is a stub answering the actor, the target, the superadmin role and
     * no invitation or session, unless given.
     *
     * @return array<string, mixed>
     */
    private function wiring
    (
        ?Documents     $users        = null ,
        ?Documents     $roles        = null ,
        ?Edges         $userHasRoles = null ,
        ?Documents     $auditLogs    = null ,
        ?Documents     $invitations  = null ,
        ?Documents     $sessions     = null ,
        ?ZitadelClient $zitadel      = null ,
    )
    :array
    {
        if( $roles === null )
        {
            $role       = new stdClass() ;
            $role->_id  = self::ROLE_ID ;
            $role->name = 'superadmin' ;

            $roles = self::stub( Documents::class , [ 'get' ] ) ;
            $roles->method( 'get' )->willReturn( $role ) ;
        }

        $empty = self::stub( Documents::class , [ 'list' , 'update' , 'insert' ] ) ;
        $empty->method( 'list' )->willReturn( [] ) ;

        return
        [
            AuthSuperadminDeleteCommand::AUDIT_LOGS_MODEL  => $auditLogs    ?? $empty ,
            AuthSuperadminDeleteCommand::INVITATIONS_MODEL => $invitations  ?? $empty ,
            AuthSuperadminDeleteCommand::ROLES_MODEL       => $roles ,
            AuthSuperadminDeleteCommand::SESSIONS_MODEL    => $sessions     ?? $empty ,
            AuthSuperadminDeleteCommand::USER_HAS_ROLES    => $userHasRoles ?? $this->userHasRoles() ,
            AuthSuperadminDeleteCommand::USERS_MODEL       => $users        ?? $this->usersStub( [ $this->actor() , $this->target() ] ) ,
            AuthSuperadminDeleteCommand::ZITADEL_CLIENT    => $zitadel      ?? self::stub( ZitadelClient::class , [ 'deleteUser' ] ) ,
        ] ;
    }
}
