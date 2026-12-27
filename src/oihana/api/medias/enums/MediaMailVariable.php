<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The names of the variables the e-mails of the media library give to their template.
 *
 * The media library does not own the templates : the application provides them. A template cannot read a PHP constant, so
 * these names are the contract between the two sides — renaming one here asks for the same change in every template that
 * reads it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaMailVariable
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
     * The code the recipient types to open what is shared with him.
     */
    public const string CODE = 'code' ;

    /**
     * Whether the link takes files instead of showing some.
     */
    public const string DEPOSIT = 'deposit' ;

    /**
     * The e-mail address of the recipient.
     */
    public const string EMAIL = 'email' ;

    /**
     * The number of minutes a code stays valid.
     */
    public const string EXPIRATION_MINUTES = 'expirationMinutes' ;

    /**
     * The day a share ends, formatted for the reader ; empty when it has none.
     */
    public const string EXPIRES_ON = 'expiresOn' ;

    /**
     * The first name of the recipient.
     */
    public const string FIRST_NAME = 'firstName' ;

    /**
     * The last name of the recipient.
     */
    public const string LAST_NAME = 'lastName' ;

    /**
     * The words the sender adds to an e-mail ; empty when there are none.
     */
    public const string MESSAGE = 'message' ;

    /**
     * What is shared, named for the reader : « le dossier », « le fichier »…
     */
    public const string OBJECT_LABEL = 'objectLabel' ;

    /**
     * The name of the folder or of the file shared.
     */
    public const string OBJECT_NAME = 'objectName' ;

    /**
     * The link that opens what is shared.
     */
    public const string OPEN_URL = 'openUrl' ;

    /**
     * Why the recipient gets the e-mail, in full sentences ; empty when there is nothing to say.
     */
    public const string REASON = 'reason' ;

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
}
