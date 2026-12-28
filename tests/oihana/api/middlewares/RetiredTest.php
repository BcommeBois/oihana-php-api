<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\enums\ApiReason ;
use oihana\api\middlewares\Retired ;
use oihana\enums\http\HttpStatusCode ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\http\RefusalAssertionTrait ;

/**
 * A version of the API that is retired answers every request with a `410` naming
 * the version to use instead ; a version in service lets every request through.
 */
#[CoversClass( Retired::class )]
final class RetiredTest extends TestCase
{
    use RefusalAssertionTrait ;

    public function testAVersionInServiceLetsTheRequestThrough() :void
    {
        $response = $this->process( [ Retired::ENABLED => false ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testOnlyTheBooleanTrueRetiresTheVersion() :void
    {
        foreach( [ 'yes' , 'true' , 1 , null ] as $value )
        {
            $this->assertSame( HttpStatusCode::OK , $this->process( [ Retired::ENABLED => $value ] )->getStatusCode() , var_export( $value , true ) ) ;
        }
    }

    public function testARetiredVersionNamesTheNextOne() :void
    {
        $response = $this->process( [ Retired::ENABLED => true , Retired::VERSION => '1.0.0' , Retired::NEXT => '2.0.0' ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::GONE , ApiReason::RETIRED ) ;
        $this->assertStringContainsString( 'You use the version `1.0.0` which you need to retire. Use now the version `2.0.0`.' , (string) $response->getBody() ) ;
    }

    /**
     * The container builds the middleware on its own when no definition sets it : the API stays open.
     */
    public function testWithoutASettingTheRequestPasses() :void
    {
        $this->assertSame( HttpStatusCode::OK , $this->process( [] )->getStatusCode() ) ;
    }

    public function testAMistypedVersionLeavesItsNameOut() :void
    {
        $response = $this->process( [ Retired::ENABLED => true , Retired::VERSION => 1 , Retired::NEXT => [ '2.0.0' ] ] ) ;

        $this->assertStringContainsString( 'You use the version `` which you need to retire. Use now the version ``.' , (string) $response->getBody() ) ;
    }

    /**
     * @param array<string, mixed> $init The settings of the middleware.
     */
    private function process( array $init ) :ResponseInterface
    {
        $handler = $this->createStub( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( HttpStatusCode::OK ) ) ;

        return new Retired( ControllerContainer::create() , $init )->process
        (
            new ServerRequestFactory()->createServerRequest( 'GET' , '/products' ) ,
            $handler
        ) ;
    }
}
