<?php

namespace oihana\api\middlewares\traits ;

use oihana\api\enums\ApiReason ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\files\enums\FileMimeType ;
use oihana\memcached\rateLimit\MemcachedRateLimitStore ;
use oihana\memcached\traits\MemcachedInitTrait ;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface ;

use Slim\Psr7\Response ;

/**
 * What the rate limiters of the API share : the Memcached counter, the
 * `X-RateLimit-*` headers and the `429` response.
 *
 * Used by {@see \oihana\api\middlewares\RateLimit}, which counts every call
 * before the token is verified, and by
 * {@see \oihana\api\middlewares\ServiceRateLimit}, which counts the calls of a
 * service account once its token is verified. Both answer a call over its
 * quota with the same body, so a client never has to tell them apart.
 *
 * The Memcached instance comes from {@see MemcachedInitTrait} : the using class
 * calls {@see self::initializeMemcached()} in its constructor.
 *
 * @package oihana\api\middlewares\traits
 * @author  Marc Alcaraz
 */
trait RateLimitResponseTrait
{
    use MemcachedInitTrait ;

    /**
     * The atomic counter store, built on the first count over {@see self::$memcached}.
     */
    protected ?MemcachedRateLimitStore $counters = null ;

    /**
     * Increments a Memcached counter, creating it with TTL when absent.
     *
     * Atomic : two requests arriving together at the start of a window are both
     * counted, and a counter evicted between two calls restarts at 1 — see
     * {@see MemcachedRateLimitStore::increment()}. One Memcached round trip in the
     * steady state.
     *
     * @param string $key The key of the counter.
     * @param int $window The length of the window, in seconds : the TTL of a new counter.
     *
     * @return int The counter value after increment.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function incrementCounter( string $key , int $window ) :int
    {
        $this->counters ??= new MemcachedRateLimitStore( [ MemcachedRateLimitStore::MEMCACHED => $this->memcached ] ) ;

        return $this->counters->increment( $key , $window ) ;
    }

    /**
     * Builds a canonical 429 response carrying the current rate-limit
     * headers (limit / reset / retry-after).
     *
     * 🚨 `Retry-After` is never below one second : the window end was computed a moment
     * earlier, and a second ticking over in between would write `0`, which a client
     * ignores — falling back on its own, longer delay when the window has just reopened.
     *
     * @param int $limit       The quota of the window.
     * @param int $windowReset The Unix timestamp at which the window ends.
     *
     * @return ResponseInterface The `429` response.
     */
    protected function tooManyRequests( int $limit , int $windowReset ) :ResponseInterface
    {
        $retryAfter = max( 1 , $windowReset - time() ) ;

        $response = new Response( HttpStatusCode::TOO_MANY_REQUESTS ) ;
        $response->getBody()->write( (string) json_encode
        ([
            Output::STATUS  => Output::ERROR ,
            Output::CODE    => HttpStatusCode::TOO_MANY_REQUESTS ,
            Output::MESSAGE => 'Too Many Requests' ,
            Output::DETAILS => "Rate limit exceeded. Try again in $retryAfter seconds." ,
            Output::REASON  => ApiReason::RATE_LIMITED ,
        ]) ) ;

        return $this->withRateLimitHeaders( $response->withHeader( HttpHeader::CONTENT_TYPE , FileMimeType::JSON ) , $limit , 0 , $windowReset )
                    ->withHeader( HttpHeader::RETRY_AFTER , (string) $retryAfter ) ;
    }

    /**
     * Writes the `X-RateLimit-*` headers on a response.
     *
     * @param ResponseInterface $response    The response.
     * @param int               $limit       The quota of the window.
     * @param int               $remaining   The calls left in the window.
     * @param int               $windowReset The Unix timestamp at which the window ends.
     *
     * @return ResponseInterface The response with its three headers.
     */
    protected function withRateLimitHeaders( ResponseInterface $response , int $limit , int $remaining , int $windowReset ) :ResponseInterface
    {
        return $response
            ->withHeader( HttpHeader::X_RATELIMIT_LIMIT     , (string) $limit       )
            ->withHeader( HttpHeader::X_RATELIMIT_REMAINING , (string) $remaining   )
            ->withHeader( HttpHeader::X_RATELIMIT_RESET     , (string) $windowReset ) ;
    }
}
