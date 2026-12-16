<?php

namespace oihana\api\init ;

use Throwable;

use DI\Container;

use Psr\Log\LoggerInterface;

/**
 * Eagerly resolves a list of DI service identifiers to trigger their
 * factory side effects.
 *
 * Some services have to be instantiated at boot time so the side
 * effects of their DI factory take place — typically, registering
 * signal listeners on Arango models. They are never injected
 * downstream because the call sites only emit events ; without an
 * eager resolution, the factory closure is never called and the
 * listeners stay dormant.
 *
 * 🔑 **Called by `api/main.php` only, and only on a request that may write** :
 * an unsafe method, or a passthrough route — see `needsWriteListeners()`. The
 * listeners those factories wire answer writes alone, and a read a token
 * authenticates fires none of them ; building the fifteen models they need cost
 * 13 ms on every call of the staging. The console never calls it either.
 *
 * The second argument accepts two shapes :
 *
 * - **`array<int,string>`** — used as-is.
 * - **`string`** — treated as a DI identifier ; the container is asked
 *   for its value, which must itself be an `array<int,string>`. This
 *   lets the eager list live in its own definition file (e.g.
 *   `definitions/eagers.php`) and stay editable without touching the
 *   bootstrap. When the identifier is missing from the container or
 *   the resolved value is not an array, the call is a silent no-op.
 *
 * Each `$container->get($id)` is wrapped in a try/catch on
 * {@see Throwable} : a service whose factory returns `null` (e.g. the
 * auth feature is disabled) or throws is treated as a no-op so the
 * boot path stays robust. Failures are logged when a logger is
 * available in the container, never re-thrown.
 *
 * @param Container             $container         The DI container.
 * @param array<int,string>|string $serviceIdsOrKey List of identifiers,
 *                                  or a DI key resolving to such a list.
 *
 * @return void
 *
 * @example
 * ```php
 * use oihana\arango\auth\CasbinPolicySync ;
 * use oihana\arango\auth\UserMaxLevelResolver ;
 * use oihana\api\enums\Definition ;
 *
 * use function oihana\api\init\eagerLoad ;
 *
 * // Direct list :
 * eagerLoad( $container ,
 * [
 *     CasbinPolicySync::class       ,
 *     UserMaxLevelResolver::class ,
 * ]) ;
 *
 * // Or via a definition file (`definitions/eagers.php`) :
 * eagerLoad( $container , Definition::EAGERS ) ;
 * ```
 */
function eagerLoad( Container $container , array|string $serviceIdsOrKey ) :void
{
    $logger = null ;

    if( $container->has( LoggerInterface::class ) )
    {
        $resolvedLogger = $container->get( LoggerInterface::class ) ;

        if( $resolvedLogger instanceof LoggerInterface )
        {
            $logger = $resolvedLogger ;
        }
    }

    if( is_string( $serviceIdsOrKey ) )
    {
        if( $serviceIdsOrKey === '' || !$container->has( $serviceIdsOrKey ) )
        {
            return ;
        }

        $resolved = $container->get( $serviceIdsOrKey ) ;

        if( !is_array( $resolved ) )
        {
            return ;
        }

        $serviceIds = $resolved ;
    }
    else
    {
        $serviceIds = $serviceIdsOrKey ;
    }

    foreach( $serviceIds as $id )
    {
        if( !is_string( $id ) || $id === '' )
        {
            continue ;
        }

        try
        {
            $container->get( $id ) ;
        }
        catch( Throwable $e )
        {
            $logger?->warning
            (
                'eagerLoad failed for "' . $id . '": ' . $e->getMessage()
            ) ;
        }
    }
}
