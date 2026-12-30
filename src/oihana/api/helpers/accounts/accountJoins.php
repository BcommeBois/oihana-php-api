<?php

namespace oihana\api\helpers\accounts ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

/**
 * Returns the joins of the accounts a document names by their key, as the `AQL::JOINS` of its model.
 *
 * Each one is served by its name : `_key`, `givenName` and `familyName`, never the email nor the rest of the account. A key no
 * account holds any longer is read null.
 *
 * ```php
 * AQL::JOINS => accountJoins( 'users.model' , 'author' , 'publishedBy' ) ,
 * ```
 *
 * @param string $users     The users model, its service in the container.
 * @param string ...$fields The fields that hold the key of an account.
 *
 * @return array<string, array<string, mixed>>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\helpers\accounts
 */
function accountJoins( string $users , string ...$fields ) :array
{
    return array_fill_keys( $fields ,
    [
        AQL::KEY    => Schema::_KEY ,
        AQL::MODEL  => $users ,
        AQL::FIELDS =>
        [
            Schema::_KEY        => Filter::DEFAULT ,
            Schema::GIVEN_NAME  => Filter::DEFAULT ,
            Schema::FAMILY_NAME => Filter::DEFAULT ,
        ] ,
    ]) ;
}
