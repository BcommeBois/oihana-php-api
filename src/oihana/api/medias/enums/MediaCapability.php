<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The prefixes of the capabilities of the media library, checked as `PARAM:<prefix>.<catalogue>` on the object of
 * the media controller.
 *
 * The reading of a catalogue keeps its own prefix, {@see MediaProp::CATALOGUE}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCapability
{
    use ConstantsTrait ;

    /**
     * Sends a file into a catalogue.
     */
    public const string UPLOAD = 'upload' ;
}
