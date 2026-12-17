<?php

namespace oihana\api\controllers\auth\traits;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\models\ApisModelTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;

use oihana\exceptions\BindException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use ReflectionException;
use org\schema\constants\Schema;

/**
 * Resolves a free-form reference to an `apis` document into a canonical ArangoDB `_key`.
 *
 * Two acceptable inputs are handled transparently:
 * - An existing ArangoDB `_key` (e.g. `"71846790"`) — used as-is.
 * - A human identifier (e.g. `"my-api"`) — resolved to the matching `_key`.
 *
 * When the input is empty, a configured default identifier (typically the active
 * API declared in `[auth.api]` config) is used as the fallback. This lets
 * controllers accept payloads that omit any `isPartOf`-like field while still
 * maintaining the underlying edge contract.
 *
 * Consumers must call {@see initializeApiResolver()} from their constructor to
 * wire both the apis model and the default identifier.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait ApiResolverTrait
{
    use ApisModelTrait ;

    /**
     * Initialization key for the default API identifier used as a fallback
     * when the caller supplies no explicit reference.
     */
    public const string DEFAULT_IDENTIFIER = 'defaultIdentifier' ;

    /**
     * The identifier of the active API (e.g. `"my-api"`), used as a
     * fallback when the caller supplies an empty or missing reference.
     */
    protected string $defaultIdentifier = '' ;

    /**
     * Wire the apis model and the default identifier from the controller's $init.
     *
     * Expected $init keys:
     * - {@see self::APIS_MODEL}: service ID or instance of the apis Documents model
     * - {@see self::DEFAULT_IDENTIFIER}: identifier of the active API
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    protected function initializeApiResolver( array $init , ?Container $container ) :void
    {
        $this->initializeApisModel( $init , $container ) ;
        $this->defaultIdentifier = (string) ( $init[ self::DEFAULT_IDENTIFIER ] ?? '' ) ;
    }

    /**
     * Resolve a raw reference into a canonical ArangoDB `_key` for an `apis` document.
     *
     * Lookup order:
     *   1. If the input is empty, substitute the configured default identifier.
     *   2. If the substituted value exists as a `_key`, return it unchanged.
     *   3. If it exists as an `identifier`, return the matching document's `_key`.
     *   4. Otherwise return null and let the caller handle the unresolved case
     *      (typically by delegating to the existing validation layer).
     *
     * @param mixed $input The raw value to resolve.
     *
     * @return string|null The canonical `_key`, or null when no resolution is possible.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ArangoException
     * @throws BindException
     */
    protected function resolveApiKey( mixed $input ) :?string
    {
        if( $this->apisModel === null )
        {
            return null ;
        }

        $candidate = is_string( $input ) ? trim( $input ) : '' ;

        if( $candidate === '' )
        {
            $candidate = $this->defaultIdentifier ;
        }

        if( $candidate === '' )
        {
            return null ;
        }

        $byKey = $this->apisModel->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $candidate ]) ;

        if( $byKey )
        {
            return (string) ( $byKey->_key ?? $candidate ) ;
        }

        $byIdentifier = $this->apisModel->get([ Arango::KEY => Schema::IDENTIFIER , Arango::VALUE => $candidate ]) ;

        if( $byIdentifier )
        {
            $resolved = $byIdentifier->_key ?? null ;
            return $resolved !== null ? (string) $resolved : null ;
        }

        return null ;
    }
}
