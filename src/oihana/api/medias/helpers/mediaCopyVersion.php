<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaSize ;
use oihana\enums\Char ;
use oihana\enums\HashAlgorithm ;

/**
 * Returns the version of a copy : a short fingerprint of what makes it — the original, the size, the quality and the
 * formats of its catalogue.
 *
 * Its address carries it (`?size=thumb&v=…`) : while nothing of it changes, the copy is the same file, and a reader
 * may keep it for good ; when the configuration changes a size, the quality or the formats, the version changes, and
 * so does the address. The format the reader gets is not in it : it is chosen by its `Accept`, which the answer
 * names in `Vary`.
 *
 * It is no secret — only a version, read again on every request.
 *
 * ```php
 * mediaCopyVersion( $sha256 , $products , $products->size( 'thumb' ) ) ; // '3f9a1c2e5b7d4a60'
 * ```
 *
 * @param string    $sha256    The SHA-256 hash of the original.
 * @param Catalogue $catalogue The catalogue of the media.
 * @param MediaSize $size      The size of the copy.
 *
 * @return string {@see MediaSize::VERSION_LENGTH} hexadecimal characters.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaCopyVersion( string $sha256 , Catalogue $catalogue , MediaSize $size ) :string
{
    $made = implode
    (
        Char::PIPE ,
        [
            $sha256 ,
            $size->name ,
            $size->width ,
            $size->height ?? 0 ,
            $size->fit ,
            $catalogue->quality ,
            implode( Char::COMMA , $catalogue->formats ) ,
        ]
    ) ;

    return substr( hash( HashAlgorithm::SHA256 , $made ) , 0 , MediaSize::VERSION_LENGTH ) ;
}
