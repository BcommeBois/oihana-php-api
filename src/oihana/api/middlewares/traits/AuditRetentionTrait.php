<?php

namespace oihana\api\middlewares\traits;

use oihana\api\middlewares\AuditLog;

use org\iso\Iso8601Format;

/**
 * Gives an end to the traces a class writes itself in the audit, as {@see AuditLog} does for the ones of the routes.
 *
 * With {@see self::PURGE_AFTER}, a number of days, a trace carries the date it is removed, {@see AuditLog::PURGE_AT} : the
 * TTL index of the audit removes it that day. Without it, or with `0`, a trace is kept for ever.
 *
 * ```php
 * // In the constructor
 * $this->initializePurgeAfter( $init ) ;
 *
 * // When the trace is written
 * $this->auditLogsModel->insert([ Arango::DOC => $this->withPurgeAt( $doc ) ]) ;
 * ```
 *
 * @package oihana\api\middlewares\traits
 * @author  Marc Alcaraz
 */
trait AuditRetentionTrait
{
    /**
     * `$init` key carrying the days a trace is kept before it is purged ; 0 keeps it.
     */
    public const string PURGE_AFTER = 'purgeAfter' ;

    /**
     * The seconds of a day.
     */
    private const int DAY_SECONDS = 86400 ;

    /**
     * The days a trace is kept ; 0 keeps it.
     */
    protected int $purgeAfter = 0 ;

    /**
     * Sets how long the traces are kept.
     *
     * @param array<string, mixed> $init The options of the class : {@see self::PURGE_AFTER}.
     *
     * @return static
     */
    protected function initializePurgeAfter( array $init = [] ) :static
    {
        $purgeAfter = $init[ self::PURGE_AFTER ] ?? 0 ;

        $this->purgeAfter = is_int( $purgeAfter ) ? $purgeAfter : 0 ;

        return $this ;
    }

    /**
     * Returns a trace with the date it is removed, or as it is when the traces are kept for ever.
     *
     * @param array<string, mixed> $trace The trace.
     *
     * @return array<string, mixed>
     */
    protected function withPurgeAt( array $trace ) :array
    {
        if( $this->purgeAfter > 0 )
        {
            $trace[ AuditLog::PURGE_AT ] = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + $this->purgeAfter * self::DAY_SECONDS ) ;
        }

        return $trace ;
    }
}
