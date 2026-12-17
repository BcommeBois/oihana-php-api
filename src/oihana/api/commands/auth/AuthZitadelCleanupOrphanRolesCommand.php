<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use oihana\zitadel\traits\ZitadelClientTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

/**
 * Lists every role registered in the Zitadel project that no longer has a
 * matching Arango role, and optionally deletes them.
 *
 * A Zitadel role is considered "claimed" when its `key` equals a key an
 * Arango role holds. Each Arango role claims both of its keys, each one when
 * it is not empty :
 *
 * - `$role->identifier` (canonical, pinned at POST time once Zitadel
 *   identifier tracking was wired up) ;
 * - `$role->name`, the key of the roles created before identifier tracking.
 *
 * An empty `identifier` never hides the `name` : such a role stays claimed.
 *
 * Any Zitadel role whose key matches neither is an orphan — typically the
 * by-product of a DELETE that happened after a PATCH rename, before the
 * stable identifier was persisted on the role vertex.
 *
 * Dry-run by default: prints the orphans without touching Zitadel. Pass
 * `--force` to actually delete.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:zitadel:cleanup:orphan:roles             # dry-run
 * bin/console.php command:auth:zitadel:cleanup:orphan:roles --force     # actually delete
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthZitadelCleanupOrphanRolesCommand extends Kernel
{
    use RolesModelTrait    ,
        ZitadelClientTrait ;

    public const string OPTION_FORCE = 'force' ;

    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeRolesModel( $init , $container ) ;
        $this->initializeZitadelClient( $init , $container ) ;
    }

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_FORCE ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Actually delete the orphan roles from Zitadel (omit for a dry-run).'
        ) ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Zitadel — Cleanup orphan roles' ) ;

        if( !$this->zitadelClient )
        {
            $io->error( 'ZitadelClient is not configured — aborting.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( !$this->rolesModel )
        {
            $io->error( 'Roles model is not configured — aborting.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $force = (bool) $input->getOption( self::OPTION_FORCE ) ;

        try
        {
            $zitadelRoles = $this->zitadelClient->listRoles() ;
            $io->writeln( sprintf( '  Zitadel roles found: <comment>%d</comment>' , count( $zitadelRoles ) ) ) ;

            $arangoRoles = $this->rolesModel->list() ?? [] ;
            $io->writeln( sprintf( '  Arango roles found: <comment>%d</comment>' , count( $arangoRoles ) ) ) ;

            $claimed = [] ;

            foreach( $arangoRoles as $role )
            {
                foreach( [ $role->identifier ?? null , $role->name ?? null ] as $key )
                {
                    if( is_string( $key ) && $key !== '' )
                    {
                        $claimed[ $key ] = true ;
                    }
                }
            }

            $orphans = [] ;

            foreach( $zitadelRoles as $zRole )
            {
                $key = $zRole->key ?? null ;

                if( $key && !isset( $claimed[ $key ] ) )
                {
                    $orphans[] = $zRole ;
                }
            }

            if( count( $orphans ) === 0 )
            {
                $io->success( 'No orphan roles found in Zitadel — nothing to clean up.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $io->section( sprintf( '%d orphan role(s) detected' , count( $orphans ) ) ) ;

            foreach( $orphans as $zRole )
            {
                $io->writeln( sprintf
                (
                    '  <comment>•</comment> key=<info>%s</info> displayName=<comment>%s</comment>' ,
                    $zRole->key ?? '?' ,
                    $zRole->displayName ?? '?'
                )) ;
            }

            if( !$force )
            {
                $io->writeln( '' ) ;
                $io->note( 'Dry-run. Re-run with --force to delete these roles from Zitadel.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $io->section( 'Deleting orphans' ) ;

            $deleted = 0 ;
            $failed  = 0 ;

            foreach( $orphans as $zRole )
            {
                $key = $zRole->key ;

                try
                {
                    if( $this->zitadelClient->deleteRole( $key ) === null )
                    {
                        $io->writeln( "  <error>✗</error> $key — refused by Zitadel (see the log)" ) ;
                        $failed++ ;
                        continue ;
                    }

                    $io->writeln( "  <info>✓</info> deleted <comment>$key</comment>" ) ;
                    $deleted++ ;
                }
                catch( Throwable $e )
                {
                    $io->writeln( "  <error>✗</error> $key — " . $e->getMessage() ) ;
                    $failed++ ;
                }
            }

            $io->writeln( '' ) ;

            if( $failed > 0 )
            {
                $io->error( "Deleted $deleted, failed $failed." ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->success( "Deleted $deleted orphan role(s)." ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
