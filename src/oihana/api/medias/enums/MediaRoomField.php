<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of the `result` of a line of the journal of the media library ({@see \oihana\api\medias\MediaHistory}).
 *
 * ```json
 * "result" : { "case" : "alert" , "freeBytes" : 19327352832 , "totalBytes" : 268435456000 , "limitBytes" : 26843545600 }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaRoomField
{
    use ConstantsTrait ;

    /**
     * The case of an email : a value of {@see MediaRoomCase}.
     */
    public const string CASE = 'case' ;

    /**
     * The bytes free on the disk of a storage.
     */
    public const string FREE_BYTES = 'freeBytes' ;

    /**
     * The threshold the room is read against : the `alertFreeBytes` or the `minFreeBytes` of a storage, the
     * `maxTotalBytes` of a catalogue.
     */
    public const string LIMIT_BYTES = 'limitBytes' ;

    /**
     * When the alert began : the Unix time of the first email of an alert that lasts, kept by each email that follows.
     */
    public const string SINCE = 'since' ;

    /**
     * The bytes of the disk of a storage.
     */
    public const string TOTAL_BYTES = 'totalBytes' ;

    /**
     * The bytes the files take : those of a storage, or those of a catalogue, its trash included.
     */
    public const string USED_BYTES = 'usedBytes' ;
}
