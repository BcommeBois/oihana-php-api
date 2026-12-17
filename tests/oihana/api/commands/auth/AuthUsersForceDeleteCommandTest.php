<?php

namespace tests\oihana\api\commands\auth ;

use DI\Container;

use oihana\api\commands\auth\AuthUsersForceDeleteCommand;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use stdClass;

use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests the `auth:users:force-delete` command end to end : the user is found by its `_key`, removed from
 * Zitadel first (best-effort) then from ArangoDB, and nothing is removed without a confirmation.
 */
#[CoversClass( AuthUsersForceDeleteCommand::class )]
final class AuthUsersForceDeleteCommandTest extends TestCase
{
    private const string EAGER_SERVICE = 'listenersProbe' ;
    private const string KEY           = '100002' ;
    private const string ZITADEL_ID    = '310000000000000201' ;

    public function testAMissingKeyFails() :void
    {
        [ $status , $output ] = $this->forceDelete( $this->usersStub( null ) , null , [] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Missing required --key <arango_key> option.' , $output ) ;
    }

    public function testAMissingUsersModelFails() :void
    {
        [ $status , $output ] = $this->forceDelete( null , null , [ '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Users model is not available' , $output ) ;
    }

    /**
     * An unknown `_key` deletes nothing, and is not an error : the user is already gone.
     */
    public function testAnUnknownUserDeletesNothing() :void
    {
        $users = $this->usersMock( null ) ;
        $users->expects( $this->never() )->method( 'delete' ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->expects( $this->never() )->method( 'deleteUser' ) ;

        [ $status , $output ] = $this->forceDelete
        (
            $users ,
            $zitadel ,
            [
                '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ,
                '--' . AuthUsersForceDeleteCommand::OPTION_YES => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'No user found with _key=' . self::KEY . ' — nothing to delete.' , $output ) ;
    }

    /**
     * A refused confirmation removes nothing, neither in ArangoDB nor in Zitadel.
     */
    public function testARefusedConfirmationDeletesNothing() :void
    {
        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->never() )->method( 'delete' ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->expects( $this->never() )->method( 'deleteUser' ) ;

        [ $status , $output ] = $this->forceDelete( $users , $zitadel , [ '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ] , [ 'no' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Force-delete this user?' , $output ) ;
        $this->assertStringContainsString( 'Aborted.' , $output ) ;
    }

    /**
     * Once confirmed, the Zitadel account goes first, then the ArangoDB document of the same user.
     */
    public function testAConfirmedDeletionRemovesZitadelThenArango() :void
    {
        $calls = [] ;

        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->once() )
              ->method( 'delete' )
              ->with( [ Arango::KEY => Schema::_KEY , Arango::VALUE => self::KEY ] )
              ->willReturnCallback( function() use ( &$calls ) { $calls[] = 'arango' ; return null ; } ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->expects( $this->once() )
                ->method( 'deleteUser' )
                ->with( self::ZITADEL_ID )
                ->willReturnCallback( function() use ( &$calls ) { $calls[] = 'zitadel' ; return new stdClass() ; } ) ;

        [ $status , $output ] = $this->forceDelete( $users , $zitadel , [ '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ] , [ 'yes' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'zitadel' , 'arango' ] , $calls ) ;
        $this->assertStringContainsString( 'Alice Example' , $output ) ;
        $this->assertStringContainsString( 'Zitadel user ' . self::ZITADEL_ID . ' deleted.' , $output ) ;
        $this->assertStringContainsString( 'User ' . self::KEY . ' force-deleted.' , $output ) ;
    }

    /**
     * The services of the `eagers` init key are resolved after Zitadel and just before the ArangoDB document
     * is deleted : their factories wire the listeners that cascade the deletion to the edges and to the
     * Casbin rows.
     */
    public function testTheEagerServicesAreResolvedBeforeTheDeletion() :void
    {
        $calls = [] ;

        $container = new Container() ;
        $container->set( self::EAGER_SERVICE , function() use ( &$calls ) :stdClass
        {
            $calls[] = 'eagers' ;
            return new stdClass() ;
        }) ;

        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->once() )
              ->method( 'delete' )
              ->willReturnCallback( function() use ( &$calls ) { $calls[] = 'arango' ; return null ; } ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->expects( $this->once() )
                ->method( 'deleteUser' )
                ->willReturnCallback( function() use ( &$calls ) { $calls[] = 'zitadel' ; return new stdClass() ; } ) ;

        [ $status , $output ] = $this->forceDelete
        (
            $users ,
            $zitadel ,
            [
                '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ,
                '--' . AuthUsersForceDeleteCommand::OPTION_YES => true ,
            ] ,
            null ,
            $container ,
            [ self::EAGER_SERVICE ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ 'zitadel' , 'eagers' , 'arango' ] , $calls ) ;
        $this->assertStringContainsString( 'Arango user row ' . self::KEY . ' deleted (edges + Casbin policies cascaded).' , $output ) ;
    }

    /**
     * Without the `eagers` init key, the console wires no listener : the line of the deletion says its edges
     * and Casbin rows may stay.
     */
    public function testWithoutEagerServicesTheDeletionSaysWhatMayStay() :void
    {
        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->once() )->method( 'delete' ) ;

        [ $status , $output ] = $this->forceDelete
        (
            $users ,
            null ,
            [
                '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ,
                '--' . AuthUsersForceDeleteCommand::OPTION_YES => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Arango user row ' . self::KEY . ' deleted — no eager service given (`eagers`) : its edges and Casbin rows may stay.' , $output ) ;
    }

    /**
     * A Zitadel failure does not keep the ArangoDB document : the OIDC step is best-effort.
     */
    public function testAZitadelFailureStillDeletesTheArangoDocument() :void
    {
        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->once() )->method( 'delete' ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->expects( $this->once() )->method( 'deleteUser' )->willThrowException( new RuntimeException( 'Zitadel unreachable' ) ) ;

        [ $status , $output ] = $this->forceDelete
        (
            $users ,
            $zitadel ,
            [
                '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ,
                '--' . AuthUsersForceDeleteCommand::OPTION_YES => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel deletion skipped: Zitadel unreachable' , $output ) ;
        $this->assertStringContainsString( 'User ' . self::KEY . ' force-deleted.' , $output ) ;
    }

    /**
     * A deletion Zitadel refuses is not announced as done ; the ArangoDB document is still deleted.
     */
    public function testAZitadelRefusalIsNotAnnouncedAsDone() :void
    {
        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->once() )->method( 'delete' ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->expects( $this->once() )->method( 'deleteUser' )->willReturn( null ) ;

        [ $status , $output ] = $this->forceDelete
        (
            $users ,
            $zitadel ,
            [
                '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ,
                '--' . AuthUsersForceDeleteCommand::OPTION_YES => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel deletion failed: refused by Zitadel (see the log) — the account ' . self::ZITADEL_ID . ' may stay on Zitadel.' , $output ) ;
        $this->assertStringNotContainsString( 'Zitadel user ' . self::ZITADEL_ID . ' deleted.' , $output ) ;
        $this->assertStringContainsString( 'User ' . self::KEY . ' force-deleted.' , $output ) ;
    }

    /**
     * Without a Zitadel client, the command says the account stays on Zitadel.
     */
    public function testWithoutZitadelClientTheAccountIsSaidToStay() :void
    {
        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->once() )->method( 'delete' ) ;

        [ $status , $output ] = $this->forceDelete
        (
            $users ,
            null ,
            [
                '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ,
                '--' . AuthUsersForceDeleteCommand::OPTION_YES => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel client not configured — the account ' . self::ZITADEL_ID . ' stays on Zitadel.' , $output ) ;
    }

    /**
     * `--no-zitadel` never calls Zitadel, and still deletes the ArangoDB document.
     */
    public function testNoZitadelSkipsTheZitadelStep() :void
    {
        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->once() )->method( 'delete' ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->expects( $this->never() )->method( 'deleteUser' ) ;

        [ $status , $output ] = $this->forceDelete
        (
            $users ,
            $zitadel ,
            [
                '--' . AuthUsersForceDeleteCommand::OPTION_KEY        => self::KEY ,
                '--' . AuthUsersForceDeleteCommand::OPTION_NO_ZITADEL => true ,
                '--' . AuthUsersForceDeleteCommand::OPTION_YES        => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Zitadel deletion skipped (--no-zitadel).' , $output ) ;
    }

    /**
     * A user without a Zitadel identifier has nothing to remove on the OIDC side.
     */
    public function testAUserWithoutIdentifierSkipsZitadel() :void
    {
        $users = $this->usersMock( $this->user( identifier : null ) ) ;
        $users->expects( $this->once() )->method( 'delete' ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->expects( $this->never() )->method( 'deleteUser' ) ;

        [ $status , $output ] = $this->forceDelete
        (
            $users ,
            $zitadel ,
            [
                '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ,
                '--' . AuthUsersForceDeleteCommand::OPTION_YES => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'identifier : (none)' , $output ) ;
        $this->assertStringContainsString( 'No Zitadel identifier on the user vertex — nothing to remove from OIDC.' , $output ) ;
    }

    /**
     * A failed ArangoDB deletion fails the command and says why.
     */
    public function testAFailedArangoDeletionFails() :void
    {
        $users = $this->usersStub( $this->user() ) ;
        $users->method( 'delete' )->willThrowException( new RuntimeException( 'database unreachable' ) ) ;

        [ $status , $output ] = $this->forceDelete
        (
            $users ,
            null ,
            [
                '--' . AuthUsersForceDeleteCommand::OPTION_KEY => self::KEY ,
                '--' . AuthUsersForceDeleteCommand::OPTION_YES => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Force delete failed: database unreachable' , $output ) ;
        $this->assertStringNotContainsString( 'force-deleted.' , $output ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Runs the command, and returns its exit status with its output, whitespace collapsed so a line
     * the console wrapped still reads as one.
     *
     * @param Documents|null          $users     The users model, or null to leave it unwired.
     * @param ZitadelClient|null      $zitadel   The Zitadel client, or null to leave it unwired.
     * @param array<string, mixed>    $options   The command line options.
     * @param array<int, string>|null $inputs    The answers to the questions, or null to run non-interactively.
     * @param Container|null          $container The DI container, or null for an empty one.
     * @param array<int, string>|null $eagers    The services to resolve before the deletion, or null for none.
     *
     * @return array{ 0: int, 1: string }
     */
    private function forceDelete
    (
        ?Documents     $users ,
        ?ZitadelClient $zitadel ,
        array          $options ,
        ?array         $inputs    = null ,
        ?Container     $container = null ,
        ?array         $eagers    = null
    )
    :array
    {
        $init = array_filter
        ([
            AuthUsersForceDeleteCommand::EAGERS         => $eagers ,
            AuthUsersForceDeleteCommand::USERS_MODEL    => $users ,
            AuthUsersForceDeleteCommand::ZITADEL_CLIENT => $zitadel ,
        ]) ;

        $tester = new CommandTester( new AuthUsersForceDeleteCommand( 'command:auth:users:force-delete' , $container ?? new Container() , $init ) ) ;

        if( $inputs !== null )
        {
            $tester->setInputs( $inputs ) ;
        }

        $status = $tester->execute( $options , [ 'interactive' => $inputs !== null ] ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    /**
     * Builds a fictional user document.
     */
    private function user( ?string $identifier = self::ZITADEL_ID ) :stdClass
    {
        $user             = new stdClass() ;
        $user->_key       = self::KEY ;
        $user->email      = 'alice@example.com' ;
        $user->givenName  = 'Alice' ;
        $user->familyName = 'Example' ;
        $user->identifier = $identifier ;

        return $user ;
    }

    /**
     * Builds a users model whose `get` answers the given user, on which a deletion can be expected.
     */
    private function usersMock( ?stdClass $user ) :Documents&MockObject
    {
        $users = $this->getMockBuilder( Documents::class )
                      ->disableOriginalConstructor()
                      ->onlyMethods( [ 'get' , 'delete' ] )
                      ->getMock() ;

        $users->method( 'get' )->willReturn( $user ) ;

        return $users ;
    }

    /**
     * Builds a users model whose `get` answers the given user, without any expectation.
     */
    private function usersStub( ?stdClass $user ) :Documents&Stub
    {
        $users = static::getStubBuilder( Documents::class )
                       ->disableOriginalConstructor()
                       ->onlyMethods( [ 'get' , 'delete' ] )
                       ->getStub() ;

        $users->method( 'get' )->willReturn( $user ) ;

        return $users ;
    }

    /**
     * Builds a Zitadel client on which a deletion can be expected.
     */
    private function zitadelMock() :ZitadelClient&MockObject
    {
        return $this->getMockBuilder( ZitadelClient::class )
                    ->disableOriginalConstructor()
                    ->onlyMethods( [ 'deleteUser' ] )
                    ->getMock() ;
    }
}
