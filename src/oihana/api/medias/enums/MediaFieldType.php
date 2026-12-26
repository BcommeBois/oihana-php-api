<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The types the media library adds to the fields of a payload, besides those of
 * {@see \oihana\arango\controllers\enums\AQLType} — for a controller that uses
 * {@see \oihana\api\medias\controllers\traits\MediaPropertyWriteTrait}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaFieldType
{
    use ConstantsTrait ;

    /**
     * A media, given by its key ; `null` takes it out. The name of the field is the one of the property of the resource.
     */
    public const string MEDIA = 'media' ;
}
