<?php

namespace oihana\api\help ;

/**
 * What an import did, or would do, of a guide ({@see HelpImporter}).
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
final readonly class HelpImportGuide
{
    /**
     * Creates the account.
     *
     * @param string       $outcome   One of {@see HelpImportOutcome}.
     * @param list<string> $languages The languages it is written in, when it enters.
     * @param int          $images    How many images it shows, when it enters.
     * @param list<string> $different What belongs to the guide and is not as in the folder, when it receives a new draft : its
     *                                subject, its color, its pages, its readers. The import does not change them.
     * @param string|null  $reason    Why it is refused.
     * @param int          $icons     How many icons it shows among its words, when it enters.
     * @param bool         $closed    Whether nobody reads it, when it enters : its readers are to be chosen.
     */
    public function __construct
    (
        public string  $outcome ,
        public array   $languages = [] ,
        public int     $images    = 0 ,
        public array   $different = [] ,
        public ?string $reason    = null ,
        public int     $icons     = 0 ,
        public bool    $closed    = false
    )
    {
    }
}
