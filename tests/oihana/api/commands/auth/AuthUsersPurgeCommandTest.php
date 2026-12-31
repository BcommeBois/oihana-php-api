<?php

namespace tests\oihana\api\commands\auth ;

use Closure ;

use DI\Container ;

use oihana\api\commands\auth\AuthSuperadminDeleteCommand ;
use oihana\api\commands\auth\AuthUsersPurgeCommand ;
use oihana\api\enums\AuditResource ;
use oihana\api\middlewares\AuditLog ;

use oihana\arango\clients\exceptions\ConflictException ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;

use oihana\commands\enums\ExitCode ;

use oihana\signals\Signal ;

use oihana\zitadel\enums\ZitadelOutput ;
use oihana\zitadel\ZitadelClient ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use RuntimeException ;

use stdClass ;

use Symfony\Component\Console\Tester\CommandTester ;

use Throwable ;

use xyz\oihana\schema\auth\User ;
use xyz\oihana\schema\constants\InvitationStatus ;
use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\enumerations\AuditActionType ;

/**
 * The daily purge of the accounts. What it removes does not come back : every case where nothing must be removed is essayed first —
 * a protected account, a superadmin, a dry run, no delay, no superadmin role, no trace, no Zitadel client.
 *
 * The models are doubles : each reading of the accounts is recognized by its conditions, and every write is noted in order.
 */
#[CoversClass( AuthUsersPurgeCommand::class )]
final class AuthUsersPurgeCommandTest extends TestCase
{
    /**
     * The conditions of the accounts disabled for long.
     */
    private const array LONG_DISABLED = [ 'doc.status == @disabled' , 'doc.disabledAt != null' , 'doc.disabledAt <= @limit' ] ;

    /**
     * The conditions of the new addresses never confirmed.
     */
    private const array PENDING_EMAILS = [ 'doc.pendingEmail != null' , 'doc.pendingEmailCodeExpiresAt < @now' ] ;

    /**
     * The conditions of the accounts disabled without a date.
     */
    private const array UNDATED = [ 'doc.status == @disabled' , 'doc.disabledAt == null' ] ;

    /**
     * The conditions of the accounts that wait for an invitation.
     */
    private const array WAITING = [ 'doc.invitationStatus == @pending' ] ;

    /**
     * What each reading of the accounts was asked, by its conditions.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $asked = [] ;

    /**
     * The accounts that changed since they were read : the base removes none of them.
     *
     * @var list<string>
     */
    private array $changed = [] ;

    /**
     * What was done, in order.
     *
     * @var list<string>
     */
    private array $calls = [] ;

    /**
     * What fails, by the name of its call : a message, or what is thrown.
     *
     * @var array<string, string|Throwable>
     */
    private array $failing = [] ;

    /**
     * The accounts each reading finds, by its conditions.
     *
     * @var array<string, list<object>>
     */
    private array $found = [] ;

    /**
     * The accounts the base no longer has.
     *
     * @var list<string>
     */
    private array $gone = [] ;

    /**
     * The accounts that still have an invitation.
     *
     * @var list<string>
     */
    private array $invited = [] ;

    /**
     * What Zitadel answers to a removal.
     */
    private ?object $removed ;

    /**
     * What Zitadel answers to a change of address.
     *
     * @var array<string, mixed>
     */
    private array $rollback = [ ZitadelOutput::SUCCESS => true ] ;

    /**
     * What the base was asked to remove, by account.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $removals = [] ;

    /**
     * The superadmin role, or `null` when the base has none.
     */
    private ?object $role ;

    /**
     * The documents written, by the name of their call.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $written = [] ;

    protected function setUp() :void
    {
        $this->removed = new stdClass() ;
        $this->role    = (object) [ Schema::_KEY => 'sa' , Schema::NAME => 'superadmin' ] ;
    }

    // =========================================================================
    // What is read
    // =========================================================================

    public function testWithoutItsModelsTheCommandFails() :void
    {
        [ $status , $output ] = $this->runPurge( [ AuthUsersPurgeCommand::USER_HAS_ROLES => null ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'One or more required models are not wired' , $output ) ;
        $this->assertSame( [] , $this->asked ) ;
    }

    public function testEachStepAsksForItsOwnAccounts() :void
    {
        $limit = gmdate( Iso8601Format::DATE_TIME_ZULU , time() - 365 * 86400 ) ;

        [ $status ] = $this->runPurge() ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame
        (
            [
                $this->reading( self::UNDATED        ) ,
                $this->reading( self::LONG_DISABLED  ) ,
                $this->reading( self::PENDING_EMAILS ) ,
                $this->reading( self::WAITING        ) ,
            ] ,
            array_keys( $this->asked )
        ) ;

        $binds = $this->asked[ $this->reading( self::LONG_DISABLED ) ] ;

        $this->assertSame( 'disabled' , $binds[ 'disabled' ] ) ;
        $this->assertGreaterThanOrEqual( $limit , $binds[ 'limit' ] ) ;
        $this->assertLessThanOrEqual( gmdate( Iso8601Format::DATE_TIME_ZULU , time() - 365 * 86400 ) , $binds[ 'limit' ] ) ;
        $this->assertLessThanOrEqual( gmdate( Iso8601Format::DATE_TIME_ZULU ) , $this->asked[ $this->reading( self::PENDING_EMAILS ) ][ 'now' ] ) ;
        $this->assertSame( [] , $this->calls ) ;
    }

    // =========================================================================
    // What is never removed
    // =========================================================================

    public function testAProtectedAccountAndASuperadminAreKept() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'guarded' , [ Oihana::PROTECTED => true ] ) , $this->old( 'root' ) , $this->old( 'bob' ) ) ;

        [ $status , $output ] = $this->runPurge() ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'users/guarded : kept, protected.' , $output ) ;
        $this->assertStringContainsString( 'users/root : kept, superadmin.'   , $output ) ;
        $this->assertSame( [ 'delete users/bob' ] , array_values( preg_grep( '/^delete/' , $this->calls ) ) ) ;
    }

    public function testADryRunTellsEverythingAndWritesNothing() :void
    {
        $this->find( self::UNDATED        , $this->account( 'undated' ) ) ;
        $this->find( self::LONG_DISABLED  , $this->old( 'bob' ) ) ;
        $this->find( self::PENDING_EMAILS , $this->account( 'carol' ) ) ;
        $this->find( self::WAITING        , $this->account( 'dave' ) ) ;

        [ $status , $output ] = $this->runPurge( options : [ '--' . AuthUsersPurgeCommand::OPTION_DRY_RUN => true ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $this->calls ) ;

        foreach( [ 'DRY RUN' , 'users/undated' , 'users/bob' , 'users/carol' , 'users/dave' , 'Nothing was written.' ] as $expected )
        {
            $this->assertStringContainsString( $expected , $output ) ;
        }
    }

    /**
     * @return array<string, array{ 0: mixed }>
     */
    public static function noDelays() :array
    {
        return [ 'zero' => [ 0 ] , 'negative' => [ -1 ] , 'missing' => [ null ] , 'not a number' => [ '365' ] ] ;
    }

    #[DataProvider( 'noDelays' )]
    public function testWithoutADelayTheAccountsAreKeptForEver( mixed $delay ) :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) ) ;

        [ $status , $output ] = $this->runPurge( [ AuthUsersPurgeCommand::PURGE_DISABLED_AFTER => $delay ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Kept for ever' , $output ) ;
        $this->assertArrayNotHasKey( $this->reading( self::LONG_DISABLED ) , $this->asked ) ;
        $this->assertSame( [] , $this->calls ) ;
    }

    public function testNobodyIsRemovedWhenTheSuperadminRoleCannotBeFound() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) ) ;
        $this->find( self::UNDATED       , $this->account( 'undated' ) ) ;

        foreach( [ null , (object) [ Schema::NAME => 'superadmin' ] ] as $role )
        {
            $this->calls = [] ;
            $this->role  = $role ;

            [ $status , $output ] = $this->runPurge() ;

            $this->assertSame( ExitCode::FAILURE , $status ) ;
            $this->assertStringContainsString( 'the superadmin role cannot be found, nobody is removed' , $output ) ;
            $this->assertSame( [ 'update users/undated' ] , $this->calls , 'The other steps still run.' ) ;
        }
    }

    public function testAnAccountWhoseTraceCannotBeWrittenIsKept() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) ) ;

        $this->failing[ 'trace bob' ] = '' ;

        [ $status , $output ] = $this->runPurge() ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'users/bob : kept, its trace cannot be written in the audit' , $output ) ;
        $this->assertSame( [ 'trace bob' ] , $this->calls ) ;
    }

    public function testWithoutAZitadelClientOnlyAnAccountUnknownToZitadelIsRemoved() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) , $this->old( 'local' , [ Schema::IDENTIFIER => null ] ) ) ;

        [ $status , $output ] = $this->runPurge( [ AuthUsersPurgeCommand::ZITADEL_CLIENT => null ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'users/bob : kept, the Zitadel client is not configured' , $output ) ;
        $this->assertSame( [ 'trace local' , 'delete users/local' , 'invitations of local' , 'sessions of local' ] , $this->calls ) ;
    }

    // =========================================================================
    // An account removed
    // =========================================================================

    /**
     * The trace comes first, then the account, whose listeners are wired just before ; the rest follows.
     */
    public function testAnAccountDisabledForLongIsRemovedWithWhatItHas() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) ) ;

        $container = new Container() ;

        $container->set( 'listeners' , function() :stdClass { $this->calls[] = 'listeners' ; return new stdClass() ; } ) ;

        [ $status ] = $this->runPurge( [ AuthUsersPurgeCommand::EAGERS => [ 'listeners' ] ] , container : $container ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame
        (
            [ 'trace bob' , 'listeners' , 'delete users/bob' , 'zitadel removes zid-bob' , 'invitations of bob' , 'sessions of bob' ] ,
            $this->calls
        ) ;

        $trace = $this->written[ 'trace bob' ] ;

        $this->assertSame( AuditActionType::DELETE            , $trace[ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( AuthUsersPurgeCommand::AUDIT_EVENT , $trace[ 'event' ] ) ;
        $this->assertSame( 'success'                          , $trace[ 'outcome' ] ) ;
        $this->assertSame( 'command:auth:users:purge'         , $trace[ Oihana::PATH ] ) ;
        $this->assertSame( AuditResource::USERS               , $trace[ Oihana::RESOURCE ] ) ;
        $this->assertSame( 'bob'                              , $trace[ Oihana::RESOURCE_ID ] ) ;
        $this->assertStringContainsString( '2020-01-01T00:00:00Z, kept 365 days' , $trace[ Oihana::REASON ] ) ;
        $this->assertArrayHasKey( AuditLog::PURGE_AT , $trace ) ;
        $this->assertStringNotContainsString( 'bob@example.com' , (string) json_encode( $trace ) ) ;
        $this->assertStringNotContainsString( 'zid-bob'         , (string) json_encode( $trace ) ) ;
    }

    /**
     * The base removes the account only while it is still what the list said.
     */
    public function testAnAccountIsRemovedOnlyWhileItIsStillDisabledSinceTheSameDate() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) ) ;

        $this->runPurge() ;

        $this->assertSame
        (
            [ 'doc.status == @disabled' , 'doc.disabledAt == @disabledAt' , 'doc.protected != true' ] ,
            $this->removals[ 'bob' ][ Arango::CONDITIONS ]
        ) ;
        $this->assertSame( [ 'disabled' => 'disabled' , 'disabledAt' => '2020-01-01T00:00:00Z' ] , $this->removals[ 'bob' ][ Arango::BINDS ] ) ;
    }

    /**
     * Enabled while the purge was removing the others : nothing of it is touched, here nor on Zitadel.
     */
    public function testAnAccountEnabledSinceTheListWasReadIsKept() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) , $this->old( 'carol' ) ) ;

        $this->changed = [ 'bob' ] ;

        [ $status , $output ] = $this->runPurge() ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'users/bob : kept, it changed since it was read.' , $output ) ;
        $this->assertStringNotContainsString( 'users/bob : disabled' , $output ) ;
        $this->assertSame
        (
            [
                'trace bob'   , 'delete users/bob'   , 'outcome of trace-bob' ,
                'trace carol' , 'delete users/carol' , 'zitadel removes zid-carol' , 'invitations of carol' , 'sessions of carol' ,
            ] ,
            $this->calls
        ) ;
        $this->assertSame
        (
            [ 'outcome' => 'failure' , AuthSuperadminDeleteCommand::AUDIT_FIELD_ERROR_MESSAGE => 'kept, it changed since it was read' ] ,
            $this->written[ 'outcome of trace-bob' ]
        ) ;
    }

    public function testAnAccountSomebodyWritesAtTheSameMomentIsKept() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) ) ;

        $this->failing[ 'delete users/bob' ] = new ConflictException() ;

        [ $status , $output ] = $this->runPurge() ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'users/bob : kept, it changed since it was read.' , $output ) ;
        $this->assertSame( [ 'trace bob' , 'delete users/bob' , 'outcome of trace-bob' ] , $this->calls ) ;
    }

    /**
     * The row is gone, and a listener of its removal failed : no later run would find the account again, so the rest goes too.
     */
    public function testAListenerThatFailsDoesNotLeaveTheAccountOnZitadel() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) ) ;

        $this->failing[ 'delete users/bob' ] = 'listener down' ;
        $this->gone                          = [ 'bob' ] ;

        [ $status , $output ] = $this->runPurge() ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'users/bob : listener down' , $output ) ;
        $this->assertSame
        (
            [ 'trace bob' , 'delete users/bob' , 'zitadel removes zid-bob' , 'invitations of bob' , 'sessions of bob' , 'outcome of trace-bob' ] ,
            $this->calls
        ) ;
        $this->assertSame( 'listener down' , $this->written[ 'outcome of trace-bob' ][ AuthSuperadminDeleteCommand::AUDIT_FIELD_ERROR_MESSAGE ] ) ;
    }

    public function testAnAccountZitadelRefusesToRemoveIsRemovedAndTold() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) ) ;

        $this->removed = null ;

        [ $status , $output ] = $this->runPurge() ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'users/bob : Zitadel refused to remove its account' , $output ) ;
        $this->assertContains( 'delete users/bob' , $this->calls ) ;
    }

    public function testARemovalThatFailsIsTracedAndDoesNotStopTheNext() :void
    {
        $this->find( self::LONG_DISABLED , $this->old( 'bob' ) , $this->old( 'carol' ) ) ;

        $this->failing[ 'delete users/bob' ] = 'base down' ;

        [ $status , $output ] = $this->runPurge() ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'users/bob : base down' , $output ) ;
        $this->assertSame
        (
            [ 'outcome' => 'failure' , AuthSuperadminDeleteCommand::AUDIT_FIELD_ERROR_MESSAGE => 'base down' ] ,
            $this->written[ 'outcome of trace-bob' ]
        ) ;
        $this->assertNotContains( 'zitadel removes zid-bob' , $this->calls ) ;
        $this->assertContains( 'delete users/carol' , $this->calls ) ;
        $this->assertArrayNotHasKey( 'outcome of trace-carol' , $this->written ) ;
    }

    // =========================================================================
    // The other steps
    // =========================================================================

    public function testAnAccountDisabledWithoutADateReceivesTheOneOfTheDay() :void
    {
        $this->find( self::UNDATED , $this->account( 'undated' ) , (object) [ Schema::_KEY => '' ] ) ;

        $before = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;

        [ $status ] = $this->runPurge() ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'update users/undated' ] , $this->calls ) ;
        $this->assertSame( [ User::DISABLED_AT ] , array_keys( $this->written[ 'update users/undated' ] ) ) ;
        $this->assertGreaterThanOrEqual( $before , $this->written[ 'update users/undated' ][ User::DISABLED_AT ] ) ;
    }

    public function testANewAddressNeverConfirmedIsGivenUpInZitadelToo() :void
    {
        $this->find( self::PENDING_EMAILS , $this->account( 'carol' ) ) ;

        [ $status ] = $this->runPurge() ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'zitadel sets carol@example.com to zid-carol' , 'update users/carol' ] , $this->calls ) ;

        $written = $this->written[ 'update users/carol' ] ;

        foreach
        (
            [ User::PENDING_EMAIL , User::PENDING_EMAIL_SINCE , User::PENDING_EMAIL_CODE_HASH , User::PENDING_EMAIL_CODE_EXPIRES_AT ]
            as $field
        )
        {
            $this->assertArrayHasKey( $field , $written ) ;
            $this->assertNull( $written[ $field ] ) ;
        }
    }

    public function testANewAddressStaysWhenZitadelRefuses() :void
    {
        $this->find( self::PENDING_EMAILS , $this->account( 'carol' ) ) ;

        $this->rollback = [ ZitadelOutput::SUCCESS => false ] ;

        [ $status , $output ] = $this->runPurge() ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'users/carol : Identity provider refused the rollback' , $output ) ;
        $this->assertNotContains( 'update users/carol' , $this->calls ) ;
    }

    /**
     * An invitation still there says what it is itself, and an account already used waits for nothing.
     */
    public function testOnlyAnAccountWhoseInvitationIsGoneBecomesExpired() :void
    {
        $this->find
        (
            self::WAITING ,
            $this->account( 'gone' ) ,
            $this->account( 'there' ) ,
            $this->account( 'used' , [ User::LOGINS_COUNT => 3 ] )
        ) ;

        $this->invited = [ 'there' ] ;

        [ $status ] = $this->runPurge() ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'update users/gone' ] , $this->calls ) ;
        $this->assertSame( InvitationStatus::EXPIRED , $this->written[ 'update users/gone' ][ User::INVITATION_STATUS ] ) ;
    }

    public function testAStepThatCannotReadDoesNotStopTheOthers() :void
    {
        $this->find( self::WAITING , $this->account( 'gone' ) ) ;

        $this->failing[ $this->reading( self::LONG_DISABLED ) ] = 'base down' ;

        [ $status , $output ] = $this->runPurge() ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'base down'       , $output ) ;
        $this->assertStringContainsString( '1 failure(s)'    , $output ) ;
        $this->assertSame( [ 'update users/gone' ] , $this->calls ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * An account.
     *
     * @param string               $key  Its key.
     * @param array<string, mixed> $more What else it has.
     *
     * @return object
     */
    private function account( string $key , array $more = [] ) :object
    {
        return (object)
        [
            Schema::_KEY        => $key ,
            Schema::EMAIL       => $key . '@example.com' ,
            Schema::IDENTIFIER  => 'zid-' . $key ,
            User::LOGINS_COUNT  => 0 ,
            User::PENDING_EMAIL => 'new-' . $key . '@example.com' ,
            ...$more ,
        ] ;
    }

    /**
     * Notes a call, or fails when it was asked to.
     *
     * @param string               $call     The call.
     * @param array<string, mixed> $document What it writes.
     *
     * @return void
     */
    private function call( string $call , array $document = [] ) :void
    {
        $this->calls[]          = $call ;
        $this->written[ $call ] = $document ;

        $failure = $this->failing[ $call ] ?? '' ;

        if( $failure !== '' )
        {
            throw $failure instanceof Throwable ? $failure : new RuntimeException( $failure ) ;
        }
    }

    /**
     * A model whose methods answer.
     *
     * @param array<string, Closure> $methods The answers, by method.
     *
     * @return Documents
     */
    private function documents( array $methods ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( array_keys( $methods ) )->getStub() ;

        foreach( $methods as $method => $answer )
        {
            $model->method( $method )->willReturnCallback( $answer ) ;
        }

        return $model ;
    }

    /**
     * Sets the accounts a reading finds.
     *
     * @param list<string> $conditions The conditions of the reading.
     * @param object       ...$accounts The accounts.
     *
     * @return void
     */
    private function find( array $conditions , object ...$accounts ) :void
    {
        $this->found[ $this->reading( $conditions ) ] = array_values( $accounts ) ;
    }

    /**
     * The name of a reading.
     *
     * @param list<string> $conditions Its conditions.
     *
     * @return string
     */
    private function reading( array $conditions ) :string
    {
        return implode( ' && ' , $conditions ) ;
    }

    /**
     * An account disabled on the 1st of January 2020.
     *
     * @param string               $key  Its key.
     * @param array<string, mixed> $more What else it has.
     *
     * @return object
     */
    private function old( string $key , array $more = [] ) :object
    {
        return $this->account( $key , [ User::DISABLED_AT => '2020-01-01T00:00:00Z' , ...$more ] ) ;
    }

    /**
     * Runs the command, with a delay of 365 days.
     *
     * @param array<string, mixed> $init      What changes in the options of the command.
     * @param array<string, mixed> $options   The options of the command line.
     * @param Container            $container The DI container.
     *
     * @return array{ 0: int, 1: string } The exit code, and the report on one line.
     */
    private function runPurge( array $init = [] , array $options = [] , Container $container = new Container() ) :array
    {
        $tester = new CommandTester( new AuthUsersPurgeCommand( 'command:auth:users:purge' , $container ,
        [
            AuthUsersPurgeCommand::AUDIT_LOGS_MODEL     => $this->documents
            ([
                'insert' => function( array $init ) :?object
                {
                    $key = $init[ Arango::DOC ][ Oihana::RESOURCE_ID ] ;

                    $this->call( 'trace ' . $key , $init[ Arango::DOC ] ) ;

                    return isset( $this->failing[ 'trace ' . $key ] ) ? null : (object) [ Schema::_KEY => 'trace-' . $key ] ;
                } ,
                'update' => function( array $init ) :null
                {
                    $this->call( 'outcome of ' . $init[ Arango::VALUE ] , $init[ Arango::DOC ] ) ;
                    return null ;
                } ,
            ]) ,
            AuthUsersPurgeCommand::INVITATIONS_MODEL    => $this->documents
            ([
                'count' => fn( array $init ) :int => in_array( $init[ Arango::BINDS ][ 'invited' ] , $this->invited , true ) ? 1 : 0 ,
                'list'  => function( array $init ) :array
                {
                    $this->call( 'invitations of ' . $init[ Arango::BINDS ][ 'invitationUserKey' ] ) ;
                    return [] ;
                } ,
            ]) ,
            AuthUsersPurgeCommand::PURGE_AFTER          => 1095 ,
            AuthUsersPurgeCommand::PURGE_DISABLED_AFTER => 365 ,
            AuthUsersPurgeCommand::ROLES_MODEL          => $this->documents([ 'get' => fn() :?object => $this->role ]) ,
            AuthUsersPurgeCommand::SESSIONS_MODEL       => $this->documents
            ([
                'list' => function( array $init ) :array
                {
                    $this->call( 'sessions of ' . $init[ Arango::BINDS ][ 'revokeUserId' ] ) ;
                    return [] ;
                } ,
            ]) ,
            AuthUsersPurgeCommand::USER_HAS_ROLES       => $this->userHasRoles() ,
            AuthUsersPurgeCommand::USERS_MODEL          => $this->users() ,
            AuthUsersPurgeCommand::ZITADEL_CLIENT       => $this->zitadel() ,
            ...$init ,
        ])) ;

        $status = $tester->execute( $options ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    /**
     * The roles of the accounts : `root` is a superadmin.
     *
     * @return Edges
     */
    private function userHasRoles() :Edges
    {
        $edges = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'count' ])->getStub() ;

        $edges->method( 'count' )->willReturnCallback
        (
            static fn( array $init ) :int => $init[ Arango::BINDS ] === [ 'userId' => 'users/root' , 'roleId' => 'roles/sa' ] ? 1 : 0
        ) ;

        $edges->from = $this->documents( [ 'get' => static fn() => null ] ) ;
        $edges->to   = $this->documents( [ 'get' => static fn() => null ] ) ;

        $edges->from->afterDelete = new Signal() ;
        $edges->from->collection  = 'users' ;
        $edges->to->afterDelete   = new Signal() ;
        $edges->to->collection    = 'roles' ;

        return $edges ;
    }

    /**
     * The accounts : a reading finds what {@see self::find()} set.
     *
     * @return Documents
     */
    private function users() :Documents
    {
        return $this->documents
        ([
            'delete' => function( array $init ) :?object
            {
                $this->removals[ $init[ Arango::VALUE ] ] = $init ;

                $this->call( 'delete users/' . $init[ Arango::VALUE ] ) ;

                return in_array( $init[ Arango::VALUE ] , $this->changed , true ) ? null : (object) [ Schema::_KEY => $init[ Arango::VALUE ] ] ;
            } ,
            'exist'  => fn( array $init ) :bool => !in_array( $init[ Arango::VALUE ] , $this->gone , true ) ,
            'get'    => function( array $init ) :?object
            {
                foreach( array_merge( ...array_values( $this->found ) ) as $account )
                {
                    if( $account->{ Schema::_KEY } === $init[ Arango::VALUE ] )
                    {
                        return $account ;
                    }
                }

                return null ;
            } ,
            'list'   => function( array $init ) :array
            {
                $name = $this->reading( $init[ Arango::CONDITIONS ] ) ;

                $this->asked[ $name ] = $init[ Arango::BINDS ] ;

                if( isset( $this->failing[ $name ] ) )
                {
                    throw new RuntimeException( $this->failing[ $name ] ) ;
                }

                return $this->found[ $name ] ?? [] ;
            } ,
            'update' => function( array $init ) :null
            {
                $this->call( 'update users/' . $init[ Arango::VALUE ] , $init[ Arango::DOC ] ) ;
                return null ;
            } ,
        ]) ;
    }

    /**
     * The client of Zitadel.
     *
     * @return ZitadelClient
     */
    private function zitadel() :ZitadelClient
    {
        $client = static::getStubBuilder( ZitadelClient::class )->disableOriginalConstructor()->onlyMethods([ 'deleteUser' , 'setEmail' ])->getStub() ;

        $client->method( 'deleteUser' )->willReturnCallback( function( string $userId ) :?object
        {
            $this->call( 'zitadel removes ' . $userId ) ;
            return $this->removed ;
        }) ;

        $client->method( 'setEmail' )->willReturnCallback( function( string $userId , string $email ) :array
        {
            $this->call( "zitadel sets $email to $userId" ) ;
            return $this->rollback ;
        }) ;

        return $client ;
    }
}
