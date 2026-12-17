<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\models\PermissionsModelTrait;
use oihana\api\enums\Definition;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\http\HttpMethod;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Slim\App;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

use function oihana\api\helpers\routing\expandOptionalSegments;
use function oihana\api\init\initRoutes;

/**
 * Dumps the registered Slim routes in a machine- or human-readable form.
 *
 * Walks the route collector after a fresh `initRoutes()` boot (the route
 * cache is cleared on each invocation so the dump always reflects the
 * current `definitions/routes.php` state) and emits one row per
 * `(method, path)` pair. Optional flags filter the rows and can join
 * each row with the matching Casbin permission resolved from the
 * `permissions` Arango collection.
 *
 * Designed as the canonical source of truth consumed by
 * {@see \oihana\api\commands\tests\auth\AuthTestServiceProbeCommand}
 * (`bun auth:test:service:probe`) which needs the full route surface
 * with the matching permission subject to compare an M2M token's
 * actual HTTP responses against the Casbin policies attached to a
 * service.
 *
 * Usage :
 *
 * ```bash
 * # Pretty table on stdout (default)
 * bun auth:routes:dump
 *
 * # JSON for downstream consumption
 * bun auth:routes:dump --format=json
 *
 * # CSV (compatible with spreadsheets / awk)
 * bun auth:routes:dump --format=csv
 *
 * # Restrict to a method subset
 * bun auth:routes:dump --method=GET,POST
 *
 * # Filter paths with a regex
 * bun auth:routes:dump --filter='^/services'
 *
 * # Join with the permissions collection
 * bun auth:routes:dump --with-permissions --format=json
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthRoutesDumpCommand extends Kernel
{
    use PermissionsModelTrait ;

    /**
     * Creates a new AuthRoutesDumpCommand instance.
     *
     * @param string|null    $name
     * @param Container|null $container
     * @param array          $init Recognized init keys :
     *                             - {@see PermissionsModelTrait::PERMISSIONS_MODEL}
     *                             - {@see self::PASSTHROUGH_PREFIXES}
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializePermissionsModel( $init , $container ) ;
        $this->passthroughPrefixes = (array) ( $init[ self::PASSTHROUGH_PREFIXES ] ?? [] ) ;
    }

    /**
     * Output formats supported by `--format`.
     */
    public const string FORMAT_TABLE = 'table' ;
    public const string FORMAT_JSON  = 'json'  ;
    public const string FORMAT_CSV   = 'csv'   ;

    /**
     * The column of a row that holds the Casbin permission subject of the route, beside its
     * `method`, `path` and `name` — with `--with-permissions` only.
     */
    public const string FIELD_PERMISSION = 'permission' ;

    /**
     * `--filter` — PCRE pattern matched against the normalized path
     * (the leading delimiters are added automatically).
     */
    public const string OPTION_FILTER = 'filter' ;

    /**
     * `--format` — one of {@see self::FORMAT_TABLE}, {@see self::FORMAT_JSON},
     * {@see self::FORMAT_CSV}.
     */
    public const string OPTION_FORMAT = 'format' ;

    /**
     * `--method` — comma-separated list of HTTP methods to include
     * (default: all canonical verbs GET / POST / PATCH / PUT / DELETE).
     */
    public const string OPTION_METHOD = 'method' ;

    /**
     * `--with-permissions` — join each row with the matching Casbin
     * permission subject resolved from the `permissions` Arango
     * collection on `(object = path, action = method)`.
     */
    public const string OPTION_WITH_PERMISSIONS = 'with-permissions' ;

    /**
     * `$init` key carrying the list of route prefixes excluded from
     * the dump (passthrough routes — login callback, OIDC webhooks…).
     * Same semantics as {@see AuthGeneratePermissionsCommand::PASSTHROUGH_PREFIXES}.
     */
    public const string PASSTHROUGH_PREFIXES = 'passthroughPrefixes' ;

    /**
     * Route prefixes that bypass the dump.
     *
     * @var array<int, string>
     */
    public array $passthroughPrefixes = [] ;

    protected function configure() :void
    {
        $this->addOption( self::OPTION_FORMAT , 'F' , InputOption::VALUE_OPTIONAL , 'Output format: table | json | csv' , self::FORMAT_TABLE ) ;
        $this->addOption( self::OPTION_METHOD , 'm' , InputOption::VALUE_OPTIONAL , 'Comma-separated HTTP methods (e.g. GET,POST). Default: all canonical verbs.' ) ;
        $this->addOption( self::OPTION_FILTER , 'f' , InputOption::VALUE_OPTIONAL , 'PCRE pattern matched against normalized paths' ) ;
        $this->addOption( self::OPTION_WITH_PERMISSIONS , 'p' , InputOption::VALUE_NONE , 'Join each row with the matching Casbin permission subject' ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        $format = (string) ( $input->getOption( self::OPTION_FORMAT ) ?? self::FORMAT_TABLE ) ;
        $format = strtolower( $format ) ;

        if( !in_array( $format , [ self::FORMAT_TABLE , self::FORMAT_JSON , self::FORMAT_CSV ] , true ) )
        {
            $this->getIO( $input , $output )->error( "Invalid --format value '$format' — expected one of: table, json, csv." ) ;
            return ExitCode::FAILURE ;
        }

        $methodsFilter = $this->parseMethodsOption( $input ) ;
        $pathFilter    = $input->getOption( self::OPTION_FILTER ) ;
        $pathFilter    = is_string( $pathFilter ) && $pathFilter !== '' ? '#' . str_replace( '#' , '\\#' , $pathFilter ) . '#' : null ;
        $withPerms     = (bool) $input->getOption( self::OPTION_WITH_PERMISSIONS ) ;

        // The table format runs the full lifecycle (banner + footer)
        // ; the machine-readable formats stay silent so the stdout
        // payload remains parseable by `jq` or a CSV consumer.
        if( $format === self::FORMAT_TABLE )
        {
            [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;
            $io->title( 'Auth Routes Dump' ) ;

            $rows = $this->scanRoutes( $methodsFilter , $pathFilter , $withPerms , $io ) ;
            $this->emitTable( $io , $rows , $withPerms ) ;

            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $io   = $this->getIO( $input , $output ) ;
        $rows = $this->scanRoutes( $methodsFilter , $pathFilter , $withPerms , $io ) ;

        match( $format )
        {
            self::FORMAT_JSON => $this->emitJson( $output , $rows ) ,
            self::FORMAT_CSV  => $this->emitCsv ( $output , $rows , $withPerms ) ,
        } ;

        return ExitCode::SUCCESS ;
    }

    /**
     * Boots the Slim routes (clears cache + re-runs `initRoutes`) and
     * walks the route collector. Returns one normalized row per
     * `(method, path)` pair, skipping the configured passthrough
     * prefixes. The path placeholders `{x:regex}` are normalized to
     * the seed-style `:x` form so rows can be compared directly with
     * `permissions.object` values.
     *
     * @param array<int, string> $methodsFilter
     * @param string|null        $pathFilter PCRE pattern (delimited).
     * @param bool               $withPermissions
     *
     * @return array<int, array{method: string, path: string, name: string|null, permission: string|null}>
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    protected function scanRoutes( array $methodsFilter , ?string $pathFilter , bool $withPermissions , SymfonyStyle $io ) :array
    {
        $appPath   = (string) $this->container->get( Definition::APP_PATH ) ;
        $cacheFile = $appPath . 'cache/routes.php' ;

        if( file_exists( $cacheFile ) )
        {
            unlink( $cacheFile ) ;
        }

        try
        {
            initRoutes( $this->container ) ;
        }
        catch( Throwable )
        {
            // Best-effort — a partial registration is still useful for
            // the dump.
        }

        /** @var App $app */
        $app    = $this->container->get( App::class ) ;
        $routes = $app->getRouteCollector()->getRoutes() ;

        $permissionIndex = $withPermissions ? $this->buildPermissionIndex() : [] ;

        $rows = [] ;

        foreach( $routes as $route )
        {
            $pattern = $route->getPattern() ;

            if( $this->isPassthrough( $pattern ) )
            {
                continue ;
            }

            // A single Slim route may carry an optional segment via
            // brackets — typically `DocumentRoute` registers
            // `/users[/{id:[0-9]+}]` to serve both `DELETE /users`
            // (multiple delete) AND `DELETE /users/123` (single
            // delete) with the same callable. Expand the pattern into
            // its concrete variants so each row is 1:1 with a seeded
            // permission.
            $patterns = expandOptionalSegments( $pattern ) ;

            foreach( $patterns as $expandedPattern )
            {
                // Normalize {param:regex} → :param so paths match the
                // `permissions.object` seed format.
                $object = preg_replace( '/\{(\w+):[^}]+}/' , ':$1' , $expandedPattern ) ;
                $object = preg_replace( '/\{(\w+)}/'      , ':$1' , $object ) ;

                if( $pathFilter !== null && !preg_match( $pathFilter , (string) $object ) )
                {
                    continue ;
                }

                foreach( $route->getMethods() as $method )
                {
                    $method = strtoupper( $method ) ;

                    if( !in_array( $method , $methodsFilter , true ) )
                    {
                        continue ;
                    }

                    $name       = $route->getName() ;
                    $permission = $withPermissions ? ( $permissionIndex[ $method . ' ' . $object ] ?? null ) : null ;

                    $rows[] =
                    [
                        Oihana::METHOD         => $method ,
                        Oihana::PATH           => (string) $object ,
                        Schema::NAME           => is_string( $name ) && $name !== '' ? $name : null ,
                        self::FIELD_PERMISSION => $permission ,
                    ] ;
                }
            }
        }

        // Stable ordering : path then method.
        usort( $rows , fn( $a , $b ) => [ $a[ Oihana::PATH ] , $a[ Oihana::METHOD ] ] <=> [ $b[ Oihana::PATH ] , $b[ Oihana::METHOD ] ] ) ;

        return $rows ;
    }

    /**
     * Builds a `"METHOD path" => subject` lookup from the `permissions`
     * collection. Walks the collection in pages so the index works even
     * on large seeds. Silent fallback to an empty index if the model is
     * not wired (e.g. running outside the API container).
     *
     * @return array<string, string>
     */
    protected function buildPermissionIndex() :array
    {
        if( !$this->permissionsModel )
        {
            return [] ;
        }

        $index = [] ;
        $skip  = 0 ;
        $limit = 500 ;

        while( true )
        {
            $page = $this->permissionsModel->list
            ([
                Arango::OFFSET => $skip ,
                Arango::LIMIT  => $limit ,
            ]) ;

            if( !is_array( $page ) || $page === [] )
            {
                break ;
            }

            foreach( $page as $perm )
            {
                $object  = is_object( $perm ) ? ( $perm->object  ?? null ) : null ;
                $action  = is_object( $perm ) ? ( $perm->action  ?? null ) : null ;
                $subject = is_object( $perm ) ? ( $perm->subject ?? null ) : null ;

                if( is_string( $object ) && is_string( $action ) && is_string( $subject ) )
                {
                    $index[ strtoupper( $action ) . ' ' . $object ] = $subject ;
                }
            }

            if( count( $page ) < $limit )
            {
                break ;
            }

            $skip += $limit ;
        }

        return $index ;
    }

    /**
     * Resolves the methods filter from `--method` (CSV) or falls back
     * on the canonical verb list.
     *
     * @return array<int, string>
     */
    protected function parseMethodsOption( InputInterface $input ) :array
    {
        $defaults = [ HttpMethod::GET , HttpMethod::POST , HttpMethod::PATCH , HttpMethod::PUT , HttpMethod::DELETE ] ;

        $raw = $input->getOption( self::OPTION_METHOD ) ;

        if( !is_string( $raw ) || $raw === '' )
        {
            return $defaults ;
        }

        $methods = array_filter( array_map( fn( $m ) => strtoupper( trim( $m ) ) , explode( ',' , $raw ) ) ) ;

        return $methods === [] ? $defaults : array_values( $methods ) ;
    }

    /**
     * Returns true when the given pattern matches one of the
     * configured passthrough prefixes (exact match for `'/'`, prefix
     * match otherwise). Same semantics as the generator command.
     */
    protected function isPassthrough( string $pattern ) :bool
    {
        return array_any
        (
            $this->passthroughPrefixes ,
            fn( $prefix ) => $prefix === '/' ? $pattern === '/' : str_starts_with( $pattern , $prefix )
        ) ;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    protected function emitJson( OutputInterface $output , array $rows ) :void
    {
        $output->writeln( (string) json_encode( $rows , JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) ;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    protected function emitCsv( OutputInterface $output , array $rows , bool $withPermissions ) :void
    {
        $headers = $withPermissions
            ? [ Oihana::METHOD , Oihana::PATH , Schema::NAME , self::FIELD_PERMISSION ]
            : [ Oihana::METHOD , Oihana::PATH , Schema::NAME ] ;

        $output->writeln( implode( ',' , $headers ) ) ;

        foreach( $rows as $row )
        {
            $cells = array_map
            (
                fn( $h ) => $this->csvEscape( (string) ( $row[ $h ] ?? '' ) ) ,
                $headers
            ) ;
            $output->writeln( implode( ',' , $cells ) ) ;
        }
    }

    protected function csvEscape( string $value ) :string
    {
        if( str_contains( $value , ',' ) || str_contains( $value , '"' ) || str_contains( $value , "\n" ) )
        {
            return '"' . str_replace( '"' , '""' , $value ) . '"' ;
        }
        return $value ;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    protected function emitTable( SymfonyStyle $io , array $rows , bool $withPermissions ) :void
    {
        $headers = $withPermissions
            ? [ 'Method' , 'Path' , 'Route name' , 'Permission' ]
            : [ 'Method' , 'Path' , 'Route name' ] ;

        $tableRows = array_map
        (
            fn( $row ) => $withPermissions
                ? [ $row[ Oihana::METHOD ] , $row[ Oihana::PATH ] , $row[ Schema::NAME ] ?? '' , $row[ self::FIELD_PERMISSION ] ?? '' ]
                : [ $row[ Oihana::METHOD ] , $row[ Oihana::PATH ] , $row[ Schema::NAME ] ?? '' ] ,
            $rows
        ) ;

        $io->table( $headers , $tableRows ) ;
        $io->writeln( '  <info>' . count( $rows ) . '</info> route(s) dumped' ) ;
    }
}
