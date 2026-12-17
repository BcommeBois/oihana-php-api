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
 * ```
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
