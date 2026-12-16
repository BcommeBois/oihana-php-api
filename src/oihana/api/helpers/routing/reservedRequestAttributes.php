<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\routing ;

use oihana\enums\http\RequestAttribute ;

/**
 * Lists the request attribute names a route placeholder must never overwrite.
 *
 * These are the names a middleware stack posts on the request so the rest of the
 * chain can read them : who is calling, under which token, with which trace, from
 * which address. They belong to the request's own context, and a route
 * placeholder that happened to bear one of them would replace it — inside the
 * controller only, since the middlewares have already run.
 *
 * 🚨 **One such collision was live** : `{userId}` against
 * {@see RequestAttribute::USER_ID}, whose value *is* the string `userId`. See
 * {@see \oihana\api\routing\ReservedAttributeRequestResponse} for what it broke.
 *
 * 🔑 **Only the shared convention is known here.** {@see RequestAttribute} is the
 * vocabulary every package agrees on ; the names an individual middleware posts
 * on top of it are the assembling application's business, and travel in
 * `$additional` from wherever that stack is wired. A helper of this layer that
 * imported the middlewares would depend on what depends on it.
 *
 * @param array<array-key, mixed> $additional The names this stack's own
 *                                            middlewares post. Anything that is
 *                                            not a string is dropped.
 *
 * @return list<string> The reserved attribute names, deduplicated.
 *
 * @package oihana\api\helpers\routing
 * @author  Marc Alcaraz
 */
function reservedRequestAttributes( array $additional = [] ) :array
{
    // `RequestAttribute::enums()` reads its constants by reflection and is
    // therefore untyped at the source ; anything that is not a string is dropped
    // rather than trusted.
    $names = [ ...RequestAttribute::enums() , ...array_values( $additional ) ] ;

    return array_values( array_unique( array_filter( $names , 'is_string' ) ) ) ;
}
