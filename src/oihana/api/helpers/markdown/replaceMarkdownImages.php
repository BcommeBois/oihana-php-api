<?php

namespace oihana\api\helpers\markdown ;

use oihana\api\enums\MarkdownPattern ;

/**
 * Gives other addresses to the images a text in Markdown shows. Their descriptions and the rest of the text stay as they are.
 *
 * An image that has no new address keeps its own.
 *
 * @param string                   $markdown  The text.
 * @param string                   $pattern   How the images are written : {@see MarkdownPattern::FILE} or
 *                                            {@see MarkdownPattern::MEDIA}.
 * @param array<array-key, string> $addresses The new addresses, by what the first group of the pattern gives : the name of the
 *                                            file, or the key of the media.
 *
 * @return string
 *
 * @example
 * ```php
 * $text = '![The basket](/medias/100042)' ;
 *
 * replaceMarkdownImages( $text , MarkdownPattern::MEDIA , [ '100042' => 'images/basket.png' ] ) ; // '![The basket](images/basket.png)'
 * replaceMarkdownImages( $text , MarkdownPattern::MEDIA , [ '100043' => 'images/quote.png'  ] ) ; // '![The basket](/medias/100042)'
 * ```
 *
 * @package oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
function replaceMarkdownImages( string $markdown , string $pattern , array $addresses ) :string
{
    return preg_replace_callback
    (
        $pattern ,
        static function( array $image ) use ( $addresses ) :string
        {
            $address = $addresses[ $image[ 1 ] ] ?? null ;

            // A description holds no square bracket : the first `](` ends it.
            return $address === null ? $image[ 0 ] : strstr( $image[ 0 ] , '](' , before_needle : true ) . '](' . $address . ')' ;
        } ,
        $markdown
    )
    ?? $markdown ;
}
