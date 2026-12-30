<?php

namespace oihana\api\helpers\markdown ;

use oihana\api\enums\MarkdownStep ;
use oihana\enums\Char ;

/**
 * Cuts a text in Markdown at its headings, and returns what each part shows, as a plain text : its steps.
 *
 * What comes before the first heading is a step without one. A part that shows nothing is still given when it has a heading.
 *
 * The signs that start a line go with the others ({@see getMarkdownText()}) : those of a list, of a quote, of a table, the numbers of
 * a list. The numbers of a heading stay : the reader sees `4. Adjust a price`. Between two fences (`` ``` ``), nothing is a sign.
 *
 * @param string $markdown The text.
 *
 * @return list<array{heading: string|null, text: string}>
 *
 * @example
 * ```php
 * getMarkdownSteps( "Two minutes.\n\n## 1. Open the basket\n\n- Choose the **customer**\n- See [the rules](/rules)" ) ;
 * // [
 * //     [ 'heading' => null                 , 'text' => 'Two minutes.'                      ] ,
 * //     [ 'heading' => '1. Open the basket' , 'text' => 'Choose the customer See the rules' ] ,
 * // ]
 * ```
 *
 * @package oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
function getMarkdownSteps( string $markdown ) :array
{
    $steps   = [] ;
    $heading = null ;
    $lines   = [] ;    // what the step says
    $start   = 0 ;     // where its last paragraph starts : underlined, it is a heading
    $fence   = null ;  // the signs that end the block of code, inside one

    $end = static function( ?string $next ) use ( &$steps , &$heading , &$lines , &$start ) :void
    {
        $text = getMarkdownText( implode( PHP_EOL , $lines ) ) ;

        if( $heading !== null || $text !== Char::EMPTY )
        {
            $steps[] = [ MarkdownStep::HEADING => $heading , MarkdownStep::TEXT => $text ] ;
        }

        $heading = $next === null ? null : getMarkdownText( $next ) ;
        $lines   = [] ;
        $start   = 0 ;
    } ;

    foreach( preg_split( '~\r\n|\r|\n~' , $markdown ) ?: [] as $line )
    {
        if( preg_match( '~^ {0,3}(`{3,}|\~{3,})(.*)$~' , $line , $found ) === 1 )
        {
            if( $fence === null )
            {
                $fence = $found[ 1 ] ;
                continue ;
            }

            if( str_starts_with( $found[ 1 ] , $fence ) && trim( $found[ 2 ] ) === Char::EMPTY )
            {
                $fence = null ;
                $start = count( $lines ) ;
                continue ;
            }
        }

        if( $fence !== null )
        {
            $lines[] = preg_replace( '~[!-/:-@\[-`{-\~]~' , '\\\\$0' , $line ) ?? $line ; // shown as it is written
            continue ;
        }

        if( preg_match( '~^ {0,3}#{1,6}(?:[ \t]+(.*?))??(?:[ \t]+#+)?[ \t]*$~' , $line , $found ) === 1 )
        {
            $end( $found[ 1 ] ?? Char::EMPTY ) ;
            continue ;
        }

        if( preg_match( '~^ {0,3}(?:=+|-+)[ \t]*$~' , $line ) === 1 && count( $lines ) > $start )
        {
            $title = implode( Char::SPACE , array_splice( $lines , $start ) ) ;
            $end( $title ) ;
            continue ;
        }

        $marked = preg_match( '~^[ \t]*(?:>|[*+\-](?=[ \t])|\d{1,9}[.)](?=[ \t])|\|)~' , $line ) === 1 ;
        $said   = trim( match( true )
        {
            preg_match( '~^[ \t]*\[[^\[\]]+\]:~' , $line ) === 1              => Char::EMPTY , // [name]: an address
            preg_match( '~^[ \t]*[|:*_\-](?:[ \t|:*_\-]*)$~' , $line ) === 1  => Char::EMPTY , // a rule, or the line under the head of a table
            $marked                                                          => str_replace( '|' , Char::SPACE , preg_replace( '~^(?:[ \t]*(?:>|[*+\-](?=[ \t])|\d{1,9}[.)](?=[ \t])))+(?:[ \t]+\[[ xX]\](?=[ \t]))?~' , Char::EMPTY , $line ) ?? $line ) ,
            default                                                          => $line ,
        }) ;

        if( $said !== Char::EMPTY )
        {
            $lines[] = $said ;
        }

        if( $said === Char::EMPTY || $marked )
        {
            $start = count( $lines ) ;
        }
    }

    $end( null ) ;

    return $steps ;
}
