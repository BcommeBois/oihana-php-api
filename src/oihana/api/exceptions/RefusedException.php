<?php

namespace oihana\api\exceptions ;

use oihana\exceptions\http\Error409 ;

/**
 * A write that the state of a thing does not allow. A route answers `409`, with the reason.
 *
 * Each domain extends it with the sentence of its reasons.
 *
 * @package oihana\api\exceptions
 * @author  Marc Alcaraz
 */
abstract class RefusedException extends Error409
{
    /**
     * Creates the refusal.
     *
     * @param string      $reason  Why : a constant of {@see \oihana\api\enums\ApiReason}.
     * @param string|null $message The sentence that tells it ; `null` for the one of a `409`.
     */
    public function __construct( public readonly string $reason , ?string $message = null )
    {
        parent::__construct( $message ?? self::DEFAULT_MESSAGE ) ;
    }
}
