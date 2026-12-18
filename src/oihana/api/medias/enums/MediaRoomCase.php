<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The cases of an email about the room of the media library ({@see \oihana\api\medias\MediaRoomAlerter}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaRoomCase
{
    use ConstantsTrait ;

    /**
     * The room is under the threshold of the alert : a storage under its `alertFreeBytes`, a catalogue that takes
     * {@see \oihana\api\medias\MediaDoctor::ALERT_RATIO} of its room.
     */
    public const string ALERT = 'alert' ;

    /**
     * The room is back above the threshold of the alert, after an alert or a refusal.
     */
    public const string NORMAL = 'normal' ;

    /**
     * A file was refused for want of room : `507`, {@see MediaRejection::STORAGE_FULL} or
     * {@see MediaRejection::CATALOGUE_FULL}.
     */
    public const string REFUSED = 'refused' ;
}
