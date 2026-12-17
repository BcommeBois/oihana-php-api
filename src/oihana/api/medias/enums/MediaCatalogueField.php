<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields a catalogue shows to its reader, besides its rules ({@see MediaConfig}) : `GET /medias/catalogues`.
 *
 * ```json
 * { "key" : "posters" , "name" : "Posters" , … , "can" : { "upload" : true , "manage" : false , "publish" : false } , "total" : 128 }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCatalogueField
{
    use ConstantsTrait ;

    /**
     * What the reader may do in the catalogue : {@see MediaCapability::UPLOAD}, {@see MediaCapability::MANAGE},
     * {@see MediaCapability::PUBLISH} — false in a catalogue that is not public —, each true or false.
     */
    public const string CAN = 'can' ;

    /**
     * The number of its media out of the trash.
     */
    public const string TOTAL = 'total' ;
}
