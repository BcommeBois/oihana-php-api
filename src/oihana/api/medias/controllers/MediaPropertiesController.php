<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaProperties ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * The controller of the properties of the types of resource that hold media : `product.image`, `product.photos`…
 *
 * A property lives in the data : the administrator of the media library makes it, changes it, removes it, no
 * deployment needed. Its type of resource is declared in the code ({@see \oihana\api\medias\MediaResources}). The
 * routes are those of the administrator — the rights are those of the routes, no capability of a catalogue.
 *
 * The list, the count and the reading of one property are those of a documents controller. The writing :
 *
 * - {@see post()} makes a property — its type, its name, its rules ;
 * - {@see patch()} changes its rules or its label ; its type and its name never change ;
 * - {@see delete()} removes it.
 *
 * A property never asks more than its catalogues allow ({@see \oihana\api\medias\MediaProperty::check()}) : `422`.
 * Two properties of a type never share a name : `409`.
 *
 * ```php
 * new MediaPropertiesController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                         => 'medias:properties' ,
 *         MediaPropertiesController::PROPERTIES => MediaProperties::class ,
 *     ]
 * ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaPropertiesController extends DocumentsController
{
    /**
     * Creates the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of a documents controller, and {@see self::PROPERTIES}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the properties are missing.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $properties = $init[ self::PROPERTIES ] ?? null ;

        if ( is_string( $properties ) && $container->has( $properties ) )
        {
            $properties = $container->get( $properties ) ;
        }

        if ( !$properties instanceof MediaProperties )
        {
            throw new InvalidArgumentException( 'The controller of the properties needs the properties, as an instance or a service of the container.' ) ;
        }

        $this->properties = $properties ;
    }

    /**
     * The option of the properties : a {@see MediaProperties} instance, or its service in the container.
     */
    public const string PROPERTIES = 'properties' ;

    /**
     * The properties.
     */
    protected MediaProperties $properties ;

    /**
     * Removes a property : `DELETE /medias/properties/{id}`.
     *
     * A property that does not exist answers `404`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the property.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or the property removed without a response.
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $key = $this->keyOf( $args ) ;

        if ( $this->properties->find( $key ) === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $removed = $this->model->delete( [ Arango::VALUE => $key ] ) ;

        return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ?? $removed ;
    }

    /**
     * Changes a property : `PATCH /medias/properties/{id}`, a JSON body.
     *
     * 1. The body holds only the fields of {@see MediaProperties::CHANGE_FIELDS} ; its type and its name — anything
     *    else — answer `422`. A limit set to null is removed.
     * 2. A property that does not exist answers `404`.
     * 3. The property changed never asks more than its catalogues allow : else `422`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the property.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the property without a response.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $key = $this->keyOf( $args ) ;

        try
        {
            $changed = $this->properties->change( $key , $this->bodyOf( $request ) ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
        }

        if ( $changed === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->success( $request , $response , $this->readProperty( $request , $key ) ) ;
    }

    /**
     * Makes a property : `POST /medias/properties`, a JSON body.
     *
     * 1. The body holds the fields of {@see MediaProperties::CREATE_FIELDS} ; `resource`, `name` and `catalogues` are
     *    required. Anything else answers `422`.
     * 2. The property never asks more than its type and its catalogues allow : else `422`.
     * 3. Its type has no property of that name : else `409`.
     *
     * The property keeps who made it (`author`, the identifier of the account). The answer is the property : `201`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     Unused, kept for the signature of a route.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the property without a response.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $author = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        try
        {
            $created = $this->properties->create( $this->bodyOf( $request ) , is_string( $author ) ? $author : null ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
        }

        if ( $created === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , 'The type already has a property of this name.' ) ;
        }

        $key = $created->{ Schema::_KEY } ?? null ;

        return $this->success
        (
            $request ,
            $response ,
            is_string( $key ) ? $this->readProperty( $request , $key ) : $created ,
            [ Output::STATUS => HttpStatusCode::CREATED ]
        ) ;
    }

    /**
     * Returns the body of a request, as a table.
     *
     * @param Request|null $request The request.
     *
     * @return array<mixed, mixed>
     */
    private function bodyOf( ?Request $request ) :array
    {
        $body = $request?->getParsedBody() ;

        return is_array( $body ) ? $body : ( is_object( $body ) ? (array) $body : [] ) ;
    }

    /**
     * Returns the key a route names.
     *
     * @param array<string,mixed> $args The arguments of the route : `id`, the key.
     *
     * @return string
     */
    private function keyOf( array $args ) :string
    {
        $key = $args[ Arango::ID ] ?? null ;

        return is_string( $key ) ? $key : '' ;
    }

    /**
     * Reads a property, as the caller reads it.
     *
     * @param Request|null $request The request.
     * @param string       $key     The key of the property.
     *
     * @return mixed The property.
     */
    private function readProperty( ?Request $request , string $key ) :mixed
    {
        $init =
        [
            Arango::KEY       => Schema::_KEY ,
            Arango::OPERATION => ModelOperation::GET ,
            Arango::VALUE     => $key ,
        ] ;

        $this->beforeModelCall( $request , $init ) ;

        return $this->model->get( $init ) ;
    }
}
