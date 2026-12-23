<?php

namespace oihana\api\medias ;

/**
 * The image the copies of a media are made from : the file of an image, the picture kept with another media
 * ({@see \oihana\api\medias\helpers\mediaPicture()}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaPicture
{
    /**
     * Creates a picture.
     *
     * @param string   $sha256         The hash of its file, in the storage of the media.
     * @param string   $encodingFormat Its MIME type.
     * @param int|null $width          Its width, in pixels ; null when the record does not say.
     * @param int|null $height         Its height, in pixels ; null when the record does not say.
     */
    public function __construct
    (
        public string $sha256         ,
        public string $encodingFormat ,
        public ?int   $width          = null ,
        public ?int   $height         = null
    )
    {
    }
}
