<?php

namespace oihana\api\helpers\http ;

use oihana\enums\Char ;

/**
 * Prepares a raw query string to be written in a log : the value of every
 * parameter that carries a secret is replaced by a mask, then the string is
 * cut to a length.
 *
 * A parameter is matched on its name, without regard to case, the brackets
 * of a list ignored (`token[]=…` is a `token`). The other parameters are kept
 * as they were sent, still encoded.
 *
 * ```php
 * maskQueryString( 'skin=full&access_token=abc&limit=10' , [ 'access_token' ] , 1000 , '***' , '…' ) ;
 * // 'skin=full&access_token=***&limit=10'
 *
 * maskQueryString( 'filter=' . str_repeat( 'a' , 20 ) , [] , 12 , '***' , '…' ) ;
 * // 'filter=aaaaa…'
 * ```
 *
 * @param string   $query     The raw query string, without its leading `?`.
 * @param string[] $sensitive The names of the parameters to mask.
 * @param int      $maxLength The largest length kept, in characters ; `0` or less keeps it whole.
 * @param string   $mask      What replaces a masked value.
 * @param string   $cutMark   What is appended to a string cut to `$maxLength`.
 *
 * @return string The query string, ready for a log.
 *
 * @package oihana\api\helpers\http
 * @author  Marc Alcaraz
 */
function maskQueryString( string $query , array $sensitive , int $maxLength , string $mask , string $cutMark ) :string
{
    if( $query === Char::EMPTY )
    {
        return $query ;
    }

    $names = array_map( strtolower(...) , $sensitive ) ;
    $pairs = explode( Char::AMPERSAND , $query ) ;

    foreach( $pairs as $index => $pair )
    {
        $rawName = explode( Char::EQUAL , $pair , 2 )[ 0 ] ;
        $name    = explode( Char::LEFT_BRACKET , strtolower( rawurldecode( $rawName ) ) , 2 )[ 0 ] ;

        if( in_array( $name , $names , true ) )
        {
            $pairs[ $index ] = $rawName . Char::EQUAL . $mask ;
        }
    }

    $masked = implode( Char::AMPERSAND , $pairs ) ;

    if( $maxLength > 0 && mb_strlen( $masked ) > $maxLength )
    {
        return mb_substr( $masked , 0 , $maxLength ) . $cutMark ;
    }

    return $masked ;
}
