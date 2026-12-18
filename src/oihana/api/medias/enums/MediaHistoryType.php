<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The kinds of the lines of the journal of the media library ({@see \oihana\api\medias\MediaHistory}) : the
 * `additionalType` of each `CheckAction`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaHistoryType
{
    use ConstantsTrait ;

    /**
     * A measure of the room of a storage or of a catalogue.
     */
    public const string ROOM = 'room' ;

    /**
     * An email about the room that left : its case is a value of {@see MediaRoomCase}.
     */
    public const string ROOM_ALERT = 'roomAlert' ;
}
