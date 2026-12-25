<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the caller may do with a catalogue : the keys of its `can` map, as the routes of the catalogues serve it.
 *
 * ```json
 * "can" : { "access" : false , "archive" : false , "restore" : false , "upload" : true , "manage" : true , "publish" : false , "update" : true , "rules" : false , "storage" : false }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCatalogueCan
{
    use ConstantsTrait ;

    /**
     * Whether the caller may read who holds the capabilities of the catalogue : the route `…/access`, and the
     * capability `manage.<key>`.
     */
    public const string ACCESS = 'access' ;

    /**
     * Whether the caller may archive the catalogue : the route `…/archive`, and the capability `manage.<key>`, on a
     * catalogue that is not a system catalogue. Opening it again is {@see self::RESTORE}.
     */
    public const string ARCHIVE = 'archive' ;

    /**
     * Whether the caller may manage its media : the capability `manage.<key>`.
     */
    public const string MANAGE = MediaCapability::MANAGE ;

    /**
     * Whether the caller may publish its media : the capability `publish.<key>`, on a public catalogue.
     */
    public const string PUBLISH = MediaCapability::PUBLISH ;

    /**
     * Whether the caller may open the catalogue again once archived : the route `…/restore`, and the capability
     * `manage.<key>`, on a catalogue that is not a system catalogue. It does not look at whether the catalogue is
     * archived : the field `active` says it.
     */
    public const string RESTORE = 'restore' ;

    /**
     * Whether the caller may change its rules : a change of the catalogue, the capability
     * {@see MediaCapability::RULES_UPDATE}, on a catalogue that is not protected.
     */
    public const string RULES = 'rules' ;

    /**
     * Whether the caller changes the security of the catalogue, whether it is protected or not.
     */
    public const string SECURITY = 'security' ;

    /**
     * Whether the caller may change its storage : a change of the catalogue, the capability
     * {@see MediaCapability::STORAGE_UPDATE}, on a catalogue that is not protected.
     */
    public const string STORAGE = 'storage' ;

    /**
     * Whether the caller may change the catalogue : the route `PATCH` of the catalogues, and the capability
     * `manage.<key>`.
     */
    public const string UPDATE = 'update' ;

    /**
     * Whether the caller may send files to it : the capability `upload.<key>`, on an active catalogue — and `publish.<key>`
     * too, on a catalogue that publishes its files as soon as they enter (`autoPublish`).
     */
    public const string UPLOAD = MediaCapability::UPLOAD ;
}
