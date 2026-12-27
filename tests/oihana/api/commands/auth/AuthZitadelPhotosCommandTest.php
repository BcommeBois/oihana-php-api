<?php

namespace tests\oihana\api\commands\auth ;

use RuntimeException ;

use DI\Container ;

use oihana\api\auth\AccountPhotos ;
use oihana\api\commands\auth\AuthZitadelPhotosCommand ;
use oihana\commands\enums\ExitCode ;
use oihana\zitadel\ZitadelClient ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\auth\AccountUsersModel ;

/**
 * Tests of {@see AuthZitadelPhotosCommand} : Marie (`12`) has a photo in Zitadel, Paul (`7`) no longer has one, Nadia (`9`) has no
 * account there.
 *
 * @package tests\oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( AuthZitadelPhotosCommand::class )]
final class AuthZitadelPhotosCommandTest extends TestCase
{
    private const string PHOTO = 'https://id.example.org/assets/v1/1/users/z12/avatar' ;

    private AccountUsersModel $users ;

    protected function setUp() :void
    {
        $this->users = new AccountUsersModel
        ([
            '12' => [ '_key' => '12' , 'identifier' => 'z12' ] ,
            '7'  => [ '_key' => '7'  , 'identifier' => 'z7' , 'accountImage' => self::PHOTO ] ,
            '9'  => [ '_key' => '9'  ] ,
        ]) ;
    }

    /**
     * What Zitadel answers of a user.
     *
     * @param array<string, string> $profile
     */
    private static function account( array $profile ) :object
    {
        return (object) [ 'user' => (object) [ 'human' => (object) [ 'profile' => (object) $profile ] ] ] ;
    }

    /**
     * Runs the command.
     *
     * @param array<string, object> $accounts What Zitadel answers, by identifier ; no answer for the others.
     * @param array<string, bool>   $options
     *
     * @return array{ int , string }
     */
    private function read( array $accounts , array $options = [] ) :array
    {
        $client = static::getStubBuilder( ZitadelClient::class )->disableOriginalConstructor()->onlyMethods( [ 'getUser' ] )->getStub() ;

        $client->method( 'getUser' )->willReturnCallback( static fn( string $id ) :?object => $accounts[ $id ] ?? null ) ;

        return self::launch( [ AuthZitadelPhotosCommand::ACCOUNT_PHOTOS => new AccountPhotos( $this->users , $client ) ] , $options ) ;
    }

    /**
     * @param array<string, mixed> $init
     * @param array<string, bool>  $options
     *
     * @return array{ int , string }
     */
    private static function launch( array $init , array $options = [] ) :array
    {
        $tester = new CommandTester( new AuthZitadelPhotosCommand( 'auth:zitadel:photos' , new Container() , $init ) ) ;
        $status = $tester->execute( $options , [ 'decorated' => false ] ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    public function testWhatChangedIsWrittenAndTold() :void
    {
        $accounts = [ 'z12' => self::account( [ 'avatarUrl' => self::PHOTO ] ) , 'z7' => self::account( [] ) ] ;

        [ $status , $output ] = $this->read( $accounts ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ [ '12' , [ 'accountImage' => self::PHOTO ] ] , [ '7' , [ 'accountImage' => null ] ] ] , $this->users->written ) ;
        $this->assertStringContainsString( 'User 12 : photo added User 7 : photo taken out' , $output ) ;
        $this->assertStringContainsString( 'Users read : 2. Photos added : 1, changed : 0, taken out : 1.' , $output ) ;
        $this->assertStringNotContainsString( 'User 9' , $output ) ;
        $this->assertStringNotContainsString( self::PHOTO , $output , 'the address stays out of the logs' ) ;

        [ $status , $output ] = $this->read( $accounts ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertCount( 2 , $this->users->written ) ;
        $this->assertStringContainsString( 'Users read : 2. Photos added : 0, changed : 0, taken out : 0.' , $output ) ;
    }

    public function testADryRunWritesNothing() :void
    {
        [ $status , $output ] = $this->read
        (
            [ 'z12' => self::account( [ 'avatarUrl' => self::PHOTO ] ) , 'z7' => self::account( [ 'avatarUrl' => self::PHOTO . '?v=2' ] ) ] ,
            [ '--' . AuthZitadelPhotosCommand::OPTION_DRY_RUN => true ]
        ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [] , $this->users->written ) ;
        $this->assertStringContainsString( 'DRY RUN — nothing is written.' , $output ) ;
        $this->assertStringContainsString( 'Users read : 2. Photos added : 1, changed : 1, taken out : 0.' , $output ) ;
    }

    /**
     * One account taken out of Zitadel does not send an alert every day.
     */
    public function testAUserWithoutAnAnswerIsNamedWithoutAFailure() :void
    {
        [ $status , $output ] = $this->read( [ 'z12' => self::account( [ 'avatarUrl' => self::PHOTO ] ) ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'User 7 : no answer of Zitadel' , $output ) ;
        $this->assertStringContainsString( 'Users read : 1. Photos added : 1, changed : 0, taken out : 0.' , $output ) ;
        $this->assertSame( self::PHOTO , $this->users->users[ '7' ][ 'accountImage' ] ?? null , 'the address stays' ) ;
    }

    public function testAnAnswerForNobodyIsAFailure() :void
    {
        [ $status , $output ] = $this->read( [] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertSame( [] , $this->users->written ) ;
        $this->assertStringContainsString( 'Zitadel answered for none of the 2 users : no photo was changed.' , $output ) ;
    }

    public function testNobodyToReadIsNotAFailure() :void
    {
        $this->users->users = [ '9' => [ '_key' => '9' ] ] ;

        [ $status , $output ] = $this->read( [] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Users read : 0.' , $output ) ;
    }

    public function testAReadingThatBreaksIsAFailure() :void
    {
        $client = static::getStubBuilder( ZitadelClient::class )->disableOriginalConstructor()->onlyMethods( [ 'getUser' ] )->getStub() ;

        $client->method( 'getUser' )->willThrowException( new RuntimeException( 'The base is closed.' ) ) ;

        [ $status , $output ] = self::launch( [ AuthZitadelPhotosCommand::ACCOUNT_PHOTOS => new AccountPhotos( $this->users , $client ) ] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'The photos could not be read : The base is closed.' , $output ) ;
    }

    public function testWithoutTheServiceTheCommandFails() :void
    {
        [ $status , $output ] = self::launch( [] ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'The photo of the accounts is not configured.' , $output ) ;
    }
}
