<?php

namespace oihana\api\helpers\zitadel ;

/**
 * Tells whether a Zitadel user state denotes a disabled account that cannot
 * authenticate and will not recover on its own — it has been locked,
 * deactivated or deleted by an administrator.
 *
 * This is deliberately distinct from a merely not-yet-activated account
 * (`USER_STATE_INITIAL`), which becomes loginnable as soon as the user sets
 * their first password. Only the irrecoverable states are reported here, so
 * a caller can refuse to grant privileges to an account nobody can use.
 *
 * Each marker is anchored on the `_<MARKER>` token boundary (or the bare
 * marker) to avoid accidental substring matches.
 *
 * @param string|null $state The raw Zitadel user state (e.g. `USER_STATE_LOCKED`).
 *
 * @return bool `true` when the state denotes a locked / inactive / deleted account.
 *
 * @package oihana\api\helpers\zitadel
 * @author  Marc Alcaraz
 */
function zitadelStateIsDisabled( ?string $state ) :bool
{
    $state = strtoupper( (string) $state ) ;

    foreach( [ 'LOCKED' , 'INACTIVE' , 'DELETED' , 'SUSPEND' ] as $marker )
    {
        if( $state === $marker || str_ends_with( $state , '_' . $marker ) )
        {
            return true ;
        }
    }

    return false ;
}
