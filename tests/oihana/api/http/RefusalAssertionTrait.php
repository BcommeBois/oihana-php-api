<?php

namespace tests\oihana\api\http ;

use oihana\enums\Output ;

use Psr\Http\Message\ResponseInterface ;

/**
 * Checks what a refused request answers beside its sentence : its status, its reason, and the values that explain it.
 */
trait RefusalAssertionTrait
{
    /**
     * Asserts the status, the reason and the values of a refusal, and that the response says nothing more.
     *
     * @param mixed               $response The response.
     * @param int                 $code     The status expected.
     * @param string              $reason   The reason expected.
     * @param array<string,mixed> $values   The values expected, in their order.
     *
     * @return void
     */
    protected function assertRefusal( mixed $response , int $code , string $reason , array $values = [] ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( $code , $response->getStatusCode() ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;

        unset( $body[ Output::STATUS ] , $body[ Output::CODE ] , $body[ Output::MESSAGE ] , $body[ Output::DETAILS ] ) ;

        $this->assertSame( [ Output::REASON => $reason , ...$values ] , $body ) ;
    }
}
