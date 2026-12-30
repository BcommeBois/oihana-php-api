<?php

namespace oihana\api\search ;

/**
 * The small words of a question, by language : « how do I make a quote ? » asks for a quote, and nothing else.
 *
 * {@see SearchQuestion} leaves them out before it searches. A word that means something in a text is not here, even a short one :
 * « ca » is the turnover, « avoir » a credit note, « may » a month.
 *
 * They are written in small letters, as a person types them : with their accents, and without. The apostrophe parts two words, so
 * what it leaves is here too : `l` and `d` in French, `s` and `don` in English.
 *
 * @package oihana\api\search
 * @author  Marc Alcaraz
 */
final class SmallWords
{
    /**
     * The small words, by language.
     *
     * @var array<string, list<string>>
     */
    public const array BY_LANGUAGE =
    [
        'en' => self::EN ,
        'fr' => self::FR ,
    ] ;

    /**
     * Those of English.
     */
    public const array EN =
    [
        'a' , 'an' , 'and' , 'are' , 'aren' , 'as' , 'at' ,
        'be' , 'been' , 'but' , 'by' ,
        'can' , 'could' , 'couldn' ,
        'd' , 'did' , 'didn' , 'do' , 'does' , 'doesn' , 'doing' , 'don' , 'done' ,
        'find' , 'for' , 'from' ,
        'get' ,
        'had' , 'has' , 'have' , 'haven' , 'how' ,
        'i' , 'if' , 'in' , 'into' , 'is' , 'isn' , 'it' , 'its' ,
        'll' ,
        'm' , 'make' , 'me' , 'my' ,
        'need' , 'not' ,
        'of' , 'on' , 'or' , 'our' ,
        'please' ,
        're' ,
        's' , 'shall' , 'should' , 'shouldn' , 'so' , 'some' ,
        't' , 'than' , 'that' , 'the' , 'their' , 'them' , 'then' , 'there' , 'these' , 'they' , 'this' , 'those' , 'to' ,
        'us' ,
        've' ,
        'want' , 'was' , 'we' , 'were' , 'what' , 'when' , 'where' , 'which' , 'who' , 'why' , 'will' , 'with' , 'would' ,
        'you' , 'your' ,
    ] ;

    /**
     * Those of French.
     */
    public const array FR =
    [
        'a' , 'à' , 'ai' , 'as' , 'au' , 'aux' , 'avec' ,
        'c' , 'ce' , 'cela' , 'ces' , 'cet' , 'cette' , 'comment' , 'ça' ,
        'd' , 'dans' , 'de' , 'des' , 'dois' , 'doit' , 'donc' , 'dont' , 'du' ,
        'elle' , 'elles' , 'en' , 'entre' , 'est' , 'et' , 'etre' , 'être' ,
        'faire' , 'fais' , 'fait' , 'faut' ,
        'il' , 'ils' ,
        'j' , 'je' , 'jusqu' ,
        'l' , 'la' , 'le' , 'les' , 'leur' , 'leurs' , 'lorsqu' , 'lorsque' , 'lui' ,
        'm' , 'ma' , 'me' , 'mes' , 'moi' , 'mon' ,
        'n' , 'ne' , 'nos' , 'notre' , 'nous' ,
        'on' , 'ont' , 'ou' , 'où' ,
        'par' , 'pas' , 'peut' , 'peux' , 'plus' , 'pour' , 'pourquoi' , 'puis' , 'puisqu' ,
        'qu' , 'quand' , 'que' , 'quel' , 'quelle' , 'quelles' , 'quels' , 'qui' , 'quoi' ,
        's' , 'sa' , 'savoir' , 'se' , 'ses' , 'si' , 'son' , 'sont' , 'sur' ,
        't' , 'ta' , 'te' , 'tes' , 'ton' , 'tous' , 'tout' , 'toute' , 'toutes' , 'trouver' , 'tu' ,
        'un' , 'une' ,
        'veut' , 'veux' , 'voir' , 'vos' , 'votre' , 'voudrais' , 'vous' ,
        'y' ,
    ] ;

    /**
     * Returns the small words of some languages.
     *
     * @param list<string> $languages The languages. One that has no list here gives none.
     *
     * @return list<string>
     *
     * @example
     * ```php
     * in_array( 'comment' , SmallWords::of([ 'fr' ]) , true ) ; // true
     * SmallWords::of([ 'de' ]) ;                                // []
     * ```
     */
    public static function of( array $languages ) :array
    {
        $words = array_intersect_key( self::BY_LANGUAGE , array_flip( $languages ) ) ;

        return array_values( array_unique( array_merge( ...array_values( $words ) ) ) ) ;
    }
}
