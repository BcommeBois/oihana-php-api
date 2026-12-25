<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What closing a folder would do : the keys of its `closing` map, as `GET /medias/folders/{id}?closing=true` serves it
 * to who may close it.
 *
 * ```json
 * "closing" : { "links" : 1 , "medias" : 12 , "others" : 3 , "published" : 1 , "shares" : 2 , "used" : 4 }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaClosing
{
    use ConstantsTrait ;

    /**
     * How many share links would be paused : those of the folder, and those of what it holds.
     */
    public const string LINKS = 'links' ;

    /**
     * How many media would be hidden from those the folder is not shared with : those it holds, at any depth, out of the
     * trash and of the closed folders already under it.
     */
    public const string MEDIAS = 'medias' ;

    /**
     * How many of them the caller does not own : their owners lose them too.
     */
    public const string OTHERS = 'others' ;

    /**
     * How many of them are published : no longer read without a token while the folder is closed.
     */
    public const string PUBLISHED = 'published' ;

    /**
     * How many shares would be paused : those of what it holds, and those made on it to a role.
     */
    public const string SHARES = 'shares' ;

    /**
     * How many of its media a resource uses : it would no longer show them.
     */
    public const string USED = 'used' ;
}
