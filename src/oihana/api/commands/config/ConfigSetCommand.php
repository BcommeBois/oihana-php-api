<?php

namespace oihana\api\commands\config ;

use oihana\commands\enums\ExitCode;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

/**
 * Targeted edit of the per-environment overlay (`config.local.toml`).
 *
 * Three shapes, all writing only the overlay (the rendered `config.toml` stays
 * the build pipeline's job):
 *
 *  1. `config:set <path> <value>` — non-interactive one-shot, for scripts / CI.
 *     The value is coerced to the path's reference type (bool / int / string).
 *  2. `config:set <path>` — prompts for the value (keyboard input hidden when
 *     the leaf is a secret), so a secret never lands in the shell history.
 *  3. `config:set` — interactive picker: choose a section, then a field, edit
 *     it, repeat. Mirrors one step of the `config:init` wizard.
 *
 * For complex values that type-inference cannot express (maps, inline tables,
 * integer arrays, nested), pass `--json` and write the value as raw JSON.
 *
 * The edit MERGES into the existing overlay — untouched keys are preserved.
 *
 * Usage:
 * ```shell
 * bun config:set                                  # interactive picker
 * bun config:set smtp.host                        # prompt for the value
 * bun config:set smtp.host smtp.office365.com     # one-shot
 * bun config:set shop.enabled true                # coerced to a boolean
 * bun config:set trustedHosts.allowedHosts "a,b"  # comma-split into an array
 * bun config:set rateLimit.routes.auth --json '{"limit":100,"window":60}'  # raw JSON
 * ```
 *
 * @package oihana\api\commands\config
 * @author  Marc Alcaraz
 */
class ConfigSetCommand extends AbstractConfigEditCommand
{
    /**
     * Name of the dotted key path argument.
     */
    public const string ARG_PATH = 'path' ;

    /**
     * Name of the value argument (omit to be prompted).
     */
    public const string ARG_VALUE = 'value' ;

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

    /**
     * Name of the `--json` option (parse the value as raw JSON).
     */
    public const string OPTION_JSON = 'json' ;

    protected function configure() :void
    {
        $this->addArgument( self::ARG_PATH  , InputArgument::OPTIONAL , 'Dotted key path to set (e.g. smtp.host). Omit for the interactive picker.' ) ;
        $this->addArgument( self::ARG_VALUE , InputArgument::OPTIONAL , 'Value to assign. Omit to be prompted (hidden input for secrets).' ) ;

        $this->addOption( self::OPTION_OVERLAY   , 'o' , InputOption::VALUE_OPTIONAL , 'Overlay file to edit (overrides the configured config.local.toml path)' ) ;
        $this->addOption( self::OPTION_REFERENCE , 'r' , InputOption::VALUE_OPTIONAL , 'Reference template file (overrides the configured config.template.toml path)' ) ;
        $this->addOption( self::OPTION_MANIFEST  , 'm' , InputOption::VALUE_OPTIONAL , 'config.manifest.toml classification file (overrides the configured path)' ) ;
        $this->addOption( self::OPTION_JSON      , 'j' , InputOption::VALUE_NONE     , 'Parse the value as raw JSON (for complex types: maps, inline tables, int arrays, nested)' ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Configuration — set' ) ;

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

        $io->writeln( '  Overlay: <comment>' . $this->overlayPath . '</comment>' ) ;
        $io->newLine() ;

        $original = $overlay ;
        $path     = $input->getArgument( self::ARG_PATH ) ;
        $value    = $input->getArgument( self::ARG_VALUE ) ;
        $json     = (bool) $input->getOption( self::OPTION_JSON ) ;

        try
        {
            if( is_string( $path ) && $path !== '' )
            {
                $overlay = $this->editOne( $io , $overlay , $path , is_string( $value ) ? $value : null , $json ) ;
            }
            else
            {
                $overlay = $this->pickLoop( $io , $overlay ) ;
            }
        }
        catch( Throwable $e )
        {
            $io->error( $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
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

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Sets one field. In JSON mode the value is decoded as raw JSON (for
     * complex types). Otherwise: with a value, it is assigned directly
     * (type-coerced); without, the interactive single-field prompt is used.
     *
     * @param array<array-key,mixed> $overlay
     *
     * @return array<array-key,mixed>
     *
     * @throws \JsonException When `$json` is set and the value is not valid JSON.
     */
    private function editOne( SymfonyStyle $io , array $overlay , string $path , ?string $value , bool $json ) :array
    {
        if( $json )
        {
            $raw = $value ;

            if( $raw === null )
            {
                $answer = $io->ask( '  JSON value for ' . $path ) ;

                if( !is_string( $answer ) || trim( $answer ) === '' )
                {
                    return $overlay ; // keep — never write a blank
                }

                $raw = trim( $answer ) ;
            }

            return $this->editor->set( $overlay , $path , json_decode( $raw , true , 512 , JSON_THROW_ON_ERROR ) ) ;
        }

        if( $value === null )
        {
            return $this->promptField( $io , $overlay , $path ) ;
        }

        if( $this->manifest->isHidden( $this->manifest->leafOf( $path ) ) )
        {
            $io->warning( 'A secret passed on the command line may be stored in your shell history. Prefer `config:set ' . $path . '` (prompted, hidden input).' ) ;
        }

        $reference = $this->referenceValues[ $path ] ?? $this->editor->get( $overlay , $path ) ;

        return $this->editor->set( $overlay , $path , $this->wizard->coerce( $value , $reference ) ) ;
    }

    /**
     * Interactive picker loop: pick a field, edit it, repeat until the user
     * backs out.
     *
     * @param array<array-key,mixed> $overlay
     *
     * @return array<array-key,mixed>
     */
    private function pickLoop( SymfonyStyle $io , array $overlay ) :array
    {
        $paths = $this->promptPaths() ;

        if( $paths === [] )
        {
            $io->warning( 'No prompt paths declared in the manifest — nothing to set.' ) ;
            return $overlay ;
        }

        while( true )
        {
            $field = $this->pickField( $io , $paths ) ;

            if( $field === null )
            {
                return $overlay ;
            }

            $overlay = $this->promptField( $io , $overlay , $field ) ;

            if( !$io->confirm( 'Edit another field?' , true ) )
            {
                return $overlay ;
            }
        }
    }
}
