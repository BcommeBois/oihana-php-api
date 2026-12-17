<?php

namespace oihana\api\medias\enums ;

use org\schema\constants\Schema ;

/**
 * The fields of the form that sends a media (`multipart/form-data`).
 *
 * ```
 * file        the file, one only
 * catalogue   the key of the catalogue it enters
 * name, alternateName, description, caption, keywords, inLanguage   the properties of the record, all optional
 * photoData[<data>]   keep or drop one data the photo tells of itself (photoData[location]=keep), optional
 * ```
 *
 * A choice of `photoData` never keeps more than the catalogue allows ({@see MediaPhotoRule}).
 *
 * Any other field refuses the sending : the record writes what it measures itself, and the rights of use wait for
 * the edition of a record, where they are guarded field by field.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
final class MediaUploadField
{
    /**
     * The key of the catalogue the file enters.
     */
    public const string CATALOGUE = 'catalogue' ;

    /**
     * The file.
     */
    public const string FILE = 'file' ;

    /**
     * The choices of the sending on the data of the photo : `photoData[<data>]` = `keep` or `drop`.
     */
    public const string PHOTO_DATA = 'photoData' ;

    /**
     * The properties of the record the form may give.
     */
    public const array RECORD_FIELDS =
    [
        Schema::ALTERNATE_NAME ,
        Schema::CAPTION        ,
        Schema::DESCRIPTION    ,
        Schema::IN_LANGUAGE    ,
        Schema::KEYWORDS       ,
        Schema::NAME           ,
    ] ;
}
