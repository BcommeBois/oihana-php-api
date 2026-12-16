<?php

namespace tests\oihana\api\routing;

use UnexpectedValueException;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use PHPUnit\Framework\TestCase;

use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use oihana\enums\http\RequestAttribute;

use oihana\api\routing\ReservedAttributeRequestResponse;

use function oihana\api\helpers\routing\reservedRequestAttributes;

/**
 * Unit coverage for {@see ReservedAttributeRequestResponse}.
 *
 * The defect this strategy exists for was invisible to every unit test of the
 * statistics surfaces, because those call the controller directly and never
 * cross Slim's invocation layer. So the layer itself is covered here : an
 * identity posted by the middleware stack must survive a route placeholder that
 * bears its name.
 */
class ReservedAttributeRequestResponseTest extends TestCase
{
    private function request() :Request
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/users/74177156/statistics/customers/summary' ) ;
    }

    private function response() :Response
    {
        return new ResponseFactory()->createResponse() ;
    }

    /**
     * Invokes the strategy and hands back the request the callable actually saw.
     *
     * @param array<string, string> $arguments
     * @param array<int, string> $reserved
     */
    private function seenRequest( array $arguments , array $reserved ) :Request
    {
        $seen = null ;

        new ReservedAttributeRequestResponse( $reserved )
        (
            function( Request $request , Response $response ) use ( &$seen ) :Response
            {
                $seen = $request ;
                return $response ;
            } ,
            $this->request() ,
            $this->response() ,
            $arguments
        ) ;

        $this->assertInstanceOf( Request::class , $seen ) ;

        return $seen ;
    }

    // ---------------------------------------------------------------------
    // The defect
    // ---------------------------------------------------------------------

    public function testAReservedNameIsNeverOverwritten() :void
    {
        $seen = $this->seenRequest
        (
            [ 'userId' => '74177156' ] ,
            [ RequestAttribute::USER_ID ] ,
        ) ;

        $this->assertNull( $seen->getAttribute( RequestAttribute::USER_ID ) ) ;
    }

    public function testTheIdentityPostedUpstreamSurvivesTheSameNamedPlaceholder() :void
    {
        $seen = null ;

        new ReservedAttributeRequestResponse( reservedRequestAttributes() )
        (
            function( Request $request , Response $response ) use ( &$seen ) :Response
            {
                $seen = $request ;
                return $response ;
            } ,
            $this->request()->withAttribute( RequestAttribute::USER_ID , '370618409022443335' ) ,
            $this->response() ,
            [ 'userId' => '74177156' ]
        ) ;

        $this->assertSame( '370618409022443335' , $seen?->getAttribute( RequestAttribute::USER_ID ) ) ;
    }

    // ---------------------------------------------------------------------
    // What must keep working
    // ---------------------------------------------------------------------

    public function testAnUnreservedPlaceholderIsStillCopied() :void
    {
        $seen = $this->seenRequest
        (
            [ 'customerId' => '728697' ] ,
            [ RequestAttribute::USER_ID ] ,
        ) ;

        $this->assertSame( '728697' , $seen->getAttribute( 'customerId' ) ) ;
    }

    public function testTheCallableAlwaysReceivesEveryArgument() :void
    {
        $arguments = [ 'userId' => '74177156' , 'id' => '176091-sale-2026-501' ] ;
        $received  = null ;

        new ReservedAttributeRequestResponse( reservedRequestAttributes() )
        (
            function( Request $request , Response $response , array $args ) use ( &$received ) :Response
            {
                $received = $args ;
                return $response ;
            } ,
            $this->request() ,
            $this->response() ,
            $arguments
        ) ;

        // The reserved name is skipped as an attribute, never as an argument :
        // `$args` is the only channel the controllers read placeholders through.
        $this->assertSame( $arguments , $received ) ;
    }

    public function testTheCallablesResponseIsReturned() :void
    {
        $expected = $this->response()->withStatus( 418 ) ;

        $returned = new ReservedAttributeRequestResponse()
        (
            fn( Request $request , Response $response ) :Response => $expected ,
            $this->request() ,
            $this->response() ,
            []
        ) ;

        $this->assertSame( $expected , $returned ) ;
    }

    // ---------------------------------------------------------------------
    // The reserved list itself
    // ---------------------------------------------------------------------

    public function testAnEmptyListCopiesEverything() :void
    {
        $seen = $this->seenRequest( [ 'userId' => '74177156' ] , [] ) ;

        $this->assertSame( '74177156' , $seen->getAttribute( RequestAttribute::USER_ID ) ) ;
    }

    public function testNonStringEntriesAreDropped() :void
    {
        $strategy = new ReservedAttributeRequestResponse( [ RequestAttribute::USER_ID , 42 , null , [ 'nested' ] ] ) ;

        $this->assertTrue ( $strategy->isReserved( RequestAttribute::USER_ID ) ) ;
        $this->assertFalse( $strategy->isReserved( '42' ) ) ;
    }

    public function testTheSharedConventionAlreadyCoversTheKnownCollision() :void
    {
        // The stack's own attribute names travel from the container definition ;
        // the historical collision is on the shared convention, which the helper
        // carries on its own.
        $strategy = new ReservedAttributeRequestResponse( reservedRequestAttributes() ) ;

        $this->assertTrue( $strategy->isReserved( RequestAttribute::USER_ID ) ) ;
    }

    public function testACallableThatAnswersNoResponseIsNamed() :void
    {
        $this->expectException( UnexpectedValueException::class ) ;
        $this->expectExceptionMessage( 'The route callable answered string instead of a PSR-7 response.' ) ;

        new ReservedAttributeRequestResponse()
        (
            fn() :string => 'not a response' ,
            $this->request() ,
            $this->response() ,
            []
        ) ;
    }
}
