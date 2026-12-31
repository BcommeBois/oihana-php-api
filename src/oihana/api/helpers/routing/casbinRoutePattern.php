<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\routing ;

use RuntimeException ;

use Psr\Http\Message\ServerRequestInterface as Request ;

use Slim\Routing\RouteContext ;

/**
 * Returns the Casbin-canonical route template for the incoming request.
 *
 * Seeded permissions use the `:name` convention (e.g. `/customers/:id`)
 * — the same convention emitted by `AuthGeneratePermissionsCommand`.
 * This helper rewrites the resolved request path back to that template
 * so a strict `r.obj == p.obj` comparison in Casbin (no `keyMatch2`)
 * matches the seeded permission unambiguously.
 *
 * The template is read from the pattern of the route, as `AuthGeneratePermissionsCommand` reads it to write the permissions : the
 * optional segments are expanded, the variant the request took is kept, and its placeholders are written `:name`. The two sides follow
 * the same rule, so they always agree.
 *
 * 🚨 The values of the arguments are not compared with the segments of the path. A value may be equal to a word of the route, as in
 * `/legal/retire/retire`, or to another value, as in `/roles/7/permissions/7` : the template would be wrong, and the request refused to
 * everybody.
 *
 * Without this helper, the previous matcher relied on
 * `keyMatch2(r.obj, p.obj)` to bridge the resolved path
 * (`/customers/123`) and the seeded pattern (`/customers/:id`).
 * `keyMatch2` treats `:id` as a wildcard for any single segment,
 * which silently allowed `/customers/count` to be authorised by
 * the `customers:get` permission. Canonicalising the request to
 * its route template removes the need for any wildcard matcher.
 *
 * Falls back to the raw request path when no Slim route is attached
 * (e.g. 404, or invocation outside the regular middleware stack), and to
 * {@see casbinCanonicalisePath()} when the pattern of the route does not
 * match the path, as behind a base path, which no pattern holds.
 *
 * @example
 * ```php
 * // GET /customers/123 (Slim pattern: /customers/{id:[0-9]+})
 * casbinRoutePattern( $request ) ; // '/customers/:id'
 *
 * // DELETE /policies/123 (Slim pattern: /policies[/{id:[0-9]+}])
 * casbinRoutePattern( $request ) ; // '/policies/:id'
 *
 * // GET /customers/count (Slim pattern: /customers/count, no args)
 * casbinRoutePattern( $request ) ; // '/customers/count'
 *
 * // POST /legal/retire/retire (Slim pattern: /legal/{id}/retire)
 * casbinRoutePattern( $request ) ; // '/legal/:id/retire'
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\helpers\routing
 */
function casbinRoutePattern( Request $request ) :string
{
    $path = $request->getUri()->getPath() ;

    try
    {
        $route = RouteContext::fromRequest( $request )->getRoute() ;
    }
    catch( RuntimeException )
    {
        return $path ;
    }

    if( $route === null )
    {
        return $path ;
    }

    $asked = rawurldecode( $path ) ;

    foreach( expandOptionalSegments( $route->getPattern() ) as $variant )
    {
        if( matchSlimPattern( $variant , $asked ) !== null )
        {
            return slimToCasbinPattern( $variant ) ;
        }
    }

    return casbinCanonicalisePath( $path , $route->getArguments() ) ;
}
