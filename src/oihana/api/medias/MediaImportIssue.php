<?php

namespace oihana\api\medias ;

/**
 * What an import could not do for a media, and why ({@see MediaImport}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaImportIssue
{
    /**
     * Creates an issue.
     *
     * @param string $name    The name of the media, for a person to know it.
     * @param string $message What happened, in a sentence.
     * @param string $reason  The reason, one of {@see \oihana\api\medias\enums\MediaRejection} ; empty when there is none.
     */
    public function __construct
    (
        public string $name ,
        public string $message ,
        public string $reason = ''
    )
    {
    }
}
