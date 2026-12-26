<?php

namespace oihana\api\commands\auth ;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use Throwable;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;

use Slim\App;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use oihana\api\commands\auth\traits\AuthSeedTrait;
use oihana\api\commands\auth\traits\PermissionIndexTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\auth\enums\PermissionEffect;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\http\HttpMethod;
use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;
use oihana\exceptions\UnsupportedOperationException;
use org\iso\ISO639_1;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

use function oihana\api\helpers\routing\expandOptionalSegments;
use function oihana\api\helpers\routing\matchRoutePrefix;
use function oihana\api\helpers\routing\slimToCasbinPattern;
use function oihana\api\init\initRoutes;

/**
 * Generates permission entries from the declared Slim routes.
 *
 * Initializes the Slim route collector from the DI container definitions
 * and generates a TOML-compatible list of permissions for all HTTP routes.
 * Optionally persists the resulting permissions in ArangoDB and assigns
 * them to a list of roles passed via `--assign` : a route that a permission
 * already guards gets no second one, the roles receive the permission it has.
 *
 * Project-specific values (the API identifier, the passthrough prefixes
 * to skip while scanning routes) are injected via `$init` so the command
 * stays free of any project enum import — see the DI definition at
 * `definitions/@commands/auth/generatePermissions.php`.
 *
 * Usage :
 * ```shell
 * bin/console.php command:auth:generate:permissions
 * bin/console.php command:auth:generate:permissions --file generated-permissions.toml
 * bin/console.php command:auth:generate:permissions --assign superadmin,admin
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthGeneratePermissionsCommand extends Kernel
{
    /**
     * Creates a new AuthGeneratePermissionsCommand instance.
     *
     * @param string|null    $name
     * @param Container|null $container
     * @param array          $init
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeSeedDependencies( $init , $container ) ;

        $this->apiIdentifier        = (string) ( $init[ self::API_IDENTIFIER        ] ?? 'default-api' ) ;
        $this->passthroughPrefixes  = (array)  ( $init[ self::PASSTHROUGH_PREFIXES  ] ?? []            ) ;
    }

    use AuthSeedTrait        ,
        PermissionIndexTrait ;

    /**
     * `$init` key carrying the API identifier (parent of imported permissions).
     */
    public const string API_IDENTIFIER = 'apiIdentifier' ;

    /**
     * `$init` key carrying the list of route prefixes to exclude from the
     * scan (typically public passthrough routes : login callback, OIDC
     * webhooks, etc.). A prefix may name a method : `GET /settings`.
     */
    public const string PASSTHROUGH_PREFIXES = 'passthroughPrefixes' ;

    public const string OPTION_ASSIGN = 'assign' ;
    public const string OPTION_FILE   = 'file' ;

    public string $apiIdentifier = 'default-api' ;

    /**
     * Route prefixes that bypass the permission scan (typically the
     * public passthrough routes such as the OIDC login callback).
     *
     * @var array<int, string>
     */
    public array $passthroughPrefixes = [] ;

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
            description : 'Output file path. If not provided, outputs to stdout.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_ASSIGN ,
            shortcut    : 'a' ,
            mode        : InputOption::VALUE_OPTIONAL ,
            description : 'Comma-separated list of roles to assign all generated permissions to (e.g. superadmin,admin).'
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
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth Generate Permissions' ) ;

        // ---- Scan routes

        $io->section( 'Scanning routes' ) ;

        $permissions = $this->scanRoutes( $io ) ;

        $count = count( $permissions ) ;
        $io->newLine() ;
        $io->writeln( "  <info>$count</info> permissions generated" ) ;

        // ---- Output

        $io->section( 'Output' ) ;

        $toml     = $this->buildPermissionsToml( $permissions ) ;
        $filePath = $input->getOption( self::OPTION_FILE ) ;

        if( $filePath )
        {
            if( !str_ends_with( $filePath , '.toml' ) )
            {
                $filePath .= '.toml' ;
            }

            file_put_contents( $filePath , $toml ) ;
            $io->writeln( "  <info>✓</info> Written to <comment>$filePath</comment>" ) ;
        }
        else
        {
            $output->writeln( $toml ) ;
        }

        // ---- Assign permissions to roles

        $assignRoles = $input->getOption( self::OPTION_ASSIGN ) ;

        if( $assignRoles && $this->permissionsModel && $this->rolesModel && $this->roleHasPermissions && $this->apiHasPermissions )
        {
            $io->section( 'Assigning permissions to roles' ) ;

            $api    = $this->apisModel?->get([ Arango::KEY => Schema::IDENTIFIER , Arango::VALUE => $this->apiIdentifier ]) ;
            $apiKey = $api->_key ?? null ;

            $permKeys  = $this->importPermissions( $io , $this->reusePermissions( $io , $permissions ) , $apiKey ) ;
            $roleNames = array_map( 'trim' , explode( ',' , $assignRoles ) ) ;

            $this->assignPermissionsToRoles( $io , $roleNames , $permKeys ) ;
        }

        $io->success( 'Generation complete!' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    // =========================================================================
    // Protected
    // =========================================================================

    /**
     * Assigns every permission key to each of the given role names. Each
     * role is looked up by its canonical `name`, missing roles are
     * reported and skipped.
     *
     * @param SymfonyStyle           $io
     * @param array<int, string>     $roleNames
     * @param array<string, ?string> $permKeys  Map of subject => permission _key.
     *
     * @return void
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    protected function assignPermissionsToRoles( SymfonyStyle $io , array $roleNames , array $permKeys ) :void
    {
        foreach( $roleNames as $roleName )
        {
            $role = $this->rolesModel->get([ Arango::KEY => Schema::NAME , Arango::VALUE => $roleName ]) ;

            if( !$role )
            {
                $io->writeln( "  <error>✗</error> Role <comment>$roleName</comment> not found" ) ;
                continue ;
            }

            $roleKey      = $role->_key ;
            $edgesCreated = 0 ;
            $edgesSkipped = 0 ;

            foreach( $permKeys as $permKey )
            {
                if( !$permKey )
                {
                    continue ;
                }

                try
                {
                    $this->roleHasPermissions->insertEdge( $roleKey , $permKey ) ;
                    $edgesCreated++ ;
                }
                catch( Error409 )
                {
                    $edgesSkipped++ ;
                }
                catch( Throwable ) {}
            }

            $io->writeln( "  <info>✓</info> Role <comment>$roleName</comment>: $edgesCreated new, $edgesSkipped existing" ) ;
        }
    }

    /**
     * Builds a TOML string for the given permissions array.
     *
     * @param array<int, array<string, mixed>> $permissions
     *
     * @return string
     */
    protected function buildPermissionsToml( array $permissions ) :string
    {
        $lines = [] ;

        $lines[] = '# Generated permissions from routes' ;
        $lines[] = '# Generated on ' . date( 'Y-m-d H:i:s' ) ;
        $lines[] = '' ;

        foreach( $permissions as $perm )
        {
            $lines[] = '[[permissions]]' ;
            $lines[] = 'subject = "' . addcslashes( $perm[ Oihana::SUBJECT ] , '"' ) . '"' ;
            $lines[] = 'object  = "' . addcslashes( $perm[ Oihana::OBJECT ] , '"' ) . '"' ;
            $lines[] = 'action  = "' . $perm[ Oihana::ACTION ] . '"' ;
            $lines[] = '' ;
            $lines[] = '[permissions.description]' ;
            $lines[] = 'fr = "' . addcslashes( $perm[ Schema::DESCRIPTION ][ ISO639_1::FR ] , '"' ) . '"' ;
            $lines[] = 'en = "' . addcslashes( $perm[ Schema::DESCRIPTION ][ ISO639_1::EN ] , '"' ) . '"' ;
            $lines[] = '' ;
        }

        return implode( "\n" , $lines ) ;
    }

    /**
     * Generates a human-readable description for a route + method pair.
     *
     * @param string $path
     * @param string $method
     * @param string $lang  ISO 639-1 language code (`fr` or `en`).
     *
     * @return string
     */
    protected function generateDescription( string $path , string $method , string $lang ) :string
    {
        $clean = ltrim( $path , '/' ) ;
        $clean = preg_replace( '/\/:[^\/]+/' , '' , $clean ) ;
        $clean = str_replace( '/' , ' ' , $clean ) ;

        $hasParam = str_contains( $path , ':' ) ;

        if( $lang === ISO639_1::FR )
        {
            return match( strtoupper( $method ) )
            {
                HttpMethod::GET    => $hasParam ? "Voir $clean" : "Lister $clean" ,
                HttpMethod::POST   => "Créer $clean" ,
                HttpMethod::PATCH  => "Modifier $clean" ,
                HttpMethod::PUT    => "Remplacer $clean" ,
                HttpMethod::DELETE => "Supprimer $clean" ,
                default            => "$method $clean" ,
            } ;
        }

        return match( strtoupper( $method ) )
        {
            HttpMethod::GET    => $hasParam ? "View $clean" : "List $clean" ,
            HttpMethod::POST   => "Create $clean" ,
            HttpMethod::PATCH  => "Update $clean" ,
            HttpMethod::PUT    => "Replace $clean" ,
            HttpMethod::DELETE => "Delete $clean" ,
            default            => "$method $clean" ,
        } ;
    }

    /**
     * Generates a permission subject from a route path and HTTP method.
     *
     * @param string $path
     * @param string $method
     *
     * @return string
     */
    protected function generateSubject( string $path , string $method ) :string
    {
        $clean = ltrim( $path , '/' ) ;
        $clean = preg_replace( '/\/:[^\/]+/' , '' , $clean ) ;
        $clean = preg_replace( '/\/\{[^}]+}/' , '' , $clean ) ;
        $clean = str_replace( '/' , '.' , $clean ) ;

        $hasParam = preg_match( '/[{:]/' , $path ) ;

        $action = match( strtoupper( $method ) )
        {
            HttpMethod::GET    => $hasParam ? 'get' : 'list' ,
            HttpMethod::POST   => 'create' ,
            HttpMethod::PATCH  => 'update' ,
            HttpMethod::PUT    => 'replace' ,
            HttpMethod::DELETE => 'delete' ,
            default            => strtolower( $method ) ,
        } ;

        return "$clean:$action" ;
    }

    /**
     * Replaces the subject of each generated permission whose route is already
     * guarded by the subject of the permission that guards it.
     *
     * The subject of a permission is free, only its path and its method are
     * compared. A route seeded as `system:info` is generated as `info:list` :
     * writing it would give the same right twice, with a poorer text.
     *
     * @param SymfonyStyle                     $io
     * @param array<int, array<string, mixed>> $permissions The generated permissions.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws Throwable When the permissions cannot be read.
     */
    protected function reusePermissions( SymfonyStyle $io , array $permissions ) :array
    {
        $index  = $this->buildPermissionIndex( PermissionEffect::ALLOW ) ;
        $reused = 0 ;

        foreach( $permissions as &$permission )
        {
            $subject = $index[ $this->permissionIndexKey( $permission[ Oihana::ACTION ] , $permission[ Oihana::OBJECT ] ) ] ?? null ;

            if( $subject !== null && $subject !== $permission[ Oihana::SUBJECT ] )
            {
                $permission[ Oihana::SUBJECT ] = $subject ;
                $reused++ ;
            }
        }

        unset( $permission ) ;

        if( $reused > 0 )
        {
            $io->writeln( "  <info>→</info> <comment>$reused</comment> route(s) already guarded under another subject : the existing permission is used" ) ;
        }

        return $permissions ;
    }

    /**
     * Registers the Slim routes and walks every registered
     * route to derive a list of permissions. Routes matching the
     * configured passthrough prefixes are excluded, as are `/count`
     * read-only sub-routes (covered by the parent `:list` permission).
     *
     * A route with an optional segment, `/users[/{id}]`, serves two paths : each one is read, the longest first, since the
     * permission is compared to the path of the request, which never holds a bracket. When both would have the same subject,
     * the longest keeps it, and the other is reported.
     *
     * @param SymfonyStyle $io
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    protected function scanRoutes( SymfonyStyle $io ) :array
    {
        try
        {
            initRoutes( $this->container ) ;
        }
        catch( Throwable ) {}

        /** @var App $app */
        $app    = $this->container->get( App::class ) ;
        $routes = $app->getRouteCollector()->getRoutes() ;

        if( empty( $routes ) )
        {
            $io->warning( 'No routes found. Make sure the route definitions are loaded.' ) ;
        }

        $permissions = [] ;
        $seen        = [] ;
        $methods     = [ HttpMethod::GET , HttpMethod::POST , HttpMethod::PATCH , HttpMethod::PUT , HttpMethod::DELETE ] ;

        foreach( $routes as $route )
        {
            foreach( array_reverse( expandOptionalSegments( $route->getPattern() ) ) as $pattern )
            {
                if( str_ends_with( $pattern , '/count' ) )
                {
                    continue ;
                }

                // {param:regex} → :param, as the seeded permissions write it
                $object = slimToCasbinPattern( $pattern ) ;

                foreach( $route->getMethods() as $method )
                {
                    $method = strtoupper( $method ) ;

                    if( !in_array( $method , $methods , true ) || $this->isPassthrough( $pattern , $method ) )
                    {
                        continue ;
                    }

                    $subject = $this->generateSubject( $object , $method ) ;

                    if( isset( $seen[ $subject ] ) )
                    {
                        if( $seen[ $subject ] !== $object )
                        {
                            $io->writeln( "  <comment>!</comment> $method $object is not generated : <comment>$subject</comment> already names {$seen[ $subject ]}" ) ;
                        }

                        continue ;
                    }

                    $seen[ $subject ] = $object ;

                    $permissions[] =
                    [
                        Oihana::SUBJECT     => $subject ,
                        Oihana::OBJECT      => $object ,
                        Oihana::ACTION      => $method ,
                        Schema::DESCRIPTION =>
                        [
                            ISO639_1::FR => $this->generateDescription( $object , $method , ISO639_1::FR ) ,
                            ISO639_1::EN => $this->generateDescription( $object , $method , ISO639_1::EN ) ,
                        ] ,
                    ] ;

                    $io->writeln( "  <info>✓</info> <comment>$subject</comment> ($method $object)" ) ;
                }
            }
        }

        return $permissions ;
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Returns true when the given route matches one of the
     * configured passthrough prefixes ({@see matchRoutePrefix()}).
     *
     * @param string $pattern
     * @param string $method
     *
     * @return bool
     */
    private function isPassthrough( string $pattern , string $method ) :bool
    {
        return array_any( $this->passthroughPrefixes , fn( $prefix ) => matchRoutePrefix( $prefix , $pattern , $method ) ) ;
    }
}
