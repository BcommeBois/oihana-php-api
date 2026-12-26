<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthRoutesDumpCommand ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Slim\App ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests that `auth:routes:dump` leaves aside the routes read without a token, and no other.
 */
#[CoversClass( AuthRoutesDumpCommand::class )]
final class AuthRoutesDumpCommandTest extends TestCase
{
    /**
     * The routes the command lists, as `GET /shops`.
     *
     * @param list<string> $passthrough The prefixes of the routes read without a token.
     *
     * @return list<string>
     */
    private function dump( array $passthrough ) :array
    {
        $container = ControllerContainer::create() ;

        foreach ( [ [ 'GET' , '/' ] , [ 'GET' , '/login/google' ] , [ 'GET' , '/settings' ] , [ 'PATCH' , '/settings' ] , [ 'DELETE' , '/shops[/{id:[0-9]+}]' ] ] as [ $method , $pattern ] )
        {
            $container->get( App::class )->map( [ $method ] , $pattern , fn() => null ) ;
        }

        $tester = new CommandTester( new AuthRoutesDumpCommand( 'command:auth:routes:dump' , $container , [ AuthRoutesDumpCommand::PASSTHROUGH_PREFIXES => $passthrough ] ) ) ;

        $tester->execute( [ '--format' => AuthRoutesDumpCommand::FORMAT_JSON ] ) ;

        $rows = json_decode( $tester->getDisplay() , true ) ;

        $this->assertIsArray( $rows ) ;

        return array_map( static fn( array $row ) :string => $row[ 'method' ] . ' ' . $row[ 'path' ] , $rows ) ;
    }

    public function testEveryRouteIsListed() :void
    {
        $this->assertSame( [ 'GET /' , 'GET /login/google' , 'GET /settings' , 'PATCH /settings' , 'DELETE /shops' , 'DELETE /shops/:id' ] , $this->dump( [] ) ) ;
    }

    /**
     * The change of an address open to be read is still a route to guard : left aside, no one would see it has no permission.
     */
    public function testTheRoutesReadWithoutATokenAreLeftAside() :void
    {
        $this->assertSame( [ 'PATCH /settings' , 'DELETE /shops' , 'DELETE /shops/:id' ] , $this->dump( [ '/' , '/login' , 'GET /settings' ] ) ) ;
    }
}
