<?php

namespace oihana\api\medias\exceptions ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaPropertyRefusal ;

/**
 * A property of media refused, though its fields can be read : it asks more than its type and its catalogues allow, or
 * would change its shape. A route answers `422`, with the reason and the values at fault.
 *
 * It is an `InvalidArgumentException`, as a property that cannot be read : who catches one catches both.
 *
 * ```php
 * try
 * {
 *     $properties->change( 'products.photos' , [ 'maxBytes' => 5242880 ] ) ;
 * }
 * catch ( MediaPropertyRefusedException $exception )
 * {
 *     $exception->reason ;   // 'maxBytes'
 *     $exception->property ; // 'products.photos'
 *     $exception->details ;  // [ 'maxBytes' => 5242880 , 'limit' => 1048576 ]
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\exceptions
 */
class MediaPropertyRefusedException extends InvalidArgumentException
{
    /**
     * Creates the refusal.
     *
     * @param string                                 $reason   Why : a value of {@see MediaPropertyRefusal}.
     * @param string                                 $property The key of the property.
     * @param string                                 $message  What the refusal says.
     * @param array<string, int|string|list<string>> $details  The values at fault, by the name of their field.
     */
    public function __construct
    (
        public readonly string $reason   ,
        public readonly string $property ,
        string                 $message  ,
        public readonly array  $details = []
    )
    {
        parent::__construct( $message ) ;
    }
}
