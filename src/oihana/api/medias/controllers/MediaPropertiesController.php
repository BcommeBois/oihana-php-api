<?php

namespace oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaProperty ;
use oihana\api\medias\MediaPropertyReview ;
use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\controllers\traits\MediaPropertyRuleTrait ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\enums\MediaPropertyRefusal ;
use oihana\api\medias\exceptions\MediaPropertyRefusedException ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaDocumentFields ;
use function oihana\core\container\resolveDependency ;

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
 * - {@see delete()} removes it — never while a resource holds a media through it : `409`.
 *
 * A property never asks more than its catalogues allow ({@see \oihana\api\medias\MediaProperty::check()}) : `422`, with
 * the reason ({@see MediaPropertyRefusal}) and the values at fault. A body that cannot be read answers `422` without a
 * reason. Two properties of a type never share a name : `409`.
 *
 * A property read — listed, read alone, written — carries its `issues` : what goes wrong with it, worked out from its
 * catalogues ({@see MediaProperties::issues()}) — all archived, one not declared ; an empty list when nothing does.
 * Nothing turns it off.
 *
 * The rule of a property is also asked without being written ({@see MediaPropertyRuleTrait}) :
 *
 * - {@see rule()} tells what it takes, to anyone who chooses a media — without the catalogues the caller does not read ;
 * - {@see check()} tries another rule ;
 * - {@see unadmitted()} lists the media its rule no longer takes.
 *
 * ```php
 * new MediaPropertiesController
 * (
 *     $container ,
 *     [
 *         Arango::MODEL                         => 'medias:properties' ,
 *         MediaPropertiesController::ATTACHER   => MediaAttacher::class ,
 *         MediaPropertiesController::CATALOGUES => Catalogues::class ,
 *         MediaPropertiesController::MEDIAS     => '/medias' ,
 *         MediaPropertiesController::PROPERTIES => MediaProperties::class ,
 *         MediaPropertiesController::RESOURCES  => MediaResources::class ,
 *         MediaPropertiesController::REVIEW     => MediaPropertyReview::class ,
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
     * @param array<string,mixed> $init      The options of a documents controller, {@see self::PROPERTIES},
     *                                       {@see self::ATTACHER} to keep a property that holds media,
     *                                       {@see self::REVIEW} to tell what a property holds, and those of
     *                                       {@see initializeRules()}.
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

        $this->initializeAccounts( $container , $init ) ;
        $this->initializeRules( $container , $init ) ;

        $attacher   = resolveDependency( $init[ self::ATTACHER   ] ?? null , $container ) ;
        $properties = resolveDependency( $init[ self::PROPERTIES ] ?? null , $container ) ;
        $review     = resolveDependency( $init[ self::REVIEW     ] ?? null , $container ) ;

        if ( !$properties instanceof MediaProperties )
        {
            throw new InvalidArgumentException( 'The controller of the properties needs the properties, as an instance or a service of the container.' ) ;
        }

        $this->attacher   = $attacher instanceof MediaAttacher ? $attacher : null ;
        $this->properties = $properties ;
        $this->review     = $review instanceof MediaPropertyReview ? $review : null ;
    }

    use MediaAccountTrait ,
        MediaPropertyRuleTrait ;

    /**
     * The option of the links : a {@see MediaAttacher} instance, or its service in the container.
     */
    public const string ATTACHER = 'attacher' ;

    /**
     * The option of the properties : a {@see MediaProperties} instance, or its service in the container.
     */
    public const string PROPERTIES = 'properties' ;

    /**
     * The option of the review : a {@see MediaPropertyReview} instance, or its service in the container.
     */
    public const string REVIEW = 'review' ;

    /**
     * The links, which keep a property that holds media.
     */
    protected ?MediaAttacher $attacher = null ;

    /**
     * The properties.
     */
    protected MediaProperties $properties ;

    /**
     * The review, which tells what a property holds.
     */
    protected ?MediaPropertyReview $review = null ;

    /**
     * Removes a property : `DELETE /medias/properties/{id}`.
     *
     * A property that does not exist answers `404` ; a property through which a resource holds a media, `409` — its
     * media are detached first ; a property the application needs, `403`, `reason` = `system`.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the property.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`, or the property removed without a response.
     *
     * @throws BindException
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $key      = $this->keyOf( $args ) ;
        $document = $this->properties->find( $key ) ;

        if ( $document === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if ( self::isSystem( $document ) )
        {
            return $this->refused( $request , $response , $key ) ;
        }

        $links = $this->attacher?->count( MediaProperty::fromArray( $document ) ) ?? 0 ;

        if ( $links > 0 )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , sprintf( 'The property "%s" holds %d media : they are detached first.' , $key , $links ) , [ Output::REASON => MediaPropertyRefusal::HOLDS_MEDIA ] ) ;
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
     * 4. A property the application needs still takes new media : `active` on `false` answers `403`, `reason` = `system`.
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
        return $this->changed
        (
            $request ,
            $response ,
            $args ,
            $this->properties->change( ... ) ,
            fn( object $changed , string $key ) :mixed => $this->readProperty( $request , $key )
        ) ;
    }

    /**
     * Makes a property : `POST /medias/properties`, a JSON body.
     *
     * 1. The body holds the fields of {@see MediaProperties::CREATE_FIELDS} ; `resource`, `name` and `catalogues` are
     *    required. Anything else answers `422`.
     * 2. The property never asks more than its type and its catalogues allow : else `422`.
     * 3. Its type has no property of that name : else `409`.
     *
     * The property keeps who made it (`author`, the `_key` of the user ; null for a service). The answer is the
     * property : `201`.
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
        try
        {
            $created = $this->properties->create( $this->bodyOf( $request ) , $this->account( $request ) ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            return $this->unwritten( $request , $response , $exception ) ;
        }

        if ( $created === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::CONFLICT , 'The type already has a property of this name.' , [ Output::REASON => MediaPropertyRefusal::EXISTS ] ) ;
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
     * Adds to every property the model returns whether its type shows it, its `issues`, and what it holds
     * ({@see MediaPropertyReview::measure()}).
     *
     * @param Request|null           $request The request.
     * @param array<array-key,mixed> $init    The options given to the model.
     * @param mixed                  $result  What the model returns : a property, a list of them, or a count.
     *
     * @throws BindException
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) :void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        if ( is_array( $result ) && array_is_list( $result ) )
        {
            $measures = $this->measures( $result ) ;
            $result   = array_map( fn( mixed $property ) :mixed => $this->described( $property , $measures ) , $result ) ;
            return ;
        }

        $result = $this->described( $result , $this->measures( [ $result ] ) ) ;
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
     * Changes a property, or tries to : both refuse the same bodies, with the same answers.
     *
     * @template T of object
     *
     * @param Request|null                                   $request  The request.
     * @param Response|null                                  $response The response.
     * @param array<string,mixed>                            $args     The arguments of the route : `id`, the key of the property.
     * @param callable(string, array<mixed, mixed>):(T|null) $change   The change : null when no property has this key.
     * @param callable(T, string):mixed                      $answer   What the route answers once the change is taken.
     *
     * @return mixed
     */
    private function changed( ?Request $request , ?Response $response , array $args , callable $change , callable $answer ) :mixed
    {
        $key  = $this->keyOf( $args ) ;
        $body = $this->bodyOf( $request ) ;

        if ( ( $body[ MediaPropertyField::ACTIVE ] ?? null ) === false && self::isSystem( $this->properties->find( $key ) ) )
        {
            return $this->refused( $request , $response , $key ) ;
        }

        try
        {
            $changed = $change( $key , $body ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            return $this->unwritten( $request , $response , $exception ) ;
        }

        if ( $changed === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->success( $request , $response , $answer( $changed , $key ) ) ;
    }

    /**
     * Returns a property with whether its type shows it, its `issues` and what it holds ; anything else — a count, a
     * property without its catalogues — as it is. The model returns a property as an object, or a table.
     *
     * @param mixed                               $property The property, as the model returns it.
     * @param array<string, array<string, mixed>> $measures What the properties hold, by key ({@see measures()}).
     *
     * @return mixed
     */
    private function described( mixed $property , array $measures ) :mixed
    {
        $document = is_array( $property ) || is_object( $property ) ? mediaDocumentFields( $property ) : [] ;

        if ( !is_array( $document[ MediaPropertyField::CATALOGUES ] ?? null ) )
        {
            return $property ;
        }

        $key    = $document[ Schema::_KEY ] ?? null ;
        $fields =
        [
            MediaPropertyField::DECLARED => $this->properties->declared( $document ) ,
            MediaPropertyField::ISSUES   => $this->properties->issues( $document ) ,
            ...( is_string( $key ) ? ( $measures[ $key ] ?? [] ) : [] ) ,
        ] ;

        foreach ( $fields as $name => $value )
        {
            if ( is_object( $property ) )
            {
                $property->{ $name } = $value ;
            }
            elseif ( is_array( $property ) )
            {
                $property[ $name ] = $value ;
            }
        }

        return $property ;
    }

    /**
     * Whether a property is one the application needs.
     *
     * @param object|null $document The document of the property.
     */
    private static function isSystem( ?object $document ) :bool
    {
        return ( $document->{ MediaPropertyField::SYSTEM } ?? null ) === true ;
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
     * Measures what several properties hold, in one reading. Their rules are read again : those the model returned may be
     * partial, and a rule left out would be a rule not asked. A property that cannot be read is not measured.
     *
     * @param array<mixed> $documents The properties, as the model returns them.
     *
     * @return array<string, array<string, mixed>> By key ; empty when the controller has no review.
     *
     * @throws BindException
     */
    private function measures( array $documents ) :array
    {
        if ( $this->review === null )
        {
            return [] ;
        }

        $keys = [] ;

        foreach ( $documents as $document )
        {
            $key = is_array( $document ) || is_object( $document ) ? ( mediaDocumentFields( $document )[ Schema::_KEY ] ?? null ) : null ;

            if ( is_string( $key ) )
            {
                $keys[] = $key ;
            }
        }

        $properties = [] ;

        foreach ( count( $keys ) > 1 ? $this->properties->all() : array_filter( array_map( $this->properties->find( ... ) , $keys ) ) as $stored )
        {
            $stored = mediaDocumentFields( $stored ) ;

            if ( !in_array( $stored[ Schema::_KEY ] ?? null , $keys , true ) )
            {
                continue ;
            }

            try
            {
                $properties[] = MediaProperty::fromArray( $stored ) ;
            }
            catch ( InvalidArgumentException )
            {
                continue ;
            }
        }

        return $this->review->measure( $properties ) ;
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

        $property = $this->model->get( $init ) ;

        $this->afterModelCall( $request , $init , $property ) ;

        return $property ;
    }

    /**
     * Answers that a property is one the application needs : `403`.
     */
    private function refused( ?Request $request , ?Response $response , string $key ) :mixed
    {
        return $this->fail
        (
            $request ,
            $response ,
            HttpStatusCode::FORBIDDEN ,
            sprintf( 'The application needs the property "%s" : it is neither removed nor stopped.' , $key ) ,
            [ Output::REASON => MediaPropertyRefusal::SYSTEM ]
        ) ;
    }

    /**
     * Refuses to write a property : `422`. A property whose fields can be read tells why, and gives the values at fault ; a
     * body that cannot be read only has its message.
     *
     * ```json
     * { "status" : "error" , "code" : 422 , "reason" : "maxBytes" , "maxBytes" : 5242880 , "limit" : 1048576 , "details" : "…" }
     * ```
     *
     * @param Request|null             $request   The request.
     * @param Response|null            $response  The response.
     * @param InvalidArgumentException $exception The refusal.
     *
     * @return mixed
     */
    private function unwritten( ?Request $request , ?Response $response , InvalidArgumentException $exception ) :mixed
    {
        return $this->fail
        (
            $request ,
            $response ,
            HttpStatusCode::UNPROCESSABLE_ENTITY ,
            $exception->getMessage() ,
            $exception instanceof MediaPropertyRefusedException ? [ Output::REASON => $exception->reason , ...$exception->details ] : []
        ) ;
    }
}
