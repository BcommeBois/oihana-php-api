<?php

namespace tests\oihana\api\controllers ;

use DI\Container ;

use Slim\App ;
use Slim\Factory\AppFactory ;
use Slim\Interfaces\RouteParserInterface ;

/**
 * The smallest container a controller can be built with : a Slim application and its route parser.
 *
 * @package tests\oihana\api\controllers
 * @author  Marc Alcaraz
 */
final class ControllerContainer
{
    /**
     * Builds the container, with the given entries on top.
     *
     * @param array<string, mixed> $entries The entries the controller reads besides the application.
     */
    public static function create( array $entries = [] ) :Container
    {
        $app = AppFactory::create() ;

        return new Container
        (
            $entries +
            [
                App::class                  => $app ,
                RouteParserInterface::class => $app->getRouteCollector()->getRouteParser() ,
            ]
        ) ;
    }
}
