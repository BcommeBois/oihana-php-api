<?php

namespace oihana\api\helpers\audience ;

use oihana\api\enums\AudienceField ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\constants\Oihana ;

use function oihana\api\helpers\accounts\accountJoins ;

/**
 * Returns the joins of the readers a thing names, as the `AQL::JOINS` of its model.
 *
 * A role is served by its key, its names and its color, a profile by its key, its name and its color, an account by its name alone
 * ({@see accountJoins()}). One that is gone is left out.
 *
 * ```php
 * AQL::JOINS => audienceJoins( 'roles.model' , 'users.model' ) ,
 * AQL::JOINS => audienceJoins( 'roles.model' , 'users.model' , 'profiles.model' ) , // of a thing that may be for profiles
 * ```
 *
 * @param string      $roles    The roles model, its service in the container.
 * @param string      $users    The users model, its service in the container.
 * @param string|null $profiles The profiles model, its service in the container ; `null` when the thing is never for profiles.
 *
 * @return array<string, array<string, mixed>>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\helpers\audience
 */
function audienceJoins( string $roles , string $users , ?string $profiles = null ) :array
{
    $joins = $profiles === null ? [] :
    [
        AudienceField::PROFILES =>
        [
            AQL::KEY    => Schema::_KEY ,
            AQL::MODEL  => $profiles ,
            AQL::FIELDS =>
            [
                Schema::_KEY  => Filter::DEFAULT ,
                Schema::NAME  => Filter::DEFAULT ,
                Oihana::COLOR => Filter::DEFAULT ,
            ] ,
        ] ,
    ] ;

    return
    [
        ...$joins ,
        AudienceField::ROLES =>
        [
            AQL::KEY    => Schema::_KEY ,
            AQL::MODEL  => $roles ,
            AQL::FIELDS =>
            [
                Schema::_KEY           => Filter::DEFAULT ,
                Schema::NAME           => Filter::DEFAULT ,
                Schema::ALTERNATE_NAME => Filter::DEFAULT ,
                Oihana::COLOR          => Filter::DEFAULT ,
            ] ,
        ] ,
        ...accountJoins( $users , AudienceField::USERS ) ,
    ] ;
}
