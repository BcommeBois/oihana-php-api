<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

/**
 * Returns the join of the path of a record of the media library, as part of the `AQL::JOINS` of its model.
 *
 * A media and a folder keep their path, `ancestors` : the keys of the folders above them, from the root of the
 * catalogue to the parent. Its reading joins each key to its folder and serves its `_key` and its `name` — what a
 * trail of the folders shows —, in the order of the path. A key no folder holds any longer is served as stored.
 *
 * ```php
 * AQL::FIELDS => mediaFields( '/medias' ) ,
 * AQL::JOINS  => [ ...mediaAccountJoins( 'users.model' , 'services.model' ) , ...mediaFolderJoins( 'folders.model' ) ] ,
 *
 * // "ancestors" : [ { "_key" : "100" , "name" : "Works" } , { "_key" : "200" , "name" : "Photos" } ]
 * ```
 *
 * @param string $folders The folders model, its service in the container.
 *
 * @return array<string, array<string, mixed>>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaFolderJoins( string $folders ) :array
{
    return
    [
        MediaProp::ANCESTORS =>
        [
            AQL::KEY    => Schema::_KEY ,
            AQL::MODEL  => $folders ,
            AQL::FIELDS =>
            [
                Schema::_KEY => Filter::DEFAULT ,
                Schema::NAME => Filter::DEFAULT ,
            ] ,
        ] ,
    ] ;
}
