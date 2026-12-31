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
     * The link that opens the account of the person the e-mail is about ; empty when there is none.
     */
    public const string ACCOUNT_URL = 'accountUrl' ;

    /**
     * The date the e-mail address was changed, formatted for the reader.
     */
    public const string CHANGED_AT = 'changedAt' ;

    /**
     * The name of the company that sends the e-mail.
     */
    public const string COMPANY_NAME = 'companyName' ;

    /**
     * The link that accepts an invitation.
     */
    public const string CONFIRM_URL = 'confirmUrl' ;

    /**
     * What the application told of the moment a message was written, by the names of
     * {@see \oihana\api\enums\ContactContext} ; each one empty when it was not told.
     */
    public const string CONTEXT = 'context' ;

    /**
     * The date a text waits for an answer until, formatted for the reader ; empty when there is none.
     */
    public const string DEADLINE = 'deadline' ;

    /**
     * The texts that wait for the recipient, each with its `title`, its `summary` and its `deadline`.
     */
    public const string DOCUMENTS = 'documents' ;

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
     * The date a link stops being valid, formatted for the reader.
     */
    public const string EXPIRES_AT = 'expiresAt' ;

    /**
     * The first name of the recipient.
     */
    public const string FIRST_NAME = 'firstName' ;

    /**
     * The name of the person who sent an invitation.
     */
    public const string INVITER_NAME = 'inviterName' ;

    /**
     * What a message is about : one of {@see \oihana\api\enums\ContactKind}.
     */
    public const string KIND = 'kind' ;

    /**
     * The language the person who writes reads the application in ; empty when it is not told.
     */
    public const string LANG = 'lang' ;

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
     * What a person writes to the reader. A text, not HTML : a template escapes it, and keeps its line breaks.
     */
    public const string MESSAGE = 'message' ;

    /**
     * The new e-mail address.
     */
    public const string NEW_EMAIL = 'newEmail' ;

    /**
     * The e-mail address being replaced.
     */
    public const string OLD_EMAIL = 'oldEmail' ;

    /**
     * The link that opens the application.
     */
    public const string OPEN_URL = 'openUrl' ;

    /**
     * Whether an image is joined to the e-mail.
     */
    public const string PICTURE = 'picture' ;

    /**
     * The date a change was requested, formatted for the reader.
     */
    public const string REQUESTED_AT = 'requestedAt' ;

    /**
     * The link that resets a password.
     */
    public const string RESET_URL = 'resetUrl' ;

    /**
     * The e-mail address of the person who writes ; empty when the account has none.
     */
    public const string SENDER_EMAIL = 'senderEmail' ;

    /**
     * The name of the person who writes.
     */
    public const string SENDER_NAME = 'senderName' ;

    /**
     * The subject of the e-mail, without the name of the company nor of the environment.
     */
    public const string SUBJECT = 'subject' ;

    /**
     * What changed in a text since the last time the recipient answered ; empty when there is nothing to tell.
     */
    public const string SUMMARY = 'summary' ;

    /**
     * The e-mail address the recipient writes to for help.
     */
    public const string SUPPORT_EMAIL = 'supportEmail' ;

    /**
     * The title of a text.
     */
    public const string TITLE = 'title' ;

    /**
     * The link that confirms a new e-mail address.
     */
    public const string VERIFY_LINK = 'verifyLink' ;
}
