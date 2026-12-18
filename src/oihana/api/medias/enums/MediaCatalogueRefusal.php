<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a change of a catalogue is refused, though its fields can be read : the reason a
 * {@see \oihana\api\medias\exceptions\MediaCatalogueRefusedException} carries. A field that cannot be read is an
 * `InvalidArgumentException`, not a refusal.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCatalogueRefusal
{
    use ConstantsTrait ;

    /**
     * The catalogue is protected : its rules and its storage do not change through a route.
     */
    public const string PROTECTED = 'protected' ;

    /**
     * The caller may not change the rules of a catalogue.
     */
    public const string RULES = 'rules' ;

    /**
     * The caller may not change the storage of a catalogue.
     */
    public const string STORAGE = 'storage' ;

    /**
     * The catalogue is a system catalogue : it cannot be archived, nor destroyed, while the flag is set.
     */
    public const string SYSTEM = 'system' ;
}
