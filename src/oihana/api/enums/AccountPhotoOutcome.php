<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What became of the photo a user has in Zitadel, once it was read again ({@see \oihana\api\auth\AccountPhotos::refreshAll()}).
 *
 * @package oihana\api\enums
 * @author  Marc Alcaraz
 */
class AccountPhotoOutcome
{
    use ConstantsTrait ;

    /**
     * The user has a photo the API did not know.
     */
    public const string ADDED = 'added' ;

    /**
     * The user has another photo.
     */
    public const string CHANGED = 'changed' ;

    /**
     * Nothing changed, with or without a photo.
     */
    public const string KEPT = 'kept' ;

    /**
     * The user has no account in Zitadel.
     */
    public const string NO_ACCOUNT = 'noAccount' ;

    /**
     * The user has no photo any more.
     */
    public const string REMOVED = 'removed' ;

    /**
     * Zitadel did not answer, or no longer has this account : the photo stays as it was.
     */
    public const string UNREAD = 'unread' ;
}
