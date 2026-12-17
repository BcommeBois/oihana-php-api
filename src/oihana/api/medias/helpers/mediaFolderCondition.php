<?php

namespace oihana\api\medias\helpers ;

use oihana\arango\db\enums\AQL ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\strings\key ;

/**
 * Returns the AQL condition that keeps what a folder holds — a media or a folder whose `isPartOf` is its key —, or
 * what lies at the root of a catalogue when no folder is given.
 *
 * ```php
 * $binds = [] ;
 *
 * echo mediaFolderCondition( '2048' , $binds , 'folder' ) ; // doc.isPartOf == @folder — $binds : [ 'folder' => '2048' ]
 * echo mediaFolderCondition( null   , $binds , 'folder' ) ; // doc.isPartOf == null
 * ```
 *
 * @param string|null         $folder The key of the folder ; null for the root of a catalogue.
 * @param array<mixed>        $binds  The bind variables of the query (by reference) : the key of the folder goes there.
 * @param string              $bind   The name of the bind variable of the key.
 *
 * @return string
 *
 * @throws BindException If the bind variable is already bound to another value.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaFolderCondition( ?string $folder , array &$binds , string $bind ) :string
{
    $property = key( Schema::IS_PART_OF , AQL::DOC ) ;

    return equal( $property , $folder === null ? AQL::NULL : aqlBind( $folder , $binds , $bind ) ) ;
}
