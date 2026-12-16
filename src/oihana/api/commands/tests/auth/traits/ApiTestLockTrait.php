<?php

namespace oihana\api\commands\tests\auth\traits ;

use ReflectionException;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use oihana\commands\traits\LockCommandTrait;

/**
 * One lock, shared by every integration command that sweeps fixtures.
 *
 * Those commands seed their fixtures straight into the collections and remove
 * them again on a prefix. The prefixes overlap — a sweep keyed on `__test_`
 * matches `__test_apt_` too — and several commands write in the same
 * collections, so two runs at the same time delete each other's fixtures and
 * answer red on steps that have nothing wrong with them.
 *
 * Holding the SAME lock name makes them mutually exclusive : the second run
 * says so and stops, instead of sabotaging the first. A lock per command (the
 * default name) would not do, since the collision is between commands.
 *
 * @package oihana\api\commands\tests\auth\traits
 * @author  Marc Alcaraz
 */
trait ApiTestLockTrait
{
    use LockCommandTrait ;

    /**
     * The name every fixture-sweeping integration command locks on.
     */
    public const string FIXTURES_LOCK = 'api:tests:fixtures' ;

    /**
     * Acquires the shared fixtures lock.
     *
     * @param InputInterface  $input
     * @param OutputInterface $output
     *
     * @return bool `false` when another sweeping command is already running, so
     *              the caller returns without touching a single collection.
     *
     * @throws ReflectionException
     */
    protected function acquireFixturesLock( InputInterface $input , OutputInterface $output ) :bool
    {
        return $this->acquireLock( $input , $output , self::FIXTURES_LOCK ) ;
    }
}
