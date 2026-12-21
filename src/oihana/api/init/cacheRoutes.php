<?php

namespace oihana\api\init ;

use FastRoute\DataGenerator\GroupCountBased ;
use FastRoute\RouteCollector ;
use FastRoute\RouteParser\Std ;

use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;

use RuntimeException ;

use Slim\Interfaces\RouteCollectorInterface ;

use function oihana\files\assertWritableDirectory ;
use function oihana\files\writeFileAtomic ;

/**
 * Gives a collector the cached table of its own routes, and writes it when it is missing.
 *
 * Slim reads the cache file as soon as it exists, without checking that it goes with the routes : after a change of the
 * routes, an address was answered by the controller of another one, while the rights were still checked on the address
 * asked. The name of the file now holds the fingerprint of the routes ({@see routesFingerprint()}) : a table never
 * serves other routes than its own, and there is nothing to remove after a change.
 *
 * The table is written aside, then put in place at once : a request that comes meanwhile never reads half of it. The
 * tables of the former routes stay beside it, to be removed by whoever deploys (`routes.*.php`).
 *
 * ```php
 * cacheRoutes( $app->getRouteCollector() , '/var/www/api/cache/routes.php' ) ;
 * // "/var/www/api/cache/routes.3c6b3ac3b19c335bc36accc814dafd3d.php"
 * ```
 *
 * 🚨 Every route is registered before the call : one that comes later is not in the table, and answers `404`.
 *
 * @param RouteCollectorInterface $collector The collector, once every route is registered.
 * @param string                  $cache     The path of the table, without the fingerprint.
 *
 * @return string The path of the table, with the fingerprint before the extension.
 *
 * @throws DirectoryException When the directory of the table is missing, or not writable.
 * @throws FileException      When the table cannot be written.
 * @throws RuntimeException   When the table cannot be read.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\init
 */
function cacheRoutes( RouteCollectorInterface $collector , string $cache ) :string
{
    $extension = pathinfo( $cache , PATHINFO_EXTENSION ) ;
    $suffix    = $extension === '' ? '' : '.' . $extension ;
    $file      = substr( $cache , 0 , strlen( $cache ) - strlen( $suffix ) ) . '.' . routesFingerprint( $collector ) . $suffix ;

    if ( !file_exists( $file ) )
    {
        assertWritableDirectory( dirname( $file ) ) ; // before the table is made, for nothing

        // The table Slim makes itself ({@see \Slim\Routing\Dispatcher}), which it would write in place.
        $table = new RouteCollector( new Std() , new GroupCountBased() ) ;

        foreach ( $collector->getRoutes() as $route )
        {
            $table->addRoute( $route->getMethods() , $collector->getBasePath() . $route->getPattern() , $route->getIdentifier() ) ;
        }

        writeFileAtomic( $file , '<?php return ' . var_export( $table->getData() , true ) . ';' ) ;
    }

    $collector->setCacheFile( $file ) ;

    return $file ;
}
