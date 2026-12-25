<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a route refuses to change or to remove a property of media, though its fields can be read : the reason its answer
 * carries.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaPropertyRefusal
{
    use ConstantsTrait ;

    /**
     * The application needs the property ({@see MediaPropertyField::SYSTEM}) : a route neither removes it, nor stops it from
     * taking new media. The answer is `403`.
     */
    public const string SYSTEM = 'system' ;
}
