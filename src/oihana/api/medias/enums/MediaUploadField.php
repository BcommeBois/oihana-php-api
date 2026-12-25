<?php

namespace oihana\api\medias\enums ;

use oihana\api\medias\MediaFacts ;

use org\schema\constants\Schema ;

/**
 * The fields of the form that sends a media (`multipart/form-data`).
 *
 * ```
 * file        the file, one only
 * embedUrl    in place of the file, the address of a video or of a sound of another site
 * catalogue   the key of the catalogue it enters
 * name, alternateName, description, caption, keywords, inLanguage   the properties of the record, all optional
 * duration, width, height, peaks, numberOfPages   what the sender tells of the file, all optional ({@see MediaFacts})
 * thumbnail   the picture that shows the file, when it is not an image : the first page of a PDF, optional
 * photoData[<data>]   keep or drop one data the photo tells of itself (photoData[location]=keep), optional
 * ```
 *
 * A choice of `photoData` never keeps more than the catalogue allows ({@see MediaPhotoRule}).
 *
 * A field of {@see self::FACT_FIELDS} that tells nothing of the type of the file is left aside : the size of an image is
 * measured, never told.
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
     * The address of a media of another site, in place of the file ({@see \oihana\api\medias\embeds\MediaEmbedRecorder}).
     */
    public const string EMBED_URL = Schema::EMBED_URL ;

    /**
     * What the sender may tell of the file, that the media library does not measure ({@see MediaFacts}).
     */
    public const array FACT_FIELDS =
    [
        Schema::DURATION        ,
        Schema::HEIGHT          ,
        Schema::NUMBER_OF_PAGES ,
        MediaProp::PEAKS        ,
        Schema::WIDTH           ,
    ] ;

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

    /**
     * The picture that shows a file that is not an image ({@see \oihana\api\medias\MediaThumbnailer}) ; left aside for an
     * image, which shows itself.
     */
    public const string THUMBNAIL = 'thumbnail' ;
}
