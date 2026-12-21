<?php

namespace oihana\api\enums\traits;

/**
 * Configuration constants for the SMTP mail transport (`[smtp]` section).
 *
 * Composed into {@see ConfigTrait}; consumers reach these through the
 * enum that uses ConfigTrait (e.g. `Config::FROM`).
 *
 * @package oihana\api\enums\traits
 * @author  Marc Alcaraz
 */
trait SMTPTrait
{
    public const string SMTP      = 'smtp'      ;
    public const string HOST      = 'host'      ;
    public const string PORT      = 'port'      ;
    public const string USERNAME  = 'username'  ;
    public const string PASSWORD  = 'password'  ;
    public const string FROM      = 'from'      ;
    public const string FROM_NAME = 'fromName'  ;
    public const string SECURE    = 'secure'    ;
    public const string DSN       = 'dsn'       ;
    public const string TIMEOUT   = 'timeout'   ;
}
