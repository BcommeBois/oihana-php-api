<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Operator ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\logicalOr ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;

/**
 * Returns the AQL conditions that keep the records holding a file of a storage : those whose file it is, and those it
 * is kept with ({@see \oihana\api\medias\MediaCompanion}).
 *
 * Whoever erases a file counts these records first : a file one of them holds stays.
 *
 * ```php
 * $binds = [] ;
 *
 * mediaHolderConditions( 'disk' , $sha256 , $binds , 'storage' , 'sha256' ) ;
 * // doc.storage == @storage
 * // (doc.sha256 == @sha256 || @sha256 IN doc.companions[*].sha256)
 * ```
 *
 * @param string       $storage     The key of the storage.
 * @param string       $sha256      The hash of the file.
 * @param array<mixed> $binds       The bind variables of the query (by reference) : the storage and the hash go there.
 * @param string       $bindStorage The name of the bind variable of the storage.
 * @param string       $bindSha256  The name of the bind variable of the hash.
 *
 * @return list<string>
 *
 * @throws BindException If a bind variable is already bound to another value.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaHolderConditions( string $storage , string $sha256 , array &$binds , string $bindStorage , string $bindSha256 ) :array
{
    $file       = aqlBind( $sha256 , $binds , $bindSha256 ) ;
    $companions = MediaProp::COMPANIONS . Operator::ARRAY_EXPANSION . Char::DOT . Schema::SHA256 ;

    return
    [
        equal( key( MediaProp::STORAGE , AQL::DOC ) , aqlBind( $storage , $binds , $bindStorage ) ) ,
        betweenParentheses( logicalOr( equal( key( Schema::SHA256 , AQL::DOC ) , $file ) , in( $file , key( $companions , AQL::DOC ) ) ) ) ,
    ] ;
}
