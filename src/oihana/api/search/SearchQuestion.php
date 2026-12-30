<?php

namespace oihana\api\search ;

use oihana\enums\Char ;
use oihana\exceptions\http\Error400 ;

/**
 * What somebody searches : the words that are kept of their question.
 *
 * - Letters and digits make the words ; every other sign parts them, an apostrophe and a comma included. What is searched is to be cut
 *   the same way ({@see self::wordsOf()}).
 * - The small words are left out ({@see SmallWords}).
 * - The last word is left out too while it may still become one : without that, the list would empty while « how do » is typed.
 * - When nothing is left, nothing is asked yet : the whole list is shown.
 *
 * ```php
 * SearchQuestion::of( 'Comment faire un devis ?' , [ 'fr' ] )->words ; // [ 'devis' ]
 * SearchQuestion::of( "annuler l'offre"          , [ 'fr' ] )->words ; // [ 'annuler' , 'offre' ]
 * SearchQuestion::of( 'devis comm'               , [ 'fr' ] )->words ; // [ 'devis' ]
 * SearchQuestion::of( 'comment faire'            , [ 'fr' ] )->words ; // []
 * ```
 *
 * @package oihana\api\search
 * @author  Marc Alcaraz
 */
final readonly class SearchQuestion
{
    /**
     * Creates the question. {@see self::of()} reads the one of a person.
     *
     * @param list<string> $words The words searched, in small letters, each once.
     */
    public function __construct( public array $words )
    {
    }

    /**
     * The most characters a question holds.
     */
    public const int MAX_LENGTH = 100 ;

    /**
     * What makes a word.
     */
    public const string WORD = '~[\p{L}\p{N}][\p{L}\p{M}\p{N}]*+~u' ;

    /**
     * Whether nothing is searched.
     *
     * @return bool
     */
    public function isEmpty() :bool
    {
        return $this->words === [] ;
    }

    /**
     * Reads what somebody asks.
     *
     * @param string|null  $search    What they typed.
     * @param list<string> $languages The languages they may write in : those of the small words.
     *
     * @return self
     *
     * @throws Error400 When it is longer than {@see self::MAX_LENGTH}.
     */
    public static function of( ?string $search , array $languages ) :self
    {
        $search ??= Char::EMPTY ;

        if( mb_strlen( $search ) > self::MAX_LENGTH )
        {
            throw new Error400( sprintf( 'The search holds %d characters at most.' , self::MAX_LENGTH ) ) ;
        }

        $words = array_map( mb_strtolower( ... ) , self::wordsOf( $search ) ) ;
        $small = SmallWords::of( $languages ) ;
        $last  = $words[ count( $words ) - 1 ] ?? Char::EMPTY ;

        if( preg_match( '~[\p{L}\p{M}\p{N}]\z~u' , $search ) === 1 && array_any( $small , static fn( string $word ) :bool => str_starts_with( $word , $last ) ) )
        {
            array_pop( $words ) ;
        }

        return new self( array_values( array_unique( array_diff( $words , $small ) ) ) ) ;
    }

    /**
     * Returns the words of a text, as they are written.
     *
     * @param string $text The text.
     *
     * @return list<string>
     */
    public static function wordsOf( string $text ) :array
    {
        preg_match_all( self::WORD , $text , $found ) ;

        return $found[ 0 ] ;
    }
}
