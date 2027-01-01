<?php

namespace oihana\api\helpers\audience ;

use oihana\api\audience\AudienceMember ;
use oihana\api\enums\AudienceField ;
use oihana\arango\db\enums\AQL ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\arrays\length ;
use function oihana\arango\db\operators\anyIn ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\logicalAnd ;
use function oihana\arango\db\operators\logicalOr ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;

/**
 * Writes the condition that keeps what somebody reads : what is for everybody, for one of their roles, for one of their profiles, or for
 * them.
 *
 * What was never given readers has none of the fields : it is for everybody. What is `restricted` never is, even when its lists are
 * empty.
 *
 * ```php
 * $binds = [] ;
 *
 * audienceCondition( new AudienceMember( '73005' , [ '2101' ] ) , $binds ) ;
 *
 * // ( ( doc.restricted != true && LENGTH( doc.profiles ) == 0 && LENGTH( doc.roles ) == 0 && LENGTH( doc.users ) == 0 )
 * //   || doc.roles ANY IN @audience_roles || @audience_users IN doc.users )
 * ```
 *
 * @param AudienceMember       $member Who asks.
 * @param array<string, mixed> $binds  The variables of the query (by reference). Only those the condition uses are added.
 * @param string               $prefix What the names of the variables begin with.
 * @param string               $doc    The name of the document in the query.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\helpers\audience
 */
function audienceCondition( AudienceMember $member , array &$binds , string $prefix = 'audience_' , string $doc = AQL::DOC ) :string
{
    $profiles = key( AudienceField::PROFILES , $doc ) ;
    $roles    = key( AudienceField::ROLES    , $doc ) ;
    $users    = key( AudienceField::USERS    , $doc ) ;

    $condition = betweenParentheses( logicalAnd
    (
        logicalAnd( notEqual( key( AudienceField::RESTRICTED , $doc ) , 'true' ) , equal( length( $profiles ) , 0 ) ) ,
        logicalAnd( equal( length( $roles ) , 0 ) , equal( length( $users ) , 0 ) )
    )) ;

    if( $member->profiles !== [] )
    {
        $condition = logicalOr( $condition , anyIn( $profiles , aqlBind( $member->profiles , $binds , $prefix . AudienceField::PROFILES ) ) ) ;
    }

    if( $member->roles !== [] )
    {
        $condition = logicalOr( $condition , anyIn( $roles , aqlBind( $member->roles , $binds , $prefix . AudienceField::ROLES ) ) ) ;
    }

    if( $member->key !== null )
    {
        $condition = logicalOr( $condition , in( aqlBind( $member->key , $binds , $prefix . AudienceField::USERS ) , $users ) ) ;
    }

    return betweenParentheses( $condition ) ;
}
