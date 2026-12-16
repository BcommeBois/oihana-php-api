<?php

namespace oihana\api\enums\traits;

/**
 * Configuration constants for outgoing emails: branding (`[emails]`) and the
 * email-change flow (`[email_change]`).
 *
 * Composed into {@see ConfigTrait}; consumers reach these through the enum
 * that uses ConfigTrait (e.g. `Config::SUPPORT_EMAIL`).
 *
 * @package oihana\api\enums\traits
 * @author  Marc Alcaraz
 */
trait EmailsTrait
{
    // ------- Emails (templates & branding)

    public const string EMAILS         = 'emails'        ;
    public const string TEMPLATES_PATH = 'templatesPath' ;
    public const string LOGO_URL       = 'logoUrl'       ;
    public const string COMPANY_NAME   = 'companyName'   ;
    public const string LOGIN_URL      = 'loginUrl'      ;
    public const string SUPPORT_EMAIL  = 'supportEmail'  ;

    // ------- Email change flow (POST /me/email + POST /users/{id}/email)

    public const string EMAIL_CHANGE   = 'email_change'  ;
    public const string EXPIRATION     = 'expiration'    ;
    public const string VERIFY_URL     = 'verifyUrl'     ;
}
