<?php

namespace oihana\api\medias ;

use Memcached ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use oihana\enums\Char ;
use oihana\memcached\rateLimit\MemcachedRateLimitStore ;

/**
 * The attempts at the password of a share link, counted by link : whatever the addresses they come from, too many wrong
 * ones close the entry of the link until the end of the window.
 *
 * An attempt is counted before the password is read — attempts sent together are all counted —, and given back when the
 * password is right : those who know it never use the attempts up.
 *
 * ```php
 * if ( !$attempts->take( '9001' ) )
 * {
 *     return $attempts->retryAfter() ; // the seconds to wait
 * }
 *
 * if ( password_verify( $password , $hash ) )
 * {
 *     $attempts->giveBack( '9001' ) ;
 * }
 * ```
 *
 * Without Memcached the attempts are not counted, as those of the rate limiter.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaShareLinkAttempts
{
    /**
     * Creates the counter.
     *
     * @param Memcached $memcached The Memcached client.
     * @param int       $limit     The wrong passwords a link takes in a window.
     * @param int       $window    The length of a window, in seconds.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct
    (
        private Memcached $memcached ,
        public  int       $limit  = self::LIMIT ,
        public  int       $window = self::WINDOW
    )
    {
        $this->counters = new MemcachedRateLimitStore( [ MemcachedRateLimitStore::MEMCACHED => $memcached ] ) ;
    }

    /**
     * The start of the keys of the counters.
     */
    public const string KEY_PREFIX = 'medias:shares:links:attempts' ;

    /**
     * The wrong passwords a link takes in a window by default.
     */
    public const int LIMIT = 10 ;

    /**
     * The length of a window by default, in seconds : a quarter of an hour.
     */
    public const int WINDOW = 900 ;

    /**
     * The counters.
     */
    private MemcachedRateLimitStore $counters ;

    /**
     * Counts an attempt, and tells how many the link took in the current window, this one included : above
     * {@see self::$limit}, it may not be made ({@see take()}) ; at `limit + 1`, the entry has just closed.
     *
     * @param string $link The key of the link.
     *
     * @return int
     */
    public function attempt( string $link ) :int
    {
        return $this->counters->increment( $this->keyOf( $link ) , $this->window ) ;
    }

    /**
     * Gives back an attempt : the password was right.
     *
     * @param string $link The key of the link.
     *
     * @return void
     */
    public function giveBack( string $link ) :void
    {
        $this->memcached->decrement( $this->keyOf( $link ) ) ;
    }

    /**
     * The seconds before the window ends, one at least.
     *
     * @return int
     */
    public function retryAfter() :int
    {
        return max( 1 , $this->window - time() % $this->window ) ;
    }

    /**
     * Counts an attempt.
     *
     * @param string $link The key of the link.
     *
     * @return bool Whether it may be made ; false once the link took too many wrong passwords.
     */
    public function take( string $link ) :bool
    {
        return $this->attempt( $link ) <= $this->limit ;
    }

    /**
     * The key of the counter of a link, in the current window.
     *
     * @param string $link The key of the link.
     *
     * @return string
     */
    private function keyOf( string $link ) :string
    {
        return implode( Char::COLON , [ self::KEY_PREFIX , $link , intdiv( time() , $this->window ) ] ) ;
    }
}
