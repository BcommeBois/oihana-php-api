<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What a share of the media library gives. To a user or a role, from the least to the most : {@see VIEW},
 * {@see CONTRIBUTE}, {@see MANAGE}. By a share link : {@see VIEW} or {@see DEPOSIT}.
 *
 * {@see self::RANKS} orders those of a user : a caller never gives a role above his own. {@see DEPOSIT} has no rank, so
 * no user receives it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareRole
{
    use ConstantsTrait ;

    /**
     * See, and send files ; change those he sent — every file with `allFiles`.
     */
    public const string CONTRIBUTE = 'contribute' ;

    /**
     * Send files into the folder, and see nothing of it : by a personal share link only
     * ({@see \oihana\api\medias\MediaShareLinks}).
     */
    public const string DEPOSIT = 'deposit' ;

    /**
     * Everything the catalogue lets a manager do, on the object only.
     */
    public const string MANAGE = 'manage' ;

    /**
     * See and download.
     */
    public const string VIEW = 'view' ;

    /**
     * The rank of each role a user receives : the higher, the more it gives.
     *
     * @var array<string, int>
     */
    public const array RANKS =
    [
        self::VIEW       => 1 ,
        self::CONTRIBUTE => 2 ,
        self::MANAGE     => 3 ,
    ] ;
}
