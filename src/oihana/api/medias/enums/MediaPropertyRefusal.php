<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a route refuses to make, to change or to remove a property of media, though its fields can be read : the reason its
 * answer carries. A field that cannot be read is an `InvalidArgumentException`, not a refusal.
 *
 * Every reason but {@see self::EXISTS}, {@see self::HOLDS_MEDIA} and {@see self::SYSTEM} comes from a
 * {@see \oihana\api\medias\exceptions\MediaPropertyRefusedException} : a route answers `422`, with the values at fault.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaPropertyRefusal
{
    use ConstantsTrait ;

    /**
     * The type of resource already has a property of this name. The answer is `409`.
     */
    public const string EXISTS = 'exists' ;

    /**
     * Media are linked by the property : they are detached before it is removed. The answer is `409`.
     */
    public const string HOLDS_MEDIA = 'holdsMedia' ;

    /**
     * The property asks for a smallest image, and none of its catalogues takes images : `minWidth` and `minHeight` give what
     * it asks for.
     */
    public const string IMAGES = 'images' ;

    /**
     * The property takes larger files than its catalogues : `maxBytes` gives what it asks for, `limit` the largest file its
     * catalogues take.
     */
    public const string MAX_BYTES = 'maxBytes' ;

    /**
     * The property takes types of file none of its catalogues takes : `mimeTypes` lists them.
     */
    public const string MIME_TYPES = 'mimeTypes' ;

    /**
     * The change would make a list of a property of one media, or the reverse : `max` gives the value refused.
     */
    public const string SHAPE = 'shape' ;

    /**
     * The application needs the property ({@see MediaPropertyField::SYSTEM}) : a route neither removes it, nor stops it from
     * taking new media. The answer is `403`.
     */
    public const string SYSTEM = 'system' ;

    /**
     * The property names catalogues that are not declared : `catalogues` lists them.
     */
    public const string UNKNOWN_CATALOGUE = 'unknownCatalogue' ;

    /**
     * The type of resource of the property is not declared : `resource` gives it.
     */
    public const string UNKNOWN_RESOURCE = 'unknownResource' ;
}
