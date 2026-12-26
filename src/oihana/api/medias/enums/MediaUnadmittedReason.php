<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a property no longer takes a media it holds : its rules, or those of a catalogue, changed after the media was linked.
 * The media stays where it is.
 *
 * But {@see self::CATALOGUE} and {@see self::MIME_TYPE}, each is the name of the rule that refuses it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaUnadmittedReason
{
    use ConstantsTrait ;

    /**
     * Its catalogue is no longer one of the property.
     */
    public const string CATALOGUE = 'catalogue' ;

    /**
     * It comes after the most media the property holds.
     */
    public const string MAX = 'max' ;

    /**
     * Its file is too large.
     */
    public const string MAX_BYTES = 'maxBytes' ;

    /**
     * Its type is no longer taken, by the property or by its catalogue.
     */
    public const string MIME_TYPE = 'mimeType' ;

    /**
     * The image is not high enough.
     */
    public const string MIN_HEIGHT = 'minHeight' ;

    /**
     * The image is not wide enough.
     */
    public const string MIN_WIDTH = 'minWidth' ;
}
