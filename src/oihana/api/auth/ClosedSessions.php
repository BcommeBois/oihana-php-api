<?php

namespace oihana\api\auth ;

/**
 * What {@see SessionsCloser::close()} did.
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
readonly class ClosedSessions
{
    /**
     * Creates the result of a closing.
     *
     * @param int          $sessions    The number of sessions closed.
     * @param int          $accounts    The number of accounts whose former access tokens are refused.
     * @param list<string> $sids        The identifiers the closed sessions have in Zitadel, each one once.
     * @param string|null  $keptAccount The key of the account that keeps the session it uses, if any.
     */
    public function __construct
    (
        public int     $sessions    = 0 ,
        public int     $accounts    = 0 ,
        public array   $sids        = [] ,
        public ?string $keptAccount = null
    )
    {}
}
