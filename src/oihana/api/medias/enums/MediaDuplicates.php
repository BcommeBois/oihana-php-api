<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What a catalogue does when a file it already holds — the same SHA-256 hash — enters again.
 *
 * The file is stored once in every case ; the rule decides the record.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaDuplicates
{
    use ConstantsTrait ;

    /**
     * One more record, sharing the stored file : two entries may have different names, captions, attachments. The default.
     */
    public const string ALLOW = 'allow' ;

    /**
     * The entry is refused, as a duplicate.
     */
    public const string REFUSE = 'refuse' ;

    /**
     * The record that already holds the file is returned, and none is written.
     */
    public const string REUSE = 'reuse' ;
}
