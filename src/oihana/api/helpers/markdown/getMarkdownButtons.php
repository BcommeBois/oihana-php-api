<?php

namespace oihana\api\helpers\markdown ;

use oihana\api\enums\MarkdownPattern ;

/**
 * Returns the buttons of the application a text in Markdown shows : those of {@see MarkdownPattern::BUTTON}.
 *
 * The names are those the application gives : nothing tells here whether it still has such a button.
 *
 * @param string $markdown The text.
 *
 * @return list<string> Their names, each once, in the order of the text.
 *
 * @example
 * ```php
 * getMarkdownButtons( 'Press [Add](#button-basket.add).' ) ; // [ 'basket.add' ]
 * getMarkdownButtons( 'Press [Basket](#icon-100042).' ) ;    // []
 * ```
 *
 * @package oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
function getMarkdownButtons( string $markdown ) :array
{
    preg_match_all( MarkdownPattern::BUTTON , $markdown , $matches ) ;

    return array_values( array_unique( $matches[ 1 ] ) ) ;
}
