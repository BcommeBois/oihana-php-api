<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the recipient of a share of the media library may do, from the least to the most.
 *
 * {@see self::RANKS} orders them : a caller never gives a role above his own.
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
     * Everything the catalogue lets a manager do, on the object only.
     */
    public const string MANAGE = 'manage' ;

    /**
     * See and download.
     */
    public const string VIEW = 'view' ;

    /**
     * The rank of each role : the higher, the more it gives.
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
