<?php

namespace tests\oihana\api\commands\tests;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

use PHPUnit\Framework\TestCase;

use oihana\api\commands\tests\auth\traits\ApiTestLockTrait;

use function oihana\reflect\helpers\hasTrait;

/**
 * Locks the mutual exclusion of every integration command that sweeps fixtures.
 *
 * Those commands seed straight into the collections and sweep on a prefix. The
 * prefixes overlap — a sweep keyed on `__test_` matches `__test_apt_` too — and
 * several of them write in the same collections, so two runs at the same time
 * delete each other's fixtures and answer red on steps that are perfectly fine.
 *
 * Holding one shared lock makes them exclusive. Nothing in the language says a
 * command that sweeps must take it, so this test says it :
 *
 * - every source under `commands/tests` that holds a sweep is in the table
 *   below, so one more sweeping command cannot be written without being
 *   locked. R-f2 widened the detection — a sweep now shows either as a call
 *   to `ArangoTestFixturesTrait` or as the AQL written out by hand — and the
 *   table grew from nine to **ten** : `AuthTestProfilesCommand` seeds `people`
 *   under `__test_owner_`, which five other commands match with their own
 *   `__test_`, and it was running unlocked ;
 * - every class in the table composes the trait and calls it ;
 * - none of them locks under its own name, which would leave the collision wide
 *   open while looking protected.
 *
 * @package tests\oihana\api\commands\tests
 * @author  Marc Alcaraz
 */
final class ApiTestFixturesLockTest extends TestCase
{
    /**
     * Every command that removes documents on a prefix.
     *
     * @var array<class-string>
     */
    private const array SWEEPING_COMMANDS =
    [
        \oihana\api\commands\tests\auth\AuthTestIdentitiesCommand::class ,
        \oihana\api\commands\tests\auth\AuthTestProfilesCommand::class ,
    ] ;

    /**
     * What a prefix sweep looks like, whichever way a command reaches for one.
     *
     * 🔑 **Both forms count, and that is deliberate.** Since R-f2 the query lives
     * in `ArangoTestFixturesTrait`, so a command sweeps by *calling* it — but a
     * command writing the AQL out by hand again is exactly the regression this
     * test exists for, and it would then sweep unlocked. Either trace puts a
     * command in scope.
     *
     * @var string[]
     */
    private const array SWEEP_SIGNATURES =
    [
        'removeTestPrefixed(' ,
        'sweepDanglingEdges(' ,
        'sweepTestPrefixed(' ,
        'REMOVE d IN @@collection' ,
        'REMOVE e IN @@collection' ,
    ] ;

    /**
     * The commands directory, read as source.
     */
    private const string COMMANDS_PATH = __DIR__ . '/../../../../../src/oihana/api/commands/tests' ;

    /**
     * A command that sweeps and is not in the table would run unlocked.
     */
    public function testEverySweepingCommandIsListed() :void
    {
        $listed = [] ;

        foreach ( self::SWEEPING_COMMANDS as $class )
        {
            $listed[] = ( new ReflectionClass( $class ) )->getShortName() ;
        }

        $found = [] ;

        foreach ( $this->commandSources() as $name => $source )
        {
            foreach ( self::SWEEP_SIGNATURES as $signature )
            {
                if ( str_contains( $source , $signature ) )
                {
                    $found[] = $name ;
                    break ;
                }
            }
        }

        sort( $listed ) ;
        sort( $found ) ;

        $this->assertSame
        (
            $listed ,
            $found ,
            'A command sweeping fixtures is missing from SWEEPING_COMMANDS (or listed without sweeping).' ,
        ) ;
    }

    /**
     * The trait brings the shared name — a command without it cannot take it.
     */
    public function testEverySweepingCommandComposesTheLockTrait() :void
    {
        foreach ( self::SWEEPING_COMMANDS as $class )
        {
            $this->assertTrue
            (
                hasTrait( new ReflectionClass( $class ) , ApiTestLockTrait::class ) ,
                $class . ' does not compose ApiTestLockTrait.' ,
            ) ;
        }
    }

    /**
     * Composing the trait proves nothing on its own : the run must take the lock.
     */
    public function testEverySweepingCommandAcquiresTheSharedLock() :void
    {
        $sources = $this->commandSources() ;

        foreach ( self::SWEEPING_COMMANDS as $class )
        {
            $name = ( new ReflectionClass( $class ) )->getShortName() ;

            $this->assertStringContainsString
            (
                '$this->acquireFixturesLock(' ,
                $sources[ $name ] ?? '' ,
                $name . ' never acquires the shared fixtures lock.' ,
            ) ;
        }
    }

    /**
     * `acquireLock()` without a name locks on the command's own name, so two
     * different commands would both believe they are protected.
     */
    public function testNoSweepingCommandLocksUnderItsOwnName() :void
    {
        $sources = $this->commandSources() ;

        foreach ( self::SWEEPING_COMMANDS as $class )
        {
            $name = ( new ReflectionClass( $class ) )->getShortName() ;

            $this->assertStringNotContainsString
            (
                '$this->acquireLock(' ,
                $sources[ $name ] ?? '' ,
                $name . ' locks under its own name instead of the shared one.' ,
            ) ;
        }
    }

    /**
     * Reads every command source once, keyed by its short class name.
     *
     * @return array<string,string>
     */
    private function commandSources() :array
    {
        $sources  = [] ;
        $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::COMMANDS_PATH ) ) ;

        /** @var SplFileInfo $file */
        foreach ( $iterator as $file )
        {
            if ( !$file->isFile() || $file->getExtension() !== 'php' )
            {
                continue ;
            }

            if ( !str_ends_with( $file->getBasename( '.php' ) , 'Command' ) )
            {
                continue ;
            }

            $sources[ $file->getBasename( '.php' ) ] = (string) file_get_contents( $file->getPathname() ) ;
        }

        return $sources ;
    }
}
