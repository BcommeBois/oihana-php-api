<?php

namespace tests\oihana\api\medias\controllers\traits ;

use Psr\Http\Message\ResponseInterface as Response ;

/**
 * Asserts that a route of the media library refuses a request, and tells why.
 *
 * @author  Marc Alcaraz
 * @package tests\oihana\api\medias\controllers\traits
 */
trait MediaRefusalAssertionTrait
{
    /**
     * Asserts the status and the reason of a refusal.
     *
     * @param int                          $status  The status expected.
     * @param string                       $reason  The reason expected.
     * @param Response|array{int,mixed}    $answer  The response, or its status and its body.
     * @param string                       $message What the case is.
     *
     * @return void
     */
    protected function assertRefused( int $status , string $reason , Response|array $answer , string $message = '' ) :void
    {
        [ $code , $body ] = $answer instanceof Response
                          ? [ $answer->getStatusCode() , json_decode( (string) $answer->getBody() , true ) ]
                          : $answer ;

        $this->assertSame( [ $status , $reason ] , [ $code , is_array( $body ) ? ( $body[ 'reason' ] ?? null ) : null ] , $message ) ;
    }
}
