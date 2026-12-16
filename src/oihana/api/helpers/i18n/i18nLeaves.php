<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\i18n ;

use oihana\enums\Char;

/**
 * Expands an i18n property into the dotted attribute path of each of its
 * language leaves.
 *
 * An i18n field is stored as a nested object — `{ "fr": "…" , "en": "…" }` —
 * whereas the filter and sort layers resolve a key **literally** against the
 * document (`$this->filters[ $key ]`, `$this->sortable[ $key ]`). Handing them
 * the property root would therefore target the object itself, never a value.
 * They need one concrete leaf per language instead.
 *
 * Feeding the language list from `[api].languages` keeps the supported locales
 * in a single place : declaring a new one exposes its leaves everywhere the
 * helper is called, with no code change.
 *
 * The function is deliberately pure — the caller resolves the languages (from
 * the container, a config array, a test fixture) and passes them in. Values are
 * used verbatim : no trimming, no case folding, no de-duplication, since the
 * config is the authority on what a valid language code looks like.
 *
 * ### Example
 * ```php
 * use function oihana\api\helpers\i18n\i18nLeaves;
 *
 * $leaves = i18nLeaves( 'alternateName' , [ 'fr' , 'en' ] ) ;
 * // [ 'alternateName.fr' , 'alternateName.en' ]
 *
 * // A plain list spreads straight into the shorthand notations :
 * AQL::SEARCHABLE => [ ...$leaves ] ,
 * AQL::SORTABLE   => [ ...$leaves ] , // shorthand : the sort token IS the field
 *
 * // Only the filters need a map — that glue stays explicit at the call site :
 * AQL::FILTERS    => [ ...array_fill_keys( $leaves , FilterType::STRING ) ] ,
 * ```
 *
 * @param string        $property  The i18n property name (e.g. `alternateName`).
 * @param array<string> $languages The supported language codes (e.g. `[ 'fr' , 'en' ]`).
 *
 * @return array<string> One dotted path per language, in the order given. Empty
 *                       when `$languages` is empty — a property with no declared
 *                       language has no queryable leaf.
 *
 * @package oihana\api\helpers\i18n
 * @author  Marc Alcaraz
 */
function i18nLeaves( string $property , array $languages ) :array
{
    $leaves = [] ;

    foreach( $languages as $language )
    {
        $leaves[] = $property . Char::DOT . $language ;
    }

    return $leaves ;
}
