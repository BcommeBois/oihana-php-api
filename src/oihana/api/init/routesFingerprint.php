<?php

namespace oihana\api\init ;

use Slim\Interfaces\RouteCollectorInterface ;

/**
 * Returns the fingerprint of the routes a collector holds : another method, address, order or number of routes gives
 * another fingerprint.
 *
 * Slim numbers the routes in the order they are registered, and a cached table keeps only these numbers : one route
 * more, or one that fails to build, renumbers all the ones after it. The fingerprint tells whether a table was made for
 * these very routes ({@see cacheRoutes()}).
 *
 * ```php
 * routesFingerprint( $app->getRouteCollector() ) ; // "3c6b3ac3b19c335bc36accc814dafd3d"
 * ```
 *
 * @param RouteCollectorInterface $collector The collector, once every route is registered.
 *
 * @return string 32 hexadecimal digits.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\init
 */
function routesFingerprint( RouteCollectorInterface $collector ) :string
{
    $hash = hash_init( 'xxh128' ) ;

    hash_update( $hash , $collector->getBasePath() . PHP_EOL ) ;

    foreach ( $collector->getRoutes() as $route )
    {
        hash_update( $hash , $route->getIdentifier() . ' ' . implode( ',' , $route->getMethods() ) . ' ' . $route->getPattern() . PHP_EOL ) ;
    }

    return hash_final( $hash ) ;
}
