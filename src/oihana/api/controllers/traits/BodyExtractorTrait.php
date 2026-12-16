<?php

namespace oihana\api\controllers\traits;

/**
 * Tiny helpers to read individual fields out of a PSR-7 parsed body.
 *
 * Pure utility trait — no dependency, no state. Mixed into controllers
 * whose `post` / `patch` handlers parse a small flat JSON body and need
 * a defensive scalar extraction (the controller domain itself stays
 * uncluttered by `isset`/`is_scalar` boilerplate).
 *
 * @package oihana\api\controllers\traits
 * @author  Marc Alcaraz
 */
trait BodyExtractorTrait
{
    /**
     * Reads a single body field and trims it. Returns an empty string when
     * the body is not an array, the key is missing, or the value is not a
     * scalar (e.g. an array was passed where a string was expected — treat
     * as malformed).
     *
     * @param mixed  $body Typically `$request->getParsedBody()`.
     * @param string $key  The expected top-level body key.
     */
    protected function extractStringField( mixed $body , string $key ) :string
    {
        if( !is_array( $body ) || !isset( $body[ $key ] ) )
        {
            return '' ;
        }

        $value = $body[ $key ] ;

        return is_scalar( $value ) ? trim( (string) $value ) : '' ;
    }
}
