<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\i18n ;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Filter;
use oihana\arango\models\enums\filters\FilterType;

/**
 * Declares an i18n property filterable, one string leaf per language.
 *
 * An i18n field is stored as a nested object — `{ "fr": "…" , "en": "…" }` — and a
 * request filters one of its leaves with a dotted key, `alternateName.fr`. The filter
 * layer reads such a key as a PATH : it looks the root up in `AQL::FILTERS`, then the
 * leaf in the root's nested filters. A leaf declared flat, under the dotted key
 * itself, is therefore never found : the root is unknown, and the request is refused.
 *
 * This is the declaration the path expects : the property as a sub-document whose
 * nested filters are its languages. Feeding the language list from `[api].languages`
 * keeps the supported locales in a single place, with {@see i18nLeaves()}.
 *
 * @param array<string> $languages The language codes, as `[api].languages` lists them.
 *
 * @return array<string,mixed> The `AQL::FILTERS` declaration of the property.
 *
 * @example
 * ```php
 * AQL::FILTERS =>
 * [
 *     Prop::NAME           => FilterType::STRING ,
 *     Prop::ALTERNATE_NAME => i18nFilter( $languages ) , // ?filter={"key":"alternateName.fr","op":"like","val":"Admin%"}
 * ]
 * ```
 *
 * @package oihana\api\helpers\i18n
 * @author  Marc Alcaraz (ekameleon)
 */
function i18nFilter( array $languages ) :array
{
    return
    [
        AQL::TYPE    => Filter::DOCUMENT ,
        AQL::FILTERS => array_fill_keys( $languages , FilterType::STRING ) ,
    ] ;
}
