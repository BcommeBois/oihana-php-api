<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What an administrator does to a closed folder he does not read, as those who manage it are told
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
     * What the folder holds goes to the trash.
     */
    public const string EMPTIED = 'emptied' ;

    /**
     * The folder is no longer shared with a user.
     */
    public const string REMOVED = 'removed' ;
}
