<?php

namespace oihana\api\helpers\zitadel ;

/**
 * Tells whether a Zitadel user state denotes an account that can already
 * authenticate — i.e. its first password is set and it is not disabled.
 *
 * Zitadel returns states as upper-snake strings such as `USER_STATE_ACTIVE`,
 * `USER_STATE_INITIAL` or `USER_STATE_LOCKED`. Only the active state means
 * the user can log in right now.
 *
 * The match is anchored on the `_ACTIVE` token boundary so the lookalike
 * `USER_STATE_INACTIVE` (a disabled account) is never mistaken for active —
 * a naive `str_contains( $state , 'ACTIVE' )` would wrongly return `true`
 * for it.
 *
 * @param string|null $state The raw Zitadel user state (e.g. `USER_STATE_ACTIVE`).
 *
 * @return bool `true` when the state denotes an active, loginnable account.
 *
 * @package oihana\api\helpers\zitadel
 * @author  Marc Alcaraz
 */
function zitadelStateIsActive( ?string $state ) :bool
{
    $state = strtoupper( (string) $state ) ;

    return $state === 'ACTIVE' || str_ends_with( $state , '_ACTIVE' ) ;
}
