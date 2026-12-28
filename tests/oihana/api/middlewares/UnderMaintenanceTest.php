<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\enums\ApiReason ;
use oihana\api\middlewares\UnderMaintenance ;
use oihana\enums\http\HttpHeader ;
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
 * Tests for the UnderMaintenance middleware.
 */
#[CoversClass( UnderMaintenance::class )]
final class UnderMaintenanceTest extends TestCase
{
    use RefusalAssertionTrait ;

    public function testOutsideMaintenanceTheRequestPasses() :void
    {
        $response = $this->process( [ UnderMaintenance::ENABLED => false ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::RETRY_AFTER ) ) ;
    }

    /**
     * The container builds the middleware on its own when no definition sets it : the API stays open.
     */
    public function testWithoutASettingTheRequestPasses() :void
    {
        $this->assertSame( HttpStatusCode::OK , $this->process( [] )->getStatusCode() ) ;
    }

    public function testOnlyTheBooleanTrueStartsTheMaintenance() :void
    {
        foreach( [ 'yes' , 'true' , 1 , null ] as $value )
        {
            $this->assertSame( HttpStatusCode::OK , $this->process( [ UnderMaintenance::ENABLED => $value ] )->getStatusCode() , var_export( $value , true ) ) ;
        }
    }

    public function testInMaintenanceTheAnswerIsA503WithFiveMinutesToWait() :void
    {
        $response = $this->process( [ UnderMaintenance::ENABLED => true ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::MAINTENANCE ) ;
        $this->assertSame( '300' , $response->getHeaderLine( HttpHeader::RETRY_AFTER ) ) ;
    }

    public function testTheDelayCanBeConfigured() :void
    {
        $response = $this->process( [ UnderMaintenance::ENABLED => true , UnderMaintenance::RETRY_AFTER => 60 ] ) ;

        $this->assertSame( '60' , $response->getHeaderLine( HttpHeader::RETRY_AFTER ) ) ;
    }

    public function testAMistypedOrNonPositiveDelayFallsBackOnTheDefault() :void
    {
        foreach( [ 0 , -5 , '60' , null ] as $value )
        {
            $response = $this->process( [ UnderMaintenance::ENABLED => true , UnderMaintenance::RETRY_AFTER => $value ] ) ;

            $this->assertSame( '300' , $response->getHeaderLine( HttpHeader::RETRY_AFTER ) , var_export( $value , true ) ) ;
        }
    }

    /**
     * @param array<string, mixed> $init The settings of the middleware.
     */
    private function process( array $init ) :ResponseInterface
    {
        $handler = $this->createStub( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( HttpStatusCode::OK ) ) ;

        return new UnderMaintenance( ControllerContainer::create() , $init )->process
        (
            new ServerRequestFactory()->createServerRequest( 'POST' , '/appointments' ) ,
            $handler
        ) ;
    }
}
