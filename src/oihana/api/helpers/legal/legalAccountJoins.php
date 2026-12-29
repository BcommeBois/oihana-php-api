<?php

namespace oihana\api\helpers\legal ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

/**
 * Returns the joins of the accounts that a text people read or accept names, as the `AQL::JOINS` of its model.
 *
 * Each one is served by its name : `_key`, `givenName` and `familyName`, never the email nor the rest of the account. A key no
 * account holds any longer is read null.
 *
 * The model of the texts and the one of their versions both spread these joins : {@see \oihana\api\legal\LegalReader} reads them.
 *
 * ```php
 * AQL::JOINS => legalAccountJoins( 'users.model' ) ,
 * ```
 *
 * @param string $users The users model, its service in the container.
 *
 * @return array<string, array<string, mixed>>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\helpers\legal
 */
function legalAccountJoins( string $users ) :array
{
    return array_fill_keys
    (
        [
            LegalDocument::RETIRED_BY          ,
            LegalDocumentVersion::CANCELLED_BY ,
            LegalDocumentVersion::PUBLISHED_BY ,
            Schema::AUTHOR                     ,
        ] ,
        [
            AQL::KEY    => Schema::_KEY ,
            AQL::MODEL  => $users ,
            AQL::FIELDS =>
            [
                Schema::_KEY        => Filter::DEFAULT ,
                Schema::GIVEN_NAME  => Filter::DEFAULT ,
                Schema::FAMILY_NAME => Filter::DEFAULT ,
            ] ,
        ]
    ) ;
}
