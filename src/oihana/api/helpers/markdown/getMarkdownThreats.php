<?php

namespace oihana\api\helpers\markdown ;

use oihana\api\enums\MarkdownThreat ;

/**
 * Tells what a text in Markdown holds and must not, before it is kept and shown to other people.
 *
 * It gives every reason found, each once :
 *
 * - {@see MarkdownThreat::HTML} : a `<` followed by a letter, `/`, `!` or `?`. An address between angle brackets is a link, not
 *   HTML ; `a < b` is text.
 * - {@see MarkdownThreat::IMAGE} : `![`, wherever it stands.
 * - {@see MarkdownThreat::LINK} : a link whose address does not start with `https://`, `mailto:`, `tel:`, `/` or `#`. Every way
 *   to write a link is looked at : `[text](address)`, `[text]: address`, `<address>`. `http://` is refused wherever it stands.
 *
 * The headings, the lists, the bold, the quotes and the tables are taken.
 *
 * It is a refusal, not a cleaning : the text is never changed. The function does not read the text as a viewer does, and
 * prefers to refuse too much : what is written between backticks, or after a backslash, is refused as the rest. So is a footnote
 * (`[^1]: …`), written as a link is. The page that shows the text still has to clean what it renders.
 *
 * @param string $markdown The text.
 *
 * @return list<string> The reasons, values of {@see MarkdownThreat} in alphabetical order ; none when the text is taken.
 *
 * @example
 * ```php
 * getMarkdownThreats( '## Kept' . PHP_EOL . 'See [the rules](https://example.org).' ) ; // []
 * getMarkdownThreats( '[Click](javascript:alert(1))' ) ;                                // [ 'link' ]
 * getMarkdownThreats( '<b>Bold</b> ![](https://example.org/a.png)' ) ;                  // [ 'html' , 'image' ]
 * ```
 *
 * @package oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
function getMarkdownThreats( string $markdown ) :array
{
    // A carriage return alone ends a line too : `^` would not see what follows it.
    $text  = str_replace( [ "\r\n" , "\r" ] , "\n" , $markdown ) ;
    $found = [] ;

    // The addresses a pattern finds, as its first group. A pattern that fails lets nothing through.
    $check = static function( string $pattern ) use ( $text , &$found ) :void
    {
        if( preg_match_all( $pattern , $text , $matches ) === false )
        {
            $found[ MarkdownThreat::LINK ] = true ;
            return ;
        }

        foreach( $matches[ 1 ] as $address )
        {
            if( preg_match( '~^(?:https://|mailto:|tel:|/(?![/\\\\])|#)~i' , $address ) !== 1 )
            {
                $found[ MarkdownThreat::LINK ] = true ;
            }
        }
    } ;

    // The address is only looked at, not taken : another link may start inside it. Its first characters tell enough, and a long
    // text made of links does not fill the memory.
    $check( '~\]\((?=\s*<?([^\s<>)]{0,8}))~' ) ;                                             // [text](address)
    $check( '~^[ \t>*+\-\d.)]*+\[(?:[^\[\]\\\\]++|\\\\.)*+\]:(?=\s*<?([^\s<>]{0,8}))~ms' ) ; // [text]: address
    $check( '~<([a-z][a-z\d+.\-]+:[^\s<>]*)>~i' ) ;                                          // <address>
    $check( '~(http://)~i' ) ;                                                               // http://… wherever it stands

    if( str_contains( $text , '![' ) )
    {
        $found[ MarkdownThreat::IMAGE ] = true ;
    }

    // An address or an email between angle brackets is a link : what is left after a `<` is HTML.
    $rest = preg_replace( '~<(?:[a-z][a-z\d+.\-]+:[^\s<>]*|[\w.%+\-]+@[a-z\d.\-]+)>~i' , ' ' , $text ) ;

    if( $rest === null || preg_match( '~<[a-z/!?]~i' , $rest ) !== 0 )
    {
        $found[ MarkdownThreat::HTML ] = true ;
    }

    ksort( $found ) ;

    return array_keys( $found ) ;
}
