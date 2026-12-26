<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of a link between a media and a resource — an edge from the resource to the media.
 *
 * ```json
 * {
 *     "_from"          : "shops/12" ,
 *     "_to"            : "medias/1048576" ,
 *     "additionalType" : "shops" ,
 *     "property"       : "photos" ,
 *     "position"       : 2 ,
 *     "origin"         : "manual" ,
 *     "own"            : false ,
 *     "author"         : "u42"
 * }
 * ```
 *
 * `additionalType` is the key of the type of resource ; `author`, the account that set a link by hand.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaLinkField
{
    use ConstantsTrait ;

    /**
     * The media of a link, as a reader reads it, in the list of the links of a resource.
     */
    public const string MEDIA = 'media' ;

    /**
     * Who set the link, one of {@see MediaOrigin}, or the name of a source.
     */
    public const string ORIGIN = 'origin' ;

    /**
     * Whether the file was sent for the resource, true, or chosen among those of the media library, false. Only a file sent
     * for its resource may leave the media library with it ({@see MediaPropertyField::ON_REMOVE}).
     */
    public const string OWN = 'own' ;

    /**
     * The place of the media in its property, from 0.
     */
    public const string POSITION = 'position' ;

    /**
     * The name of the property of the resource the media is linked to.
     */
    public const string PROPERTY = 'property' ;

    /**
     * Why the property no longer takes the media, one of {@see MediaUnadmittedReason} each : worked out when the link is
     * read, never stored.
     */
    public const string REASONS = 'reasons' ;
}
