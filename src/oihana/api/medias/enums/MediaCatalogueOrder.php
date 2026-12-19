<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of the order of the catalogues : the body that orders them, and the keys a refused order names
 * ({@see \oihana\api\medias\exceptions\MediaCatalogueOrderRefusedException}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCatalogueOrder
{
    use ConstantsTrait ;

    /**
     * The keys sent that name an archived catalogue : it is not ordered.
     */
    public const string ARCHIVED = 'archived' ;

    /**
     * The keys of the catalogues, in their new order : the field of the body.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The keys sent more than once.
     */
    public const string DUPLICATES = 'duplicates' ;

    /**
     * The keys of the active catalogues the order leaves out.
     */
    public const string MISSING = 'missing' ;

    /**
     * The keys sent that name no catalogue.
     */
    public const string UNKNOWN = 'unknown' ;
}
