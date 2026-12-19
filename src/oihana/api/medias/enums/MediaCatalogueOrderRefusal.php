<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why an order of the catalogues is refused : the reason a
 * {@see \oihana\api\medias\exceptions\MediaCatalogueOrderRefusedException} carries.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCatalogueOrderRefusal
{
    use ConstantsTrait ;

    /**
     * The keys sent are not exactly those of the active catalogues : one names no catalogue, or an archived one, or an
     * active catalogue is left out. A route answers `409`.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The order cannot be read : not a list, an empty one, a key that is not one, a key sent twice. A route answers
     * `422`.
     */
    public const string INVALID = 'invalid' ;

    /**
     * The caller does not manage every active catalogue. A route answers `403`.
     */
    public const string MANAGE = 'manage' ;
}
