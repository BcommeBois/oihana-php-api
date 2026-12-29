<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\traits\InvitationLifecycleTrait;
use oihana\arango\auth\traits\models\InvitationsModelTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\Output;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;
use xyz\oihana\schema\constants\Oihana;

/**
 * Recomputes `user.invitationStatus` from the latest invitation row
 * attached to each user, healing any historical drift between the two
 * collections.
 *
 * Why this exists: until the cancel-side mirror was wired in, every
 * `DELETE /invitations/{id}` left the corresponding user document with
 * a stale `invitationStatus`. This command is the catch-up tool — it
 * walks every user, looks up their most recent invitation by `created`
 * timestamp, and writes the matching status onto the user.
 *
 * Decision matrix (cf. {@see InvitationLifecycleTrait::computeMirrorTarget}):
 *
 *  - `user.loginsCount > 0`   → skipped (user activated, mirror irrelevant)
 *  - no invitation row at all → user.invitationStatus is kept : the invitation was
 *    removed once it had ended long ago. `pending` becomes `expired`, and a user
 *    without any status gets `none`
 *  - latest invitation found  → user.invitationStatus = invitation.actionStatus
 *
 * Dry-run by default. Pass `--force` to actually write the diffs.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:invitations:resync           # dry-run
 * bin/console.php command:auth:invitations:resync --force   # apply
 * ```
 *
 * Note: like `auth:rbac:purge:orphans`, the command preloads the users
 * and invitations collections in memory. Adapt to paginated streaming
 * if either collection grows past ~100k rows.
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthInvitationsResyncCommand extends Kernel
{
    use InvitationLifecycleTrait ,
        InvitationsModelTrait    ,
        UsersModelTrait          ;

    /**
     * The `--force` option : writes the diffs. Without it, the command only prints them.
     */
    public const string OPTION_FORCE = 'force' ;

    /**
     * The bucket of the writes that failed.
     */
    private const string BUCKET_ERRORS = 'errors' ;

    /**
     * The bucket of the users left alone, because they are activated.
     */
    private const string BUCKET_SKIPPED = 'skipped' ;

    /**
     * The bucket of the diffs to write.
     */
    private const string BUCKET_SYNCED = 'synced' ;

    /**
     * The bucket of the users already in step.
     */
    private const string BUCKET_UNCHANGED = 'unchanged' ;

    /**
     * The status a diff reads on the user.
     */
    private const string ROW_CURRENT = 'current' ;

    /**
     * The status a diff writes on the user.
     */
    private const string ROW_TARGET = 'target' ;

    /**
     * Creates a new AuthInvitationsResyncCommand.
     *
     * @param string|null          $name      The name of the command.
     * @param Container|null       $container The DI container, which gives the models.
     * @param array<string, mixed> $init      The options of the command : the models of the invitations and of the users.
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeInvitationsModel( $init , $container ) ;
        $this->initializeUsersModel( $init , $container ) ;
    }

    /**
     * Declares the `--force` option.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_FORCE ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Actually write the resynced invitationStatus values (omit for a dry-run that prints diffs only).'
        ) ;
    }

    /**
     * Prints the users whose status does not follow their latest invitation, and writes it with `--force`.
     *
     * @param InputInterface  $input  The input of the command, with its option.
     * @param OutputInterface $output Where the diffs are told.
     *
     * @return int The exit code : a failure when a model is missing, or when a reading or a write fails.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth invitations — user.invitationStatus resync' ) ;

        if( !$this->usersModel || !$this->invitationsModel )
        {
            $io->error( 'Required models are not configured — aborting.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $force = (bool) $input->getOption( self::OPTION_FORCE ) ;

        try
        {
            $latestByUser = $this->indexLatestInvitations( $this->invitationsModel->list([ Arango::RAW => true ]) ) ;

            $io->writeln( sprintf( '  Indexed latest invitation for <info>%d</info> user(s).' , count( $latestByUser ) ) ) ;

            [ $buckets , $totalUsers ] = $this->bucketUsers( $this->usersModel->list([ Arango::RAW => true ]) , $latestByUser ) ;

            $io->writeln( sprintf( "  Inspected <comment>%d</comment> user(s).\n" , $totalUsers ) ) ;

            // ----------------------------------------------------------
            // Report.
            // ----------------------------------------------------------

            $io->section( sprintf( 'Diffs — %d user(s) need a write' , count( $buckets[ self::BUCKET_SYNCED ] ) ) ) ;

            foreach( $buckets[ self::BUCKET_SYNCED ] as $row )
            {
                $io->writeln( sprintf
                (
                    '  <comment>•</comment> users/<info>%s</info>  invitationStatus: <fg=red>%s</> → <fg=green>%s</>' ,
                    $row[ Oihana::USER_KEY ] , $row[ self::ROW_CURRENT ] , $row[ self::ROW_TARGET ]
                )) ;
            }

            $io->writeln( '' ) ;
            $io->writeln( sprintf( '  Unchanged : <info>%d</info>' , $buckets[ self::BUCKET_UNCHANGED ] ) ) ;
            $io->writeln( sprintf( '  Skipped   : <info>%d</info> (loginsCount > 0 — mirror irrelevant)' , $buckets[ self::BUCKET_SKIPPED ] ) ) ;

            if( count( $buckets[ self::BUCKET_SYNCED ] ) === 0 )
            {
                $io->success( 'All users are in sync — nothing to do.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( !$force )
            {
                $io->writeln( '' ) ;
                $io->note( sprintf( 'Dry-run. Re-run with --force to apply the %d diff(s).' , count( $buckets[ self::BUCKET_SYNCED ] ) ) ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            // ----------------------------------------------------------
            // Apply (--force).
            // ----------------------------------------------------------

            $io->section( 'Applying diffs' ) ;

            $applied = 0 ;

            foreach( $buckets[ self::BUCKET_SYNCED ] as $row )
            {
                try
                {
                    $this->writeUserInvitationStatus( $row[ Oihana::USER_KEY ] , $row[ self::ROW_TARGET ] ) ;
                    $applied++ ;
                }
                catch( Throwable $e )
                {
                    $buckets[ self::BUCKET_ERRORS ][] =
                    [
                        Oihana::USER_KEY => $row[ Oihana::USER_KEY ] ,
                        Output::MESSAGE  => $e->getMessage() ,
                    ] ;
                }
            }

            if( count( $buckets[ self::BUCKET_ERRORS ] ) > 0 )
            {
                $io->section( sprintf( 'Errors — %d', count( $buckets[ self::BUCKET_ERRORS ] ) ) ) ;

                foreach( $buckets[ self::BUCKET_ERRORS ] as $err )
                {
                    $io->writeln( sprintf( '  <comment>•</comment> users/<info>%s</info>  %s' , $err[ Oihana::USER_KEY ] , $err[ Output::MESSAGE ] ) ) ;
                }

                $io->error( sprintf( 'Applied %d diff(s), failed %d.' , $applied , count( $buckets[ self::BUCKET_ERRORS ] ) ) ) ;
            }
            else
            {
                $io->success( sprintf( 'Applied %d diff(s).' , $applied ) ) ;
            }
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand
        (
            $input ,
            $output ,
            count( $buckets[ self::BUCKET_ERRORS ] ?? [] ) > 0 ? ExitCode::FAILURE : ExitCode::SUCCESS ,
            $timestamp
        ) ;
    }

    /**
     * Buckets every user into the resync decision lattice :
     *  - `synced`   : current != target — needs a write
     *  - `unchanged`: current already matches target
     *  - `skipped`  : `computeMirrorTarget()` returned null (activated user)
     *
     * Side-effect free, testable in isolation. Returns `[$buckets, $totalUsers]`
     * where `$buckets` is `[ 'synced' => [...], 'unchanged' => int, 'skipped' => int, 'errors' => [] ]`.
     *
     * @param iterable<int,object>      $users        Iterable of user docs.
     * @param array<string,object>      $latestByUser Map userKey => latest invitation row.
     *
     * @return array{0: array{synced: list<array{userKey:string,current:string,target:string}>, unchanged: int, skipped: int, errors: list<array{userKey:string,message:string}>}, 1: int}
     */
    protected function bucketUsers( iterable $users , array $latestByUser ) :array
    {
        $buckets =
        [
            self::BUCKET_SYNCED    => [] ,
            self::BUCKET_UNCHANGED => 0  ,
            self::BUCKET_SKIPPED   => 0  ,
            self::BUCKET_ERRORS    => [] ,
        ] ;

        $totalUsers = 0 ;

        foreach( $users as $user )
        {
            $totalUsers++ ;

            $userKey = (string) ( $user->_key ?? '' ) ;

            if( $userKey === '' )
            {
                continue ;
            }

            $loginsCount = isset( $user->loginsCount ) ? (int) $user->loginsCount : 0 ;
            $current     = $user->invitationStatus ?? null ;

            $latest             = $latestByUser[ $userKey ] ?? null ;
            $latestActionStatus = $latest->actionStatus     ?? null ;

            $target = $this->computeMirrorTarget( $loginsCount , $latestActionStatus , $current ) ;

            if( $target === null )
            {
                $buckets[ self::BUCKET_SKIPPED ]++ ;
                continue ;
            }

            if( $current === $target )
            {
                $buckets[ self::BUCKET_UNCHANGED ]++ ;
                continue ;
            }

            $buckets[ self::BUCKET_SYNCED ][] =
            [
                Oihana::USER_KEY  => $userKey ,
                self::ROW_CURRENT => $current ?? '∅' ,
                self::ROW_TARGET  => $target ,
            ] ;
        }

        return [ $buckets , $totalUsers ] ;
    }

    /**
     * Indexes the latest invitation per user, by `created` timestamp
     * (with `_key` as a deterministic tie-breaker).
     *
     * Side-effect free, testable in isolation.
     *
     * @param iterable<int,object> $invitations Iterable of invitation docs.
     *
     * @return array<string,object>  Map userKey => latest invitation row.
     */
    protected function indexLatestInvitations( iterable $invitations ) :array
    {
        $latestByUser = [] ;

        foreach( $invitations as $invitation )
        {
            $userKey = (string) ( $invitation->object ?? '' ) ;

            if( $userKey === '' )
            {
                continue ;
            }

            $current = $latestByUser[ $userKey ] ?? null ;

            if( $current === null || $this->isMoreRecent( $invitation , $current ) )
            {
                $latestByUser[ $userKey ] = $invitation ;
            }
        }

        return $latestByUser ;
    }

    /**
     * True when `$candidate` is more recent than `$current`. The comparison
     * uses `created` first (ISO 8601 strings sort lexicographically), then
     * falls back to `_key` to make ordering deterministic when two rows
     * carry the same timestamp.
     *
     * @param object $candidate The invitation to compare.
     * @param object $current   The most recent invitation found so far.
     *
     * @return bool Whether `$candidate` takes its place.
     */
    protected function isMoreRecent( object $candidate , object $current ) :bool
    {
        $a = (string) ( $candidate->created ?? '' ) ;
        $b = (string) ( $current->created   ?? '' ) ;

        if( $a !== $b )
        {
            return $a > $b ;
        }

        return (string) ( $candidate->_key ?? '' ) > (string) ( $current->_key ?? '' ) ;
    }
}
