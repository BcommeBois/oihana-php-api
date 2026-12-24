<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

use xyz\oihana\schema\constants\traits\medias\MediaDepositTrait ;

/**
 * The fields of a file sent by a share link, those that {@see \org\schema\constants\Schema} does not name.
 *
 * Their names come from the class that declares them, {@see \xyz\oihana\schema\medias\MediaDeposit} : each is written once.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaDepositField
{
    use ConstantsTrait ,
        MediaDepositTrait ;
}
