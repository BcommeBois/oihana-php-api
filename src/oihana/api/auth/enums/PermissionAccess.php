<?php

namespace oihana\api\auth\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of the access of a permission that are its own : who holds it, as
 * {@see \oihana\api\auth\PermissionHolders::read()} reads it. The others — `roles`, `policies`, `services`, `users` —
 * are those of the schema.
 *
 * ```json
 * { "permission" : { "_key" : "81001" , … } , "everyone" : false , "users" : { "total" : 132 , "items" : [ … ] } , … }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\auth\enums
 */
class PermissionAccess
{
    use ConstantsTrait ;

    /**
     * Whether the permission is given to the holder itself, and not only through a role or a policy.
     */
    public const string DIRECT = 'direct' ;

    /**
     * Whether the base role holds the permission : every other role inherits from it, so every account that has a role
     * holds it too.
     */
    public const string EVERYONE = 'everyone' ;

    /**
     * The users of the page asked for.
     */
    public const string ITEMS = 'items' ;

    /**
     * The permission itself : its key, its subject and its effect.
     */
    public const string PERMISSION = 'permission' ;
}
