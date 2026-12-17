<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the prune of the diagnosis of the media library removes ({@see \oihana\api\commands\medias\MediasDoctorCommand}) :
 * `--only` and `--except` name them.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaPruneTarget
{
    use ConstantsTrait ;

    /**
     * The copies no original asks for any more.
     */
    public const string COPIES = 'copies' ;

    /**
     * The files no record holds, old enough to go.
     */
    public const string FILES = 'files' ;

    /**
     * The links whose resource, or whose media, is gone.
     */
    public const string LINKS = 'links' ;
}
