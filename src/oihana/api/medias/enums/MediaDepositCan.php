<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the caller may do with a file sent by a share link that is not in its folder : the keys of its `can` map.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaDepositCan
{
    use ConstantsTrait ;

    /**
     * Whether the caller may let it into its folder : it is held ({@see MediaDepositStatus::HELD}). A service (M2M) never does.
     */
    public const string ADMIT = 'admit' ;

    /**
     * Whether the caller may remove it : it is not being examined. A service (M2M) never does.
     */
    public const string DELETE = 'delete' ;
}
