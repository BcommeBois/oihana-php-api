<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields that tell who reads a thing.
 *
 * @package oihana\api\enums
 * @author  Marc Alcaraz
 */
class AudienceField
{
    use ConstantsTrait ;

    /**
     * The keys of the profiles of accounts that read it.
     */
    public const string PROFILES = 'profiles' ;

    /**
     * Whether the thing is for some readers only. The API alone writes it : a thing whose last reader is removed stays closed.
     */
    public const string RESTRICTED = 'restricted' ;

    /**
     * The keys of the roles that read it.
     */
    public const string ROLES = 'roles' ;

    /**
     * The keys of the accounts that read it, besides those profiles and those roles.
     */
    public const string USERS = 'users' ;
}
