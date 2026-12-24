<?php

namespace oihana\api\medias ;

/**
 * What a run of the examinations did ({@see MediaDepositExaminer::run()}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaDepositsRun
{
    /**
     * Creates the report.
     *
     * @param array<string, int> $counts   How many deposits ended in each state, one of {@see \oihana\api\medias\enums\MediaDepositStatus}.
     * @param list<string>       $failures A line by deposit whose examination broke : its key and the cause.
     * @param string|null        $stopped  Why the examiner does not answer ; null when it does.
     * @param bool               $late     Whether a file has waited for it more than {@see MediaDepositExaminer::LATE_MINUTES}
     *                                     minutes : someone must know.
     */
    public function __construct
    (
        public array   $counts   = [] ,
        public array   $failures = [] ,
        public ?string $stopped  = null ,
        public bool    $late     = false
    )
    {
    }
}
