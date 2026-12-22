<?php

namespace oihana\api\medias\helpers ;

use oihana\enums\Char ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;

use Psr\Http\Message\ResponseInterface as Response ;

/**
 * Returns the bytes of the file a response gives : its `Content-Length`, or for a piece the whole the `Content-Range`
 * tells after its slash.
 *
 * ```php
 * mediaResponseBytes( $response ) ; // 51370 : `200`, `Content-Length: 51370`
 * mediaResponseBytes( $piece    ) ; // 51370 : `206`, `Content-Range: bytes 0-4/51370`
 * ```
 *
 * @param Response $response The response.
 *
 * @return int|null Null when they are not known.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaResponseBytes( Response $response ) :?int
{
    $bytes = $response->getStatusCode() === HttpStatusCode::PARTIAL_CONTENT
           ? substr( strrchr( $response->getHeaderLine( HttpHeader::CONTENT_RANGE ) , Char::SLASH ) ?: Char::EMPTY , 1 )
           : $response->getHeaderLine( HttpHeader::CONTENT_LENGTH ) ;

    return ctype_digit( $bytes ) ? (int) $bytes : null ;
}
