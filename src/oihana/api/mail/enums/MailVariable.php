<?php

namespace oihana\api\mail\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The names of the variables an e-mail template reads.
 *
 * The API renders its e-mails from compiled templates it does not own : the
 * application provides them (`[emails].templatesPath`). A template cannot read a
 * PHP constant, so these names are the contract between the two sides —
 * renaming one here asks for the same change in every template that reads it.
 *
 * Some values match the configuration keys of
 * {@see \oihana\api\enums\traits\EmailsTrait} (`logoUrl`, `companyName`…) :
 * same spelling, other meaning — the configuration is read once, the variable
 * is what a template prints.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\mail\enums
 */
class MailVariable
{
    use ConstantsTrait ;

    /**
     * What a share lets someone do, in full sentences ; empty when there is nothing to say.
     */
    public const string ACCESS = 'access' ;

    /**
     * The name of who did what the e-mail tells.
     */
    public const string ACTOR_NAME = 'actorName' ;

    /**
     * What was done, in one sentence for the reader.
     */
    public const string CHANGE = 'change' ;

    /**
     * The date the e-mail address was changed, formatted for the reader.
     */
    public const string CHANGED_AT = 'changedAt' ;

    /**
     * The code the recipient types to open what is shared with him.
     */
    public const string CODE = 'code' ;

    /**
     * The name of the company that sends the e-mail.
     */
    public const string COMPANY_NAME = 'companyName' ;

    /**
     * The link that accepts an invitation.
     */
    public const string CONFIRM_URL = 'confirmUrl' ;

    /**
     * Whether the link takes files instead of showing some.
     */
    public const string DEPOSIT = 'deposit' ;

    /**
     * The e-mail address of the recipient.
     */
    public const string EMAIL = 'email' ;

    /**
     * The date of the event that triggered the e-mail, formatted for the reader.
     */
    public const string EVENT_TIME = 'eventTime' ;

    /**
     * The number of hours a link stays valid.
     */
    public const string EXPIRATION_HOURS = 'expirationHours' ;

    /**
     * The number of minutes a code stays valid.
     */
    public const string EXPIRATION_MINUTES = 'expirationMinutes' ;

    /**
     * The date a link stops being valid, formatted for the reader.
     */
    public const string EXPIRES_AT = 'expiresAt' ;

    /**
     * The day a share ends, formatted for the reader ; empty when it has none.
     */
    public const string EXPIRES_ON = 'expiresOn' ;

    /**
     * The first name of the recipient.
     */
    public const string FIRST_NAME = 'firstName' ;

    /**
     * The name of the person who sent an invitation.
     */
    public const string INVITER_NAME = 'inviterName' ;

    /**
     * The last name of the recipient.
     */
    public const string LAST_NAME = 'lastName' ;

    /**
     * The link to the sign-in page.
     */
    public const string LOGIN_URL = 'loginUrl' ;

    /**
     * The address of the logo printed in the header of the e-mail.
     */
    public const string LOGO_URL = 'logoUrl' ;

    /**
     * The words the sender adds to an e-mail ; empty when there are none.
     */
    public const string MESSAGE = 'message' ;

    /**
     * The new e-mail address.
     */
    public const string NEW_EMAIL = 'newEmail' ;

    /**
     * What is shared, named for the reader : « le dossier », « le fichier »…
     */
    public const string OBJECT_LABEL = 'objectLabel' ;

    /**
     * The name of the folder or of the file shared.
     */
    public const string OBJECT_NAME = 'objectName' ;

    /**
     * The e-mail address being replaced.
     */
    public const string OLD_EMAIL = 'oldEmail' ;

    /**
     * The link that opens what is shared.
     */
    public const string OPEN_URL = 'openUrl' ;

    /**
     * Why the recipient gets the e-mail, in full sentences ; empty when there is nothing to say.
     */
    public const string REASON = 'reason' ;

    /**
     * The date a change was requested, formatted for the reader.
     */
    public const string REQUESTED_AT = 'requestedAt' ;

    /**
     * The link that resets a password.
     */
    public const string RESET_URL = 'resetUrl' ;

    /**
     * What the recipient of a share may do, named for the reader : « Voir », « Contribuer »…
     */
    public const string ROLE_LABEL = 'roleLabel' ;

    /**
     * The name of the person who shares.
     */
    public const string SHARER_NAME = 'sharerName' ;

    /**
     * The subject of the e-mail, for a template that repeats it.
     */
    public const string SUBJECT = 'subject' ;

    /**
     * The e-mail address the recipient writes to for help.
     */
    public const string SUPPORT_EMAIL = 'supportEmail' ;

    /**
     * The link that confirms a new e-mail address.
     */
    public const string VERIFY_LINK = 'verifyLink' ;
}
