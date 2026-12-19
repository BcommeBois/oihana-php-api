<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The names of the roles the API falls back to when its configuration names none.
 *
 * The seed of the application is expected to declare a role under each of these names.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class RoleName
{
    use ConstantsTrait ;

    /**
     * The role of the administrators of the application, below the superadmin : what they may do is what the seed
     * gives them.
     */
    public const string ADMIN = 'admin' ;

    /**
     * The role given to a new user, and whose permissions a new role starts from.
     */
    public const string GUEST = 'guest' ;

    /**
     * The role of the administrators of the whole API, whose holders the routes guarded by
     * {@see \oihana\api\controllers\auth\traits\SuperadminGuardTrait} refuse to touch.
     */
    public const string SUPERADMIN = 'superadmin' ;
}
