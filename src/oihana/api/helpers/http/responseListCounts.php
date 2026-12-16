<?php

namespace oihana\api\helpers\http ;

use oihana\enums\Char ;
use oihana\enums\Output ;

use Psr\Http\Message\ResponseInterface ;

/**
 * Reads the `count` and the `total` of a list in the envelope of a response, without decoding
 * the whole body.
 *
 * The envelope of a list writes them before its documents :
 * `{"status":200,"url":"…","count":500,"total":12000,"result":[…]}`. Only the first `$length`
 * bytes are read, and only what comes before `"result"` : a document of the list that holds
 * a `count` field of its own is never taken for the envelope. A field not found is left out.
 *
 * ```php
 * responseListCounts( $list , 1024 ) ;     // [ 'count' => 500 , 'total' => 12000 ]
 * responseListCounts( $document , 1024 ) ; // []
 * ```
 *
 * @param ResponseInterface $response The response.
 * @param int               $length   The largest number of bytes read.
 *
 * @return array<string, int> The `count` and the `total` found, keyed by {@see Output::COUNT} and {@see Output::TOTAL}.
 *
 * @package oihana\api\helpers\http
 * @author  Marc Alcaraz
 */
function responseListCounts( ResponseInterface $response , int $length ) :array
{
    $head = readResponseHead( $response , $length ) ;

    if( $head === null )
    {
        return [] ;
    }

    $result = strpos( $head , Char::DOUBLE_QUOTE . Output::RESULT . Char::DOUBLE_QUOTE ) ;
    $head   = $result === false ? $head : substr( $head , 0 , $result ) ;
    $counts = [] ;

    foreach( [ Output::COUNT , Output::TOTAL ] as $field )
    {
        if( preg_match( '/"' . $field . '"\s*:\s*(\d+)/' , $head , $matches ) === 1 )
        {
            $counts[ $field ] = (int) $matches[ 1 ] ;
        }
    }

    return $counts ;
}
