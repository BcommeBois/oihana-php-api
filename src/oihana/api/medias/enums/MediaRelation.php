<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The names a resource uses to show its media in its own record — one field by property, read through the links
 * ({@see \oihana\api\medias\helpers\mediaPropertyRelation()}) : the bind variable of the readable catalogues, and the
 * options of a controller that uses {@see \oihana\api\medias\controllers\traits\MediaRelationTrait}, or
 * {@see \oihana\api\medias\controllers\traits\MediaPropertyWriteTrait} to write them.
 *
 * ```php
 * new ShopsController( $container ,
 * [
 *     MediaRelation::CATALOGUES => Catalogues::class ,
 *     MediaRelation::FIELDS     => [ 'cover' , 'photos' ] ,
 *     MediaRelation::OBJECT     => '/medias' ,
 *     MediaRelation::SHORT      => [ 'category.icon' ] ,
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
     * The option of the links a controller writes : a {@see \oihana\api\medias\MediaAttacher}, or its service in the container.
     */
    public const string ATTACHER = 'mediaAttacher' ;

    /**
     * The bind variable that holds the catalogues the caller reads, in the rule of every media relation.
     */
    public const string BIND = 'mediaRelationCatalogues' ;

    /**
     * The option of the register of the catalogues : an instance, or its service in the container.
     */
    public const string CATALOGUES = 'mediaCatalogues' ;

    /**
     * The option of the fields of the record that hold media : a list of names. The media of a record held by another one
     * is given by its path, `category.icon` — through an object or a list of them.
     */
    public const string FIELDS = 'mediaRelationFields' ;

    /**
     * The option of the media of the records a record holds, read once it is : the model of these records, by path, under the
     * property that holds one media — `[ 'icon' => [ 'roles' => 'model:roles' ] ]`. Optional
     * ({@see \oihana\api\medias\controllers\traits\MediaHeldTrait}).
     */
    public const string HELD = 'mediaRelationHeld' ;

    /**
     * The option of what reads the media of {@see self::HELD} : a {@see \oihana\api\medias\MediaHeldReader}, or its service
     * in the container.
     */
    public const string HELD_READER = 'mediaHeldReader' ;

    /**
     * The option of the object the capabilities of the catalogues are given on — the path of the media library,
     * `/medias` —, whatever the object of the controller of the resource.
     */
    public const string OBJECT = 'mediaRelationObject' ;

    /**
     * The option of the catalogues everybody reads in the records of this controller, a visitor without an account too : a list
     * of keys. Only their public media are shown ({@see \oihana\api\medias\helpers\mediaIsPublic()}), the same to everybody.
     * It opens these records only : neither the media library, nor the choice of a media. Optional.
     */
    public const string OPEN = 'mediaRelationOpen' ;

    /**
     * The option of the photo of the persons a controller shows : a {@see \oihana\api\medias\MediaPortraits}, or its service in
     * the container. Optional ({@see \oihana\api\medias\controllers\traits\MediaPortraitTrait}).
     */
    public const string PORTRAITS = 'mediaPortraits' ;

    /**
     * The absolute address of the route that reads a file without a token — `https://api.example.org/files` — : a
     * published media of a public catalogue is shown with its public addresses. Optional : without it, every address
     * keeps its token.
     */
    public const string PUBLIC_URL = 'mediaRelationPublicUrl' ;

    /**
     * The option of what becomes of a media that leaves its resource : a {@see \oihana\api\medias\MediaReleaser}, or its
     * service in the container. Optional : without it, every media stays in the media library.
     */
    public const string RELEASER = 'mediaReleaser' ;

    /**
     * The option of the type of the resource a controller writes : a {@see \oihana\api\medias\MediaResource}, or its key in
     * the register given under {@see self::RESOURCES}.
     */
    public const string RESOURCE = 'mediaResource' ;

    /**
     * The option of the register of the types of resource : an instance, or its service in the container.
     */
    public const string RESOURCES = 'mediaResources' ;

    /**
     * The option of the fields whose media are shown in their short form ({@see \oihana\api\medias\helpers\mediaShortForm()}) :
     * a list of names or of paths, as {@see self::FIELDS}. A field named in both is short. Optional.
     */
    public const string SHORT = 'mediaRelationShort' ;
}
