<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;
use Memcached ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\exceptions\MediaShareCodesUnavailableException ;
use oihana\enums\Char ;

use Random\RandomException ;

/**
 * The codes that open the personal share links : six digits, sent by mail to the recipient of the link, used once.
 *
 * The code itself is never kept, only its seal ({@see MediaShareLinks::sealOf()}), in Memcached, for the time it lives.
 * Another code replaces the former one. A code falls after {@see self::TRIES} wrong tries. A link sends a code a minute
 * at most, and {@see self::SENDS} an hour : nobody fills the mailbox of the recipient.
 *
 * ```php
 * $wait = $codes->ask( '9001' ) ; // 0 : a code may be sent ; else the seconds to wait
 * $code = MediaShareLinkCodes::draw() ;
 *
 * $codes->keep( '9001' , $links->sealOf( $link , $code ) ) ;
 *
 * $codes->uses( '9001' , $links->sealOf( $link , '482913' ) ) ; // true, once
 * ```
 *
 * Without Memcached nothing is sent nor checked : every method throws {@see MediaShareCodesUnavailableException}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaShareLinkCodes
{
    /**
     * Creates the codes.
     *
     * @param Memcached $memcached The Memcached client.
     * @param int       $ttl       How long a code lives, in seconds.
     *
     * @throws InvalidArgumentException If the duration is not positive.
     */
    public function __construct
    (
        private Memcached $memcached ,
        public  int       $ttl = self::TTL
    )
    {
        if ( $ttl < 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The code of a share link lives at least one second, %d given.' , $ttl ) ) ;
        }
    }

    /**
     * The digits of a code.
     */
    public const int DIGITS = 6 ;

    /**
     * The start of the keys in the cache.
     */
    public const string KEY_PREFIX = 'medias:shares:links:codes' ;

    /**
     * The seconds between two codes sent for a link.
     */
    public const int PAUSE = 60 ;

    /**
     * The codes a link sends in a window.
     */
    public const int SENDS = 5 ;

    /**
     * The wrong tries a code takes : the last one makes it fall.
     */
    public const int TRIES = 5 ;

    /**
     * How long a code lives by default, in seconds : a quarter of an hour.
     */
    public const int TTL = 900 ;

    /**
     * The length of the window the codes sent are counted in, in seconds : an hour.
     */
    public const int WINDOW = 3600 ;

    /**
     * The key of the code kept.
     */
    private const string CODE = 'code' ;

    /**
     * The key of the pause between two codes.
     */
    private const string PAUSED = 'pause' ;

    /**
     * The key of the count of the codes sent.
     */
    private const string SENT = 'sent' ;

    /**
     * The key of the count of the wrong tries.
     */
    private const string TRIED = 'tried' ;

    /**
     * Creates the codes from the section `[medias]` of the configuration : `codeTtl`, in its table `shares`.
     *
     * @param Memcached $memcached The Memcached client.
     * @param mixed     $section   The section `[medias]`.
     *
     * @return self
     *
     * @throws InvalidArgumentException If the duration is not a positive whole number.
     */
    public static function fromConfig( Memcached $memcached , mixed $section ) :self
    {
        $shares = is_array( $section ) ? ( $section[ MediaConfig::SHARES ] ?? null ) : null ;
        $ttl    = is_array( $shares  ) ? ( $shares[ MediaConfig::CODE_TTL ] ?? self::TTL ) : self::TTL ;

        if ( !is_int( $ttl ) )
        {
            throw new InvalidArgumentException( 'The life of the code of a share link must be a whole number of seconds.' ) ;
        }

        return new self( $memcached , $ttl ) ;
    }

    /**
     * Draws a code.
     *
     * @return string
     *
     * @throws RandomException When no number can be drawn.
     */
    public static function draw() :string
    {
        return str_pad( (string) random_int( 0 , 10 ** self::DIGITS - 1 ) , self::DIGITS , '0' , STR_PAD_LEFT ) ;
    }

    /**
     * Reads a code as a visitor types it : the spaces do not count.
     *
     * @param mixed $code What the visitor sends.
     *
     * @return string|null The digits ; null when it has not the shape of a code.
     */
    public static function read( mixed $code ) :?string
    {
        $digits = is_string( $code ) ? preg_replace( '/\s+/u' , Char::EMPTY , $code ) : null ;

        return is_string( $digits ) && preg_match( '/^[0-9]{' . self::DIGITS . '}$/D' , $digits ) === 1 ? $digits : null ;
    }

    /**
     * Asks to send a code, and counts it when it may be sent.
     *
     * @param string $link The key of the link.
     *
     * @return int The seconds to wait before a code may be sent ; 0 when it may be now.
     *
     * @throws MediaShareCodesUnavailableException When the cache does not answer.
     */
    public function ask( string $link ) :int
    {
        $now   = time() ;
        $pause = $this->keyOf( self::PAUSED , $link ) ;

        if ( !$this->memcached->add( $pause , $now + self::PAUSE , self::PAUSE ) )
        {
            $until = $this->valueOf( $pause ) ;

            return is_int( $until ) ? max( 1 , $until - $now ) : 1 ;
        }

        $sent = $this->count( $this->keyOf( self::SENT , $link , (string) intdiv( $now , self::WINDOW ) ) , self::WINDOW ) ;

        return $sent <= self::SENDS ? 0 : self::WINDOW - $now % self::WINDOW ;
    }

    /**
     * Forgets the code of a link, and lets another one be asked at once : its mail did not leave. It stays counted.
     *
     * @param string $link The key of the link.
     *
     * @return void
     */
    public function forget( string $link ) :void
    {
        $this->memcached->delete( $this->keyOf( self::CODE   , $link ) ) ;
        $this->memcached->delete( $this->keyOf( self::PAUSED , $link ) ) ;
    }

    /**
     * Keeps the code of a link, in place of the former one.
     *
     * @param string $link The key of the link.
     * @param string $seal The seal of the code.
     *
     * @return void
     *
     * @throws MediaShareCodesUnavailableException When the cache does not answer.
     */
    public function keep( string $link , string $seal ) :void
    {
        if ( !$this->memcached->set( $this->keyOf( self::CODE , $link ) , $seal , $this->ttl ) )
        {
            throw $this->unavailable() ;
        }
    }

    /**
     * Uses the code of a link : right, it falls and never serves again ; wrong too many times, it falls too.
     *
     * @param string $link The key of the link.
     * @param string $seal The seal of the code given.
     *
     * @return bool Whether it was the code. Of two visitors who give it at the same instant, one only uses it.
     *
     * @throws MediaShareCodesUnavailableException When the cache does not answer.
     */
    public function uses( string $link , string $seal ) :bool
    {
        $key  = $this->keyOf( self::CODE , $link ) ;
        $kept = $this->valueOf( $key ) ;

        if ( !is_string( $kept ) )
        {
            return false ;
        }

        // Counted by code : another one starts anew.
        $tries = $this->count( $this->keyOf( self::TRIED , $link , $kept ) , $this->ttl ) ;

        if ( $tries <= self::TRIES && hash_equals( $kept , $seal ) )
        {
            return $this->memcached->delete( $key ) ;
        }

        if ( $tries >= self::TRIES )
        {
            $this->memcached->delete( $key ) ;
        }

        return false ;
    }

    /**
     * Adds one to a count.
     *
     * @param string $key The key of the count.
     * @param int    $ttl How long it lives, in seconds.
     *
     * @return int The count.
     *
     * @throws MediaShareCodesUnavailableException When the cache does not answer.
     */
    private function count( string $key , int $ttl ) :int
    {
        $count = $this->memcached->increment( $key ) ;

        if ( is_int( $count ) )
        {
            return $count ;
        }

        if ( $this->memcached->add( $key , 1 , $ttl ) )
        {
            return 1 ;
        }

        $count = $this->memcached->increment( $key ) ;

        return is_int( $count ) ? $count : throw $this->unavailable() ;
    }

    /**
     * Returns a key in the cache.
     *
     * @param string ...$parts What the key names.
     *
     * @return string
     */
    private function keyOf( string ...$parts ) :string
    {
        return implode( Char::COLON , [ self::KEY_PREFIX , ...$parts ] ) ;
    }

    /**
     * Returns the error of a cache that does not answer.
     *
     * @return MediaShareCodesUnavailableException
     */
    private function unavailable() :MediaShareCodesUnavailableException
    {
        return new MediaShareCodesUnavailableException( sprintf( 'The codes of the share links cannot be kept : %s.' , $this->memcached->getResultMessage() ) ) ;
    }

    /**
     * Reads a value of the cache.
     *
     * @param string $key The key.
     *
     * @return mixed The value ; null when there is none.
     *
     * @throws MediaShareCodesUnavailableException When the cache does not answer.
     */
    private function valueOf( string $key ) :mixed
    {
        $value = $this->memcached->get( $key ) ;

        if ( $value !== false )
        {
            return $value ;
        }

        return $this->memcached->getResultCode() === Memcached::RES_NOTFOUND ? null : throw $this->unavailable() ;
    }
}
