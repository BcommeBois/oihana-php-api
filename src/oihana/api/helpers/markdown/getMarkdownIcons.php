<?php

namespace oihana\api\helpers\markdown ;

use oihana\api\enums\MarkdownPattern ;

/**
 * Returns the icons a text in Markdown shows among its words : those of {@see MarkdownPattern::ICON}.
 *
 * @param string $markdown The text.
 *
 * @return list<string> The keys of their media, each once, in the order of the text.
 *
 * @example
 * ```php
 * getMarkdownIcons( 'Press [Basket](#icon-100042).' ) ;       // [ '100042' ]
 * getMarkdownIcons( '> [Delivery](#note-success-100043)' ) ;  // [ '100043' ]
 * getMarkdownIcons( '> [Delivery](#note-123456)' ) ;          // [] : 123456 is a color
 * ```
 *
 * @package oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
function getMarkdownIcons( string $markdown ) :array
{
    preg_match_all( MarkdownPattern::ICON , $markdown , $matches ) ;

    return array_values( array_unique( $matches[ 1 ] ) ) ;
}
