<?php

declare( strict_types = 1 );

namespace oihana\api\routing ;

use UnexpectedValueException ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use Slim\Interfaces\InvocationStrategyInterface ;

/**
 * Invokes a route callable **without letting a route placeholder overwrite a
 * reserved request attribute**.
 *
 * Slim's own {@see \Slim\Handlers\Strategies\RequestResponse} copies every route
 * argument into the request attributes just before calling the controller. A
 * placeholder whose name happens to match an attribute the middleware stack has
 * already posted therefore **replaces** it, silently, and only inside the
 * controller — the middlewares ran earlier and still saw the right value.
 *
 * 🚨 **That is how `/users/{userId}/…` lost the caller's identity.**
 * {@see \oihana\enums\http\RequestAttribute::USER_ID} is the literal string
 * `userId`, which the authentication middleware fills with the token subject.
 * The placeholder bears the same name, so from the controller onwards the
 * request claimed to come from the account named in the URL. Every permission
 * gate consulted downstream — the AQL projection authorizer, the capability
 * checks, the offers perimeter — then answered about a subject the policy table
 * has never heard of, and refused. The answer stayed a well-formed `200`, minus
 * whatever the gates had removed.
 *
 * 🔑 **Skipping the copy costs nothing here.** The route arguments are handed to
 * the callable as `$routeArguments` regardless, and that is the only channel
 * this application reads them through — no controller, no trait and no
 * middleware looks a placeholder up as an attribute. The copy was pure
 * side-effect, and the reserved names are simply left alone.
 *
 * The reserved list is supplied by the caller so the strategy stays independent
 * of any particular middleware stack : the shared convention comes from
 * {@see \oihana\api\helpers\routing\reservedRequestAttributes()}, and the names an
 * individual stack posts on top of it are added where that stack is assembled —
 * here, the `App` container definition.
 *
 * @package oihana\api\routing
 * @author  Marc Alcaraz
 */
readonly class ReservedAttributeRequestResponse implements InvocationStrategyInterface
{
    /**
     * Creates a new ReservedAttributeRequestResponse instance.
     *
     * @param array<array-key, mixed> $reserved The attribute names a route
     *                                          placeholder must never overwrite.
     *                                          Anything that is not a string is
     *                                          dropped.
     */
    public function __construct( array $reserved = [] )
    {
        $this->reserved = array_fill_keys( array_values( array_filter( $reserved , 'is_string' ) ) , true ) ;
    }

    /**
     * The reserved names, flipped into a lookup map.
     *
     * @var array<string, bool>
     */
    protected array $reserved ;

    /**
     * Copies the route arguments into the request attributes — reserved names
     * excepted — then invokes the route callable.
     *
     * @param callable $callable The route callable.
     * @param Request $request The current PSR-7 request.
     * @param Response $response The response to hand to the callable.
     * @param array<string, string> $routeArguments The route's placeholder arguments.
     *
     * @return Response The response returned by the callable.
     *
     * @throws UnexpectedValueException When the route callable answers something
     * other than a PSR-7 response.
     */
    public function __invoke( callable $callable , Request $request , Response $response , array $routeArguments ) :Response
    {
        foreach ( $routeArguments as $name => $value )
        {
            if ( isset( $this->reserved[ $name ] ) )
            {
                continue ;
            }

            $request = $request->withAttribute( $name , $value ) ;
        }

        $returned = $callable( $request , $response , $routeArguments ) ;

        // A `callable` says nothing of what it answers. Named here rather than
        // left to the return type's own error, which would point at this line
        // without naming the route that misbehaved.
        if ( !$returned instanceof Response )
        {
            throw new UnexpectedValueException
            (
                'The route callable answered ' . get_debug_type( $returned ) . ' instead of a PSR-7 response.'
            ) ;
        }

        return $returned ;
    }

    /**
     * Tells whether a name is reserved, and therefore never overwritten.
     *
     * @param string $name The attribute name.
     *
     * @return bool
     */
    public function isReserved( string $name ) :bool
    {
        return isset( $this->reserved[ $name ] ) ;
    }
}
