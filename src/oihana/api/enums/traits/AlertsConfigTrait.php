<?php

namespace oihana\api\enums\traits;

/**
 * Configuration constants of the alerts sent by email when a scheduled job fails or finds a drift.
 *
 * Read in the alerts section of the configuration : `enabled`, `environment` (the instance named in capitals at
 * the head of every alert : STAGING, PRODUCTION), `machine` (the name of the machine, printed before its system
 * name) and `emails` (the recipients, {@see EmailsTrait::EMAILS}).
 *
 * Composed into {@see ConfigTrait}; consumers reach these through the enum that uses ConfigTrait
 * (e.g. `Config::ENVIRONMENT`).
 *
 * @package oihana\api\enums\traits
 * @author  Marc Alcaraz
 */
trait AlertsConfigTrait
{
    public const string ALERTS      = 'alerts'      ;
    public const string ENVIRONMENT = 'environment' ;
    public const string MACHINE     = 'machine'     ;
}
