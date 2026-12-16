<?php

namespace oihana\api\commands\auth ;

use DI\Container;

use DI\DependencyException;
use DI\NotFoundException;
use oihana\arango\auth\traits\models\PermissionsModelTrait;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use oihana\api\enums\Definition;

use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;
use oihana\reflect\exceptions\ConstantException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Exports permissions and roles from ArangoDB to a TOML seed file.
 *
 * Generates a seed file compatible with auth:import and auth:setup.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:export
 * bin/console.php command:auth:export --file my-export.toml
 * ```
 */
class AuthExportCommand extends Kernel
{
    use PermissionsModelTrait ,
        RolesModelTrait       ;

    public const string OPTION_FILE = 'file' ;

    /**
     * Creates a new AuthExportCommand instance.
     *
     * @param string|null $name
     * @param Container|null $container
     * @param array $init
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeRolesModel( $init , $container ) ;
        $this->initializePermissionsModel( $init , $container ) ;
    }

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
            description : 'Output file path (default: api/configs/auth-export.toml).'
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
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth Export' ) ;

        $configPath = $this->container->get( Definition::CONFIG_PATH ) ;
        $filePath   = $input->getOption( self::OPTION_FILE ) ?? $configPath . '/auth-export.toml' ;

        if( !str_ends_with( $filePath , '.toml' ) )
        {
            $filePath .= '.toml' ;
        }

        // ---- Export roles

        $io->section( 'Exporting roles' ) ;

        $roles = $this->rolesModel->list([ Arango::LIMIT => 0 , Arango::SKIN => 'full' ]) ;

        $tomlRoles      = [] ;
        $tomlRolesPerms = [] ;

        foreach( $roles as $role )
        {
            $entry =
            [
                'name'      => $role->name      ?? '' ,
                'color'     => $role->color     ?? '' ,
                'level'     => $role->level     ?? 0 ,
                'system'    => $role->system    ?? false ,
                'protected' => $role->protected ?? false ,
            ] ;

            if( $role->protected ?? false )
            {
                $entry[ 'wildcard' ] = true ;
            }

            $alternateName = $role->alternateName ?? null ;
            if( is_object( $alternateName ) )
            {
                $entry[ 'alternateName' ] = (array) $alternateName ;
            }
            elseif( is_array( $alternateName ) )
            {
                $entry[ 'alternateName' ] = $alternateName ;
            }

            $description = $role->description ?? null ;
            if( is_object( $description ) )
            {
                $entry[ 'description' ] = (array) $description ;
            }
            elseif( is_array( $description ) )
            {
                $entry[ 'description' ] = $description ;
            }

            $tomlRoles[] = $entry ;

            // Collect role permissions mapping
            $roleName    = $role->name ?? '' ;
            $permissions = $role->permissions ?? [] ;

            if( !empty( $permissions ) )
            {
                $tomlRolesPerms[ $roleName ] = array_map
                (
                    fn( $p ) => $p->subject ?? '' ,
                    $permissions
                ) ;
            }

            $io->writeln( "  <info>✓</info> Role <comment>$roleName</comment>" ) ;
        }

        // ---- Export permissions

        $io->section( 'Exporting permissions' ) ;

        $permissions = $this->permissionsModel->list([ Arango::LIMIT => 0 ]) ;

        $tomlPermissions = [] ;

        foreach( $permissions as $perm )
        {
            $entry =
            [
                'subject' => $perm->subject ?? '' ,
                'object'  => $perm->object  ?? '' ,
                'action'  => $perm->action  ?? '' ,
            ] ;

            $description = $perm->description ?? null ;
            if( is_object( $description ) )
            {
                $entry[ 'description' ] = (array) $description ;
            }
            elseif( is_array( $description ) )
            {
                $entry[ 'description' ] = $description ;
            }

            $tomlPermissions[] = $entry ;
        }

        $count = count( $tomlPermissions ) ;
        $io->writeln( "  <info>✓</info> <comment>$count</comment> permissions exported" ) ;

        // ---- Write TOML file

        $io->section( 'Writing file' ) ;

        $toml = $this->buildToml( $tomlRoles , $tomlPermissions , $tomlRolesPerms ) ;

        file_put_contents( $filePath , $toml ) ;

        $io->writeln( "  <info>✓</info> Written to <comment>$filePath</comment>" ) ;

        $io->success( 'Export complete!' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    // =========================================================================
    // Protected
    // =========================================================================

    /**
     * Builds a TOML string from the exported data.
     */
    protected function buildToml( array $roles , array $permissions , array $rolesPerms ) :string
    {
        $lines = [] ;

        $lines[] = '# Auth Seed Export' ;
        $lines[] = '# Generated by auth:export on ' . date( 'Y-m-d H:i:s' ) ;
        $lines[] = '' ;

        // ---- Roles

        $lines[] = '# Roles' ;
        $lines[] = '' ;

        foreach( $roles as $role )
        {
            $lines[] = '[[roles]]' ;
            $lines[] = 'name        = ' . $this->tomlString( $role[ 'name' ] ) ;
            $lines[] = 'color       = ' . $this->tomlString( $role[ 'color' ] ) ;
            $lines[] = 'level       = ' . $role[ 'level' ] ;
            $lines[] = 'system      = ' . ( $role[ 'system' ] ? 'true' : 'false' ) ;
            $lines[] = 'protected   = ' . ( $role[ 'protected' ] ? 'true' : 'false' ) ;

            if( $role[ 'wildcard' ] ?? false )
            {
                $lines[] = 'wildcard    = true' ;
            }

            $lines[] = '' ;

            // The i18n sub-tables must trail every scalar key of the `[[roles]]`
            // entry : in TOML, a key written after a `[roles.x]` header would bind
            // to that sub-table instead of the role itself.

            if( isset( $role[ 'alternateName' ] ) )
            {
                $lines[] = '[roles.alternateName]' ;
                foreach( $role[ 'alternateName' ] as $lang => $text )
                {
                    $lines[] = "$lang = " . $this->tomlString( $text ) ;
                }
                $lines[] = '' ;
            }

            if( isset( $role[ 'description' ] ) )
            {
                $lines[] = '[roles.description]' ;
                foreach( $role[ 'description' ] as $lang => $text )
                {
                    $lines[] = "$lang = " . $this->tomlString( $text ) ;
                }
                $lines[] = '' ;
            }
        }

        // ---- Permissions

        $lines[] = '# Permissions' ;
        $lines[] = '' ;

        foreach( $permissions as $perm )
        {
            $lines[] = '[[permissions]]' ;
            $lines[] = 'subject = ' . $this->tomlString( $perm[ 'subject' ] ) ;
            $lines[] = 'object  = ' . $this->tomlString( $perm[ 'object' ] ) ;
            $lines[] = 'action  = ' . $this->tomlString( $perm[ 'action' ] ) ;
            $lines[] = '' ;

            if( isset( $perm[ 'description' ] ) )
            {
                $lines[] = '[permissions.description]' ;
                foreach( $perm[ 'description' ] as $lang => $text )
                {
                    $lines[] = "$lang = " . $this->tomlString( $text ) ;
                }
                $lines[] = '' ;
            }
        }

        // ---- Roles permissions mapping

        $lines[] = '# Role -> Permissions mappings' ;
        $lines[] = '' ;
        $lines[] = '[roles_permissions]' ;
        $lines[] = '' ;

        foreach( $rolesPerms as $roleName => $subjects )
        {
            $quoted = array_map( fn( $s ) => $this->tomlString( $s ) , $subjects ) ;
            $lines[] = "$roleName = [" ;
            $lines[] = '    ' . implode( ' , ' , $quoted ) . ' ,' ;
            $lines[] = ']' ;
            $lines[] = '' ;
        }

        return implode( "\n" , $lines ) ;
    }

    /**
     * Escapes a string for TOML.
     */
    private function tomlString( string $value ) :string
    {
        return '"' . addcslashes( $value , '"\\' ) . '"' ;
    }
}
