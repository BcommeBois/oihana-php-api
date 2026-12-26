<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

/**
 * Returns the fields of a folder of the media library, to spread in the model of its collection.
 *
 * | Group    | Fields                                                     |
 * |:---------|:-----------------------------------------------------------|
 * | Identity | `_key`, `url` (built on `$path`), `name`, `description`, `color` |
 * | Place    | `catalogue`, `isPartOf` — the key of its parent, null at the root of the catalogue ; `ancestors` — its path ; `closed` ; `closedIn` — the closed folder it lies in, itself when it is closed |
 * | Origin   | `author` — the user who made it ; `service` — the service (M2M) that made it |
 * | Dates    | `created`, `modified`                                      |
 *
 * `author` and `service` are joins : the model spreads {@see mediaAccountJoins()} in its `AQL::JOINS` ; `ancestors`
 * and `closedIn` are too, {@see mediaFolderJoins()}.
 *
 * ```php
 * AQL::FIELDS => mediaFolderFields( '/medias/folders' ) ,
 * AQL::JOINS  => [ ...mediaAccountJoins( 'users.model' , 'services.model' ) , ...mediaFolderJoins( 'folders.model' ) ] ,
 * ```
 *
 * @param string $path The path of the route of the folders, for their `url`.
 *
 * @return array<string,mixed>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaFolderFields( string $path ) :array
{
    return
    [
        Schema::_KEY         => Filter::DEFAULT ,
        Schema::URL          => [ Field::FILTER => Filter::URL , Field::PATH => $path ] ,
        Schema::NAME         => Filter::DEFAULT ,
        Schema::DESCRIPTION  => Filter::DEFAULT ,
        MediaProp::COLOR     => Filter::DEFAULT ,

        MediaProp::CATALOGUE => Filter::DEFAULT ,
        Schema::IS_PART_OF   => Filter::DEFAULT ,
        MediaProp::ANCESTORS => [ Field::FILTER => Filter::JOINS , Field::ELSE => true ] ,
        MediaProp::CLOSED    => Filter::BOOL ,
        MediaProp::CLOSED_IN => [ Field::FILTER => Filter::JOIN , Field::ELSE => true ] ,

        Schema::AUTHOR       => Filter::JOIN ,
        MediaProp::SERVICE   => Filter::JOIN ,

        Schema::CREATED      => Filter::DATETIME ,
        Schema::MODIFIED     => Filter::DATETIME ,
    ] ;
}
