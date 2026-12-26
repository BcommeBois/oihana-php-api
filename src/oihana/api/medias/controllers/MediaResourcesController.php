<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\controllers\Controller ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\medias\MediaResourceType ;

use function oihana\core\container\resolveDependency ;

/**
 * The types of resource that hold media : `GET /medias/resources`.
 *
 * They are declared in the code ({@see MediaResources}), and a property is made for one of them : who makes a property
 * chooses its type in this list, and its name among the properties the type shows — `fields`, true for a list of media,
 * false for a single one ; absent when the type does not tell them.
 *
 * ```json
 * [ { "_key" : "shops" , "alternateName" : { "en" : "Shops" } , "path" : "/shops" , "fields" : { "logo" : false , "photos" : true } } ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaResourcesController extends Controller
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a controller, and {@see self::RESOURCES}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the types of resource are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $resources = resolveDependency( $init[ self::RESOURCES ] ?? null , $container ) ;

        if ( !$resources instanceof MediaResources )
        {
            throw new InvalidArgumentException( 'The controller of the types of resource needs the types, as an instance or a service of the container.' ) ;
        }

        $this->resources = $resources ;
    }

    /**
     * The option of the types of resource : a {@see MediaResources} instance, or its service in the container.
     */
    public const string RESOURCES = 'resources' ;

    /**
     * The types of resource that hold media.
     */
    protected MediaResources $resources ;

    /**
     * Lists the types of resource that hold media, in the order they are declared : `GET /medias/resources`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the list without a response.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->success
        (
            $request ,
            $response ,
            array_map( static fn( MediaResource $resource ) :MediaResourceType => $resource->type() , $this->resources->values() )
        ) ;
    }
}
