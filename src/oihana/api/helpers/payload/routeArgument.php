<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\payload ;

use oihana\arango\enums\Arango ;

/**
 * Reads a route placeholder off a model init, or null when the route carries none.
 *
 * A controller receives the placeholders of the route that reached it — the
 * `{customerId}` of `/customers/{customerId}/quotes`, the `{key}` of a
 * salesperson-anchored one — under {@see Arango::ARGS}, the same way the read
 * verbs do. A surface anchored on a party reads its own segment from there
 * rather than from the request body: what the URL already says is never taken
 * from the caller.
 *
 * The value is normalised to a string, because a numeric segment reaches the
 * hooks as an int on one route and as a string on another, and the difference
 * says nothing about the record being designated.
 *
 * @param array<array-key,mixed> $init The init handed to the model, carrying the placeholders.
 * @param string                 $name The placeholder to read.
 *
 * @return string|null The placeholder value, or null when absent or not a scalar.
 *
 * @example
 * ```php
 * use function oihana\api\helpers\payload\routeArgument;
 *
 * routeArgument( [ Arango::ARGS => [ 'customerId' => 127805669 ] ] , 'customerId' ) ; // '127805669'
 * routeArgument( [] , 'customerId' ) ;                                               // null
 * ```
 *
 * @package oihana\api\helpers\payload
 * @author  Marc Alcaraz
 */
function routeArgument( array $init , string $name ) :?string
{
    $args  = $init[ Arango::ARGS ] ?? null ;
    $value = is_array( $args ) ? ( $args[ $name ] ?? null ) : null ;

    return is_string( $value ) || is_int( $value ) ? (string) $value : null ;
}
