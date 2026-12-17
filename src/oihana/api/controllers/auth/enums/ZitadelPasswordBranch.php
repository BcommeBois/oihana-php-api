<?php

namespace oihana\api\controllers\auth\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The branches of an answer of Zitadel to a password change that the three password routes share.
 *
 * Each route maps them to its own outcome codes in `zitadelOutcomes()`
 * ({@see \oihana\api\controllers\auth\traits\ZitadelPasswordOutcomeTrait}) : these are the keys of
 * that table, not outcome codes.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\controllers\auth\enums
 */
class ZitadelPasswordBranch
{
    use ConstantsTrait ;

    /**
     * Any other unexpected status.
     */
    public const string OTHER = 'other' ;

    /**
     * A `400` left once the route has read it : the password breaks the policy.
     */
    public const string PASSWORD_POLICY = 'passwordPolicy' ;

    /**
     * A `5xx` of Zitadel.
     */
    public const string SERVER_ERROR = 'serverError' ;

    /**
     * The password was recorded.
     */
    public const string SUCCESS = 'success' ;

    /**
     * A `401` or `403` : the service account of the API is no longer accepted.
     */
    public const string UNAUTHENTICATED = 'unauthenticated' ;

    /**
     * Zitadel was not reached, or gave no answer.
     */
    public const string UNREACHABLE = 'unreachable' ;
}
