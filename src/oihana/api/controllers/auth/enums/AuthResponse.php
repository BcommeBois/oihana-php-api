<?php

namespace oihana\api\controllers\auth\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the bodies the auth routes answer that no schema names.
 *
 * The keys that are properties of a document (`email`, `status`, `sentAt`…) stay on the schema
 * constants ; these are the ones the routes add of their own.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\controllers\auth\enums
 */
class AuthResponse
{
    use ConstantsTrait ;

    /**
     * The key — or the keys — of the invitations a route cancelled.
     */
    public const string CANCELLED = 'cancelled' ;

    /**
     * Whether a pending invitation may still be sent again.
     */
    public const string CAN_RETRY = 'canRetry' ;

    /**
     * The seconds left before a link stops being valid.
     */
    public const string EXPIRES_IN_SEC = 'expiresInSec' ;

    /**
     * The name of the person who sent an invitation.
     */
    public const string INVITER_NAME = 'inviterName' ;

    /**
     * The key — or the number — of the sessions a route revoked.
     */
    public const string REVOKED = 'revoked' ;

    /**
     * The number of sessions revoked here that are still open in Zitadel.
     */
    public const string ZITADEL_FAILED = 'zitadelFailed' ;
}
