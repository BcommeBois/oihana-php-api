<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a change of a catalogue is refused, though its fields can be read : the reason a
 * {@see \oihana\api\medias\exceptions\MediaCatalogueRefusedException} carries. A field that cannot be read is an
 * `InvalidArgumentException`, not a refusal.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCatalogueRefusal
{
    use ConstantsTrait ;

    /**
     * The catalogue names sites whose media the media library does not take ({@see \oihana\api\medias\embeds\MediaEmbeds}) :
     * they are named with the refusal. A route answers `422`.
     */
    public const string EMBEDS = 'embeds' ;

    /**
     * A catalogue already has the key. A route answers `409`.
     */
    public const string EXISTS = 'exists' ;

    /**
     * The caller does not manage the catalogue : he only reads it, or sends files into it. A route answers `403`.
     */
    public const string MANAGE = 'manage' ;

    /**
     * The catalogue names types of file the media library does not take ({@see \oihana\api\medias\MediaTypes}) :
     * they are named with the refusal. A route answers `422`.
     */
    public const string MIME_TYPES = 'mimeTypes' ;

    /**
     * The catalogue still holds records, in the trash or not : it is not destroyed.
     */
    public const string NOT_EMPTY = 'notEmpty' ;

    /**
     * Properties of media name the catalogue, or would no longer hold if it changed : they are named with the refusal.
     */
    public const string PROPERTIES = 'properties' ;

    /**
     * The catalogue is protected : its rules and its storage do not change through a route, and it is neither emptied
     * nor destroyed while the flag is set.
     */
    public const string PROTECTED = 'protected' ;

    /**
     * Media of the catalogue are in properties that need them ({@see MediaPropertyField::REQUIRED}) : it is neither emptied
     * nor destroyed. Its message names the properties.
     */
    public const string REQUIRED_PROPERTY = 'requiredProperty' ;

    /**
     * The key is reserved ({@see \oihana\api\medias\MediaCatalogues}) : no new catalogue takes it — a client uses it
     * for a page of its own. A route answers `422`.
     */
    public const string RESERVED = 'reserved' ;

    /**
     * The caller may not change the rules of a catalogue.
     */
    public const string RULES = 'rules' ;

    /**
     * The catalogue takes images, names no size for their copies and does not say it makes none (`copies` on `none`) :
     * its images would have no copy to be shown by. A route answers `422`.
     */
    public const string SIZES = 'sizes' ;

    /**
     * The caller may not change the storage of a catalogue.
     */
    public const string STORAGE = 'storage' ;

    /**
     * The catalogue is a system catalogue : it is neither archived, nor emptied, nor destroyed while the flag is set.
     */
    public const string SYSTEM = 'system' ;
}
