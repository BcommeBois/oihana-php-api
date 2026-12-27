<?php

namespace oihana\api\http ;

use oihana\enums\Output ;

/**
 * Why a request is refused : a sentence for a developer, a code for the application, and the values that explain it.
 *
 * A check that answers a sentence alone loses its code on the way to the response. It answers a `Refusal` instead, or null
 * when nothing stands in the way, and the controller writes it whole :
 *
 * ```php
 * $refusal = $this->checkProtection( $request , $args ) ;
 *
 * if ( $refusal !== null )
 * {
 *     return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , $refusal->details , $refusal->options() ) ;
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\http
 */
final readonly class Refusal
{
    /**
     * Creates the refusal.
     *
     * @param string              $reason  The code, a constant of {@see \oihana\api\enums\ApiReason}.
     * @param string              $details The sentence, in English.
     * @param array<string,mixed> $values  The values that explain it, by the constants of {@see \oihana\api\enums\ApiRefusalField}.
     */
    public function __construct
    (
        public string $reason ,
        public string $details ,
        public array  $values = []
    )
    {
    }

    /**
     * Returns what the response adds to its status and its sentence : the code, then the values.
     *
     * @return array<string,mixed>
     */
    public function options() :array
    {
        return [ Output::REASON => $this->reason , ...$this->values ] ;
    }
}
