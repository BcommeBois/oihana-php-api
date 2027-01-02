<?php

namespace oihana\api\auth ;

use Memcached ;

use oihana\enums\HashAlgorithm ;

/**
 * Keeps a burst of gestures from sending a burst of emails.
 *
 * The first gesture of someone on a record sends its email at once. The next ones of the same person, on the same record, send
 * none for a while. Someone else, or another record, sends a new one.
 *
 * An email that could not leave silences nothing : the next gesture tries again. Neither does a Memcached that does not
 * answer : one email too many is better than one that nobody received.
 *
 * ```php
 * $silence = new AlertSilence( $memcached , 900 ) ;
 *
 * $silence->unlessSilent( 'account-1' , 'service:41' , fn() :bool => $mailer->send( $subject , $lines ) ) ; // sends
 * $silence->unlessSilent( 'account-1' , 'service:41' , fn() :bool => $mailer->send( $subject , $lines ) ) ; // sends nothing
 * ```
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class AlertSilence
{
    /**
     * Creates the silence.
     *
     * @param Memcached $memcached What remembers the emails sent.
     * @param int       $seconds   The seconds without another email ; `0` : one email for each gesture.
     */
    public function __construct
    (
        private readonly Memcached $memcached ,
        private readonly int       $seconds   = self::SECONDS
    )
    {}

    /**
     * What every key begins with.
     */
    public const string KEY_PREFIX = 'alert:silenced:' ;

    /**
     * The seconds without another email, by default.
     */
    public const int SECONDS = 900 ;

    /**
     * The length of the silence, for an email to tell it.
     *
     * @return int The minutes, rounded up ; `0` when there is no silence.
     */
    public function minutes() :int
    {
        return max( 0 , (int) ceil( $this->seconds / 60 ) ) ;
    }

    /**
     * Sends an email, unless the same person already sent one about the same record a moment ago.
     *
     * @param string          $author The identifier of who did the gesture ; empty when nobody is known.
     * @param string          $about  The record : its kind and its key.
     * @param callable():bool $send   Sends the email, and tells whether it left.
     *
     * @return bool Whether the email left.
     */
    public function unlessSilent( string $author , string $about , callable $send ) :bool
    {
        if( $this->seconds <= 0 )
        {
            return $send() ;
        }

        $key = self::KEY_PREFIX . hash( HashAlgorithm::SHA256 , $author . "\n" . $about ) ;

        if( !$this->memcached->add( $key , 1 , $this->seconds ) && $this->memcached->getResultCode() === Memcached::RES_NOTSTORED )
        {
            return false ;
        }

        $sent = $send() ;

        if( !$sent )
        {
            $this->memcached->delete( $key ) ;
        }

        return $sent ;
    }
}
