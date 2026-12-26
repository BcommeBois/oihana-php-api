<?php

namespace oihana\api\commands\auth ;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;
use oihana\exceptions\UnsupportedOperationException;
use ReflectionException;
use Throwable;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\auth\traits\AuthSeedTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use xyz\oihana\schema\constants\Oihana;

use function oihana\core\arrays\toArray;

/**
 * Imports permissions and roles from one or more seed TOML files into
 * ArangoDB.
 *
 * The seed list, the configs base directory, the optional seeds base
 * directory, and the API identity (identifier + display name) used as
 * the parent of the imported permissions are all injected via `$init`.
 * The DI definition resolves them once from the active config so the
 * command stays free of project-specific config-traversal logic.
 *
 * Multi-seed semantics : the entries declared in
 * {@see self::DEFAULT_SEEDS} are loaded in order. Each seed is **purely
 * additive** — permissions and roles already created by an earlier seed
 * are skipped, role-permission edges are merged. A seed that re-declares
 * a role only **extends** its permission set, never replaces it.
 *
 * Each entry of the list is either :
 *   - a relative name (e.g. `"business-seed"`) — resolved against
 *     {@see self::SEEDS_PATH} (or {@see self::CONFIG_PATH} as fallback),
 *     `.toml` extension appended automatically when missing ;
 *   - an absolute path (e.g. `"/var/secrets/legacy-seed.toml"`) —
 *     handed straight to {@see resolveTomlConfig()}.
 *
 * Idempotent : existing permissions and roles are skipped, new
 * permissions are linked to the configured API via edges, new
 * role-permission mappings are created via edges.
 *
 * One thing follows the seed on an existing permission : its description.
 * A text corrected in the seed reaches the base on the next import.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:import
 * bin/console.php command:auth:import --file custom-seed.toml
 * bin/console.php command:auth:import --force-flags
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthImportCommand extends Kernel
{
    /**
     * Creates a new AuthImportCommand instance.
     *
     * @param string|null    $name
     * @param Container|null $container
     * @param array          $init
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeSeedDependencies( $init , $container ) ;

        $this->apiIdentifier = (string) ( $init[ self::API_IDENTIFIER ] ?? 'default-api'  ) ;
        $this->apiName       = (string) ( $init[ self::API_NAME       ] ?? 'Default API'  ) ;
        $this->configPath    = (string) ( $init[ self::CONFIG_PATH    ] ?? ''             ) ;
        $this->seedsPath     = (string) ( $init[ self::SEEDS_PATH     ] ?? ''             ) ;

        $this->defaultSeeds = array_values
        (
            array_filter
            (
                toArray( $init[ self::DEFAULT_SEEDS ] ?? [] ) ,
                fn( $entry ) :bool => is_string( $entry ) && $entry !== ''
            )
        ) ;
    }

    use AuthSeedTrait ;

    /**
     * `$init` key carrying the API identifier (parent of imported permissions).
     */
    public const string API_IDENTIFIER = 'apiIdentifier' ;

    /**
     * `$init` key carrying the human-readable API name used at creation time.
     */
    public const string API_NAME = 'apiName' ;

    /**
     * `$init` key carrying the absolute base path used to resolve the
     * seed file when the CLI `--file` option is relative or omitted.
     */
    public const string CONFIG_PATH = 'configPath' ;

    /**
     * `$init` key carrying the ordered list of seed files (names or paths)
     * imported when the CLI `--file` option is not supplied. Each entry
     * is wrapped through {@see toArray()} so a bare string is accepted
     * too. Relative entries are resolved against {@see self::SEEDS_PATH}
     * (when provided) or {@see self::CONFIG_PATH} (fallback).
     */
    public const string DEFAULT_SEEDS = 'defaultSeeds' ;

    /**
     * `$init` key carrying the base directory used to resolve relative
     * entries of {@see self::DEFAULT_SEEDS}. Defaults to
     * {@see self::CONFIG_PATH} when omitted.
     */
    public const string SEEDS_PATH = 'seedsPath' ;

    public const string OPTION_FILE        = 'file' ;
    public const string OPTION_FORCE_FLAGS = 'force-flags' ;

    /**
     * The section of a seed that attaches the permissions to the roles, beside its `permissions`
     * and its `roles`.
     */
    private const string SEED_ROLES_PERMISSIONS = 'roles_permissions' ;

    public string $apiIdentifier = 'default-api' ;
    public string $apiName       = 'Default API' ;
    public string $configPath    = '' ;

    /**
     * Ordered list of seed entries imported when `--file` is not
     * supplied. Each entry is a string (name relative to
     * {@see self::$seedsPath} / {@see self::$configPath}, or absolute
     * path). Empty entries are filtered out at construction time.
     *
     * @var array<int, string>
     */
    public array $defaultSeeds = [] ;

    /**
     * Optional base directory used to resolve relative entries of
     * {@see self::$defaultSeeds}. Empty string means « fall back to
     * {@see self::$configPath} ».
     */
    public string $seedsPath = '' ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_FILE ,
            shortcut    : 'f' ,
            mode        : InputOption::VALUE_OPTIONAL ,
            description : 'Path to the seed TOML file (relative to configs/ or absolute).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_FORCE_FLAGS ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Force-rewrite the system / protected / default flags on existing roles from the seed (default: preserve runtime values, only fill in missing flags).'
        ) ;
    }

    /**
     * Executes the current command.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     *
     * @return int
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws ReflectionException
     * @throws ArangoException
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws Error409
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth Import' ) ;

        // ---- Resolve which seeds to load
        //
        // --file (CLI) takes precedence as a single-file override (useful
        // for debug / one-off seeds). Otherwise we iterate over the list
        // declared in the DI definition (sourced from config.toml).

        $cliOverride = $input->getOption( self::OPTION_FILE ) ;

        $seedsToLoad = $cliOverride !== null ? [ (string) $cliOverride ] : $this->defaultSeeds ;

        if( empty( $seedsToLoad ) )
        {
            $io->warning( 'No seeds configured — set [auth].seeds in config.toml or pass --file.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // Relative entries are resolved against seedsPath (when set) or
        // configPath (fallback). Absolute entries are handed straight to
        // resolveTomlConfig() which short-circuits.

        $basePath  = $this->seedsPath !== '' ? $this->seedsPath : $this->configPath ;
        $forceFlags = (bool) $input->getOption( self::OPTION_FORCE_FLAGS ) ;

        // ---- Resolve API once (idempotent, but reading once keeps logs clean)

        $apiKey = $this->resolveApi( $io , $this->apiIdentifier , $this->apiName ) ;

        // ---- Import each seed in order

        foreach( $seedsToLoad as $index => $seedEntry )
        {
            $position = ( $index + 1 ) . '/' . count( $seedsToLoad ) ;

            $io->section( "[$position] Importing seed: $seedEntry" ) ;

            try
            {
                $seed = $this->loadSeed( null , $seedEntry , $basePath ) ;
            }
            catch( Throwable $e )
            {
                $io->error( "Failed to load seed '$seedEntry': " . $e->getMessage() ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $permissionsMap = $this->importPermissions( $io , $seed[ Oihana::PERMISSIONS ] ?? [] , $apiKey , refreshDescriptions : true ) ;

            $this->importRoles
            (
                $io ,
                $seed[ Oihana::ROLES ] ?? [] ,
                $seed[ self::SEED_ROLES_PERMISSIONS ] ?? [] ,
                $permissionsMap ,
                $forceFlags
            ) ;
        }

        // No explicit cache invalidation needed here: every `$model->insert()`
        // / `update()` / `delete()` call performed by `importPermissions()`
        // emits its `afterInsert` / `afterUpdate` / `afterDelete` signal,
        // and the DI factory of `Models::PERMISSIONS` connects those
        // signals to `PermissionSubjectResolver::invalidate()`. The cached
        // `subject → (object, action)` map is therefore dropped naturally
        // on every catalog mutation — see definitions/@api/auth/permissions/permissions.php.

        $io->success( 'Import complete!' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
