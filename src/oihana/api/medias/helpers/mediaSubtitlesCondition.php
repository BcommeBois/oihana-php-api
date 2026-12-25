<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaSubtitler ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Clause ;
use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\arrays\arrayFilter ;
use function oihana\arango\db\functions\arrays\length ;
use function oihana\arango\db\operators\anyIn ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\noneIn ;
use function oihana\arango\db\operators\notIn ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;

/**
 * Writes the condition of the filter `subtitles` : the media that have subtitles in a language, in one of several, or in
 * none.
 *
 * ```
 * ?filter={"key":"subtitles","val":"fr"}                      in French
 * ?filter={"key":"subtitles","op":"ne","val":"fr"}            not in French
 * ?filter={"key":"subtitles","op":"in","val":["fr","en"]}     in French or in English
 * ?filter={"key":"subtitles","op":"nin","val":["fr","en"]}    neither in French nor in English
 * ?filter={"key":"subtitles","val":null}                      without subtitles
 * ?filter={"key":"subtitles","op":"ne","val":null}            with subtitles, whatever their language
 * ```
 *
 * A media that takes no subtitles — a photo, a PDF — has none : whoever looks for the videos without subtitles asks for the
 * videos too.
 *
 * It is a filter of a model :
 *
 * ```php
 * AQL::FILTERS =>
 * [
 *     MediaProp::SUBTITLES => fn( array $init , array &$binds , string $docRef ) :string
 *         => mediaSubtitlesCondition( $init , $binds , $docRef ) ,
 * ]
 * ```
 *
 * {@see mediaFilterOperator()} says which operators it takes. A language is read under any spelling, as when the subtitles
 * are sent ({@see MediaSubtitler::languageOf()}).
 *
 * @param array<mixed> $init   The filter of the request : `key`, `op`, `val`.
 * @param array<mixed> $binds  The bind variables (by reference).
 * @param string       $docRef The reference of the record in the query.
 *
 * @return string The condition, between parentheses : a `not` written before it bears on all of it.
 *
 * @throws BindException              If a bind variable is already bound to another value.
 * @throws RequestValidationException When the filter cannot be read — a `400`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaSubtitlesCondition( array $init , array &$binds , string $docRef = AQL::DOC ) :string
{
    $operator = mediaFilterOperator( MediaProp::SUBTITLES , $init ) ;
    $single   = $operator === FilterComparator::EQ || $operator === FilterComparator::NE ;
    $value    = $init[ FilterParam::VAL ] ?? null ;
    $none     = $single && $value === null && array_key_exists( FilterParam::VAL , $init ) ;
    $values   = $single ? [ $value ] : $value ;
    $codes    = [] ;

    foreach ( is_array( $values ) && !$none ? $values : [] as $given )
    {
        $codes[] = is_string( $given ) ? MediaSubtitler::languageOf( $given ) : null ;
    }

    if ( !$none && ( $codes === [] || in_array( null , $codes , true ) ) )
    {
        throw new RequestValidationException( sprintf
        (
            'The filter "%s" expects %s.' ,
            MediaProp::SUBTITLES ,
            $single ? 'the code of a language, as "fr" or "pt-BR", or null' : 'a list of codes of languages, as "fr" or "pt-BR"'
        ) ) ;
    }

    $role      = aqlBind( MediaCompanionRole::SUBTITLE , $binds ) ;
    $languages = key( Schema::IN_LANGUAGE , arrayFilter( key( MediaProp::COMPANIONS , $docRef ) , equal( key( MediaCompanion::ROLE , Clause::CURRENT ) , $role ) ) ) ;

    if ( $none )
    {
        return betweenParentheses( $operator === FilterComparator::EQ ? equal( length( $languages ) , 0 ) : greaterThan( length( $languages ) , 0 ) , trim : false ) ;
    }

    $expected = aqlBind( $single ? $codes[ 0 ] : $codes , $binds ) ;

    return betweenParentheses( match( $operator )
    {
        FilterComparator::EQ => in( $expected , $languages ) ,
        FilterComparator::NE => notIn( $expected , $languages ) ,
        FilterComparator::IN => anyIn( $expected , $languages ) ,
        default              => noneIn( $expected , $languages ) ,
    } , trim : false ) ;
}
