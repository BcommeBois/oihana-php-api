<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\enums\Char ;

/**
 * Returns the capability that reads the media of a catalogue.
 *
 * The capability is checked as `PARAM:<capability>` on the object of the media controller, so a seed grants the
 * catalogue `posters` with :
 *
 * ```toml
 * [[permissions]]
 * subject = "medias:catalogue.posters"
 * object  = "/medias"
 * action  = "PARAM:catalogue.posters"
 * ```
 *
 * ```php
 * echo mediaCatalogueCapability( 'posters' ) ; // catalogue.posters
 * ```
 *
 * @param string $key The key of the catalogue.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaCatalogueCapability( string $key ) :string
{
    return MediaProp::CATALOGUE . Char::DOT . $key ;
}
