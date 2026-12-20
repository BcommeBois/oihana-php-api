<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Who receives a share of the media library : one user, or every user of a role.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareRecipient
{
    use ConstantsTrait ;

    /**
     * Every user of a role.
     */
    public const string ROLE = 'role' ;

    /**
     * One user.
     */
    public const string USER = 'user' ;
}
