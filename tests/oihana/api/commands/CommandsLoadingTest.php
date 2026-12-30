<?php

namespace tests\oihana\api\commands ;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;

use Symfony\Component\Console\Command\Command;

/**
 * Loading-time smoke test for the `auth:*` commands and for the whole
 * end-to-end test base.
 *
 * Each command class is loaded via {@see ReflectionClass} so that PHP fully
 * resolves :
 *
 *  - the imports of the file (covering the case where a `use TraitName ;`
 *    inside the class declaration is missing a top-level
 *    `use Namespace\TraitName ;` import — PHP would only fail at class
 *    materialisation, NOT at compile time / php-lint),
 *  - the parent class (`oihana\commands\Kernel`),
 *  - every `use SomeTrait` statement inside the class body,
 *  - constants and property types.
 *
 * If any of those is wrong (missing import, unresolved trait, typoed parent),
 * `ReflectionClass::__construct` triggers a fatal autoload error that PHPUnit
 * surfaces as a failed test — the regression is caught the moment it lands.
 *
 * The test does NOT instantiate the commands (that would require a real DI
 * container with collections + models wired up). Instantiation lives in the
 * dedicated per-command tests.
 *
 * 🚨 **The perimeters are scanned, and that is the point of this file.** The
 * list used to be held by hand and it had holes : five of the twenty-six
 * `commands/auth` classes and twenty-two of the thirty-seven end-to-end command
 * classes were never loaded by it, every `business/` and `thesaurus/` command
 * among them. A command added to one of the scanned directories is guarded the
 * day it lands, which is what makes a trait extraction across this base safe :
 * **a trait conflict is a fatal at class load**, so nothing but loading the
 * class proves the composition holds.
 */
final class CommandsLoadingTest extends TestCase
{
    /**
     * The scanned directories, relative to `api/src`.
     *
     * Each one holds its command classes as `*Command.php` files ; the traits of
     * the base live in a `traits/` subdirectory and are not commands, so the
     * suffix tells them apart on its own. The list is explicit rather than
     * recursive, so a new family of commands is a deliberate addition here.
     *
     * @var string[]
     */
    private const array PERIMETERS =
    [
        'oihana/api/commands/auth' ,
        'oihana/api/commands/help' ,
        'oihana/api/commands/tests' ,
        'oihana/api/commands/tests/api' ,
        'oihana/api/commands/tests/auth' ,
    ] ;

    /**
     * How many command classes the guard covers.
     *
     * A scanner that quietly found nothing would leave every assertion below
     * unexecuted and the suite green — the very failure this file exists to
     * prevent. The figure is therefore pinned : adding a command is a
     * deliberate bump of this constant.
     */
    private const int EXPECTED_COMMANDS = 56 ;

    /**
     * @return array<string, array{0: string}>
     */
    public static function commandClassProvider() :array
    {
        $cases = [] ;

        foreach( self::PERIMETERS as $perimeter )
        {
            foreach( self::commandsOf( $perimeter ) as $fqn )
            {
                $cases[ $fqn ] = [ $fqn ] ;
            }
        }

        return $cases ;
    }

    public function testEveryScannedPerimeterHoldsCommands() :void
    {
        foreach( self::PERIMETERS as $perimeter )
        {
            $this->assertNotEmpty
            (
                self::commandsOf( $perimeter ) ,
                "No `*Command.php` found under src/$perimeter — the directory moved or was renamed, " .
                'and every command it used to hold is now unguarded.'
            ) ;
        }
    }

    public function testTheGuardCoversEveryCommandClass() :void
    {
        $covered = self::commandClassProvider() ;

        $this->assertCount
        (
            self::EXPECTED_COMMANDS ,
            $covered ,
            'The number of guarded command classes changed. Bump EXPECTED_COMMANDS once you have ' .
            'checked the new classes belong here : ' . implode( ', ' , array_keys( $covered ) )
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    #[DataProvider( 'commandClassProvider' )]
    public function testCommandClassLoadsViaReflection( string $fqn ) :void
    {
        $this->assertTrue
        (
            class_exists( $fqn ) ,
            "Class $fqn could not be autoloaded. Most likely cause : a `use SomeTrait ;` " .
            'inside the class is missing its top-level `use Namespace\\SomeTrait ;` import, ' .
            'or a parent / property type cannot be resolved. ' .
            'Run `composer dump-autoload` and re-run the test ; if it still fails, grep the ' .
            'file for `use \\w+Trait ;` statements that lack a matching top-level import.'
        ) ;

        $reflection = new ReflectionClass( $fqn ) ;

        $this->assertTrue
        (
            $reflection->isInstantiable() ,
            "Class $fqn must be instantiable (concrete, not abstract / interface / trait)."
        ) ;

        $this->assertTrue
        (
            $reflection->isSubclassOf( Command::class ) ,
            "Class $fqn must extend Symfony's Command (via oihana\\commands\\Kernel)."
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    #[DataProvider( 'commandClassProvider' )]
    public function testCommandClassResolvesAllItsTraits( string $fqn ) :void
    {
        // ReflectionClass::getTraitNames() walks every `use SomeTrait`
        // statement in the class body and triggers autoload for each
        // trait. If an import is missing the call dies with a fatal
        // "Trait X not found" — surfaced here as a clean assertion
        // failure instead of a runtime crash deep in production.
        $reflection = new ReflectionClass( $fqn ) ;
        $traits     = $reflection->getTraitNames() ;

        // Guard the test against `failOnRisky=true` for commands that
        // legitimately use no trait at all (e.g. AuthSetupCommand).
        // The mere fact that `getTraitNames()` returned proves the
        // class loaded — that is the entire contract we care about.
        $this->assertIsArray( $traits ) ;

        foreach( $traits as $traitName )
        {
            $this->assertTrue
            (
                trait_exists( $traitName ) ,
                "Class $fqn declares `use $traitName` but the trait cannot be resolved. " .
                'Check the top-level `use ...` imports of the command file.'
            ) ;
        }
    }

    /**
     * Returns the fully qualified names of the command classes a perimeter
     * holds, sorted.
     *
     * The PSR-4 root of the package — `oihana\api\` — mirrors its directory
     * under `src`, so the path IS the namespace.
     *
     * @return string[]
     */
    private static function commandsOf( string $perimeter ) :array
    {
        $files = glob( self::sourceRoot() . '/' . $perimeter . '/*Command.php' ) ?: [] ;

        $namespace = str_replace( '/' , '\\' , $perimeter ) ;

        $found = array_map
        (
            static fn( string $file ) :string => $namespace . '\\' . basename( $file , '.php' ) ,
            $files
        ) ;

        sort( $found ) ;

        return $found ;
    }

    private static function sourceRoot() :string
    {
        return dirname( __DIR__ , 4 ) . '/src' ;
    }
}
