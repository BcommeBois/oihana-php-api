<?php

namespace oihana\api\medias\exceptions ;

use RuntimeException ;
use Throwable ;

use oihana\api\medias\enums\MediaRejection ;

/**
 * Thrown when the media library refuses a file : the file breaks a rule of its catalogue.
 *
 * The reason, one of {@see MediaRejection}, lets a route answer with a clear error ; nothing is stored and no
 * record is written when it is thrown.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\exceptions
 */
class MediaRejectedException extends RuntimeException
{
    /**
     * Creates the exception.
     *
     * @param string               $reason    Why the file is refused, one of {@see MediaRejection}.
     * @param string               $catalogue The key of the catalogue the file was given to.
     * @param string               $message   The message.
     * @param Throwable|null       $previous  The cause, if any.
     * @param array<string, mixed> $details   What the caller needs besides the reason : the links that refuse a move,
     *                                        the record that already holds the file… ; empty for most refusals.
     */
    public function __construct
    (
        public readonly string $reason ,
        public readonly string $catalogue ,
        string                 $message ,
        ?Throwable             $previous = null ,
        public readonly array  $details  = []
    )
    {
        parent::__construct( $message , 0 , $previous ) ;
    }
}
