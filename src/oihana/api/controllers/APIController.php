<?php

namespace oihana\api\controllers;

use ReflectionException;

use DI\Container;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\controllers\Controller;

use org\schema\WebAPI;

/**
 * Main controller for handling API definitions and exposing them via HTTP requests.
 *
 * This controller centralizes access to a {@see WebAPI} definition,
 * allowing it to be resolved from a container service, an array,
 * or provided directly as a value object.
 *
 * It provides a standard `get()` endpoint that returns the API definition
 * as a JSON response (via {@see Controller::success()}).
 *
 * ### Example
 * Use an IoC definition to initialize the route and api controller.
 * ```php
 * <?php
 *
 * use DI\Container;
 *
 * use tdl\mydomain\enums\Controllers;
 * use tdl\mydomain\enums\Paths;
 * use tdl\mydomain\enums\Routes;
 *
 * use oihana\api\controllers\APIController;
 * use oihana\api\enums\Definition;
 * use oihana\routes\http\GetRoute;
 * use oihana\routes\Route;
 *
 * use org\schema\constants\Prop;
 * use org\schema\CreativeWork;
 * use org\schema\WebAPI;
 *
 * return
 * [
 *    Controllers::API => fn( Container $container ) => new APIController
 *    (
 *       container  : $container      ,
 *       definition : Definition::API ,
 *    ) ,
 *
 *    Definition::API => fn( Container $container ) => new WebAPI
 *    ([
 *        Prop::NAME          => $container->get( Definition::NAME ),
 *        Prop::DOCUMENTATION => new CreativeWork
 *        ([
 *               Prop::VERSION => $container->get( Definition::VERSION ) ,
 *        ])
 *    ]),
 *
 *    Routes::INDEX => fn( Container $container ) => new GetRoute( $container ,
 *    [
 *        Route::CONTROLLER_ID => Controllers::API ,
 *        Route::ROUTE         => Paths::INDEX ,
 *    ]) ,
 * ];
 * ```
 *
 * @package oihana\controllers\api
 * author  Marc Alcaraz
 * @since   1.0.0
 */
class APIController extends Controller
{
    /**
     * Creates a new {@see APIController} instance.
     *
     * @param Container                $container  The dependency injection container.
     * @param string|array|WebAPI|null $definition The API **definition* source (service ID, array, WebAPI instance, or null).
     * @param array                    $init       Additional initialization parameters passed to the parent controller.
     *
     * @throws ContainerExceptionInterface If a container error occurs during API resolution.
     * @throws NotFoundExceptionInterface If the API service cannot be found in the container.
     * @throws ReflectionException
     */
    public function __construct( Container $container , null|string|array|WebAPI $definition = null , array $init = [] )
    {
        parent::__construct( $container , $init ) ;
        $this->initializeDefinition( $definition , $container );
    }

    /**
     * The API definition bound to this controller.
     *
     * This can be injected as:
     * - a service identifier resolvable from the container,
     * - an associative array (converted to {@see WebAPI}),
     * - a {@see WebAPI} instance directly,
     * - or `null` if not available.
     *
     * @var WebAPI|null
     */
    public ?WebAPI $definition ;

    /**
     * Handles a GET request and returns the API definition.
     *
     * The API definition is returned using the standard success response format.
     *
     * @param Request  $request  The incoming HTTP request.
     * @param Response $response The outgoing HTTP response.
     *
     * @return Response|null A success response containing the API definition, or null on failure.
     */
    public function get( Request $request , Response $response ) : ?Response
    {
        return $this->success
        (
            $request ,
            $response ,
            $this->definition
        ) ;
    }

    /**
     * Initializes the internal {@see $definition} property.
     *
     * Resolution order:
     * - If `$definition` is a string and matches a service in the container, the service is retrieved.
     * - If `$definition` is an array, it is converted to a {@see WebAPI} instance.
     * - If `$definition` is already a {@see WebAPI}, it is stored as-is.
     * - Otherwise, the property is set to `null`.
     *
     * @param string|array|WebAPI|null $definition The API definition source.
     * @param ContainerInterface|null $container An optional DI container to resolve service IDs.
     *
     * @return static Returns the current instance for fluent chaining.
     *
     * @throws ContainerExceptionInterface If the container fails to resolve the API service.
     * @throws NotFoundExceptionInterface If the API service cannot be found in the container.
     * @throws ReflectionException
     */
    public function initializeDefinition( null|string|array|WebAPI $definition , ?ContainerInterface $container = null ):static
    {
        if( is_string( $definition ) && $container?->has( $definition ) )
        {
            $definition = $container->get( $definition ) ;
        }

        if( is_array( $definition ) )
        {
            $definition = new WebAPI( $definition ) ;
        }

        $this->definition = $definition instanceof WebAPI ? $definition : null ;

        return $this ;
    }
}