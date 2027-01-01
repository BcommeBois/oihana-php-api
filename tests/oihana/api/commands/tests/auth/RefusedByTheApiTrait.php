<?php

namespace tests\oihana\api\commands\tests\auth ;

use GuzzleHttp\Client ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Middleware ;
use GuzzleHttp\Psr7\Response ;

/**
 * Gives a command an API that refuses every request, and keeps what it was sent.
 */
trait RefusedByTheApiTrait
{
    /**
     * What the command sent.
     *
     * @var list<mixed>
     */
    public array $sent = [] ;

    public function buildBearerClient( string $baseUrl , string $token , int $timeout = self::DEFAULT_TIMEOUT ) :Client
    {
        $refusal = fn() :Response => new Response( 401 , [ 'Content-Type' => 'application/json' ] , '{"status":"error","code":401,"message":"Unauthorized"}' ) ;
        $stack   = HandlerStack::create( new MockHandler( array_fill( 0 , 200 , $refusal ) ) ) ;

        $stack->push( Middleware::history( $this->sent ) ) ;

        return new Client( [ 'base_uri' => $baseUrl , 'handler' => $stack , 'http_errors' => false ] ) ;
    }
}
