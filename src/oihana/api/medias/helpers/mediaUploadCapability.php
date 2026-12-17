<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaCapability ;
use oihana\enums\Char ;

/**
 * Returns the capability that sends a file into a catalogue.
 *
 * The capability is checked as `PARAM:<capability>` on the object of the media controller, beside the permission of
 * the route : a caller may read a catalogue without being able to send into it. A seed grants the catalogue
 * `posters` with :
 *
 * ```toml
 * [[permissions]]
 * subject = "medias:upload.posters"
 * object  = "/medias"
 * action  = "PARAM:upload.posters"
 * ```
 *
 * ```php
 * echo mediaUploadCapability( 'posters' ) ; // upload.posters
 * ```
 *
 * @param string $key The key of the catalogue.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaUploadCapability( string $key ) :string
{
    return MediaCapability::UPLOAD . Char::DOT . $key ;
}
