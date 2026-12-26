<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaRelation ;

/**
 * Returns the default binds of a model whose records show media ({@see mediaPropertyRelation()}) : no catalogue is readable.
 *
 * The relation names the catalogues the caller reads, and only the controller of the resource knows them. Without a default,
 * whatever reads the model on its own — a command, another service — is refused by the base, since the bind has no value. With
 * it, the record is read, and its media are `null`. The catalogues a controller binds take the place of the default.
 *
 * ```php
 * AQL::BINDS => mediaRelationBinds() ,
 * AQL::EDGES => [ 'cover' => mediaPropertyRelation( 'shopHasMedia' , 'cover' , '/medias' ) ] ,
 * ```
 *
 * @return array<string, list<string>>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaRelationBinds() :array
{
    return [ MediaRelation::BIND => [] ] ;
}
