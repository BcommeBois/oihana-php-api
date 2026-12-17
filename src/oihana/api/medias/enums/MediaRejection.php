<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why the entry of a file, or the reading of a copy, is refused : the reason a
 * {@see \oihana\api\medias\exceptions\MediaRejectedException} carries.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaRejection
{
    use ConstantsTrait ;

    /**
     * The files of the catalogue would take more room than it has (`maxTotalBytes`).
     */
    public const string CATALOGUE_FULL = 'catalogueFull' ;

    /**
     * The catalogue refuses a file it already holds.
     */
    public const string DUPLICATE = 'duplicate' ;

    /**
     * The file holds nothing.
     */
    public const string EMPTY = 'empty' ;

    /**
     * The storage would have less room left than the media library keeps free (`minFreeBytes`).
     */
    public const string STORAGE_FULL = 'storageFull' ;

    /**
     * The file weighs more than the catalogue takes.
     */
    public const string TOO_LARGE = 'tooLarge' ;

    /**
     * The image has more pixels than the catalogue takes.
     */
    public const string TOO_MANY_PIXELS = 'tooManyPixels' ;

    /**
     * The type read in the content of the file is not one the catalogue takes.
     */
    public const string TYPE_NOT_ALLOWED = 'typeNotAllowed' ;

    /**
     * No catalogue is declared under the key given.
     */
    public const string UNKNOWN_CATALOGUE = 'unknownCatalogue' ;

    /**
     * The size asked for is not one of the catalogue, or the media has no copies — a catalogue without copies, a file
     * that is not an image the API can open.
     */
    public const string UNKNOWN_SIZE = 'unknownSize' ;

    /**
     * The content says an image, but its dimensions cannot be read.
     */
    public const string UNREADABLE_IMAGE = 'unreadableImage' ;
}
