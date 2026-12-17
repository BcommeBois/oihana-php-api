<?php

namespace oihana\api\controllers\auth\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The outcomes the log lines of {@see PasswordLogField} write under `outcome`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\controllers\auth\enums
 */
class PasswordLogOutcome
{
    use ConstantsTrait ;

    /**
     * The webhook already handled this event.
     */
    public const string DUPLICATE = 'duplicate' ;

    /**
     * The call failed on an unexpected error.
     */
    public const string ERROR = 'error' ;

    /**
     * The webhook could not read its payload.
     */
    public const string MALFORMED_PAYLOAD = 'malformed_payload' ;

    /**
     * The public reset received no e-mail address.
     */
    public const string MISSING_EMAIL = 'missing_email' ;

    /**
     * No user holds the e-mail address of the public reset.
     */
    public const string NOT_FOUND = 'not_found' ;

    /**
     * The call did what it was asked.
     */
    public const string OK = 'ok' ;

    /**
     * The prefix of a refused signature, followed by the verdict of the verifier.
     */
    public const string SIGNATURE_PREFIX = 'signature_' ;

    /**
     * The user of the public reset has not activated the account yet.
     */
    public const string USER_NOT_ACTIVATED = 'user_not_activated' ;

    /**
     * The webhook found no user for its event.
     */
    public const string USER_NOT_FOUND = 'user_not_found' ;

    /**
     * Zitadel handed out no verification code.
     */
    public const string ZITADEL_REFUSED = 'zitadel_refused' ;
}
