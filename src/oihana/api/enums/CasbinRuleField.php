<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The columns of a Casbin rule, as the `rbac` collection stores them.
 *
 * `ptype` holds the type of the rule ({@see CasbinPolicyType}) ; `v0` to `v5` hold its values in the
 * order the model declares them — for a policy : subject, domain, object, action, effect ; for a
 * grouping : user, role, domain.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class CasbinRuleField
{
    use ConstantsTrait ;

    /**
     * The type of the rule.
     */
    public const string PTYPE = 'ptype' ;

    /**
     * The first value : the subject of a policy, the user of a grouping.
     */
    public const string V0 = 'v0' ;

    /**
     * The second value : the domain of a policy, the role of a grouping.
     */
    public const string V1 = 'v1' ;

    /**
     * The third value : the object of a policy, the domain of a grouping.
     */
    public const string V2 = 'v2' ;

    /**
     * The fourth value : the action of a policy.
     */
    public const string V3 = 'v3' ;

    /**
     * The fifth value : the effect of a policy.
     */
    public const string V4 = 'v4' ;

    /**
     * The sixth value, unused by the model.
     */
    public const string V5 = 'v5' ;
}
