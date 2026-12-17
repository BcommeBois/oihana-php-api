<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

use xyz\oihana\schema\auth\User;

use org\schema\constants\Schema;

/**
 * Toggles the `protected` flag on a user document.
 *
 * Marks a user as immutable through the public REST API : every
 * destructive route (`DELETE /users/{id}`, `PATCH /users/{id}`,
 * `DELETE /users/{id}/roles/{targetId}` for the superadmin role)
 * refuses to operate on a `protected: true` document and emits the
 * stable `protected_user` reason.
 *
 * Reserved for the bootstrap superadmin (Marc) and any future system
 * account that must survive every cleanup operation. Idempotent : a
 * second run with the same option flips no field.
 *
 * Typical use :
 *
 * ```shell
 * # Protect Alice by email
 * bin/console.php command:auth:protect:user --email=alice@example.com
 *
 * # Protect by Arango _key
 * bin/console.php command:auth:protect:user --user-key=100001
 *
 * # Lift the protection
 * bin/console.php command:auth:protect:user --email=alice@example.com --unprotect
 *
 * # Preview without writing
 * bin/console.php command:auth:protect:user --email=alice@example.com --dry-run
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthProtectUserCommand extends Kernel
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

        $this->initializeUsersModel( $init , $container ) ;
    }

    use UsersModelTrait ;

    public const string OPTION_DRY_RUN   = 'dry-run' ;
    public const string OPTION_EMAIL     = 'email' ;
    public const string OPTION_UNPROTECT = 'unprotect' ;
    public const string OPTION_USER_KEY  = 'user-key' ;
    public const string OPTION_YES       = 'yes' ;

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_EMAIL ,
            shortcut    : 'e' ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Email address of the user to protect (mutually exclusive with --user-key).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_USER_KEY ,
            shortcut    : 'k' ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Arango _key of the user document (mutually exclusive with --email).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_UNPROTECT ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Remove the `protected` flag instead of setting it.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_DRY_RUN ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Preview the change without writing to ArangoDB.'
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

        $email     = (string) ( $input->getOption( self::OPTION_EMAIL    ) ?? '' ) ;
        $userKey   = (string) ( $input->getOption( self::OPTION_USER_KEY ) ?? '' ) ;
        $unprotect = (bool)     $input->getOption( self::OPTION_UNPROTECT ) ;
        $dryRun    = (bool)     $input->getOption( self::OPTION_DRY_RUN   ) ;
        $yes       = (bool)     $input->getOption( self::OPTION_YES       ) ;

        $action = $unprotect ? 'unprotect' : 'protect' ;

        $io->title( $unprotect ? 'Unprotect user' : 'Protect user' ) ;

        if( $email === '' && $userKey === '' )
        {
            $io->error( 'Missing target — pass --email <address> or --user-key <_key>.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( $email !== '' && $userKey !== '' )
        {
            $io->error( '--email and --user-key are mutually exclusive.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( !$this->usersModel )
        {
            $io->error( 'Users model is not available — pass it via the `' . self::USERS_MODEL . '` init key.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        try
        {
            $user = $userKey !== ''
                ? $this->usersModel->get([ Arango::KEY => Schema::_KEY  , Arango::VALUE => $userKey ])
                : $this->usersModel->get([ Arango::KEY => Schema::EMAIL , Arango::VALUE => $email   ]) ;

            if( !$user )
            {
                $io->warning( $userKey !== ''
                    ? "No user found with _key=$userKey."
                    : "No user found with email=$email." ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $resolvedKey   = (string) ( $user->_key      ?? '' ) ;
            $resolvedEmail = (string) ( $user->email     ?? '(no email)' ) ;
            $given         = (string) ( $user->givenName  ?? '' ) ;
            $family        = (string) ( $user->familyName ?? '' ) ;
            $current       = (bool)   ( $user->protected ?? false ) ;
            $target        = !$unprotect ;

            $io->writeln( '  <comment>Target user</comment>' ) ;
            $io->writeln( "    _key      : <info>$resolvedKey</info>" ) ;
            $io->writeln( "    name      : <info>$given $family</info>" ) ;
            $io->writeln( "    email     : <info>$resolvedEmail</info>" ) ;
            $io->writeln( '    protected : <info>' . ( $current ? 'true' : 'false' ) . '</info>' ) ;
            $io->newLine() ;

            if( $current === $target )
            {
                $io->success( "User $resolvedKey is already " . ( $target ? 'protected' : 'unprotected' ) . ' — nothing to do.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( $dryRun )
            {
                $io->writeln( '  <comment>DRY RUN</comment> — no changes written.' ) ;
                $io->success( "Would $action user $resolvedKey ( protected: " . ( $current ? 'true' : 'false' ) . ' → ' . ( $target ? 'true' : 'false' ) . ' ).' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( !$yes && !$io->confirm( ucfirst( $action ) . " user $resolvedKey?" , false ) )
            {
                $io->writeln( '  <comment>Aborted.</comment>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $this->usersModel->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $resolvedKey ,
                Arango::DOC   =>
                [
                    User::PROTECTED => $target ,
                ] ,
            ]) ;

            $io->newLine() ;
            $io->success( "User $resolvedKey " . ( $target ? 'protected' : 'unprotected' ) . ' ( protected: ' . ( $current ? 'true' : 'false' ) . ' → ' . ( $target ? 'true' : 'false' ) . ' ).' ) ;
        }
        catch( Throwable $e )
        {
            $io->error( ucfirst( $action ) . ' failed: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
