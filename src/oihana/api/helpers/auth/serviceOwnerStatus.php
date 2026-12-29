<?php

namespace oihana\api\helpers\auth ;

use xyz\oihana\schema\auth\User ;
use xyz\oihana\schema\constants\ServiceOwnerStatus ;
use xyz\oihana\schema\constants\UserStatus ;

/**
 * Tells the state of the account that owns a service, from the account itself.
 *
 * The rule is written once : {@see \oihana\api\middlewares\CheckJwtAuthentication} refuses the calls of a service whose owner is
 * not active, and the lists of services tell why.
 *
 * An account without a state, or with one this function does not know, is not active : its services are refused too.
 *
 * ```php
 * serviceOwnerStatus( (object) [ 'status' => 'active'   ] ) ; // 'active'
 * serviceOwnerStatus( (object) [ 'status' => 'disabled' ] ) ; // 'disabled'
 * serviceOwnerStatus( null ) ;                                // 'deleted'
 * ```
 *
 * @param object|null $account The account, or null when it no longer exists.
 *
 * @return string A value of {@see ServiceOwnerStatus}.
 *
 * @package oihana\api\helpers\auth
 * @author  Marc Alcaraz
 */
function serviceOwnerStatus( ?object $account ) :string
{
    if( $account === null )
    {
        return ServiceOwnerStatus::DELETED ;
    }

    $active = ( $account->{ User::STATUS } ?? null ) === UserStatus::ACTIVE ;

    return $active ? ServiceOwnerStatus::ACTIVE : ServiceOwnerStatus::DISABLED ;
}
