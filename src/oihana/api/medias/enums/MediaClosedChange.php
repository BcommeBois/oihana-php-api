<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What is done to a closed folder, as those who manage it are told
 * ({@see \oihana\api\medias\MediaClosedNotifier}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaClosedChange
{
    use ConstantsTrait ;

    /**
     * The folder is shared with one more user.
     */
    public const string ADDED = 'added' ;

    /**
     * The rights or the end of the share of a user change.
     */
    public const string CHANGED = 'changed' ;

    /**
     * A share link takes files into the folder from someone without an account.
     */
    public const string DEPOSIT_ADDED = 'depositAdded' ;

    /**
     * A share link that takes files into the folder is removed.
     */
    public const string DEPOSIT_REMOVED = 'depositRemoved' ;

    /**
     * A share link the closing of the folder had paused takes files into it again.
     */
    public const string DEPOSIT_RESUMED = 'depositResumed' ;

    /**
     * What the folder holds goes to the trash.
     */
    public const string EMPTIED = 'emptied' ;

    /**
     * A share link opens the folder to someone without an account.
     */
    public const string LINK_ADDED = 'linkAdded' ;

    /**
     * A share link to the folder is removed.
     */
    public const string LINK_REMOVED = 'linkRemoved' ;

    /**
     * A share link the closing of the folder had paused opens it again.
     */
    public const string LINK_RESUMED = 'linkResumed' ;

    /**
     * The folder is no longer shared with a user.
     */
    public const string REMOVED = 'removed' ;
}
