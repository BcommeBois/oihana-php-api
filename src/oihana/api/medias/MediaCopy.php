<?php

namespace oihana\api\medias ;

/**
 * A copy of an image, ready to be read : where it lies, and what it is.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaCopy
{
    /**
     * Creates a copy.
     *
     * @param string      $storage  The key of the storage of its original, whose copies it is among.
     * @param string      $key      Its key in the storage of the copies : the SHA-256 hash of what made it.
     * @param string      $format   Its format, one of {@see Catalogue::COPY_FORMATS}.
     * @param string      $mimeType Its MIME type.
     * @param string|null $path     The path of its file, when its storage keeps it on a disk.
     */
    public function __construct
    (
        public string  $storage ,
        public string  $key ,
        public string  $format ,
        public string  $mimeType ,
        public ?string $path = null
    )
    {
    }
}
