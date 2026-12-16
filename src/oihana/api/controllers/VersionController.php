<?php

namespace oihana\api\controllers;

use DI\Container;

use DI\DependencyException;
use DI\NotFoundException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\controllers\Controller;
use ReflectionException;

/**
 * Controller responsible for providing the current API version.
 */
class VersionController extends Controller
{
    /**
     * Creates a new {@see VersionController} instance.
     *
     * @param Container $container The dependency injection container.
     * @param string|null $version The version of the API.
     * @param array $init Additional initialization parameters passed to the parent controller.
     *
     * @throws ContainerExceptionInterface If a container error occurs during API resolution.
     * @throws NotFoundExceptionInterface If the API service cannot be found in the container.
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ReflectionException
     */
    public function __construct( Container $container , ?string $version , array $init = [] )
    {
        parent::__construct( $container , $init ) ;
        $this->version = $version ;
    }

    /**
     * The current API version.
     *
     * If not set explicitly, the version will be fetched from the container.
     */
    protected string|null $version = null;

    /**
     * @param Request|null  $request  Optional PSR-7 request object.
     * @param Response|null $response Optional PSR-7 response object.
     *
     */
    public function get( ?Request $request = null , ?Response $response = null ) : mixed
    {
        return $this->success( $request , $response , $this->version ) ;
    }
}

