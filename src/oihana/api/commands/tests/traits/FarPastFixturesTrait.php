<?php

namespace oihana\api\commands\tests\traits ;

/**
 * The age of the fixtures of a test command that runs a real command on every old row of a collection.
 *
 * A command that anonymizes or purges takes a number of days, and every row older than it. The test runs it for real, on the
 * collection that also holds the real rows : the threshold is the only thing that keeps them apart.
 *
 * 🚨 **A threshold of a few days reaches the real rows**, and what is anonymized or purged never comes back. The fixtures are
 * therefore dated much earlier than any real row can be, and the threshold falls between the two :
 *
 * | Rows          | Age                 | Taken |
 * |---------------|---------------------|-------|
 * | the old ones  | 20 000 days         | yes   |
 * | the threshold | 10 000 days         |       |
 * | the real ones | a few years at most | no    |
 *
 * @package oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
trait FarPastFixturesTrait
{
    /**
     * How many days ago the fixtures the command must take are dated : about fifty-five years.
     */
    public const int FIXTURE_AGE_DAYS = 20000 ;

    /**
     * The threshold given to the command, in days : about twenty-seven years, older than any real row.
     */
    public const int FIXTURE_THRESHOLD_DAYS = 10000 ;
}
