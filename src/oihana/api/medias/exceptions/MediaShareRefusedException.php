<?php

namespace oihana\api\medias\exceptions ;

use RuntimeException ;
use Throwable ;

use oihana\api\medias\enums\MediaShareRefusal ;

/**
 * A share of the media library is not made or not changed : {@see self::$reason} says why.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\exceptions
 */
class MediaShareRefusedException extends RuntimeException
{
    /**
     * Creates the refusal.
     *
     * @param string         $reason   Why : a value of {@see MediaShareRefusal}.
     * @param string         $message  What the refusal says.
     * @param string|null    $share    The key of the share already there ({@see MediaShareRefusal::ALREADY_SHARED}).
     * @param Throwable|null $previous The cause.
     */
    public function __construct
    (
        public readonly string  $reason ,
        string                  $message ,
        public readonly ?string $share    = null ,
        ?Throwable              $previous = null
    )
    {
        parent::__construct( $message , 0 , $previous ) ;
    }
}
