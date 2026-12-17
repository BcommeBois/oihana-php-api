<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The types of a Casbin rule, written in its `ptype` column ({@see CasbinRuleField::PTYPE}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class CasbinPolicyType
{
    use ConstantsTrait ;

    /**
     * A grouping : a user holds a role in a domain.
     */
    public const string GROUPING = 'g' ;

    /**
     * A policy : a subject may do an action on an object in a domain.
     */
    public const string POLICY = 'p' ;
}
