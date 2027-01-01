<?php

namespace tests\oihana\api\commands\tests\auth ;

use DI\Container ;

use oihana\api\commands\tests\auth\AuthTestPermissionsCommand ;
use oihana\api\commands\tests\auth\AuthTestPoliciesCommand ;
use oihana\api\commands\tests\auth\AuthTestRolesCommand ;
use oihana\api\commands\tests\auth\AuthTestUsersCommand ;

use PHPUnit\Framework\Attributes\CoversNothing ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Command\Command ;
use Symfony\Component\Console\Tester\CommandTester ;

/**
 * A live test command stops when the API refuses its token.
 *
 * The API answers `401` with a body : an answer is not enough to say who is there, the account has to be in it.
 */
#[CoversNothing]
final class TestCommandsStopOnADeadTokenTest extends TestCase
{
    /**
     * @return array<string,array{0:Command&object{sent:list<mixed>}}>
     */
    public static function commands() :array
    {
        return
        [
            'permissions' => [ new class( 'test' , new Container() ) extends AuthTestPermissionsCommand { use RefusedByTheApiTrait ; } ] ,
            'policies'    => [ new class( 'test' , new Container() ) extends AuthTestPoliciesCommand    { use RefusedByTheApiTrait ; } ] ,
            'roles'       => [ new class( 'test' , new Container() ) extends AuthTestRolesCommand       { use RefusedByTheApiTrait ; } ] ,
            'users'       => [ new class( 'test' , new Container() ) extends AuthTestUsersCommand       { use RefusedByTheApiTrait ; } ] ,
        ] ;
    }

    #[DataProvider( 'commands' )]
    public function testARefusedTokenStopsTheRunAtItsFirstRequest( Command $command ) :void
    {
        $tester = new CommandTester( $command ) ;

        $status = $tester->execute( [ '--token' => 'fake-token' , '--url' => 'https://api.example.com' ] , [ 'interactive' => false ] ) ;

        $this->assertSame( Command::FAILURE , $status ) ;
        $this->assertStringContainsString( '/me did not return a user' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'Authenticated as' , $tester->getDisplay() ) ;
        $this->assertCount( 1 , $command->sent ) ;
    }
}
