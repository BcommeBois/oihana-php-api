<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaCapability ;
use oihana\enums\Char ;

/**
 * Returns the capability that manages the media of a catalogue : change a record, put it in the trash, restore it,
 * purge it.
 *
 * The capability is checked as `PARAM:<capability>` on the object of the media controller, beside the permission of
 * the route : a caller may read a catalogue, or send into it, without being able to change what it holds. A seed
 * grants the catalogue `posters` with :
 *
 * ```toml
 * [[permissions]]
 * subject = "medias:manage.posters"
 * object  = "/medias"
 * action  = "PARAM:manage.posters"
 * ```
 *
 * ```php
 * echo mediaManageCapability( 'posters' ) ; // manage.posters
 * ```
 *
 * @param string $key The key of the catalogue.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaManageCapability( string $key ) :string
{
    return MediaCapability::MANAGE . Char::DOT . $key ;
}
