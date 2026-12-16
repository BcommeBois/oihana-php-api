<?php

namespace oihana\api\commands\config ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Devium\Toml\Toml;
use Devium\Toml\TomlError;

use oihana\api\config\ConfigDiff;
use oihana\api\config\ConfigManifest;
use oihana\api\config\ConfigManifestLoader;
use oihana\api\config\enums\ConfigDiffKey;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use oihana\api\config\ConfigCompiler;
use oihana\api\config\enums\ConfigFile;

use function oihana\files\path\canonicalizePath;

/**
 * Health-checks the active configuration against a reference configuration
 * (its structural contract) and the {@see ConfigManifest} classification
 * (loaded from `config.manifest.toml`).
 *
 * Reports three things, all derived from the four manifest lists:
 *
 *  1. **Missing keys** — present in the reference but absent from the active
 *     config (a key forgotten after a `git pull`). Optional sections are
 *     suppressed unless `--all`.
 *  2. **Values to fix** — `required` paths present but empty, and `sensitive`
 *     paths still equal to the reference default (a secret left unchanged).
 *  3. **Extra keys** — present in the active config but not in the example.
 *     Informational only.
 *
 * The key STRUCTURE is compared, never arbitrary values — only `sensitive`
 * paths are value-compared (to detect an unchanged default). Reports 1 and 2
 * make the command exit non-zero.
 *
 * Usage:
 * ```shell
 * bun config:doctor
 * bun config:doctor --all
 * bun config:doctor --config api/configs/config.toml --manifest /path/to/config.manifest.toml
 * ```
 *
 * @package oihana\api\commands\config
 * @author  Marc Alcaraz
 */
class ConfigDoctorCommand extends Kernel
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

        $this->configPath    = is_string( $init[ self::CONFIG_PATH    ] ?? null ) ? $init[ self::CONFIG_PATH    ] : '' ;
        $this->referencePath = is_string( $init[ self::REFERENCE_PATH ] ?? null ) ? $init[ self::REFERENCE_PATH ] : '' ;
        $this->manifestPath  = is_string( $init[ self::MANIFEST_PATH  ] ?? null ) ? $init[ self::MANIFEST_PATH  ] : '' ;
    }

    // CONFIG_PATH (init key) + $configPath (property) are inherited from
    // Kernel's ConfigTrait — do not redeclare.

    /**
     * Init key for the reference config path (the structural contract).
     */
    public const string REFERENCE_PATH = 'referencePath' ;

    /**
     * Init key for the `config.manifest.toml` path.
     */
    public const string MANIFEST_PATH = 'manifestPath' ;

    /**
     * Name of the `--all` option (include optional sections in the report).
     */
    public const string OPTION_ALL = 'all' ;

    /**
     * Name of the `--config` option (override the active config path).
     */
    public const string OPTION_CONFIG = 'config' ;

    /**
     * Name of the `--reference` option (override the reference config path).
     */
    public const string OPTION_REFERENCE = 'reference' ;

    /**
     * Name of the `--manifest` option (override the manifest path).
     */
    public const string OPTION_MANIFEST = 'manifest' ;

    /**
     * Reason label: a `required` value is present but empty.
     */
    private const string REASON_EMPTY = 'empty — must be set' ;

    /**
     * Reason label: a `sensitive` value still equals the reference default.
     */
    private const string REASON_DEFAULT = 'still the default value — must be changed' ;

    protected string $referencePath = '' ;
    protected string $manifestPath  = '' ;

    protected function configure() :void
    {
        $this->addOption( self::OPTION_CONFIG    , 'c' , InputOption::VALUE_OPTIONAL , 'Active (merged) config file (overrides the configured path)' ) ;
        $this->addOption( self::OPTION_REFERENCE , 'r' , InputOption::VALUE_OPTIONAL , 'Reference config file — the structural contract (overrides the configured path)' ) ;
        $this->addOption( self::OPTION_MANIFEST  , 'm' , InputOption::VALUE_OPTIONAL , 'config.manifest.toml classification file (overrides the configured path)' ) ;
        $this->addOption( self::OPTION_ALL      , 'a' , InputOption::VALUE_NONE     , 'Include optional sections (valet, …) in the report' ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Configuration doctor' ) ;

        $configPath    = $this->resolvePath( $input->getOption( self::OPTION_CONFIG    ) , $this->configPath ) ;
        $referencePath = $this->resolvePath( $input->getOption( self::OPTION_REFERENCE ) , $this->referencePath ) ;
        $manifestPath  = $this->resolvePath( $input->getOption( self::OPTION_MANIFEST  ) , $this->manifestPath ) ;
        $includeAll    = (bool) $input->getOption( self::OPTION_ALL ) ;

        try
        {
            $reference = $this->loadToml( $referencePath ) ;
            $active    = $this->loadToml( $configPath ) ;
            $manifest  = new ConfigManifestLoader()->fromFile( $manifestPath ) ;
        }
        catch( Throwable $e )
        {
            $io->error( $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( '  Reference : <comment>' . $referencePath . '</comment>' ) ;
        $io->writeln( '  Active    : <comment>' . $configPath    . '</comment>' ) ;
        $io->writeln( '  Manifest  : <comment>' . $manifestPath  . '</comment>' ) ;
        $io->newLine() ;

        $diff            = new ConfigDiff() ;
        $result          = $diff->compare( $reference , $active ) ;
        $activeValues    = $diff->flattenValues( $active ) ;
        $referenceValues = $diff->flattenValues( $reference ) ;

        $missing = $this->filterReportable( $manifest , $result[ ConfigDiffKey::MISSING ] , $includeAll ) ;
        $extra   = $this->filterReportable( $manifest , $result[ ConfigDiffKey::EXTRA ]   , $includeAll ) ;
        $issues  = $this->findValueIssues( $manifest , $activeValues , $referenceValues ) ;

        // The compiled rendering is what the API reads : a missing or stale one
        // means the TOML is parsed on every request. Said, not counted as a
        // failure — the next `bun refresh` writes it.
        $compiledPath = dirname( $configPath ) . DIRECTORY_SEPARATOR . ConfigFile::COMPILED ;

        if ( !ConfigCompiler::isFresh( $configPath , $compiledPath ) )
        {
            $io->warning( 'The compiled configuration ' . $compiledPath . ' is missing or older than the TOML : the API parses the TOML on every request. Compile the configuration again.' ) ;
        }

        $this->reportList ( $io , 'Missing required keys' , $missing , 'error' ) ;
        $this->reportIssues( $io , $issues ) ;
        $this->reportList ( $io , 'Extra keys (informational)' , $extra , 'comment' ) ;

        $failures = count( $missing ) + count( $issues ) ;

        if( $failures === 0 )
        {
            $io->success( 'Configuration is compatible with the config.template.toml reference.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $io->error( $failures . ' issue(s) found — see above.' ) ;
        return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Returns the value issues: `required` paths that are empty, and
     * `sensitive` paths still equal to the reference default.
     *
     * @param array<string,mixed> $activeValues    Flattened active config.
     * @param array<string,mixed> $referenceValues Flattened reference config.
     *
     * @return list<array{0:string,1:string}> Pairs of [ path, reason ].
     */
    private function findValueIssues( ConfigManifest $manifest , array $activeValues , array $referenceValues ) :array
    {
        $issues = [] ;

        foreach( $activeValues as $path => $value )
        {
            $required  = $manifest->isRequired( $path ) ;
            $sensitive = $manifest->isSensitive( $path ) ;

            if( ( $required || $sensitive ) && $manifest->isBlank( $value ) )
            {
                $issues[ $path ] = [ $path , self::REASON_EMPTY ] ;
            }
            else if( $sensitive
                && array_key_exists( $path , $referenceValues )
                && $referenceValues[ $path ] === $value )
            {
                $issues[ $path ] = [ $path , self::REASON_DEFAULT ] ;
            }
        }

        ksort( $issues ) ;

        return array_values( $issues ) ;
    }

    /**
     * Returns paths that should be reported, dropping optional sections
     * unless `$includeAll`.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function filterReportable( ConfigManifest $manifest , array $paths , bool $includeAll ) :array
    {
        if( $includeAll )
        {
            return $paths ;
        }

        return array_values( array_filter( $paths , fn( string $p ) => !$manifest->isOptional( $p ) ) ) ;
    }

    /**
     * Loads and decodes a TOML file into an associative array.
     *
     * @return array<array-key,mixed>
     *
     * @throws TomlError
     */
    private function loadToml( string $path ) :array
    {
        if( $path === '' || !is_file( $path ) )
        {
            throw new RuntimeException( 'Config file not found: ' . ( $path === '' ? '(empty path)' : $path ) ) ;
        }

        $decoded = Toml::decode( (string) file_get_contents( $path ) , true ) ;

        return is_array( $decoded ) ? $decoded : [] ;
    }

    /**
     * Renders a titled list of key paths with the given output style.
     *
     * @param list<string> $items
     */
    private function reportList( SymfonyStyle $io , string $title , array $items , string $style ) :void
    {
        if( $items === [] )
        {
            return ;
        }

        $io->section( $title . ' (' . count( $items ) . ')' ) ;

        foreach( $items as $item )
        {
            $io->writeln( '  <' . $style . '>•</' . $style . '> ' . $item ) ;
        }
    }

    /**
     * Renders the value-issue list (path + reason).
     *
     * @param list<array{0:string,1:string}> $issues
     */
    private function reportIssues( SymfonyStyle $io , array $issues ) :void
    {
        if( $issues === [] )
        {
            return ;
        }

        $io->section( 'Values to fix (' . count( $issues ) . ')' ) ;

        foreach( $issues as [ $path , $reason ] )
        {
            $io->writeln( '  <error>•</error> ' . $path . ' <comment>(' . $reason . ')</comment>' ) ;
        }
    }

    /**
     * Picks the CLI override when provided, otherwise the configured default,
     * and canonicalises it (collapses `.` / `..`, e.g. `bin/../configs`).
     */
    private function resolvePath( mixed $override , string $default ) :string
    {
        $path = is_string( $override ) && $override !== '' ? $override : $default ;

        return $path === '' ? '' : canonicalizePath( $path ) ;
    }
}
