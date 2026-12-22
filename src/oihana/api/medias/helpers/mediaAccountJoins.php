<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

/**
 * Returns the joins of the accounts a record of the media library names, as the `AQL::JOINS` of its model.
 *
 * A record keeps the `_key` of an account ; its reading joins it, and serves only what shows who it is — never the
 * email nor the rest of the account. A key no account holds any longer is read null.
 *
 * | Field                                                      | Joined to    | Served                             |
 * | :--                                                        | :--          | :--                                |
 * | `owner`, `author`, `publishedBy`, `trashedBy`, `vouchedBy` | a user       | `_key`, `givenName`, `familyName`  |
 * | `contributor` (a list)                                     | users        | idem, for each                     |
 * | `service`                                                  | a service    | `_key`, `name`                     |
 *
 * The fields of {@see mediaFields()}, {@see mediaFolderFields()}, {@see mediaPropertyFields()}, the links of
 * {@see \oihana\api\medias\MediaAttacher::FIELDS} and the share links of {@see \oihana\api\medias\MediaShareLinks::FIELDS}
 * read these fields as joins : their model spreads these joins.
 *
 * ```php
 * AQL::FIELDS => mediaFields( '/medias' ) ,
 * AQL::JOINS  => mediaAccountJoins( 'users.model' , 'services.model' ) ,
 * ```
 *
 * @param string $users    The users model, its service in the container.
 * @param string $services The services model, its service in the container.
 *
 * @return array<string, array<string, mixed>>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaAccountJoins( string $users , string $services ) :array
{
    $user =
    [
        AQL::KEY    => Schema::_KEY ,
        AQL::MODEL  => $users ,
        AQL::FIELDS =>
        [
            Schema::_KEY        => Filter::DEFAULT ,
            Schema::GIVEN_NAME  => Filter::DEFAULT ,
            Schema::FAMILY_NAME => Filter::DEFAULT ,
        ] ,
    ] ;

    return
    [
        Schema::OWNER                   => $user ,
        Schema::AUTHOR                  => $user ,
        Schema::CONTRIBUTOR             => $user ,
        MediaProp::PUBLISHED_BY         => $user ,
        MediaProp::TRASHED_BY           => $user ,
        MediaShareLinkField::VOUCHED_BY => $user ,
        MediaProp::SERVICE              =>
        [
            AQL::KEY    => Schema::_KEY ,
            AQL::MODEL  => $services ,
            AQL::FIELDS =>
            [
                Schema::_KEY => Filter::DEFAULT ,
                Schema::NAME => Filter::DEFAULT ,
            ] ,
        ] ,
    ] ;
}
