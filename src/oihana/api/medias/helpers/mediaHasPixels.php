<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\files\enums\ImageMimeType ;

/**
 * Tells whether a type of file is an image made of pixels : a type `image/…` other than SVG, which is drawn.
 *
 * Such an image is measured when it comes in, and its copies are made by the API. A SVG has no copies, and the dimensions of
 * its record are those its file tells : its shape, not a number of pixels.
 *
 * ```php
 * mediaHasPixels( 'image/jpeg'    ) ; // true
 * mediaHasPixels( 'image/svg+xml' ) ; // false
 * mediaHasPixels( 'application/pdf' ) ; // false
 * ```
 *
 * @param string $mimeType The MIME type, normalized.
 *
 * @return bool
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaHasPixels( string $mimeType ) :bool
{
    return str_starts_with( $mimeType , Catalogue::IMAGE_FAMILY ) && $mimeType !== ImageMimeType::SVG ;
}
