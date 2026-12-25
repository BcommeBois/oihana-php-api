<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaCompanion ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Clause ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\arrays\arrayFilter ;
use function oihana\arango\db\functions\arrays\push ;
use function oihana\arango\db\operators\logicalOr ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\key ;

/**
 * Returns the AQL expression of the files kept with a media once one of them is replaced, or taken away : the entries of its
 * role — and of its language, for a text track — leave the list, the new one enters it, the others stay as they are.
 *
 * The base reads the list and writes it again in the same query : of two files sent at the same instant for the same media,
 * none erases the other, which a list read then written by PHP would do.
 *
 * ```php
 * $binds = [] ;
 *
 * mediaCompanionsExpression( MediaCompanionRole::SUBTITLE , 'fr' , $companion , $binds , 'role' , 'language' , 'companion' ) ;
 * // PUSH(doc.companions[* FILTER CURRENT.role != @role || CURRENT.inLanguage != @language],@companion)
 *
 * mediaCompanionsExpression( MediaCompanionRole::THUMBNAIL , null , null , $binds , 'role' , 'language' , 'companion' ) ;
 * // doc.companions[* FILTER CURRENT.role != @role]
 * ```
 *
 * @param string              $role          The role of the file, one of {@see \oihana\api\medias\enums\MediaCompanionRole}.
 * @param string|null         $language      Its language ; null for every file of the role.
 * @param MediaCompanion|null $companion     The file that enters the list ; null to take the former one away.
 * @param array<mixed>        $binds         The bind variables of the query (by reference).
 * @param string              $bindRole      The name of the bind variable of the role.
 * @param string              $bindLanguage  The name of the bind variable of the language.
 * @param string              $bindCompanion The name of the bind variable of the new file.
 *
 * @return string
 *
 * @throws BindException If a bind variable is already bound to another value.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaCompanionsExpression
(
    string          $role ,
    ?string         $language ,
    ?MediaCompanion $companion ,
    array           &$binds ,
    string          $bindRole ,
    string          $bindLanguage ,
    string          $bindCompanion
)
:string
{
    $others = notEqual( key( MediaCompanion::ROLE , Clause::CURRENT ) , aqlBind( $role , $binds , $bindRole ) ) ;

    if ( $language !== null )
    {
        $others = logicalOr( $others , notEqual( key( Schema::IN_LANGUAGE , Clause::CURRENT ) , aqlBind( $language , $binds , $bindLanguage ) ) ) ;
    }

    $kept = arrayFilter( key( MediaProp::COMPANIONS , AQL::DOC ) , $others ) ;

    return $companion === null ? $kept : push( $kept , aqlBind( $companion->toArray() , $binds , $bindCompanion ) ) ;
}
