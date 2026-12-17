<?php

namespace oihana\api\medias ;

/**
 * What a run of the copies did : the copies made, those already there, and the failures.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaCopiesRun
{
    /**
     * Creates the report.
     *
     * @param int          $made     The copies made.
     * @param int          $present  The copies already there.
     * @param list<string> $failures A line by copy that could not be made : the media, the size, the format, the cause.
     */
    public function __construct
    (
        public int   $made     = 0 ,
        public int   $present  = 0 ,
        public array $failures = []
    )
    {
    }
}
