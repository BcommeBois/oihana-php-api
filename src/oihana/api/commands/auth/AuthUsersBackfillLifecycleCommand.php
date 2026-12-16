<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

/**
 * Backfills the lifecycle fields introduced by the U1.8 phase on legacy users.
 *
 * Four fields are written when missing on a user document:
 *
 * - `status`           : defaults to `'active'`. Distinct from `activated` —
 *                        admin-controlled gate for refusing future logins.
 * - `activated`        : derived as `(activated == true) OR (firstLoginAt != null)`.
 *                        Catches users created before `activated` was forced
 *                        to `false` at POST and who already logged in.
 * - `invitationStatus` : materialized projection of the latest invitation row.
 *                        Resolution order:
 *                          1. existing user.invitationStatus when present;
 *                          2. `'accepted'` if the user is already activated;
 *                          3. `'pending'` if a pending invitation row exists;
 *                          4. `'none'` otherwise.
 * - `loginsCount`      : defaults to `0`. Real history is unrecoverable, but
 *                        future logins increment correctly from zero.
 *
 * Without this backfill, the U1.8.c login gate (refuse session when
 * `status !== 'active'`) would lock out every legacy user — superadmin
 * included — because their `status` would read as `null` and not match
 * the active sentinel.
 *
 * `--dry-run` previews the count without writing, `--yes` skips the prompt.
 *
 * Typical one-shot use at deploy time:
 *
 * ```shell
 * bin/console.php command:auth:users:backfill-lifecycle --dry-run
 * bin/console.php command:auth:users:backfill-lifecycle --yes
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthUsersBackfillLifecycleCommand extends Kernel
{
    /**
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

        $this->initializeDatabase( $init , $container ) ;

        $this->invitationsCollection = (string) ( $init[ self::INVITATIONS_COLLECTION ] ?? '' ) ;
        $this->usersCollection       = (string) ( $init[ self::USERS_COLLECTION       ] ?? '' ) ;
    }

    use ArangoTrait ;

    /**
     * `$init` key carrying the Arango collection holding the invitations.
     */
    public const string INVITATIONS_COLLECTION = 'invitationsCollection' ;

    /**
     * `$init` key carrying the Arango collection holding the users.
     */
    public const string USERS_COLLECTION = 'usersCollection' ;

    public const string OPTION_DRY_RUN = 'dry-run' ;
    public const string OPTION_YES     = 'yes'     ;

    /**
     * The invitations collection name. Hydrated from `$init[ self::INVITATIONS_COLLECTION ]`.
     */
    public string $invitationsCollection = '' ;

    /**
     * The users collection name. Hydrated from `$init[ self::USERS_COLLECTION ]`.
     */
    public string $usersCollection = '' ;

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_DRY_RUN ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Preview how many users would be updated without writing.'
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

        $io->title( 'Backfill lifecycle fields on legacy users (status, activated, invitationStatus, loginsCount)' ) ;

        $dryRun = (bool) $input->getOption( self::OPTION_DRY_RUN ) ;
        $yes    = (bool) $input->getOption( self::OPTION_YES ) ;

        if( $dryRun )
        {
            $io->writeln( '  <comment>DRY RUN</comment> — no changes will be made.' ) ;
        }

        $io->newLine() ;

        if( $this->usersCollection === '' || $this->invitationsCollection === '' )
        {
            $io->warning( 'Collections not configured — pass them via the `' . self::USERS_COLLECTION . '` and `' . self::INVITATIONS_COLLECTION . '` init keys.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        try
        {
            $usersCollection       = $this->usersCollection ;
            $invitationsCollection = $this->invitationsCollection ;

            // Eligible = at least one lifecycle field is null.
            $countQuery = '
                FOR u IN @@collection
                    FILTER u.status == null
                        OR u.activated == null
                        OR u.invitationStatus == null
                        OR u.loginsCount == null
                    COLLECT WITH COUNT INTO total
                    RETURN total
            ' ;

            $countBinds = [ '@collection' => $usersCollection ] ;

            $results = $this->getDocuments( $countQuery , $countBinds , [] , true ) ;
            $count   = $results[ 0 ] ?? 0 ;

            if( $count === 0 )
            {
                $io->success( 'No users require backfill. Every user already carries the lifecycle fields.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $io->writeln( "  Found <comment>$count</comment> user(s) with at least one missing lifecycle field." ) ;

            if( $dryRun )
            {
                $io->newLine() ;
                $io->success( "Dry run complete. $count user(s) would be backfilled." ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( !$yes && !$io->confirm( "Backfill $count user(s) with status='active' + derived activated/invitationStatus + loginsCount=0?" , false ) )
            {
                $io->writeln( '  <comment>Aborted.</comment>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            // The sub-query against invitations only fires for users that
            // need an invitationStatus inferred — we keep it inside the
            // resolution to avoid pulling unnecessary rows on already-activated
            // legacy users.
            $backfillQuery = '
                FOR u IN @@collection
                    FILTER u.status == null
                        OR u.activated == null
                        OR u.invitationStatus == null
                        OR u.loginsCount == null
                    LET resolvedActivated = u.activated == true OR u.firstLoginAt != null
                    LET pendingInv = LENGTH(
                        FOR i IN @@invitations
                            FILTER i.object == u._key AND i.actionStatus == "pending"
                            LIMIT 1
                            RETURN 1
                    )
                    LET resolvedInvStatus = u.invitationStatus != null
                        ? u.invitationStatus
                        : ( resolvedActivated
                            ? "accepted"
                            : ( pendingInv > 0 ? "pending" : "none" )
                          )
                    UPDATE u WITH {
                        status          : u.status != null      ? u.status      : "active" ,
                        activated       : resolvedActivated ,
                        invitationStatus: resolvedInvStatus ,
                        loginsCount     : u.loginsCount != null ? u.loginsCount : 0 ,
                        modified        : DATE_ISO8601( DATE_NOW() )
                    } IN @@collection
            ' ;

            $this->prepareAndExecute
            (
                $backfillQuery ,
                [
                    '@collection'  => $usersCollection ,
                    '@invitations' => $invitationsCollection ,
                ]
            ) ;

            $io->newLine() ;
            $io->success( "$count user(s) backfilled." ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Backfill failed: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
