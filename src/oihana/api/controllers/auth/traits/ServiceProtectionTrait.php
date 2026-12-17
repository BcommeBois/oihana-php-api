<?php

namespace oihana\api\controllers\auth\traits;

use oihana\api\controllers\traits\DeletedIdsTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;

use oihana\exceptions\BindException;
use oihana\exceptions\ValidationException;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use ReflectionException;

/**
 * Shared trait for service immutability checks (admin + self-service).
 *
 * Services marked `protected: true` are immutable for deletion and
 * deactivation. The flag is server-written (excluded from POST/PATCH
 * whitelists) and toggled out-of-band via the
 * `bun auth:services:protect <id>` command, so an HTTP caller can
 * never flip it. Renames and policy re-attachment remain available on
 * flagged services — the trait only guards verbs that destroy or
 * disable the service.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait ServiceProtectionTrait
{
    use DeletedIdsTrait ;

    /**
     * The verb of a deactivation, written in the refusal.
     */
    public const string VERB_DEACTIVATE = 'deactivate' ;

    /**
     * The verb of a deletion, written in the refusal.
     */
    public const string VERB_DELETE = 'delete' ;

    /**
     * The verb written in the refusal when the caller names none.
     */
    public const string VERB_MODIFY = 'modify' ;

    /**
     * Returns a 403-suitable reason string when any of the targeted services
     * is marked `protected`, null otherwise.
     *
     * The targeted services are those of the route id, otherwise those of the
     * `id` query parameter — the ids the generic delete removes.
     *
     * @param Request|null $request The PSR-7 request, whose `id` query parameter lists the ids without a route id.
     * @param array $args Route arguments (expects `Arango::ID`, scalar or list).
     * @param string $verb The verb the caller would apply (e.g. `delete`,
     *                              `deactivate`). Surfaces in the failure message.
     *
     * @return string|null The reason, or null when free to proceed.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function getProtectionReason( ?Request $request , array $args , string $verb = self::VERB_MODIFY ) :?string
    {
        foreach( $this->deletedIds( $request , $args ) as $serviceId )
        {
            $service = $this->model->get([ Arango::VALUE => $serviceId ]) ;

            if( !$service )
            {
                continue ;
            }

            if( $service->protected ?? false )
            {
                return sprintf( 'Cannot %s the protected service "%s"' , $verb , $service->name ?? $serviceId ) ;
            }
        }

        return null ;
    }

    /**
     * Tells whether a request body deactivates the service : it sets `active` to a
     * false value.
     *
     * @param mixed $body The parsed body of the request.
     *
     * @return bool `true` when the body carries `active` and that value is false.
     */
    private function isDeactivation( mixed $body ) :bool
    {
        return is_array( $body )
            && array_key_exists( Schema::ACTIVE , $body )
            && !$body[ Schema::ACTIVE ] ;
    }

    /**
     * The 403 answered when one of the targeted services is protected against the verb.
     *
     * @param Request|null         $request  The PSR-7 request.
     * @param Response|null        $response The PSR-7 response the route received.
     * @param array<string, mixed> $args     Route arguments (expects `Arango::ID`, scalar or list).
     * @param string               $verb     The verb the caller would apply, written in the refusal.
     *
     * @return Response|null The refusal, or null when no targeted service is protected.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function refuseProtectedService( ?Request $request , ?Response $response , array $args , string $verb ) :?Response
    {
        $reason = $this->getProtectionReason( $request , $args , $verb ) ;

        if( $reason === null )
        {
            return null ;
        }

        return $this->fail
        (
            request  : $request ,
            response : $response ,
            code     : HttpStatusCode::FORBIDDEN ,
            details  : $reason
        ) ;
    }
}
