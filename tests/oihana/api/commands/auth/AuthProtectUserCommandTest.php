<?php

namespace tests\oihana\api\commands\auth ;

use DI\Container;

use oihana\api\commands\auth\AuthProtectUserCommand;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use stdClass;

use Symfony\Component\Console\Tester\CommandTester;

use xyz\oihana\schema\auth\User;

/**
 * Tests the `auth:protect:user` command end to end : the target is resolved by email or by `_key`,
 * the `protected` flag is written only once confirmed, and never on a dry run, a refusal or a no-op.
 */
#[CoversClass( AuthProtectUserCommand::class )]
final class AuthProtectUserCommandTest extends TestCase
{
    private const string EMAIL = 'alice@example.com' ;
    private const string KEY   = '100001' ;

    public function testAMissingTargetFails() :void
    {
        [ $status , $output ] = $this->protect( $this->usersStub( null ) , [] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Missing target' , $output ) ;
    }

    public function testEmailAndKeyTogetherFail() :void
    {
        [ $status , $output ] = $this->protect
        (
            $this->usersStub( null ) ,
            [
                '--' . AuthProtectUserCommand::OPTION_EMAIL    => self::EMAIL ,
                '--' . AuthProtectUserCommand::OPTION_USER_KEY => self::KEY ,
            ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( '--email and --user-key are mutually exclusive.' , $output ) ;
    }

    public function testAMissingUsersModelFails() :void
    {
        [ $status , $output ] = $this->protect( null , [ '--' . AuthProtectUserCommand::OPTION_EMAIL => self::EMAIL ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Users model is not available' , $output ) ;
    }

    /**
     * An unknown email is reported by its email, and nothing is written.
     */
    public function testAnUnknownEmailFails() :void
    {
        $users = $this->usersMock( null ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        [ $status , $output ] = $this->protect( $users , [ '--' . AuthProtectUserCommand::OPTION_EMAIL => self::EMAIL ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'No user found with email=' . self::EMAIL . '.' , $output ) ;
    }

    /**
     * An unknown `_key` is reported by its key, and the lookup goes through `_key`, not the email.
     */
    public function testAnUnknownKeyFails() :void
    {
        $users = $this->getMockBuilder( Documents::class )
                      ->disableOriginalConstructor()
                      ->onlyMethods( [ 'get' , 'update' ] )
                      ->getMock() ;

        $users->expects( $this->once() )
              ->method( 'get' )
              ->with( [ Arango::KEY => Schema::_KEY , Arango::VALUE => self::KEY ] )
              ->willReturn( null ) ;

        [ $status , $output ] = $this->protect( $users , [ '--' . AuthProtectUserCommand::OPTION_USER_KEY => self::KEY ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'No user found with _key=' . self::KEY . '.' , $output ) ;
    }

    /**
     * A user already protected is left alone : a second run flips nothing.
     */
    public function testAnAlreadyProtectedUserIsLeftAlone() :void
    {
        $users = $this->usersMock( $this->user( protected : true ) ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        [ $status , $output ] = $this->protect
        (
            $users ,
            [
                '--' . AuthProtectUserCommand::OPTION_EMAIL => self::EMAIL ,
                '--' . AuthProtectUserCommand::OPTION_YES   => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'User ' . self::KEY . ' is already protected — nothing to do.' , $output ) ;
    }

    public function testADryRunWritesNothing() :void
    {
        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        [ $status , $output ] = $this->protect
        (
            $users ,
            [
                '--' . AuthProtectUserCommand::OPTION_EMAIL   => self::EMAIL ,
                '--' . AuthProtectUserCommand::OPTION_DRY_RUN => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'DRY RUN' , $output ) ;
        $this->assertStringContainsString( 'Would protect user ' . self::KEY . ' ( protected: false → true ).' , $output ) ;
    }

    public function testARefusedConfirmationWritesNothing() :void
    {
        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        [ $status , $output ] = $this->protect( $users , [ '--' . AuthProtectUserCommand::OPTION_EMAIL => self::EMAIL ] , [ 'no' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Protect user ' . self::KEY . '?' , $output ) ;
        $this->assertStringContainsString( 'Aborted.' , $output ) ;
    }

    /**
     * Once confirmed, the flag is set on the `_key` of the user found by its email.
     */
    public function testAConfirmedProtectionWritesTheFlag() :void
    {
        $users = $this->usersMock( $this->user() ) ;

        $users->expects( $this->once() )
              ->method( 'update' )
              ->with
              ([
                  Arango::KEY   => Schema::_KEY ,
                  Arango::VALUE => self::KEY ,
                  Arango::DOC   => [ User::PROTECTED => true ] ,
              ]) ;

        [ $status , $output ] = $this->protect( $users , [ '--' . AuthProtectUserCommand::OPTION_EMAIL => self::EMAIL ] , [ 'yes' ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'User ' . self::KEY . ' protected ( protected: false → true ).' , $output ) ;
    }

    /**
     * `--unprotect --yes` lifts the flag without a question.
     */
    public function testUnprotectLiftsTheFlag() :void
    {
        $users = $this->usersMock( $this->user( protected : true ) ) ;

        $users->expects( $this->once() )
              ->method( 'update' )
              ->with
              ([
                  Arango::KEY   => Schema::_KEY ,
                  Arango::VALUE => self::KEY ,
                  Arango::DOC   => [ User::PROTECTED => false ] ,
              ]) ;

        [ $status , $output ] = $this->protect
        (
            $users ,
            [
                '--' . AuthProtectUserCommand::OPTION_USER_KEY  => self::KEY ,
                '--' . AuthProtectUserCommand::OPTION_UNPROTECT => true ,
                '--' . AuthProtectUserCommand::OPTION_YES       => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Unprotect user' , $output ) ;
        $this->assertStringContainsString( 'User ' . self::KEY . ' unprotected ( protected: true → false ).' , $output ) ;
    }

    /**
     * A user already unprotected is left alone too.
     */
    public function testAnAlreadyUnprotectedUserIsLeftAlone() :void
    {
        $users = $this->usersMock( $this->user() ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        [ $status , $output ] = $this->protect
        (
            $users ,
            [
                '--' . AuthProtectUserCommand::OPTION_USER_KEY  => self::KEY ,
                '--' . AuthProtectUserCommand::OPTION_UNPROTECT => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'is already unprotected — nothing to do.' , $output ) ;
    }

    /**
     * A failed write fails the command and says why.
     */
    public function testAFailedWriteFails() :void
    {
        $users = $this->usersStub( $this->user() ) ;
        $users->method( 'update' )->willThrowException( new RuntimeException( 'database unreachable' ) ) ;

        [ $status , $output ] = $this->protect
        (
            $users ,
            [
                '--' . AuthProtectUserCommand::OPTION_EMAIL => self::EMAIL ,
                '--' . AuthProtectUserCommand::OPTION_YES   => true ,
            ]
        ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Protect failed: database unreachable' , $output ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Runs the command, and returns its exit status with its output, whitespace collapsed so a line
     * the console wrapped still reads as one.
     *
     * @param Documents|null       $users   The users model, or null to leave it unwired.
     * @param array<string, mixed> $options The command line options.
     * @param array<int, string>|null $inputs The answers to the questions, or null to run non-interactively.
     *
     * @return array{ 0: int, 1: string }
     */
    private function protect( ?Documents $users , array $options , ?array $inputs = null ) :array
    {
        $init = $users ? [ AuthProtectUserCommand::USERS_MODEL => $users ] : [] ;

        $tester = new CommandTester( new AuthProtectUserCommand( 'command:auth:protect:user' , new Container() , $init ) ) ;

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
    private function user( bool $protected = false ) :stdClass
    {
        $user             = new stdClass() ;
        $user->_key       = self::KEY ;
        $user->email      = self::EMAIL ;
        $user->givenName  = 'Alice' ;
        $user->familyName = 'Example' ;
        $user->protected  = $protected ;

        return $user ;
    }

    /**
     * Builds a users model whose `get` answers the given user, on which a write can be expected.
     */
    private function usersMock( ?stdClass $user ) :Documents&MockObject
    {
        $users = $this->getMockBuilder( Documents::class )
                      ->disableOriginalConstructor()
                      ->onlyMethods( [ 'get' , 'update' ] )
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
                       ->onlyMethods( [ 'get' , 'update' ] )
                       ->getStub() ;

        $users->method( 'get' )->willReturn( $user ) ;

        return $users ;
    }
}
