<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The names a resource uses to show its media in its own record — one field by property, read through the links
 * ({@see \oihana\api\medias\helpers\mediaPropertyRelation()}) : the bind variable of the readable catalogues, and the
 * options of a controller that uses {@see \oihana\api\medias\controllers\traits\MediaRelationTrait}.
 *
 * ```php
 * new ShopsController( $container ,
 * [
 *     MediaRelation::CATALOGUES => Catalogues::class ,
 *     MediaRelation::FIELDS     => [ 'cover' , 'photos' ] ,
 *     MediaRelation::OBJECT     => '/medias' ,
 * ]) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaRelation
{
    use ConstantsTrait ;

    /**
     * The bind variable that holds the catalogues the caller reads, in the rule of every media relation.
     */
    public const string BIND = 'mediaRelationCatalogues' ;

    /**
     * The option of the register of the catalogues : an instance, or its service in the container.
     */
    public const string CATALOGUES = 'mediaCatalogues' ;

    /**
     * The option of the fields of the record that hold media : a list of names.
     */
    public const string FIELDS = 'mediaRelationFields' ;

    /**
     * The option of the object the capabilities of the catalogues are given on — the path of the media library,
     * `/medias` —, whatever the object of the controller of the resource.
     */
    public const string OBJECT = 'mediaRelationObject' ;

    /**
     * The absolute address of the route that reads a file without a token — `https://api.example.org/files` — : a
     * published media of a public catalogue is shown with its public addresses. Optional : without it, every address
     * keeps its token.
     */
    public const string PUBLIC_URL = 'mediaRelationPublicUrl' ;
}
