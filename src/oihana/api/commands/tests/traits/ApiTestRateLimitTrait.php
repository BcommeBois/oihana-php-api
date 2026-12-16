<?php

namespace oihana\api\commands\tests\traits ;

use Symfony\Component\Console\Style\SymfonyStyle ;

/**
 * Emptying the rate-limit counters before a live test command runs.
 *
 * Kept apart from {@see ApiTestPreflightTrait} on purpose : trying the door needs
 * an HTTP client, this needs a Memcached one, and a command that does the first
 * does not necessarily hold a cache — `BusinessAuditThingsCommand` reads surfaces
 * and never empties a counter.
 *
 * Consumes `oihana\memcached\traits\MemcachedInitTrait` (`$memcached`) — the host
 * command must compose it too.
 *
 * @package oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
trait ApiTestRateLimitTrait
{
    /**
     * Empties the rate-limit counters, so a run is not throttled by the one before.
     *
     * A command that hits the same surface forty times in ten seconds looks exactly
     * like something to throttle. Without this, the second run of the day answers
     * `429` on assertions that are perfectly fine.
     *
     * 🚨 **It does nothing at all when the cache was never wired, and that is how it
     * once went unnoticed** : the command's definition has to pass the shared
     * Memcached instance. The announcement below is the **only evidence** it did —
     * a run that never prints that line is a run whose counters were never cleared,
     * whatever the code seems to say. Which is why `$announce` is left true at the
     * start of a run, and silenced only mid-way, where the line would be repeated.
     *
     * @param bool $announce Whether to say so. A run says it once at the start ; a
     *                       step that resets the counters mid-way says nothing, or
     *                       the report drowns in it.
     */
    protected function resetRateLimitCounters( SymfonyStyle $io , bool $announce = true ) :void
    {
        if( $this->memcached === null )
        {
            return ;
        }

        $this->memcached->flush() ;

        if( $announce )
        {
            $io->writeln( '  <info>✓</info> Memcached flushed (rate-limit counters reset)' ) ;
        }
    }
}
