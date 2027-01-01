<?php

namespace oihana\api\controllers\auth ;

use Exception ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\controllers\auth\traits\CurrentUserTrait ;
use oihana\api\controllers\auth\traits\LevelHierarchyGuardTrait ;
use oihana\api\enums\ApiReason ;
use oihana\api\enums\ApiRefusalField ;
use oihana\api\http\Refusal ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\controllers\EdgesController ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\enums\Char ;
use oihana\enums\http\HttpStatusCode ;
use oihana\exceptions\BindException ;
use oihana\reflect\exceptions\ConstantException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\arango\db\functions\documents\keep ;
use function oihana\core\arrays\toArray ;

/**
 * Links an account to the persons it is in the business data, and keeps three rules :
 *
 * - the account is **below the caller**, unless it is their own : an identity opens the data of the person
 *   — see {@see LevelHierarchyGuardTrait} ;
 * - an account has **one identity of each type** at most : a salesperson and a contact of a customer, never two salespersons ;
 * - a person is the identity of **one account** only.
 *
 * The link stays bare : the type is read from the `additionalType` of the person, never stored on the edge. A person without
 * a type is not held by the rule of the types.
 *
 * An account that broke one of the last two rules before it was kept loses nothing : its identities are served as before, and any
 * of them can be removed. These two look at what is added.
 *
 * ### Two requests at the same moment
 * A unique index on the `_to` of the edges holds the rule of the person, declared by the application. The one of the types cannot be an
 * index, since the edge does not know the type : it is checked before the link is made, then once more after. A link made
 * meanwhile by another request is seen by one of the two at least, which takes its own link back and answers the refusal. Both
 * may be refused, never both accepted.
 *
 * ```php
 * new UserIdentitiesController( $container ,
 * [
 *     EdgesController::EDGES => 'edges:user:has:identity' ,
 *     EdgesController::FROM  => 'model:users' ,
 *     EdgesController::TO    => 'model:people' ,
 * ]) ;
 * ```
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UserIdentitiesController extends EdgesController
{
    use CurrentUserTrait         ,
        LevelHierarchyGuardTrait ;

    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The keys of the parent. The accounts are read in the model of the source
     *                                        ({@see EdgesController::FROM}), unless {@see self::USERS_MODEL} gives another one.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeUsersModel( [ self::USERS_MODEL => $init[ self::USERS_MODEL ] ?? $this->from ] , $container ) ;
    }

    /**
     * Takes a person back from an account, when the account is within reach.
     *
     * @param Request|null         $request  The PSR-7 request.
     * @param Response|null        $response The PSR-7 response.
     * @param array<string, mixed> $args     The route placeholders : `Schema::ID`, the account, and `self::TARGET_ID`, the person.
     * @param array<string, mixed> $init     Optional settings.
     *
     * @return mixed 403 when the account is not below the caller, otherwise what the parent answers.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     */
    public function delete
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        $userKey = $args[ Schema::ID ] ?? null ;

        if( !is_string( $userKey ) || $userKey === Char::EMPTY )
        {
            return parent::delete( $request , $response , $args , $init ) ;
        }

        try
        {
            return $this->ensureAccountHierarchy( $request , $response , $userKey )
                ?? parent::delete( $request , $response , $args , $init ) ;
        }
        catch( Exception $e )
        {
            return $this->fail
            (
                request  : $request ,
                response : $this->withFreshBody( $response ) ,
                code     : HttpStatusCode::fromException( $e ) ,
                details  : $e->getMessage()
            ) ;
        }
    }

    /**
     * Links a person to an account, when the rules allow it.
     *
     * @param Request|null         $request  The PSR-7 request.
     * @param Response|null        $response The PSR-7 response.
     * @param array<string, mixed> $args     The route placeholders : `Schema::ID`, the account, and `self::TARGET_ID`, the person.
     * @param array<string, mixed> $init     Optional settings.
     *
     * @return mixed 201 with the link, 403 when the account is not below the caller, 409 with a reason when another rule refuses it,
     *               otherwise what the parent answers.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     */
    public function post
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        $userKey   = $args[ Schema::ID      ] ?? null ;
        $personKey = $args[ self::TARGET_ID ] ?? null ;

        if( !is_string( $userKey ) || $userKey === Char::EMPTY || !is_string( $personKey ) || $personKey === Char::EMPTY )
        {
            return parent::post( $request , $response , $args , $init ) ;
        }

        try
        {
            $denied = $this->ensureAccountHierarchy( $request , $response , $userKey ) ;

            if( $denied !== null )
            {
                return $denied ;
            }

            $refusal = $this->refusal( $userKey , $personKey ) ;

            if( $refusal !== null )
            {
                return $this->refuse( $request , $response , $refusal ) ;
            }

            $result = parent::post( $request , $response , $args , $init ) ;
            $status = $result instanceof Response ? $result->getStatusCode() : null ;

            // The link was refused by the base : another request made one since the check above, which now tells which.
            if( $status === HttpStatusCode::CONFLICT )
            {
                $refusal = $this->refusal( $userKey , $personKey ) ;
            }

            if( $status === HttpStatusCode::CREATED )
            {
                $refusal = $this->typeRefusal( $userKey , $personKey ) ;

                if( $refusal !== null )
                {
                    $this->edges->deleteEdge( $userKey , $personKey ) ;
                }
            }

            return $refusal !== null ? $this->refuse( $request , $response , $refusal ) : $result ;
        }
        catch( Exception $e )
        {
            return $this->fail
            (
                request  : $request ,
                response : $this->withFreshBody( $response ) ,
                code     : HttpStatusCode::fromException( $e ) ,
                details  : $e->getMessage()
            ) ;
        }
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Why the person cannot be linked to the account, or null when nothing stands in the way.
     *
     * @param string $userKey   The `_key` of the account.
     * @param string $personKey The `_key` of the person.
     *
     * @return Refusal|null
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function refusal( string $userKey , string $personKey ) :?Refusal
    {
        if( $this->edges->existEdge( $userKey , $personKey ) )
        {
            return new Refusal( ApiReason::IDENTITY_ALREADY_ATTACHED , "The person \"$personKey\" is already an identity of this account." ) ;
        }

        if( $this->edges->existEdgeTo( $personKey ) )
        {
            return new Refusal( ApiReason::IDENTITY_ALREADY_TAKEN , "The person \"$personKey\" is already the identity of another account." ) ;
        }

        return $this->typeRefusal( $userKey , $personKey ) ;
    }

    /**
     * Answers a refusal, in a body nothing was written in.
     *
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     * @param Refusal       $refusal  The refusal.
     *
     * @return mixed
     */
    private function refuse( ?Request $request , ?Response $response , Refusal $refusal ) :mixed
    {
        return $this->fail
        (
            request  : $request ,
            response : $this->withFreshBody( $response ) ,
            code     : HttpStatusCode::CONFLICT ,
            details  : $refusal->details ,
            options  : $refusal->options()
        ) ;
    }

    /**
     * Why the type of the person is refused : the account has **another** person of this type.
     *
     * @param string $userKey   The `_key` of the account.
     * @param string $personKey The `_key` of the person.
     *
     * @return Refusal|null
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function typeRefusal( string $userKey , string $personKey ) :?Refusal
    {
        $types = $this->types( $this->to?->get([ Arango::VALUE => $personKey ]) ) ;

        if( $types === [] )
        {
            return null ;
        }

        $persons = $this->edges->getOutboundVertices( $userKey ,
        [
            AQL::RAW    => true ,
            AQL::RETURN => keep( AQL::VERTEX , Schema::_KEY , Schema::ADDITIONAL_TYPE ) ,
        ]) ;

        foreach( is_array( $persons ) ? $persons : [] as $person )
        {
            if( !is_object( $person ) || ( $person->{ Schema::_KEY } ?? null ) === $personKey )
            {
                continue ;
            }

            $held = array_values( array_intersect( $types , $this->types( $person ) ) )[ 0 ] ?? null ;

            if( $held !== null )
            {
                return new Refusal
                (
                    ApiReason::IDENTITY_TYPE_ALREADY_HELD ,
                    "The account already has an identity of the type \"$held\"." ,
                    [ ApiRefusalField::IDENTITY_TYPE => $held ]
                ) ;
            }
        }

        return null ;
    }

    /**
     * The types of a person, one or several.
     *
     * @param mixed $person The person, or null when nobody has the key.
     *
     * @return list<string>
     */
    private function types( mixed $person ) :array
    {
        $types = is_object( $person ) ? ( $person->{ Schema::ADDITIONAL_TYPE } ?? null ) : null ;

        return array_values( array_filter( toArray( $types ) , fn( mixed $type ) :bool => is_string( $type ) && $type !== Char::EMPTY ) ) ;
    }
}
