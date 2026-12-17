<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;

use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\key ;

/**
 * Returns the AQL condition that keeps the media out of the trash, or only those in it.
 *
 * ```php
 * echo mediaTrashCondition() ;       // doc.trashed == null
 * echo mediaTrashCondition( true ) ; // doc.trashed != null
 * ```
 *
 * @param bool $trashed True for the media in the trash, false for the others.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaTrashCondition( bool $trashed = false ) :string
{
    $property = key( MediaProp::TRASHED , AQL::DOC ) ;

    return $trashed ? notEqual( $property , AQL::NULL ) : equal( $property , AQL::NULL ) ;
}
