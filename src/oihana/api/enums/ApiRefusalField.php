<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The values a refused request may add beside its `reason`, each under its own name, to help a client explain it.
 *
 * {@see ApiReason} tells which reason carries which value.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class ApiRefusalField
{
    use ConstantsTrait ;

    /**
     * The highest level of the roles of the caller.
     */
    public const string ACTOR_LEVEL = 'actor_level' ;

    /**
     * The type the person of an account must have, for the profile asked.
     */
    public const string EXPECTED_TYPE = 'expected_type' ;

    /**
     * The type of the business identity in question.
     */
    public const string IDENTITY_TYPE = 'identity_type' ;

    /**
     * The largest number allowed.
     */
    public const string LIMIT = 'limit' ;

    /**
     * The subject of the permission the caller does not hold — or its key, without a subject.
     */
    public const string PERMISSION = 'permission' ;

    /**
     * The name of the policy in question — or its key, when its name is not read.
     */
    public const string POLICY = 'policy' ;

    /**
     * The name of the role in question — or its key, when no role has it.
     */
    public const string ROLE = 'role' ;

    /**
     * The level of the role in question, or the level asked for it.
     */
    public const string ROLE_LEVEL = 'role_level' ;

    /**
     * The highest level of the roles of the user acted on.
     */
    public const string TARGET_LEVEL = 'target_level' ;
}
