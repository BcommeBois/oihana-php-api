<?php

namespace oihana\api\medias\helpers ;

use oihana\arango\db\enums\AQL ;

use org\schema\constants\Schema ;

use function oihana\arango\db\functions\document ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\logicalOr ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;

/**
 * Returns the AQL condition that keeps the broken links between the media and the resources : those whose resource, or
 * whose media, is no longer there.
 *
 * It holds its own parentheses : a condition beside it applies to both cases.
 *
 * ```php
 * echo mediaBrokenLinkCondition() ; // (DOCUMENT(doc._from) == null || DOCUMENT(doc._to) == null)
 * ```
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaBrokenLinkCondition() :string
{
    return betweenParentheses
    (
        logicalOr
        (
            equal( document( key( Schema::_FROM , AQL::DOC ) ) , AQL::NULL ) ,
            equal( document( key( Schema::_TO   , AQL::DOC ) ) , AQL::NULL )
        )
    ) ;
}
