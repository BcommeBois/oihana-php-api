<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\traits\EagerServicesTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\zitadel\traits\ZitadelClientTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;
use org\schema\constants\Schema;

/**
 * Force-deletes a user from ArangoDB and (optionally) from Zitadel,
 * bypassing the level-hierarchy guard enforced on the HTTP route.
 *
 * Designed for CLI cleanup of orphan users that the standard
 * `DELETE /users/{id}` route refuses to remove — typically a peer
 * created by an integration test or a same-level admin who must
 * be evicted by another peer.
 *
 * The command goes straight through the Documents model. Its
 * `afterDelete` signal purges the `user_has_roles` and
 * `user_has_permissions` edges and the `rbac` rows (Casbin policies +
 * groupings) of the deleted subject only when their listeners are wired :
 * the services of the {@see EagerServicesTrait::EAGERS} init key are
 * resolved just before the deletion, as the HTTP entry point resolves
 * them at boot. Without that key, the console wires none of them.
 * Zitadel synchronisation runs first so the OIDC user is removed
 * before the Arango row disappears.
 *
 * No level check, no self-delete check, no session revocation cascade —
 * this is a maintenance escape hatch, not a request flow. The CLI is
 * intentionally interactive (confirmation required) unless `--yes` is
 * passed, to prevent accidental wipes.
 *
 * Typical use :
 *
 * ```shell
 * bin/console.php command:auth:users:force-delete --key 100002
 * bin/console.php command:auth:users:force-delete --key 100002 --yes
 * bin/console.php command:auth:users:force-delete --key 100002 --no-zitadel --yes
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthUsersForceDeleteCommand extends Kernel
{
    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeEagers        ( $init )
             ->initializeUsersModel    ( $init , $container )
             ->initializeZitadelClient ( $init , $container ) ;
    }

    use EagerServicesTrait ,
        UsersModelTrait    ,
        ZitadelClientTrait ;

    public const string OPTION_KEY        = 'key' ;
    public const string OPTION_NO_ZITADEL = 'no-zitadel' ;
    public const string OPTION_YES        = 'yes' ;

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_KEY ,
            shortcut    : 'k' ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Arango _key of the user document to delete.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_NO_ZITADEL ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the Zitadel deletion step (use when the Zitadel user is already gone).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the interactive confirmation prompt.'
        ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Force delete user (bypass level-hierarchy guard)' ) ;

        $key       = (string) ( $input->getOption( self::OPTION_KEY ) ?? '' ) ;
        $noZitadel = (bool)   $input->getOption( self::OPTION_NO_ZITADEL ) ;
        $yes       = (bool)   $input->getOption( self::OPTION_YES ) ;

        if( $key === '' )
        {
            $io->error( 'Missing required --key <arango_key> option.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( !$this->usersModel )
        {
            $io->error( 'Users model is not available — pass it via the `' . self::USERS_MODEL . '` init key.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        try
        {
            $user = $this->usersModel->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $key ]) ;

            if( !$user )
            {
                $io->warning( "No user found with _key=$key — nothing to delete." ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $identifier = $user->identifier ?? null ;
            $email      = $user->email      ?? '(no email)' ;
            $given      = $user->givenName  ?? '' ;
            $family     = $user->familyName ?? '' ;

            $io->writeln( '  <comment>Target user</comment>' ) ;
            $io->writeln( "    _key       : <info>$key</info>" ) ;
            $io->writeln( "    name       : <info>$given $family</info>" ) ;
            $io->writeln( "    email      : <info>$email</info>" ) ;
            $io->writeln( '    identifier : <info>' . ( $identifier ?? '(none)' ) . '</info>' ) ;
            $io->newLine() ;

            if( !$yes && !$io->confirm( "Force-delete this user? Edges + Casbin policies will be cleaned via the standard cascade. Zitadel deletion: " . ( $noZitadel ? '<comment>SKIPPED</comment>' : '<info>ENABLED</info>' ) , false ) )
            {
                $io->writeln( '  <comment>Aborted.</comment>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            // ---- Step 1 : Zitadel cleanup (best-effort, log on failure
            //               so the Arango row can still be removed even
            //               when the OIDC side is unreachable or the
            //               account is already gone).
            if( !$noZitadel && $this->zitadelClient && $identifier )
            {
                try
                {
                    if( $this->zitadelClient->deleteUser( (string) $identifier ) === null )
                    {
                        $io->writeln( "  <comment>·</comment> Zitadel deletion failed: refused by Zitadel (see the log) — the account <comment>$identifier</comment> may stay on Zitadel." ) ;
                    }
                    else
                    {
                        $io->writeln( "  <info>✓</info> Zitadel user <comment>$identifier</comment> deleted." ) ;
                    }
                }
                catch( Throwable $e )
                {
                    $io->writeln( "  <comment>·</comment> Zitadel deletion skipped: " . $e->getMessage() ) ;
                }
            }
            else if( $noZitadel )
            {
                $io->writeln( '  <comment>·</comment> Zitadel deletion skipped (--no-zitadel).' ) ;
            }
            else if( !$identifier )
            {
                $io->writeln( '  <comment>·</comment> No Zitadel identifier on the user vertex — nothing to remove from OIDC.' ) ;
            }
            else
            {
                $io->writeln( "  <comment>·</comment> Zitadel client not configured — the account <comment>$identifier</comment> stays on Zitadel." ) ;
            }

            // ---- Step 2 : Arango deletion. The listeners of the eager
            //               services purge, on the afterDelete signal,
            //               the user_has_roles / user_has_permissions
            //               edges and the rbac rows keyed on the user.
            $this->loadEagers( $this->container ) ;

            $this->usersModel->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $key ]) ;

            $io->writeln
            (
                empty( $this->eagers )
                ? "  <comment>·</comment> Arango user row <comment>$key</comment> deleted — no eager service given (`" . self::EAGERS . "`) : its edges and Casbin rows may stay."
                : "  <info>✓</info> Arango user row <comment>$key</comment> deleted (edges + Casbin policies cascaded)."
            ) ;

            $io->newLine() ;
            $io->success( "User $key force-deleted." ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Force delete failed: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
