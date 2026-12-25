<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaPropertyField ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

/**
 * Returns the fields of a property of a type of resource that holds media, to spread in the model of its collection.
 *
 * | Group    | Fields                                                                         |
 * |:---------|:-------------------------------------------------------------------------------|
 * | Identity | `_key` (`products.photos`), `url` (built on `$path`), `resource`, `name`       |
 * | Label    | `alternateName`, `description` — a text, or a text by language                 |
 * | Rules    | `max`, `catalogues`, `mimeTypes`, `maxBytes`, `minWidth`, `minHeight`, `photoData`, `active`, `required`, `onRemove`, `system` |
 * | Origin   | `author` — the user who made it                                                |
 * | Dates    | `created`, `modified`                                                          |
 *
 * `author` is a join : the model spreads {@see mediaAccountJoins()} in its `AQL::JOINS`.
 *
 * ```php
 * AQL::FIELDS => mediaPropertyFields( '/medias/properties' ) ,
 * AQL::JOINS  => mediaAccountJoins( 'users.model' , 'services.model' ) ,
 * ```
 *
 * @param string $path The path of the route of the properties, for their `url`.
 *
 * @return array<string,mixed>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPropertyFields( string $path ) :array
{
    return
    [
        Schema::_KEY                       => Filter::DEFAULT ,
        Schema::URL                        => [ Field::FILTER => Filter::URL , Field::PATH => $path ] ,
        MediaPropertyField::RESOURCE       => Filter::DEFAULT ,
        MediaPropertyField::NAME           => Filter::DEFAULT ,
        MediaPropertyField::ALTERNATE_NAME => Filter::DEFAULT ,
        MediaPropertyField::DESCRIPTION    => Filter::DEFAULT ,
        MediaPropertyField::MAX            => Filter::DEFAULT ,
        MediaPropertyField::CATALOGUES     => Filter::DEFAULT ,
        MediaPropertyField::MIME_TYPES     => Filter::DEFAULT ,
        MediaPropertyField::MAX_BYTES      => Filter::DEFAULT ,
        MediaPropertyField::MIN_WIDTH      => Filter::DEFAULT ,
        MediaPropertyField::MIN_HEIGHT     => Filter::DEFAULT ,
        MediaPropertyField::PHOTO_DATA     => Filter::DEFAULT ,
        MediaPropertyField::ACTIVE         => Filter::DEFAULT ,
        MediaPropertyField::REQUIRED       => Filter::DEFAULT ,
        MediaPropertyField::ON_REMOVE      => Filter::DEFAULT ,
        MediaPropertyField::SYSTEM         => Filter::DEFAULT ,
        Schema::AUTHOR                     => Filter::JOIN ,
        Schema::CREATED                    => Filter::DATETIME ,
        Schema::MODIFIED                   => Filter::DATETIME ,
    ] ;
}
