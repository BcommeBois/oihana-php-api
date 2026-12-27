<?php

namespace oihana\api\auth\m2m ;

use oihana\api\medias\interfaces\MediaCaller ;
/**
 * Tells which service account (M2M) the current request comes from.
 *
 * The log of the service accounts is written by one middleware,
 * {@see \oihana\api\middlewares\ServiceAccessLog}, placed above the layers
 * that identify the caller. A PSR-7 request is immutable : what an inner
 * middleware writes into its attributes never reaches an outer one. This
 * record, shared by the container, carries the identity back up :
 * - {@see \oihana\api\middlewares\RateLimit} calls {@see suspect()} with the
 *   service it reads from a token whose signature is NOT verified yet ;
 * - {@see \oihana\api\middlewares\CheckJwtAuthentication} calls
 *   {@see identify()} once the token is verified and its service found.
 *
 * 🔑 One record per request : the API runs under PHP-FPM, where a process
 * serves one request and starts again from a fresh container. A server that
 * keeps its workers between requests (RoadRunner, FrankenPHP in worker mode)
 * would have to reset it at the start of every request.
 *
 * @package oihana\api\auth\m2m
 * @author  Marc Alcaraz
 */
class ServiceCall implements MediaCaller
{
    /**
     * The `_key` of the service, or `null` while no service is known.
     */
    public ?string $key = null ;

    /**
     * The name of the service, known once its token is verified.
     */
    public ?string $name = null ;

    /**
     * Whether the token naming the service was verified by the API.
     */
    public bool $verified = false ;

    /**
     * Records the service of a verified token.
     *
     * @param string      $key  The `_key` of the service.
     * @param string|null $name The name of the service.
     *
     * @return static Returns the current instance for method chaining.
     */
    public function identify( string $key , ?string $name ) :static
    {
        $this->key      = $key ;
        $this->name     = $name ;
        $this->verified = true ;

        return $this ;
    }

    /**
     * Indicates whether the request is known to come from a service.
     *
     * @return bool `true` once {@see identify()} or {@see suspect()} named a service.
     */
    public function isKnown() :bool
    {
        return $this->key !== null ;
    }

    /**
     * Records the service read from a token whose signature is not verified
     * yet. Never overrides a verified service.
     *
     * @param string $key The `_key` of the service.
     *
     * @return static Returns the current instance for method chaining.
     */
    public function suspect( string $key ) :static
    {
        if( !$this->verified )
        {
            $this->key = $key ;
        }

        return $this ;
    }

    /**
     * The `_key` of the service, once its token is verified.
     *
     * @return string|null `null` while no service is known, or while its token is only suspected.
     */
    public function verifiedKey() :?string
    {
        return $this->verified ? $this->key : null ;
    }
}
