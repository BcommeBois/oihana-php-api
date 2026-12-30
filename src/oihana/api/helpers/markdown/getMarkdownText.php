<?php

namespace oihana\api\helpers\markdown ;

use oihana\enums\Char ;

/**
 * Returns what a piece of Markdown shows, as a plain text on one line : what a reader sees of it, and nothing else.
 *
 * - A link gives its text, an image its description. Their address is left out, and so is one written alone (`https://…`, `mailto:…`,
 *   `tel:…`).
 * - The signs of the bold, the italic, the strikethrough and the code go, and so does a backslash before a sign. What is written
 *   between backticks stays as it is.
 * - An entity (`&amp;`) gives its character.
 *
 * It reads a line, or several that follow one another : a heading, a paragraph, an item of a list. {@see getMarkdownSteps()} takes the
 * signs that start a line away before.
 *
 * It is a plain text, not a safe HTML : `&lt;b&gt;` gives `<b>`. The page that shows it writes it as a text.
 *
 * @param string $markdown The piece of Markdown.
 *
 * @return string
 *
 * @example
 * ```php
 * getMarkdownText( 'Touchez **[Créer le devis](#create-quote)**.' ) ;      // 'Touchez Créer le devis.'
 * getMarkdownText( '![The basket](/medias/100042) Choose `a*b*c` \*now\*' ) ; // 'The basket Choose a*b*c *now*'
 * getMarkdownText( 'See https://example.org/rules first' ) ;               // 'See first'
 * ```
 *
 * @package oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
function getMarkdownText( string $markdown ) :string
{
    // A pattern that fails leaves the text as it was.
    $replace = static fn( string $pattern , string $by , string $text ) :string => preg_replace( $pattern , $by , $text ) ?? $text ;

    // What is written as it is shown is set aside : its signs become characters no text holds, until the end.
    $signs = '[!-/:-@\[-`{-\~]' ;
    $aside = static fn( string $text ) :string => preg_replace_callback
    (
        '~' . $signs . '~' ,
        static fn( array $sign ) :string => (string) mb_chr( 0xE000 + ord( $sign[ 0 ] ) ) ,
        $text
    ) ?? $text ;

    // The first of a backslash or a backtick wins, from left to right.
    $text = preg_replace_callback
    (
        '~\\\\(' . $signs . ')|(`++)(.+?)(?<!`)\2(?!`)~s' ,
        static fn( array $found ) :string => $aside( $found[ 3 ] ?? $found[ 1 ] ) ,
        $markdown
    )
    ?? $markdown ;

    $text = $replace( '~\\\\$~m'                                    , Char::SPACE , $text ) ; // the end of a line
    $text = $replace( '~<([\w.%+\-]+@[a-z\d.\-]+)>~i'               , '$1'        , $text ) ; // <an email>, shown as it is
    $text = $replace( '~<[a-z][a-z\d+.\-]+:[^\s<>]*>~i'             , Char::SPACE , $text ) ; // <an address>
    $text = $replace( '~!\[([^\[\]]*+)\]\([^()]*+\)~'               , ' $1 '      , $text ) ; // ![description](address)

    $address = '\(\s*+(?:<[^<>]*+>|(?:[^\s()]++|\([^\s()]*+\))*+)(?:\s++(?:"[^"]*+"|\'[^\']*+\'|\([^()]*+\)))?\s*+\)' ;

    $text = $replace( '~\[([^\[\]]*+)\]' . $address . '~'           , '$1'        , $text ) ; // [text](address "title")
    $text = $replace( '~\[([^\[\]]++)\](?:\[[^\[\]]*+\])?~'         , '$1'        , $text ) ; // [text][name] or [text]
    $text = $replace( '~(?:https?://|\bmailto:|\btel:)[^\s<>]++~iu' , Char::SPACE , $text ) ; // an address written alone

    // The signs that go by pairs, from the inside : ***a*** and **a *b* c** take several turns.
    for( $turn = 0 ; $turn < 3 ; $turn++ )
    {
        $text = $replace( '~(\*{1,3})(?=[^\s*])([^*]*+)(?<=[^\s])\1~'                                      , '$2' , $text ) ;
        $text = $replace( '~(?<![\p{L}\p{N}_])(_{1,3})(?=[^\s_])([^_]*+)(?<=[^\s])\1(?![\p{L}\p{N}_])~u' , '$2' , $text ) ;
    }

    $text = $replace( '~\~\~(?=\S)([^\~]*+)(?<=\S)\~\~~' , '$1' , $text ) ;

    $text = html_entity_decode( $text , ENT_QUOTES | ENT_HTML5 , 'UTF-8' ) ;

    $text = preg_replace_callback
    (
        '~[\x{E021}-\x{E07E}]~u' ,
        static fn( array $sign ) :string => chr( mb_ord( $sign[ 0 ] ) - 0xE000 ) ,
        $text
    )
    ?? $text ;

    return trim( $replace( '~\s++~u' , Char::SPACE , $text ) ) ;
}
