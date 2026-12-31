<?php

namespace oihana\api\helpers\legal ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

use function oihana\api\helpers\accounts\accountJoins ;

/**
 * Returns the joins of the accounts that a text people read or accept names, as the `AQL::JOINS` of its model.
 *
 * Each one is served by its name alone : {@see accountJoins()}.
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
    return accountJoins
    (
        $users ,
        LegalDocument::RETIRED_BY          ,
        LegalDocument::USERS               ,
        LegalDocumentVersion::CANCELLED_BY ,
        LegalDocumentVersion::PUBLISHED_BY ,
        Schema::AUTHOR
    ) ;
}
