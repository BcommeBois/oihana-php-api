<?php

namespace oihana\api\helpers\markdown ;

use oihana\api\enums\MarkdownPattern ;

/**
 * Names otherwise the icons a text in Markdown shows. The words, the look of the notes and the rest of the text stay as they are.
 *
 * An icon that has no new name keeps its own.
 *
 * @param string                   $markdown The text.
 * @param string                   $pattern  How the icons are written : {@see MarkdownPattern::ICON} or
 *                                           {@see MarkdownPattern::ICON_FILE}.
 * @param array<array-key, string> $names    The new names, by what the first group of the pattern gives : the key of the media, or the
 *                                           name of the file.
 *
 * @return string
 *
 * @example
 * ```php
 * $text = '> [Delivery](#note-success-100042)' ;
 *
 * replaceMarkdownIcons( $text , MarkdownPattern::ICON , [ '100042' => 'truck.svg'  ] ) ; // '> [Delivery](#note-success-truck.svg)'
 * replaceMarkdownIcons( $text , MarkdownPattern::ICON , [ '100043' => 'basket.svg' ] ) ; // '> [Delivery](#note-success-100042)'
 * ```
 *
 * @package oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
function replaceMarkdownIcons( string $markdown , string $pattern , array $names ) :string
{
    // The patterns keep what comes before the name out of what they find : the name is replaced alone.
    return preg_replace_callback( $pattern , static fn( array $icon ) :string => $names[ $icon[ 1 ] ] ?? $icon[ 0 ] , $markdown ) ?? $markdown ;
}
