<?php

namespace oihana\api\medias\helpers ;

use oihana\enums\http\ContentDisposition ;

/**
 * Returns the `Content-Disposition` of the content of a media.
 *
 * - An image, a sound, a video or a PDF is shown by the browser (`inline`) ; any other type is saved (`attachment`)
 *   ({@see mediaIsShown()}).
 * - The name of the file is the one given — the name of the record —, cleaned, with its extension ({@see mediaFileName()}).
 * - It is written twice, as RFC 6266 asks : `filename` in ASCII for the old clients, `filename*` in UTF-8.
 *
 * ```php
 * echo mediaContentDisposition( 'image/png' , 'Façade sud' , '1048576' ) ;
 * // inline; filename="Fa_ade sud.png"; filename*=UTF-8''Fa%C3%A7ade%20sud.png
 *
 * echo mediaContentDisposition( 'application/zip' , '' , '1048576' ) ;
 * // attachment; filename="1048576.zip"; filename*=UTF-8''1048576.zip
 * ```
 *
 * @param string $mimeType   The MIME type of the content, normalized.
 * @param string $name       The name of the file — the name of the record.
 * @param string $fallback   The name used when `$name` holds nothing once cleaned — the key of the record.
 * @param bool   $attachment True to have the browser save the file, whatever its type.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaContentDisposition( string $mimeType , string $name , string $fallback , bool $attachment = false ) :string
{
    $filename = mediaFileName( $mimeType , $name , $fallback ) ;

    return sprintf
    (
        '%s; filename="%s"; filename*=UTF-8\'\'%s' ,
        !$attachment && mediaIsShown( $mimeType ) ? ContentDisposition::INLINE : ContentDisposition::ATTACHMENT ,
        preg_replace( '/[^\x20-\x7E]|%/u' , '_' , $filename ) ,
        rawurlencode( $filename )
    ) ;
}
