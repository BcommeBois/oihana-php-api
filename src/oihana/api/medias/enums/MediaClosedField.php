<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What a closed folder tells who administers it without reading it, besides its key, its name, its catalogue and its path
 * ({@see \oihana\api\medias\MediaClosedFolders}) : counts, never the name of a file.
 *
 * What a closed folder under it holds is not counted : that one is told apart.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaClosedField
{
    use ConstantsTrait ;

    /**
     * The bytes of its media, out of the trash.
     */
    public const string BYTES = 'bytes' ;

    /**
     * How many folders it holds, at any depth.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * How many share links open it now.
     */
    public const string LINKS = 'links' ;

    /**
     * How many users not disabled manage it, through a share that still holds : at zero, nobody is in charge of it.
     */
    public const string MANAGERS = 'managers' ;

    /**
     * How many media it holds, at any depth, out of the trash.
     */
    public const string MEDIAS = 'medias' ;

    /**
     * How many of its media lie in the trash.
     */
    public const string TRASH = 'trash' ;
}
