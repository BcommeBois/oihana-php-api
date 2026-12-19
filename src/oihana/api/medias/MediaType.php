<?php

namespace oihana\api\medias ;

/**
 * A type of file of the media library : its family, the extensions of its files, and whether they are images made of
 * pixels.
 *
 * ```php
 * $jpeg = new MediaType( 'image/jpeg' , MediaFamily::IMAGE , [ 'jpeg' , 'jpg' ] , true ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaType
{
    /**
     * Creates a type.
     *
     * @param string       $mimeType   The type, normalized : `image/jpeg`.
     * @param string       $family     Its family : a value of {@see \oihana\api\medias\enums\MediaFamily}.
     * @param list<string> $extensions The extensions of its files, without their dot.
     * @param bool         $pixels     Whether its files are images made of pixels.
     */
    public function __construct
    (
        public string $mimeType   ,
        public string $family     ,
        public array  $extensions ,
        public bool   $pixels
    ) {}
}
