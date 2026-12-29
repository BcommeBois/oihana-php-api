<?php

namespace oihana\api\auth ;

/**
 * Tells which account the current request comes from, to a code that does not receive the request — a listener of a model,
 * for instance.
 *
 * {@see \oihana\api\middlewares\CheckJwtAuthentication} calls {@see identify()} once the token is accepted. Nobody is known
 * on a route open to all, nor in a command of the console.
 *
 * 🔑 One record per request : the API runs under PHP-FPM, where a process serves one request and starts again from a fresh
 * container. A server that keeps its workers between requests (RoadRunner, FrankenPHP in worker mode) would have to reset it
 * at the start of every request.
 *
 * ```php
 * $caller = $container->get( CurrentCaller::class ) ;
 *
 * echo $caller->identifier ?? 'nobody' ;
 * ```
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class CurrentCaller
{
    /**
     * The identifier the account has at the identity provider — the `sub` claim of its token —, or `null` while nobody is known.
     */
    public private(set) ?string $identifier = null ;

    /**
     * Records the account of an accepted token.
     *
     * @param string|null $identifier The `sub` claim of the token ; empty or `null` when nobody is known.
     *
     * @return static Returns the current instance for method chaining.
     */
    public function identify( ?string $identifier ) :static
    {
        $this->identifier = $identifier === '' ? null : $identifier ;

        return $this ;
    }
}
