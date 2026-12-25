<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\enums\Scope ;

use org\schema\constants\Schema ;

/**
 * Returns the fields of a media shown in the record of a resource ({@see mediaPropertyRelation()}) : what a reader
 * needs to show it — its key, its type ({@see mediaAdditionalType()}), its name, its address, its format, its dimensions,
 * its caption —, its catalogue its nature, the hash of its original and the files kept with it — to give it its copies and their versions —,
 * the date it was published and the end of its rights — to give a published media its public addresses —, and its place,
 * read on the link.
 *
 * The files kept with it and the end of its rights decide, and are not shown : `presentMediaRelations()` takes them out of the
 * record ({@see \oihana\api\medias\controllers\traits\MediaRelationTrait}).
 *
 * The rest of a media — its photo data, its position, its rights… — is read at `/medias/{key}`, under its own rights.
 *
 * ```php
 * mediaRelationFields( '/medias' ) ;
 * // [ '_key' => 'default' , 'additionalType' => 'default' , 'name' => 'default' , 'contentUrl' => [ … ] , … , 'position' => [ 'filter' => 'number' , 'scope' => 'edge' ] ]
 * ```
 *
 * @param string $path The path of the media library, to build the address of a media : `/medias`.
 *
 * @return array<string, mixed>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaRelationFields( string $path ) :array
{
    $fields = mediaFields( $path ) ;

    return
    [
        Schema::_KEY            => $fields[ Schema::_KEY            ] ,
        Schema::ADDITIONAL_TYPE => $fields[ Schema::ADDITIONAL_TYPE ] ,
        Schema::NAME            => $fields[ Schema::NAME            ] ,
        Schema::CAPTION         => $fields[ Schema::CAPTION         ] ,
        MediaProp::CATALOGUE    => $fields[ MediaProp::CATALOGUE    ] ,
        MediaProp::COMPANIONS   => $fields[ MediaProp::COMPANIONS   ] ,
        MediaProp::NATURE       => $fields[ MediaProp::NATURE       ] ,
        Schema::ENCODING_FORMAT => $fields[ Schema::ENCODING_FORMAT ] ,
        Schema::SHA256          => $fields[ Schema::SHA256          ] ,
        Schema::WIDTH           => $fields[ Schema::WIDTH           ] ,
        Schema::HEIGHT          => $fields[ Schema::HEIGHT          ] ,
        Schema::CONTENT_URL     => $fields[ Schema::CONTENT_URL     ] ,
        Schema::EMBED_URL       => $fields[ Schema::EMBED_URL       ] ,
        Schema::EXPIRES         => $fields[ Schema::EXPIRES         ] ,
        Schema::DATE_PUBLISHED  => $fields[ Schema::DATE_PUBLISHED  ] ,
        MediaLinkField::POSITION =>
        [
            Field::FILTER => Filter::NUMBER ,
            Field::SCOPE  => Scope::EDGE ,
        ] ,
    ] ;
}
