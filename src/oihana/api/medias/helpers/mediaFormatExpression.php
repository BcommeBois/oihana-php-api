<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaSource ;
use oihana\arango\db\enums\AQL ;

use org\schema\constants\Schema ;

use function oihana\arango\db\helpers\aqlValue ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\ternary ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;

/**
 * Returns the AQL expression of what the rules of a catalogue judge in a media : the type of its file — or, for a media of
 * another site, the name of the site ({@see \oihana\api\medias\Catalogue::takes()}).
 *
 * The two never meet : a type holds a slash, the name of a site none.
 *
 * ```php
 * echo mediaFormatExpression() ;
 * // (doc.nature == 'embedded' ? doc.source.name : doc.encodingFormat)
 * ```
 *
 * @param string $docRef The variable of the record.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaFormatExpression( string $docRef = AQL::DOC ) :string
{
    return betweenParentheses( ternary
    (
        equal( key( MediaProp::NATURE , $docRef ) , aqlValue( MediaNature::EMBEDDED ) ) ,
        key( [ MediaProp::SOURCE , MediaSource::NAME ] , $docRef ) ,
        key( Schema::ENCODING_FORMAT , $docRef )
    ) , trim : false ) ;
}
