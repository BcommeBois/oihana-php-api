<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\medias\controllers\traits\MediaHeldDocumentsTrait;
use oihana\api\medias\enums\MediaRelation;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\traits\inject\InjectFilterTrait;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\exceptions\BindException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use org\schema\constants\Schema;

/**
 * Read-only admin view of the M2M Service Accounts owned by a given user.
 *
 * `GET /users/{id}/services` is the admin counterpart of
 * `GET /me/services` — instead of filtering on the current
 * session's user, it filters on the `_key` carried by the path
 * argument so an operator can audit anyone's M2M services without
 * impersonating the user.
 *
 * Wires the `services` Documents model and forwards every other
 * concern (skin, pagination, projection, capability gating) to the
 * generic `DocumentsController`. The trait `InjectFilterTrait` adds
 * a forced `owner == :userKey` clause to the AQL `init` array
 * before delegating to `parent::list`.
 *
 * Gated through the dedicated permission `users.services:list`
 * (admin + superadmin only by default ; never granted to user-base
 * or guest — operators do not need self-introspection through this
 * endpoint, they have `/me/services`).
 *
 * Mutations on a user's service must go through the central
 * `/services/{serviceId}` admin routes (PATCH, DELETE, POST `/policies`,
 * POST `/rotate-key`) — the `/users/{id}/services` surface stays
 * read-only by design to avoid duplicating mutation forms across the
 * admin UI.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UserServicesController extends DocumentsController
{
    /**
     * Creates a new UserServicesController instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init      Supports the parent `DocumentsController` keys plus {@see MediaRelation::HELD} and
     *                                        {@see MediaRelation::HELD_READER}: the media of the records held (optional).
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

        $this->initializeMediaHeld( $container , $init ) ;
    }

    use InjectFilterTrait       ,
        MediaHeldDocumentsTrait ;

    /**
     * Lists every M2M service owned by the user pointed by
     * `Arango::ID` in the route arguments.
     *
     * Returns 400 when the path argument is missing — the route
     * regex (`{id:[0-9]+}`) already enforces presence at the Slim
     * level, this is the safety net for direct invocation.
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args     Route placeholders (expects `id`).
     * @param array         $init     Optional settings for the model layer.
     *
     * @return mixed The filtered list result.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function list
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        $userKey = $args[ Arango::ID ] ?? null ;

        if( !is_string( $userKey ) || $userKey === '' )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::BAD_REQUEST ,
                details  : 'Missing user identifier in the route'
            ) ;
        }

        $this->injectFilter( $init , Schema::OWNER , $userKey ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }
}
