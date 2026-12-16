<?php

namespace oihana\api\helpers\http ;

use Psr\Http\Message\ResponseInterface ;

use Throwable ;

/**
 * Reads the first bytes of the body of a response, and leaves the body as it found it.
 *
 * The body of a Slim response is a seekable stream (`php://temp`) : it is read from its
 * start, then put back where it was, so the response still sends it whole. A body that cannot
 * be sought — a stream sent as it is produced — is never read : reading it would take what
 * the client is due.
 *
 * ```php
 * readResponseHead( $response , 1024 ) ; // '{"status":200,"url":"…","count":500,…'
 * ```
 *
 * @param ResponseInterface $response The response.
 * @param int               $length   The largest number of bytes read.
 *
 * @return string|null The first bytes, or `null` when the body cannot be sought or read, or `$length` is not positive.
 *
 * @package oihana\api\helpers\http
 * @author  Marc Alcaraz
 */
function readResponseHead( ResponseInterface $response , int $length ) :?string
{
    if( $length <= 0 )
    {
        return null ;
    }

    $body = $response->getBody() ;

    if( !$body->isSeekable() || !$body->isReadable() )
    {
        return null ;
    }

    try
    {
        $position = $body->tell() ;

        $body->rewind() ;
        $head = $body->read( $length ) ;
        $body->seek( $position ) ;

        return $head ;
    }
    catch( Throwable )
    {
        return null ;
    }
}
