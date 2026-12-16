<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\CasbinSyncTrait;
use oihana\api\controllers\auth\traits\ApiResolverTrait;
use oihana\arango\controllers\DocumentsController;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

/**
 * Permissions controller with automatic resolution of `isPartOf`.
 *
 * Extends the generic DocumentsController to pre-normalize the `isPartOf`
 * field before POST reaches the validation and edge-creation pipeline:
 *
 * - If the body omits `isPartOf` (or sends an empty string), the controller
 *   falls back on the active API identifier declared in `[auth.api]` config.
 *   This is the common path for the current mono-API UI — the admin does not
 *   have to know about the `apis` collection at all.
 * - If the body carries `isPartOf` as an identifier string (e.g. `"my-api"`)
 *   rather than a raw ArangoDB `_key`, the controller resolves it to the `_key`
 *   via the `apis` model. This enables the future multi-API admin UI to work
 *   with stable human identifiers instead of opaque document keys.
 * - If the body already carries a valid `_key`, it is left untouched.
 *
 * The contract of the CustomRules::APIS_HAS_API validation rule is preserved:
 * by the time the parent controller validates, `isPartOf` is always a valid
 * `_key` when the resolution succeeds, or an unknown value that fails
 * validation with a clear 400 error.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class PermissionsController extends DocumentsController
{
    /**
     * Creates a new PermissionsController instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports the parent `DocumentsController` keys plus:
     *                             - {@see ApiResolverTrait::APIS_MODEL}: service ID or instance of the `apis` Documents model
     *                             - {@see ApiResolverTrait::DEFAULT_IDENTIFIER}: identifier of the active API (from `[auth.api]`)
     *                             - {@see self::CASBIN_SYNC}: optional Casbin policy sync service. The cleanup of
     *                               derived `rbac` policies on DELETE is wired automatically via the
     *                               permissions model `beforeDelete` signal — see
     *                               `CasbinPolicySync::registerPermissionDelete`. Kept here so future
     *                               consumers of the trait can resolve the service if needed.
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

        $this->initializeApiResolver( $init , $container ) ;
        $this->initializeCasbinSync ( $init , $container ) ;
    }

    use ApiResolverTrait,
        CasbinSyncTrait  ;

    /**
     * Name of the body field that carries the parent API reference.
     */
    protected const string FIELD_IS_PART_OF = 'isPartOf' ;

    /**
     * Creates a new permission. Normalizes the body's `isPartOf` field and then
     * delegates to the parent POST handler.
     *
     * @param Request|null  $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args Route placeholders.
     * @param array         $init Optional settings for the model layer.
     *
     * @return mixed The parent's response, or a validation error when the
     *               resolution cannot produce a known API.
     *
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
        if( $request !== null )
        {
            $body = $request->getParsedBody() ;
            $body = is_array( $body ) ? $body : [] ;

            $resolved = $this->resolveApiKey( $body[ self::FIELD_IS_PART_OF ] ?? null ) ;

            if( $resolved !== null )
            {
                $body[ self::FIELD_IS_PART_OF ] = $resolved ;
                $request = $request->withParsedBody( $body ) ;
            }
        }

        return parent::post( $request , $response , $args , $init ) ;
    }
}
