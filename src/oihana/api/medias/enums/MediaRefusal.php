<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a gesture on a folder or a media is refused, when no rule of a catalogue breaks — that is {@see MediaRejection} — :
 * a right the caller has not, or a place that does not suit. A route answers it under `reason`.
 *
 * A `403` without a reason says that the caller may do nothing of this kind with the object.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaRefusal
{
    use ConstantsTrait ;

    /**
     * The caller may not change the owner, the author or the contributors of the media. A route answers `403`.
     */
    public const string ACCOUNTS = 'accounts' ;

    /**
     * The caller may not close the folder, nor open it, nor make a closed one there. A route answers `403`.
     */
    public const string CLOSING = 'closing' ;

    /**
     * The end asked for a link cannot be read, or is past. A route answers `422`.
     */
    public const string EXPIRES = 'expires' ;

    /**
     * The folder named is not one of the catalogue, or the folder moved would go into itself. A closed folder the caller
     * does not enter answers the same, for nobody to learn that it is there. A route answers `422`.
     */
    public const string FOREIGN_FOLDER = 'foreignFolder' ;

    /**
     * A folder of this name is already in the same place. A route answers `409`.
     */
    public const string NAME_TAKEN = 'nameTaken' ;

    /**
     * The folder holds folders or media : it is emptied before it is removed. A route answers `409`.
     */
    public const string NOT_EMPTY = 'notEmpty' ;

    /**
     * The caller sees the copies of the image, not its original. A route answers `403`.
     */
    public const string ORIGINAL = 'original' ;

    /**
     * Only a part of the file came : it is sent again. A route answers `400`.
     */
    public const string PARTIAL = 'partial' ;

    /**
     * The caller may not put the object in this place, or take it from where it is. A route answers `403`.
     */
    public const string PLACE = 'place' ;

    /**
     * The caller may not publish the media of the catalogue — nor send one into a catalogue that publishes at once. A
     * route answers `403`.
     */
    public const string PUBLISH = 'publish' ;

    /**
     * The caller may not change the rights of use of the media. A route answers `403`.
     */
    public const string RIGHTS_OF_USE = 'rightsOfUse' ;

    /**
     * The caller may not send files into the catalogue. A route answers `403`.
     */
    public const string UPLOAD = 'upload' ;
}
