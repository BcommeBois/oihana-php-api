<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

use org\schema\constants\Schema ;

/**
 * What the archive of a catalogue tells of what it holds ({@see \oihana\api\medias\MediaExporter}) : its description,
 * {@see self::FILE}, beside the directory of the files, {@see self::FILES}.
 *
 * ```json
 * {
 *     "version"   : 1 ,
 *     "catalogue" : "posters" ,
 *     "folders"   : [ { "path" : [ "Shows" ] } , { "path" : [ "Shows" , "Summer" ] , "description" : "Outside" } ] ,
 *     "medias"    :
 *     [
 *         {
 *             "name"           : "The storm" ,
 *             "folder"         : [ "Shows" , "Summer" ] ,
 *             "encodingFormat" : "image/webp" ,
 *             "sha256"         : "3f9a…" ,
 *             "published"      : true ,
 *             "usages"         : [ { "resource" : "shows" , "property" : "poster" , "identifier" : "S-204" , "position" : 1 } ]
 *         }
 *     ]
 * }
 * ```
 *
 * The other fields of a media keep the names they have in its record.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaManifest
{
    use ConstantsTrait ;

    /**
     * The key of the catalogue the media come from.
     */
    public const string CATALOGUE = 'catalogue' ;

    /**
     * The name of the description, in the archive.
     */
    public const string FILE = 'manifest.json' ;

    /**
     * The directory of the files, in the archive : each one is named by its hash.
     */
    public const string FILES = 'files' ;

    /**
     * The folder of a media : the names that lead to it from the root ; not told at the root.
     */
    public const string FOLDER = 'folder' ;

    /**
     * The folders, a parent always before what it holds.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * The value that names the resource of a use, whatever the instance ({@see \oihana\api\medias\MediaResource::IDENTIFIER}).
     */
    public const string IDENTIFIER = Schema::IDENTIFIER ;

    /**
     * The media.
     */
    public const string MEDIAS = 'medias' ;

    /**
     * The path of a folder : the names that lead to it from the root, its own the last.
     */
    public const string PATH = 'path' ;

    /**
     * The place of a use, in the property of its resource.
     */
    public const string POSITION = MediaLinkField::POSITION ;

    /**
     * The property of a use.
     */
    public const string PROPERTY = MediaLinkField::PROPERTY ;

    /**
     * Whether a media is published : told when it is.
     */
    public const string PUBLISHED = 'published' ;

    /**
     * The key of the type of the resource of a use.
     */
    public const string RESOURCE = MediaUsageField::RESOURCE ;

    /**
     * Where a media is used : told when a resource uses it.
     */
    public const string USAGES = 'usages' ;

    /**
     * The version of the description.
     */
    public const string VERSION = 'version' ;
}
