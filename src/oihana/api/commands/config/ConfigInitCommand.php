<?php

namespace oihana\api\commands\config ;

use oihana\api\config\ConfigWizard;
use oihana\commands\enums\ExitCode;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

/**
 * Guided, section-by-section setup of the per-environment overlay
 * (`config.local.toml`).
 *
 * Walks the ordered `prompt` list declared in `config.manifest.toml` (falling
 * back to the template's required ∪ sensitive paths), grouped by section. For
 * each field it shows the current value (secrets masked), an example hint when
 * unset, and reads a new value (keyboard input hidden for secrets). Pressing
 * Enter keeps the current value; a blank is never written. A final recap lets
 * the user write, edit any field, or quit.
 *
 * It only ever WRITES `config.local.toml`, and it MERGES into the existing
 * overlay — an already-configured install keeps every key it does not touch.
 * Rendering the merged `config.toml` stays the build pipeline's job, so the
 * command closes by suggesting `bun config:refresh` (fast re-render that itself
 * ends with a `config:doctor` check).
 *
 * Usage:
 * ```shell
 * bun config:init
 * bun config:init --overlay /path/to/config.local.toml --manifest /path/to/config.manifest.toml
 * ```
 *
 * @package oihana\api\commands\config
 * @author  Marc Alcaraz
 */
class ConfigInitCommand extends AbstractConfigEditCommand
{
    /**
     * Name of the `--overlay` option (override the overlay path).
     */
    public const string OPTION_OVERLAY = 'overlay' ;

    /**
     * Name of the `--reference` option (override the reference template path).
     */
    public const string OPTION_REFERENCE = 'reference' ;

    /**
     * Name of the `--manifest` option (override the manifest path).
     */
    public const string OPTION_MANIFEST = 'manifest' ;

    protected function configure() :void
    {
        $this->addOption( self::OPTION_OVERLAY   , 'o' , InputOption::VALUE_OPTIONAL , 'Overlay file to edit (overrides the configured config.local.toml path)' ) ;
        $this->addOption( self::OPTION_REFERENCE , 'r' , InputOption::VALUE_OPTIONAL , 'Reference template file (overrides the configured config.template.toml path)' ) ;
        $this->addOption( self::OPTION_MANIFEST  , 'm' , InputOption::VALUE_OPTIONAL , 'config.manifest.toml classification file (overrides the configured path)' ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Configuration — guided setup' ) ;

        $this->overlayPath   = $this->resolvePath( $input->getOption( self::OPTION_OVERLAY   ) , $this->overlayPath   ) ;
        $this->referencePath = $this->resolvePath( $input->getOption( self::OPTION_REFERENCE ) , $this->referencePath ) ;
        $this->manifestPath  = $this->resolvePath( $input->getOption( self::OPTION_MANIFEST  ) , $this->manifestPath  ) ;

        try
        {
            $this->loadContext() ;
            $overlay = $this->editor->load( $this->overlayPath ) ;
        }
        catch( Throwable $e )
        {
            $io->error( $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $paths = $this->promptPaths() ;

        if( $paths === [] )
        {
            $io->warning( 'No prompt paths declared in the manifest — nothing to configure.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $io->writeln( ( $overlay === [] ? '  Creating overlay: ' : '  Editing overlay: ' ) . '<comment>' . $this->overlayPath . '</comment>' ) ;
        $io->writeln( '  Press <info>Enter</info> to keep a value. Secrets are hidden and shown as <comment>' . ConfigWizard::MASK . '</comment>.' ) ;

        $original = $overlay ;

        foreach( $this->wizard->sections( $paths ) as $section )
        {
            $io->section( $section ) ;

            foreach( $this->wizard->pathsInSection( $paths , $section ) as $path )
            {
                $overlay = $this->promptField( $io , $overlay , $path ) ;
            }
        }

        $overlay = $this->reviewLoop( $io , $overlay , $paths ) ;

        if( $overlay === null )
        {
            $io->warning( 'Aborted — the overlay was not written.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        if( $overlay === $original )
        {
            $io->success( 'No changes — overlay left untouched: ' . $this->overlayPath ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        try
        {
            $this->editor->save( $this->overlayPath , $overlay ) ;
        }
        catch( Throwable $e )
        {
            $io->error( $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->success( 'Overlay written to ' . $this->overlayPath ) ;
        $this->suggestRefresh( $io ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
