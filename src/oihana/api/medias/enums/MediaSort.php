<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The sorts a visitor may ask of the media of a share link, `GET /links/{token}/medias?sort=` — a `-` before one reverses
 * it ({@see \oihana\api\medias\controllers\MediaSharePublicController}).
 *
 * The model of the media declares each of them in its `AQL::SORTABLE`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaSort
{
    use ConstantsTrait ;

    /**
     * By type of file : the images, the videos, the sounds… The model gives the types their order, and what sorts the
     * media of a same type :
     * ```php
     * MediaSort::ADDITIONAL_TYPE =>
     * [
     *     Field::PATH  => Schema::ADDITIONAL_TYPE ,
     *     Field::ORDER => [ ImageObject::getSchemaType() , VideoObject::getSchemaType() ] ,
     *     Field::THEN  => sortKeys( Schema::ENCODING_FORMAT , Schema::NAME ) ,
     * ]
     * ```
     */
    public const string ADDITIONAL_TYPE = 'additionalType' ;

    /**
     * By the date the media entered the library.
     */
    public const string CREATED = 'created' ;

    /**
     * By name.
     */
    public const string NAME = 'name' ;
}
