<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What an import does to a catalogue : what {@see \oihana\api\medias\MediaCatalogues::import()} returns, by key.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCatalogueChange
{
    use ConstantsTrait ;

    /**
     * The catalogue is not in the base : it is written.
     */
    public const string CREATED = 'created' ;

    /**
     * The catalogue is in the base as the import gives it : nothing is written.
     */
    public const string UNCHANGED = 'unchanged' ;

    /**
     * The catalogue is in the base, otherwise : its fields are written.
     */
    public const string UPDATED = 'updated' ;
}
