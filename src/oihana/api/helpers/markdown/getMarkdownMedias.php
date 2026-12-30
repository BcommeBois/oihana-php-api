<?php

namespace oihana\api\helpers\markdown ;

use oihana\api\enums\MarkdownPattern ;

/**
 * Returns the media a text in Markdown shows : the images written `![description](/medias/100042)`.
 *
 * An image written otherwise is left out : {@see getMarkdownThreats()} refuses it.
 *
 * @param string $markdown The text.
 *
 * @return list<string> The keys of the media, each once, in the order of the text.
 *
 * @example
 * ```php
 * getMarkdownMedias( '![The basket](/medias/100042) then ![The quote](/medias/100043)' ) ; // [ '100042' , '100043' ]
 * getMarkdownMedias( 'See [the basket](/medias/100042).' ) ;                               // []
 * ```
 *
 * @package oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
function getMarkdownMedias( string $markdown ) :array
{
    preg_match_all( MarkdownPattern::MEDIA , $markdown , $matches ) ;

    return array_values( array_unique( $matches[ 1 ] ) ) ;
}
