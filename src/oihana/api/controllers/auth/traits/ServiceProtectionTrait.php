<?php

namespace oihana\api\controllers\auth\traits;

use oihana\arango\enums\Arango;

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
    /**
     * Returns a 403-suitable reason string when any of the targeted services
     * is marked `protected`, null otherwise.
     *
     * @param array  $args Route arguments (expects `Arango::ID`, scalar or list).
     * @param string $verb The verb the caller would apply (e.g. `delete`,
     *                     `deactivate`). Surfaces in the failure message.
     *
     * @return string|null The reason, or null when free to proceed.
     */
    private function getProtectionReason( array $args , string $verb = 'modify' ) :?string
    {
        $id = $args[ Arango::ID ] ?? null ;

        if( !$id )
        {
            return null ;
        }

        $ids = is_array( $id ) ? $id : [ $id ] ;

        foreach( $ids as $serviceId )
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
}
