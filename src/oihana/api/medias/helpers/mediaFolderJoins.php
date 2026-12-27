<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

/**
 * Returns the joins of the place of a record of the media library — its path, and its closed folder —, as part of the `AQL::JOINS` of its model.
 *
 * A media and a folder keep their path, `ancestors` : the keys of the folders above them, from the root of the
 * catalogue to the parent. Its reading joins each key to its folder and serves its `_key`, its `name`, whether it
 * is `closed` and its `color` — what a trail of the folders shows —, in the order of the path. The closed folder a
 * record lies in, `closedIn`, is served with its `_key` and its `name`, null when there is none. A key no folder holds
 * any longer is served as stored.
 *
 * ```php
 * AQL::FIELDS => mediaFields( '/medias' ) ,
 * AQL::JOINS  => [ ...mediaAccountJoins( 'users.model' , 'services.model' ) , ...mediaFolderJoins( 'folders.model' ) ] ,
 *
 * // "ancestors" : [ { "_key" : "100" , "name" : "Works"  , "closed" : false , "color" : "#1565C0" } ,
 * //                 { "_key" : "200" , "name" : "Photos" , "closed" : true  , "color" : null      } ]
 * // "closedIn"  : { "_key" : "200" , "name" : "Photos" }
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
                Schema::_KEY      => Filter::DEFAULT ,
                Schema::NAME      => Filter::DEFAULT ,
                MediaProp::CLOSED => Filter::BOOL    ,
                MediaProp::COLOR  => Filter::DEFAULT ,
            ] ,
        ] ,

        MediaProp::CLOSED_IN =>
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
