<?php

namespace oihana\api\helpers\audience ;

use Throwable ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\business\UserProfile ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * Returns the keys of the profiles an account is of : those whose role it holds, and whose expected type is the one of a person it is
 * linked to.
 *
 * An account does not keep the profile it was made from : this is told by what it holds now. A profile without a role or without a type
 * is the one of nobody.
 *
 * ```php
 * audienceProfiles( $profiles , [ '2101' ] , [ 'https://schema.oihana.xyz/Seller' ] ) ; // [ '4101' ]
 * audienceProfiles( $profiles , [ '2101' ] , [] ) ;                                     // [] : linked to nobody, nothing is read
 * ```
 *
 * @param ListModel    $profiles The model of the profiles : {@see UserProfile}.
 * @param list<string> $roles    The keys of the roles the account holds itself.
 * @param list<string> $types    The `additionalType` of the persons it is linked to.
 *
 * @return list<string>
 *
 * @throws Throwable When the base cannot be read.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\helpers\audience
 */
function audienceProfiles( ListModel $profiles , array $roles , array $types ) :array
{
    if( $roles === [] || $types === [] )
    {
        return [] ;
    }

    $binds      = [] ;
    $conditions =
    [
        in( key( UserProfile::ROLE          , AQL::DOC ) , aqlBind( $roles , $binds , UserProfile::ROLE          ) ) ,
        in( key( UserProfile::EXPECTED_TYPE , AQL::DOC ) , aqlBind( $types , $binds , UserProfile::EXPECTED_TYPE ) ) ,
    ] ;

    $found = $profiles->list
    ([
        Arango::BINDS        => $binds ,
        Arango::CONDITIONS   => $conditions ,
        Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
    ]) ;

    return array_values( array_filter( array_column( $found , Schema::_KEY ) , is_string( ... ) ) ) ;
}
