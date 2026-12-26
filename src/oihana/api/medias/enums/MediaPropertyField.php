<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of a property of a type of resource that holds media ({@see \oihana\api\medias\MediaProperty}).
 *
 * ```json
 * {
 *     "resource"   : "products" ,
 *     "name"       : "photos" ,
 *     "max"        : 20 ,
 *     "catalogues" : [ "products" ] ,
 *     "mimeTypes"  : [ "image/jpeg" , "image/webp" ] ,
 *     "maxBytes"   : 5242880 ,
 *     "minWidth"   : 800 ,
 *     "photoData"  : { "location" : "drop" } ,
 *     "active"     : true ,
 *     "required"   : false ,
 *     "onRemove"   : "keep" ,
 *     "system"     : false ,
 *     "declared"   : true ,
 *     "issues"     : [] ,
 *     "mediaCount" : 12 ,
 *     "trashCount" : 0 ,
 *     "unadmittedCount"   : 2 ,
 *     "unadmittedReasons" : { "maxBytes" : 2 }
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaPropertyField
{
    use ConstantsTrait ;

    /**
     * Whether the property still takes new media ; `false` keeps those it holds.
     */
    public const string ACTIVE = 'active' ;

    /**
     * The label of the property : a text, or a text by language.
     */
    public const string ALTERNATE_NAME = 'alternateName' ;

    /**
     * The catalogues its media come from ; the first takes a file sent through the property.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * Whether the resources of the type show the property ({@see \oihana\api\medias\MediaResource::shows()}), null when the type
     * does not tell : worked out when the property is read, never stored.
     */
    public const string DECLARED = 'declared' ;

    /**
     * What the property is for : a text, or a text by language.
     */
    public const string DESCRIPTION = 'description' ;

    /**
     * What goes wrong with the property, one of {@see MediaPropertyIssue} each : worked out from its catalogues and
     * its type when it is read, never stored, never written.
     */
    public const string ISSUES = 'issues' ;

    /**
     * The most media the property holds : 1, one media ; more, an ordered list.
     */
    public const string MAX = 'max' ;

    /**
     * The largest file the property takes, in bytes ; no more than the largest of its catalogues.
     */
    public const string MAX_BYTES = 'maxBytes' ;

    /**
     * The number of media the property holds, out of the trash : counted when it is read, never stored.
     */
    public const string MEDIA_COUNT = 'mediaCount' ;

    /**
     * The types of file the property takes, each one a catalogue of the property takes.
     */
    public const string MIME_TYPES = 'mimeTypes' ;

    /**
     * The smallest height of an image the property takes, in pixels. A SVG passes it.
     */
    public const string MIN_HEIGHT = 'minHeight' ;

    /**
     * The smallest width of an image the property takes, in pixels. A SVG passes it.
     */
    public const string MIN_WIDTH = 'minWidth' ;

    /**
     * The name of the property, its identity with the type : it never changes.
     */
    public const string NAME = 'name' ;

    /**
     * What becomes of a media the property lets go, one of {@see MediaOnRemove} : it stays in the media library by default.
     */
    public const string ON_REMOVE = 'onRemove' ;

    /**
     * What the property keeps of the data of a photo sent through it : a rule of {@see MediaPhotoRule} by data of
     * {@see MediaPhotoData}, the stricter of its rule and the one of the catalogue applying.
     */
    public const string PHOTO_DATA = 'photoData' ;

    /**
     * Whether the property needs its media : one it holds neither goes to the trash nor stops being shown, even when the
     * caller confirms it, and its last one is replaced, never taken out ({@see MediaRejection::REQUIRED_PROPERTY}). False by
     * default.
     */
    public const string REQUIRED = 'required' ;

    /**
     * The type of resource of the property, its identity with the name : it never changes.
     */
    public const string RESOURCE = 'resource' ;

    /**
     * Whether the application needs the property : no route removes it, nor stops it from taking new media
     * ({@see MediaPropertyRefusal::SYSTEM}). Its limits still change. False by default ; only an import or the command of the properties
     * sets it.
     */
    public const string SYSTEM = 'system' ;

    /**
     * The number of media in the trash the property still holds : counted when it is read, never stored.
     */
    public const string TRASH_COUNT = 'trashCount' ;

    /**
     * The number of media the property holds and no longer takes, out of the trash : counted when it is read, never stored.
     */
    public const string UNADMITTED_COUNT = 'unadmittedCount' ;

    /**
     * How many media the property no longer takes, by reason ({@see MediaUnadmittedReason}) : counted when it is read, never
     * stored.
     */
    public const string UNADMITTED_REASONS = 'unadmittedReasons' ;
}
