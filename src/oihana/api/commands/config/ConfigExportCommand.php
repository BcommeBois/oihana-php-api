<?php

namespace oihana\api\commands\config ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\config\ConfigManifestLoader;
use oihana\api\config\ConfigRedactor;
use oihana\api\config\enums\ConfigFile;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

use function oihana\files\path\canonicalizePath;

/**
 * Exports the active configuration with every secret and semi-sensitive
 * identifier masked, for safe external review (pasting into a support
 * thread, a diff, an LLM session, …).
 *
 * The export is produced line by line from the raw TOML (see
 * {@see ConfigRedactor}), so key alignment and section order are preserved —
 * only the values whose leaf key is listed under `redact` in the
 * {@see \oihana\api\config\ConfigManifest} are replaced with a token. NOTHING
 * is decoded or re-encoded. **Comments are stripped by default** (the export
 * targets review, not documentation); pass `--keep-comments` to preserve them.
 *
 * By default the result is written next to the active config as
 * `config.safe.toml`. Use `--stdout` to print it, or `--output` to pick a
 * path. The generated file contains no secret and is safe to share.
 *
 * Usage:
 * ```shell
 * bun config:export                      # writes <dir>/config.safe.toml
 * bun config:export --stdout             # prints to stdout (pipe-friendly)
 * bun config:export --keep-comments      # preserve comments
 * bun config:export --output /tmp/c.toml --manifest /path/to/config.manifest.toml
 * ```
 *
 * @package oihana\api\commands\config
 * @author  Marc Alcaraz
 */
class ConfigExportCommand extends Kernel
{
    /**
     * @param string|null        $name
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

        $this->configPath   = is_string( $init[ self::CONFIG_PATH   ] ?? null ) ? $init[ self::CONFIG_PATH   ] : '' ;
        $this->manifestPath = is_string( $init[ self::MANIFEST_PATH ] ?? null ) ? $init[ self::MANIFEST_PATH ] : '' ;
    }

    // CONFIG_PATH (init key) + $configPath (property) are inherited from
    // Kernel's ConfigTrait — do not redeclare.

    /**
     * Init key for the `config.manifest.toml` path.
     */
    public const string MANIFEST_PATH = 'manifestPath' ;

    /**
     * Default basename written next to the active config.
     */
    public const string DEFAULT_OUTPUT = ConfigFile::SAFE ;

    /**
     * Name of the `--config` option (override the active config path).
     */
    public const string OPTION_CONFIG = 'config' ;

    /**
     * Name of the `--keep-comments` option (preserve comments in the export).
     */
    public const string OPTION_KEEP_COMMENTS = 'keep-comments' ;

    /**
     * Name of the `--manifest` option (override the manifest path).
     */
    public const string OPTION_MANIFEST = 'manifest' ;

    /**
     * Name of the `--output` option (target file for the redacted copy).
     */
    public const string OPTION_OUTPUT = 'output' ;

    /**
     * Name of the `--stdout` option (print to stdout instead of a file).
     */
    public const string OPTION_STDOUT = 'stdout' ;

    protected string $manifestPath = '' ;

    protected function configure() :void
    {
        $this->addOption( self::OPTION_CONFIG        , 'c' , InputOption::VALUE_OPTIONAL , 'Active config file (overrides the configured path)' ) ;
        $this->addOption( self::OPTION_MANIFEST      , 'm' , InputOption::VALUE_OPTIONAL , 'config.manifest.toml classification file (overrides the configured path)' ) ;
        $this->addOption( self::OPTION_OUTPUT        , 'o' , InputOption::VALUE_OPTIONAL , 'Target file for the redacted copy' ) ;
        $this->addOption( self::OPTION_STDOUT        , 's' , InputOption::VALUE_NONE     , 'Print the redacted config to stdout instead of a file' ) ;
        $this->addOption( self::OPTION_KEEP_COMMENTS , 'k' , InputOption::VALUE_NONE     , 'Keep comments in the export (stripped by default)' ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $configOption   = $input->getOption( self::OPTION_CONFIG ) ;
        $configPath     = is_string( $configOption ) && $configOption !== '' ? $configOption : $this->configPath ;
        $manifestOption = $input->getOption( self::OPTION_MANIFEST ) ;
        $manifestPath   = is_string( $manifestOption ) && $manifestOption !== '' ? $manifestOption : $this->manifestPath ;

        $configPath   = $configPath   === '' ? '' : canonicalizePath( $configPath ) ;
        $manifestPath = $manifestPath === '' ? '' : canonicalizePath( $manifestPath ) ;

        if( $configPath === '' || !is_file( $configPath ) )
        {
            $io->error( 'Config file not found: ' . ( $configPath === '' ? '(empty path)' : $configPath ) ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        try
        {
            // Refuse to export without a manifest — masking secrets is the
            // whole point; a missing manifest would leak them.
            $keepComments = (bool) $input->getOption( self::OPTION_KEEP_COMMENTS ) ;
            $manifest     = new ConfigManifestLoader()->fromFile( $manifestPath ) ;
            $raw          = (string) file_get_contents( $configPath ) ;
            $redacted     = new ConfigRedactor( $manifest )->redact( $raw , $keepComments ) ;
        }
        catch( Throwable $e )
        {
            $io->error( $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // --- stdout mode: emit ONLY the redacted TOML, no decoration.
        if( (bool) $input->getOption( self::OPTION_STDOUT ) )
        {
            $output->writeln( $redacted ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        // --- file mode.
        $outputOption = $input->getOption( self::OPTION_OUTPUT ) ;
        $outputPath   = canonicalizePath( is_string( $outputOption ) && $outputOption !== ''
                      ? $outputOption
                      : dirname( $configPath ) . DIRECTORY_SEPARATOR . self::DEFAULT_OUTPUT ) ;

        if( file_put_contents( $outputPath , $redacted ) === false )
        {
            $io->error( 'Failed to write redacted config to ' . $outputPath ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->success( 'Redacted config written to ' . $outputPath ) ;
        $io->note( 'Secrets and semi-sensitive identifiers are masked. Safe to share — `cat ' . $outputPath . '`. Delete it once used.' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
