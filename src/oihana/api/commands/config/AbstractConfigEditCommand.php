<?php

namespace oihana\api\commands\config ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\config\ConfigDiff;
use oihana\api\config\ConfigLocalEditor;
use oihana\api\config\ConfigManifest;
use oihana\api\config\ConfigManifestLoader;
use oihana\api\config\ConfigWizard;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Style\SymfonyStyle;

use function oihana\files\path\canonicalizePath;

/**
 * Shared base for the two commands that edit the per-environment overlay
 * (`config:init` and `config:set`).
 *
 * Both edit ONLY `config.local.toml`; the rendered, merged `config.toml`
 * remains the build pipeline's job (`bun refresh`). This base owns everything
 * they have in common: resolving the three file paths (overlay / reference
 * template / manifest), loading the editor + manifest + flattened template
 * defaults, and the interactive building blocks — prompting one field
 * (current value shown, secrets masked, keyboard input hidden for secrets,
 * Enter to keep, never writing a blank), rendering a recap, and picking a
 * field through a section → field menu.
 *
 * The reference template is loaded for two reasons only: to show an example
 * hint on a not-yet-set field, and to coerce a typed answer to the right
 * scalar type (bool / int / string). It is never written to.
 *
 * @package oihana\api\commands\config
 * @author  Marc Alcaraz
 */
abstract class AbstractConfigEditCommand extends Kernel
{
    /**
     * @param string|null         $name
     * @param Container           $container
     * @param array<string,mixed> $init
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->overlayPath   = is_string( $init[ self::OVERLAY_PATH   ] ?? null ) ? $init[ self::OVERLAY_PATH   ] : '' ;
        $this->referencePath = is_string( $init[ self::REFERENCE_PATH ] ?? null ) ? $init[ self::REFERENCE_PATH ] : '' ;
        $this->manifestPath  = is_string( $init[ self::MANIFEST_PATH  ] ?? null ) ? $init[ self::MANIFEST_PATH  ] : '' ;
    }

    /**
     * Init key for the overlay path (`config.local.toml`, the only file written).
     */
    public const string OVERLAY_PATH = 'overlayPath' ;

    /**
     * Init key for the reference template path (read for examples + types).
     */
    public const string REFERENCE_PATH = 'referencePath' ;

    /**
     * Init key for the `config.manifest.toml` path.
     */
    public const string MANIFEST_PATH = 'manifestPath' ;

    protected string $overlayPath   = '' ;
    protected string $referencePath = '' ;
    protected string $manifestPath  = '' ;

    /**
     * The loaded manifest (set by {@see self::loadContext()}).
     */
    protected ConfigManifest $manifest ;

    /**
     * The overlay editor (set by {@see self::loadContext()}).
     */
    protected ConfigLocalEditor $editor ;

    /**
     * The presentation / coercion helper (set by {@see self::loadContext()}).
     */
    protected ConfigWizard $wizard ;

    /**
     * Flattened reference (template) values, keyed by dotted path. Drives the
     * example hints and the answer type-coercion.
     *
     * @var array<string,mixed>
     */
    protected array $referenceValues = [] ;

    // =========================================================================
    // Context
    // =========================================================================

    /**
     * Loads the manifest, builds the editor + wizard, and flattens the
     * reference template defaults. Call once at the top of `execute()`.
     *
     * @throws \Devium\Toml\TomlError
     * @throws \RuntimeException When the manifest cannot be read.
     */
    protected function loadContext() :void
    {
        $this->manifest = new ConfigManifestLoader()->fromFile( $this->manifestPath ) ;
        $this->editor   = new ConfigLocalEditor() ;
        $this->wizard   = new ConfigWizard( $this->manifest ) ;

        if( $this->referencePath !== '' && is_file( $this->referencePath ) )
        {
            $reference             = $this->editor->load( $this->referencePath ) ;
            $this->referenceValues = new ConfigDiff()->flattenValues( $reference ) ;
        }
    }

    /**
     * The ordered prompt list. Falls back to the template's `required ∪
     * sensitive` paths when the manifest declares no explicit `prompt`.
     *
     * @return list<string>
     */
    protected function promptPaths() :array
    {
        $prompt = $this->manifest->prompt() ;

        if( $prompt !== [] )
        {
            return $prompt ;
        }

        $fallback = [] ;

        foreach( array_keys( $this->referenceValues ) as $path )
        {
            if( $this->manifest->isRequired( $path ) || $this->manifest->isSensitive( $path ) )
            {
                $fallback[] = $path ;
            }
        }

        return $fallback ;
    }

    // =========================================================================
    // Interactive building blocks
    // =========================================================================

    /**
     * Prompts for a single field and returns the (possibly unchanged) overlay.
     * Shows the current value (secrets masked), hides keyboard input for
     * secrets, keeps the value on empty input, and never writes a blank.
     *
     * @param array<array-key,mixed> $overlay
     *
     * @return array<array-key,mixed>
     */
    protected function promptField( SymfonyStyle $io , array $overlay , string $path ) :array
    {
        $current   = $this->editor->get( $overlay , $path ) ;
        $reference = $this->referenceValues[ $path ] ?? null ;
        $hidden    = $this->manifest->isHidden( $this->manifest->leafOf( $path ) ) ;

        $shown = $this->wizard->display( $path , $current ) ;
        $hint  = $this->manifest->isBlank( $current ) ? $this->wizard->exampleHint( $path , $reference ) : '' ;

        $line = '  <info>' . $path . '</info> — current: <comment>' . $shown . '</comment>' ;
        if( $hint !== '' )
        {
            $line .= ' <comment>(e.g. ' . $hint . ')</comment>' ;
        }
        $io->writeln( $line ) ;

        $question = '  new value' . ( $hidden ? ' (hidden)' : '' ) . ' — Enter to keep' ;
        $answer   = $hidden ? $io->askHidden( $question ) : $io->ask( $question ) ;

        if( !is_string( $answer ) || trim( $answer ) === '' )
        {
            return $overlay ; // keep — never write a blank
        }

        return $this->editor->set( $overlay , $path , $this->wizard->coerce( trim( $answer ) , $reference ?? $current ) ) ;
    }

    /**
     * Renders a recap table of the given paths with their current values
     * (secrets masked).
     *
     * @param array<array-key,mixed> $overlay
     * @param list<string>           $paths
     */
    protected function renderRecap( SymfonyStyle $io , array $overlay , array $paths ) :void
    {
        $rows = [] ;

        foreach( $paths as $path )
        {
            $rows[] = [ $path , $this->wizard->display( $path , $this->editor->get( $overlay , $path ) ) ] ;
        }

        $io->section( 'Overlay recap (secrets masked)' ) ;
        $io->table( [ 'Key' , 'Value' ] , $rows ) ;
    }

    /**
     * Recap + confirm loop: shows the recap, then offers to write, edit a
     * field (looping back), or quit. Returns the final overlay to write, or
     * null when the user quits without writing.
     *
     * @param array<array-key,mixed> $overlay
     * @param list<string>           $paths
     *
     * @return array<array-key,mixed>|null
     */
    protected function reviewLoop( SymfonyStyle $io , array $overlay , array $paths ) :?array
    {
        $write = 'Write the overlay' ;
        $edit  = 'Edit a field' ;
        $quit  = 'Quit without writing' ;

        while( true )
        {
            $this->renderRecap( $io , $overlay , $paths ) ;

            $choice = $io->choice( 'Apply' , [ $write , $edit , $quit ] , $write ) ;

            if( $choice === $write )
            {
                return $overlay ;
            }

            if( $choice === $quit )
            {
                return null ;
            }

            $field = $this->pickField( $io , $paths ) ;

            if( $field !== null )
            {
                $overlay = $this->promptField( $io , $overlay , $field ) ;
            }
        }
    }

    /**
     * Interactive field picker: choose a section, then a field within it.
     * Returns the chosen dotted path, or null when the user backs out.
     *
     * @param list<string> $paths
     */
    protected function pickField( SymfonyStyle $io , array $paths ) :?string
    {
        $sections = $this->wizard->sections( $paths ) ;

        if( $sections === [] )
        {
            return null ;
        }

        $back    = '↩ back' ;
        $section = $io->choice( 'Section' , [ ...$sections , $back ] , $back ) ;

        if( !is_string( $section ) || $section === $back )
        {
            return null ;
        }

        $fields = $this->wizard->pathsInSection( $paths , $section ) ;
        $field  = $io->choice( 'Field' , $fields , $fields[ 0 ] ?? null ) ;

        return is_string( $field ) ? $field : null ;
    }

    /**
     * Resolves a CLI override against the configured default and canonicalises
     * the result.
     */
    protected function resolvePath( mixed $override , string $default ) :string
    {
        $path = is_string( $override ) && $override !== '' ? $override : $default ;

        return $path === '' ? '' : canonicalizePath( $path ) ;
    }

    /**
     * Prints the post-edit suggestion: re-render the config. `bun
     * config:refresh` re-renders `api/configs/config.toml` from the overlay and
     * ends with a `config:doctor` check — fast, no full project rebuild.
     */
    protected function suggestRefresh( SymfonyStyle $io ) :void
    {
        $io->note( 'Apply the change — re-render the config (also runs config:doctor):' . PHP_EOL . '  bun config:refresh' ) ;
    }
}
