<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The resource a link names, as `GET /medias/{id}/usages` adds it to the link ({@see MediaLinkField}) :
 *
 * ```json
 * { "_from" : "shops/12" , … , "resource" : { "additionalType" : "shops" , "id" : "12" , "name" : "Harbour shop" } }
 * ```
 *
 * `name` is read only by a caller who may read the resource ; null for any other, and for a resource gone.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaUsageField
{
    use ConstantsTrait ;

    /**
     * The key of the resource.
     */
    public const string ID = 'id' ;

    /**
     * Its name, or null.
     */
    public const string NAME = 'name' ;

    /**
     * The resource, added to a link.
     */
    public const string RESOURCE = 'resource' ;

    /**
     * The type of the resource, added to a link : its label and its path.
     */
    public const string RESOURCE_TYPE = 'resourceType' ;
}
