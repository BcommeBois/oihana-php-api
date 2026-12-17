<?php

namespace tests\oihana\api\commands\auth ;

use DI\Container;

use oihana\api\commands\auth\AuthSuperadminCreateCommand;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\commands\enums\ExitCode;
use oihana\exceptions\http\Error409;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Prop;
use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use stdClass;

use Symfony\Component\Console\Tester\CommandTester;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\InvitationStatus;
use xyz\oihana\schema\constants\UserStatus;

/**
 * Tests the `auth:superadmin:create` command end to end : it stops when a superadmin exists, asks for
 * what the options leave out, reuses an existing Zitadel account rather than creating a second one,
 * completes an existing ArangoDB user rather than duplicating it, and attaches the superadmin role.
 */
#[CoversClass( AuthSuperadminCreateCommand::class )]
final class AuthSuperadminCreateCommandTest extends TestCase
{
    private const string EMAIL      = 'alice@example.com' ;
    private const string ROLE_KEY   = '200001' ;
    private const string USER_KEY   = '100001' ;
    private const string ZITADEL_ID = '310000000000000101' ;

    // =========================================================================
    // Before any write
    // =========================================================================

    /**
     * Once a user holds the superadmin role, the command stops : it never adds a second one.
     */
    public function testAnExistingSuperadminStopsTheCommand() :void
    {
        $userHasRoles = $this->mock( Edges::class , [ 'existEdgeTo' , 'insertEdge' ] ) ;
        $userHasRoles->expects( $this->once() )->method( 'existEdgeTo' )->with( self::ROLE_KEY )->willReturn( true ) ;
        $userHasRoles->expects( $this->never() )->method( 'insertEdge' ) ;

        $users = $this->mock( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->expects( $this->never() )->method( 'insert' ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , userHasRoles : $userHasRoles ) ,
            $this->options()
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'A superadmin user already exists. Skipping.' , $output ) ;
    }

    /**
     * An email made of blanks is no email.
     */
    public function testABlankEmailFails() :void
    {
        $users = $this->mock( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->expects( $this->never() )->method( 'insert' ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users ) ,
            [ '--' . AuthSuperadminCreateCommand::OPTION_EMAIL => '   ' ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Skipping superadmin creation (missing email).' , $output ) ;
    }

    /**
     * Without `--email`, the email is asked until it is valid, then stored in lower case.
     */
    public function testTheEmailIsAskedUntilValid() :void
    {
        $users = $this->newUsers() ;
        $users->expects( $this->once() )
              ->method( 'insert' )
              ->with( $this->callback( fn( array $init ) :bool => $init[ Arango::DOC ][ Prop::EMAIL ] === self::EMAIL ) ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users ) ,
            [
                '--' . AuthSuperadminCreateCommand::OPTION_GIVEN_NAME  => 'Alice' ,
                '--' . AuthSuperadminCreateCommand::OPTION_FAMILY_NAME => 'Example' ,
                '--' . AuthSuperadminCreateCommand::OPTION_NO_ZITADEL  => true ,
            ] ,
            [ 'not-an-email' , 'Alice@Example.com' ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Superadmin email' , $output ) ;
        $this->assertStringContainsString( 'Invalid email address.' , $output ) ;
    }

    /**
     * Without the names, they are asked ; a name left empty stops the command before any write.
     */
    public function testAMissingNameFails() :void
    {
        $users = $this->mock( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->expects( $this->never() )->method( 'insert' ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users ) ,
            [
                '--' . AuthSuperadminCreateCommand::OPTION_EMAIL      => self::EMAIL ,
                '--' . AuthSuperadminCreateCommand::OPTION_NO_ZITADEL => true ,
            ] ,
            [ 'Alice' , '' ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'First name' , $output ) ;
        $this->assertStringContainsString( 'Last name' , $output ) ;
        $this->assertStringContainsString( 'Skipping superadmin creation (missing info).' , $output ) ;
    }

    // =========================================================================
    // Without Zitadel
    // =========================================================================

    /**
     * With `--no-zitadel`, Zitadel is never called ; the user is created active, without identifier,
     * then given the superadmin role.
     */
    public function testNoZitadelCreatesTheLocalUserAndAssignsTheRole() :void
    {
        $zitadel = $this->mock( ZitadelClient::class , [ 'findUserByEmail' , 'createUser' ] ) ;
        $zitadel->expects( $this->never() )->method( 'findUserByEmail' ) ;

        $document = null ;

        $users = $this->newUsers() ;
        $users->expects( $this->once() )
              ->method( 'insert' )
              ->willReturnCallback( function( array $init ) use ( &$document ) { $document = $init[ Arango::DOC ] ; return null ; } ) ;

        $userHasRoles = $this->mock( Edges::class , [ 'existEdgeTo' , 'insertEdge' ] ) ;
        $userHasRoles->expects( $this->once() )->method( 'insertEdge' )->with( self::USER_KEY , self::ROLE_KEY ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , userHasRoles : $userHasRoles , zitadel : $zitadel ) ,
            $this->options() + [ '--' . AuthSuperadminCreateCommand::OPTION_NO_ZITADEL => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;

        $this->assertSame( 'Alice'                    , $document[ Prop::GIVEN_NAME        ] ) ;
        $this->assertSame( 'Example'                  , $document[ Prop::FAMILY_NAME       ] ) ;
        $this->assertSame( self::EMAIL                , $document[ Prop::EMAIL             ] ) ;
        $this->assertTrue (                             $document[ User::ACTIVATED         ] ) ;
        $this->assertSame( InvitationStatus::ACCEPTED , $document[ User::INVITATION_STATUS ] ) ;
        $this->assertSame( 0                          , $document[ User::LOGINS_COUNT      ] ) ;
        $this->assertSame( UserStatus::ACTIVE         , $document[ User::STATUS            ] ) ;
        $this->assertNotEmpty( $document[ User::FIRST_LOGIN_AT ] ) ;
        $this->assertArrayNotHasKey( Prop::IDENTIFIER , $document ) ;

        $this->assertStringContainsString( 'Zitadel step skipped (--no-zitadel).' , $output ) ;
        $this->assertStringContainsString( 'User ' . self::EMAIL . ' created in ArangoDB' , $output ) ;
        $this->assertStringContainsString( 'Superadmin role assigned to ' . self::EMAIL , $output ) ;
    }

    public function testWithoutZitadelClientOnlyTheLocalUserIsCreated() :void
    {
        $users = $this->newUsers() ;
        $users->expects( $this->once() )->method( 'insert' ) ;

        [ $status , $output ] = $this->createSuperadmin( $this->wiring( users : $users , zitadel : false ) , $this->options() ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel client not available. Creating local user only.' , $output ) ;
    }

    // =========================================================================
    // An existing Zitadel account
    // =========================================================================

    /**
     * An existing Zitadel account is reused — never a second one — and its names fill the missing options.
     */
    public function testAnExistingZitadelAccountIsReused() :void
    {
        $zitadel = $this->mock( ZitadelClient::class , [ 'findUserByEmail' , 'createUser' ] ) ;
        $zitadel->expects( $this->once() )->method( 'findUserByEmail' )->with( self::EMAIL )->willReturn( $this->zitadelUser( 'USER_STATE_ACTIVE' ) ) ;
        $zitadel->expects( $this->never() )->method( 'createUser' ) ;

        $users = $this->newUsers() ;
        $users->expects( $this->once() )
              ->method( 'insert' )
              ->with( $this->callback( fn( array $init ) :bool => $init[ Arango::DOC ][ Prop::IDENTIFIER ] === self::ZITADEL_ID
                                                                && $init[ Arango::DOC ][ Prop::GIVEN_NAME ] === 'Alice'
                                                                && $init[ Arango::DOC ][ Prop::FAMILY_NAME ] === 'Example' ) ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , zitadel : $zitadel ) ,
            [ '--' . AuthSuperadminCreateCommand::OPTION_EMAIL => self::EMAIL ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Found in Zitadel: Alice Example (ID: ' . self::ZITADEL_ID . ')' , $output ) ;
        $this->assertStringContainsString( 'Zitadel state: USER_STATE_ACTIVE' , $output ) ;
        $this->assertStringContainsString( '(identifier: ' . self::ZITADEL_ID . ')' , $output ) ;
    }

    /**
     * An account not yet active is provisioned, with a warning : the invitation flow will activate it.
     */
    public function testAnAccountNotYetActiveWarns() :void
    {
        $users = $this->newUsers() ;
        $users->expects( $this->once() )->method( 'insert' ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , zitadel : $this->zitadelFinding( $this->zitadelUser( 'USER_STATE_INITIAL' ) ) ) ,
            $this->options()
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel reports state=USER_STATE_INITIAL for this user' , $output ) ;
    }

    /**
     * An account without a state is reused without a word on it.
     */
    public function testAnAccountWithoutStateIsReused() :void
    {
        $users = $this->newUsers() ;
        $users->expects( $this->once() )->method( 'insert' ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , zitadel : $this->zitadelFinding( $this->zitadelUser( null ) ) ) ,
            $this->options()
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringNotContainsString( 'Zitadel state:' , $output ) ;
        $this->assertStringNotContainsString( 'Zitadel reports state=' , $output ) ;
    }

    /**
     * A locked account could never log in : it is refused, and nothing is written.
     */
    public function testADisabledAccountIsRefused() :void
    {
        $users = $this->mock( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->expects( $this->never() )->method( 'insert' ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , zitadel : $this->zitadelFinding( $this->zitadelUser( 'USER_STATE_LOCKED' ) ) ) ,
            $this->options()
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'The Zitadel account for "' . self::EMAIL . '" is disabled (state=USER_STATE_LOCKED).' , $output ) ;
        $this->assertStringContainsString( 'pass --force to provision it anyway.' , $output ) ;
    }

    /**
     * `--force` provisions a locked account anyway.
     */
    public function testForceProvisionsADisabledAccount() :void
    {
        $users = $this->newUsers() ;
        $users->expects( $this->once() )->method( 'insert' ) ;

        [ $status ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , zitadel : $this->zitadelFinding( $this->zitadelUser( 'USER_STATE_LOCKED' ) ) ) ,
            $this->options() + [ '--' . AuthSuperadminCreateCommand::OPTION_FORCE => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
    }

    // =========================================================================
    // No Zitadel account yet
    // =========================================================================

    /**
     * With `--yes`, a missing Zitadel account is created, and its id becomes the identifier of the user.
     */
    public function testAMissingAccountIsCreatedInZitadel() :void
    {
        $zitadel = $this->mock( ZitadelClient::class , [ 'findUserByEmail' , 'createUser' ] ) ;
        $zitadel->method( 'findUserByEmail' )->willReturn( null ) ;
        $zitadel->expects( $this->once() )
                ->method( 'createUser' )
                ->with( self::EMAIL , 'Alice' , 'Example' )
                ->willReturn( (object) [ 'userId' => self::ZITADEL_ID ] ) ;

        $users = $this->newUsers() ;
        $users->expects( $this->once() )
              ->method( 'insert' )
              ->with( $this->callback( fn( array $init ) :bool => $init[ Arango::DOC ][ Prop::IDENTIFIER ] === self::ZITADEL_ID ) ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , zitadel : $zitadel ) ,
            $this->options() + [ '--' . AuthSuperadminCreateCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Not found in Zitadel.' , $output ) ;
        $this->assertStringContainsString( 'User created in Zitadel (ID: ' . self::ZITADEL_ID . ')' , $output ) ;
    }

    /**
     * Without the names, they are asked before the account is created, once confirmed.
     */
    public function testTheNamesAreAskedBeforeCreatingTheAccount() :void
    {
        $zitadel = $this->mock( ZitadelClient::class , [ 'findUserByEmail' , 'createUser' ] ) ;
        $zitadel->method( 'findUserByEmail' )->willReturn( null ) ;
        $zitadel->expects( $this->once() )
                ->method( 'createUser' )
                ->with( self::EMAIL , 'Alice' , 'Example' )
                ->willReturn( (object) [ 'userId' => self::ZITADEL_ID ] ) ;

        $users = $this->newUsers() ;
        $users->expects( $this->once() )->method( 'insert' ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , zitadel : $zitadel ) ,
            [ '--' . AuthSuperadminCreateCommand::OPTION_EMAIL => self::EMAIL ] ,
            [ 'Alice' , 'Example' , 'yes' ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Create this user in Zitadel?' , $output ) ;
    }

    /**
     * A refused creation creates no Zitadel account : the local user is created without identifier.
     */
    public function testARefusedCreationCreatesTheLocalUserOnly() :void
    {
        $zitadel = $this->mock( ZitadelClient::class , [ 'findUserByEmail' , 'createUser' ] ) ;
        $zitadel->method( 'findUserByEmail' )->willReturn( null ) ;
        $zitadel->expects( $this->never() )->method( 'createUser' ) ;

        $users = $this->newUsers() ;
        $users->expects( $this->once() )
              ->method( 'insert' )
              ->with( $this->callback( fn( array $init ) :bool => !array_key_exists( Prop::IDENTIFIER , $init[ Arango::DOC ] ) ) ) ;

        [ $status ] = $this->createSuperadmin( $this->wiring( users : $users , zitadel : $zitadel ) , $this->options() , [ 'no' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
    }

    /**
     * A failed Zitadel creation is reported, and the local user is created without identifier.
     */
    public function testAFailedCreationIsReported() :void
    {
        $zitadel = $this->mock( ZitadelClient::class , [ 'findUserByEmail' , 'createUser' ] ) ;
        $zitadel->method( 'findUserByEmail' )->willReturn( null ) ;
        $zitadel->expects( $this->once() )->method( 'createUser' )->willReturn( null ) ;

        $users = $this->newUsers() ;
        $users->expects( $this->once() )
              ->method( 'insert' )
              ->with( $this->callback( fn( array $init ) :bool => !array_key_exists( Prop::IDENTIFIER , $init[ Arango::DOC ] ) ) ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , zitadel : $zitadel ) ,
            $this->options() + [ '--' . AuthSuperadminCreateCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Failed to create user in Zitadel' , $output ) ;
    }

    // =========================================================================
    // An existing ArangoDB user
    // =========================================================================

    /**
     * An existing ArangoDB user is completed, never duplicated : only its missing fields are written,
     * and `firstLoginAt` takes its last login.
     */
    public function testAnExistingUserIsCompleted() :void
    {
        $existing            = new stdClass() ;
        $existing->_key      = self::USER_KEY ;
        $existing->email     = self::EMAIL ;
        $existing->lastLogin = '2026-01-02T03:04:05Z' ;

        $users = $this->mock( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->method( 'get' )->willReturn( $existing ) ;
        $users->expects( $this->never() )->method( 'insert' ) ;
        $users->expects( $this->once() )
              ->method( 'update' )
              ->with
              ([
                  Arango::KEY   => Schema::_KEY ,
                  Arango::VALUE => self::USER_KEY ,
                  Arango::DOC   =>
                  [
                      Prop::IDENTIFIER        => self::ZITADEL_ID ,
                      User::ACTIVATED         => true ,
                      User::FIRST_LOGIN_AT    => '2026-01-02T03:04:05Z' ,
                      User::STATUS            => UserStatus::ACTIVE ,
                      User::INVITATION_STATUS => InvitationStatus::ACCEPTED ,
                      User::LOGINS_COUNT      => 0 ,
                  ] ,
              ]) ;

        $userHasRoles = $this->mock( Edges::class , [ 'existEdgeTo' , 'insertEdge' ] ) ;
        $userHasRoles->expects( $this->once() )->method( 'insertEdge' )->with( self::USER_KEY , self::ROLE_KEY ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , userHasRoles : $userHasRoles , zitadel : $this->zitadelFinding( $this->zitadelUser( 'USER_STATE_ACTIVE' ) ) ) ,
            $this->options()
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'User ' . self::EMAIL . ' already exists in ArangoDB' , $output ) ;
        $this->assertStringContainsString( 'Updated fields: identifier, activated, firstLoginAt, status, invitationStatus, loginsCount' , $output ) ;
    }

    /**
     * A complete existing user is not written at all, and still gets the role.
     */
    public function testACompleteUserIsNotWritten() :void
    {
        $existing                   = new stdClass() ;
        $existing->_key             = self::USER_KEY ;
        $existing->email            = self::EMAIL ;
        $existing->identifier       = self::ZITADEL_ID ;
        $existing->activated        = true ;
        $existing->firstLoginAt     = '2026-01-02T03:04:05Z' ;
        $existing->status           = UserStatus::ACTIVE ;
        $existing->invitationStatus = InvitationStatus::ACCEPTED ;
        $existing->loginsCount      = 3 ;

        $users = $this->mock( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->method( 'get' )->willReturn( $existing ) ;
        $users->expects( $this->never() )->method( 'insert' ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        $userHasRoles = $this->mock( Edges::class , [ 'existEdgeTo' , 'insertEdge' ] ) ;
        $userHasRoles->expects( $this->once() )->method( 'insertEdge' )->with( self::USER_KEY , self::ROLE_KEY ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , userHasRoles : $userHasRoles ) ,
            $this->options() + [ '--' . AuthSuperadminCreateCommand::OPTION_NO_ZITADEL => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringNotContainsString( 'Updated fields' , $output ) ;
    }

    // =========================================================================
    // The role
    // =========================================================================

    /**
     * A role already attached is not an error.
     */
    public function testARoleAlreadyAssignedIsNotAnError() :void
    {
        $userHasRoles = $this->mock( Edges::class , [ 'existEdgeTo' , 'insertEdge' ] ) ;
        $userHasRoles->expects( $this->once() )->method( 'insertEdge' )->willThrowException( new Error409() ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $this->newUsersStub() , userHasRoles : $userHasRoles ) ,
            $this->options() + [ '--' . AuthSuperadminCreateCommand::OPTION_NO_ZITADEL => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Superadmin role already assigned' , $output ) ;
    }

    /**
     * A failed role assignment is shown with its reason, and fails the command : nobody holds the role.
     */
    public function testAFailedRoleAssignmentFails() :void
    {
        $userHasRoles = $this->mock( Edges::class , [ 'existEdgeTo' , 'insertEdge' ] ) ;
        $userHasRoles->expects( $this->once() )->method( 'insertEdge' )->willThrowException( new RuntimeException( 'database unreachable' ) ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $this->newUsersStub() , userHasRoles : $userHasRoles ) ,
            $this->options() + [ '--' . AuthSuperadminCreateCommand::OPTION_NO_ZITADEL => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( '✗ Error assigning role: database unreachable' , $output ) ;
        $this->assertStringNotContainsString( 'Superadmin role assigned to' , $output ) ;
    }

    /**
     * Without the superadmin role, the command refuses before any write : no Zitadel account, no user.
     */
    public function testAMissingRoleRefusesBeforeAnyWrite() :void
    {
        $zitadel = $this->mock( ZitadelClient::class , [ 'findUserByEmail' , 'createUser' ] ) ;
        $zitadel->expects( $this->never() )->method( 'findUserByEmail' ) ;

        $users = $this->mock( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->expects( $this->never() )->method( 'insert' ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , zitadel : $zitadel , withRole : false ) ,
            $this->options() + [ '--' . AuthSuperadminCreateCommand::OPTION_YES => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'The `superadmin` role is missing from the roles collection — import the seeds first.' , $output ) ;
    }

    /**
     * Without the `user_has_roles` model, the command refuses before any write.
     */
    public function testAnUnwiredEdgeModelRefusesBeforeAnyWrite() :void
    {
        $users = $this->mock( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->expects( $this->never() )->method( 'insert' ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , userHasRoles : false ) ,
            $this->options() + [ '--' . AuthSuperadminCreateCommand::OPTION_NO_ZITADEL => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'The user_has_roles model is not wired — the superadmin role cannot be attached.' , $output ) ;
    }

    /**
     * A user that cannot be read back after its insertion gets no role, and the command fails.
     */
    public function testAUserNotReadBackFails() :void
    {
        $users = $this->mock( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->method( 'get' )->willReturn( null ) ;
        $users->expects( $this->once() )->method( 'insert' ) ;

        $userHasRoles = $this->mock( Edges::class , [ 'existEdgeTo' , 'insertEdge' ] ) ;
        $userHasRoles->expects( $this->never() )->method( 'insertEdge' ) ;

        [ $status , $output ] = $this->createSuperadmin
        (
            $this->wiring( users : $users , userHasRoles : $userHasRoles ) ,
            $this->options() + [ '--' . AuthSuperadminCreateCommand::OPTION_NO_ZITADEL => true ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'The user ' . self::EMAIL . ' could not be read back from ArangoDB — the superadmin role is not attached.' , $output ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Runs the command, and returns its exit status with its output, whitespace collapsed so a line
     * the console wrapped still reads as one.
     *
     * @param array<string, mixed>    $init    The dependencies of the command.
     * @param array<string, mixed>    $options The command line options.
     * @param array<int, string>|null $inputs  The answers to the questions, or null to run non-interactively.
     *
     * @return array{ 0: int, 1: string }
     */
    private function createSuperadmin( array $init , array $options , ?array $inputs = null ) :array
    {
        $tester = new CommandTester( new AuthSuperadminCreateCommand( 'command:auth:superadmin:create' , new Container() , $init ) ) ;

        if( $inputs !== null )
        {
            $tester->setInputs( $inputs ) ;
        }

        $status = $tester->execute( $options , [ 'interactive' => $inputs !== null ] ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    /**
     * The created user, as read back after its insertion.
     */
    private function created() :stdClass
    {
        $user        = new stdClass() ;
        $user->_key  = self::USER_KEY ;
        $user->email = self::EMAIL ;

        return $user ;
    }

    /**
     * Builds a mock of the given class, whose given methods can be expected.
     *
     * @template T of object
     *
     * @param class-string<T>    $class
     * @param array<int, string> $methods
     *
     * @return T&MockObject
     */
    private function mock( string $class , array $methods ) :MockObject
    {
        return $this->getMockBuilder( $class )->disableOriginalConstructor()->onlyMethods( $methods )->getMock() ;
    }

    /**
     * A users model in which the email is unknown, then found once inserted ; an insertion can be expected.
     */
    private function newUsers() :Documents&MockObject
    {
        $users = $this->mock( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->method( 'get' )->willReturnOnConsecutiveCalls( null , $this->created() ) ;

        return $users ;
    }

    /**
     * A users model in which the email is unknown, then found once inserted, without any expectation.
     */
    private function newUsersStub() :Documents&Stub
    {
        $users = self::stub( Documents::class , [ 'get' , 'insert' , 'update' ] ) ;
        $users->method( 'get' )->willReturnOnConsecutiveCalls( null , $this->created() ) ;

        return $users ;
    }

    /**
     * The complete command line : the email and the names.
     *
     * @return array<string, string>
     */
    private function options() :array
    {
        return
        [
            '--' . AuthSuperadminCreateCommand::OPTION_EMAIL       => self::EMAIL ,
            '--' . AuthSuperadminCreateCommand::OPTION_GIVEN_NAME  => 'Alice' ,
            '--' . AuthSuperadminCreateCommand::OPTION_FAMILY_NAME => 'Example' ,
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
     * Wires the command : the superadmin role exists and nobody holds it (an edges model given answers no
     * edge unless told otherwise), the users model knows nobody,
     * and Zitadel finds no account — unless given. `false` leaves the Zitadel client or the edges model
     * unwired ; `withRole : false` removes the superadmin role.
     *
     * @return array<string, mixed>
     */
    private function wiring
    (
        ?Documents               $users        = null ,
        Edges|false|null         $userHasRoles = null ,
        ZitadelClient|false|null $zitadel      = null ,
        bool                     $withRole     = true ,
    )
    :array
    {
        $role       = new stdClass() ;
        $role->_key = self::ROLE_KEY ;
        $role->name = 'superadmin' ;

        $roles = self::stub( Documents::class , [ 'get' ] ) ;
        $roles->method( 'get' )->willReturn( $withRole ? $role : null ) ;

        if( $userHasRoles === null )
        {
            $userHasRoles = self::stub( Edges::class , [ 'existEdgeTo' , 'insertEdge' ] ) ;
            $userHasRoles->method( 'existEdgeTo' )->willReturn( false ) ;
        }

        $init =
        [
            AuthSuperadminCreateCommand::ROLES_MODEL => $roles ,
            AuthSuperadminCreateCommand::USERS_MODEL => $users ?? $this->newUsersStub() ,
        ] ;

        if( $userHasRoles !== false )
        {
            $init[ AuthSuperadminCreateCommand::USER_HAS_ROLES ] = $userHasRoles ;
        }

        if( $zitadel !== false )
        {
            $init[ AuthSuperadminCreateCommand::ZITADEL_CLIENT ] = $zitadel ?? $this->zitadelFinding( null ) ;
        }

        return $init ;
    }

    /**
     * A Zitadel client whose search by email answers the given account.
     */
    private function zitadelFinding( ?stdClass $account ) :ZitadelClient&Stub
    {
        $zitadel = self::stub( ZitadelClient::class , [ 'findUserByEmail' , 'createUser' ] ) ;
        $zitadel->method( 'findUserByEmail' )->willReturn( $account ) ;

        return $zitadel ;
    }

    /**
     * Builds a fictional Zitadel account of Alice Example in the given state.
     */
    private function zitadelUser( ?string $state ) :stdClass
    {
        $account        = new stdClass() ;
        $account->id    = self::ZITADEL_ID ;
        $account->human = (object) [ 'profile' => (object) [ 'firstName' => 'Alice' , 'lastName' => 'Example' ] ] ;

        if( $state !== null )
        {
            $account->state = $state ;
        }

        return $account ;
    }
}
