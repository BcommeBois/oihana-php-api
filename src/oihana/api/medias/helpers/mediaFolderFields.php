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
 * | Identity | `_key`, `url` (built on `$path`), `name`, `description`    |
 * | Place    | `catalogue`, `isPartOf` — the key of its parent, null at the root of the catalogue |
 * | Origin   | `author` — the identifier of the account that made it      |
 * | Dates    | `created`, `modified`                                      |
 *
 * ```php
 * AQL::FIELDS => mediaFolderFields( '/medias/folders' ) ,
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

        MediaProp::CATALOGUE => Filter::DEFAULT ,
        Schema::IS_PART_OF   => Filter::DEFAULT ,

        Schema::AUTHOR       => Filter::DEFAULT ,

        Schema::CREATED      => Filter::DATETIME ,
        Schema::MODIFIED     => Filter::DATETIME ,
    ] ;
}
