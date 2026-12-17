<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\zitadel\schema\constants\Zitadel;
use oihana\zitadel\traits\ZitadelClientTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

/**
 * Scans the Zitadel project, identifies users that no longer exist in
 * Arango, and optionally deletes them from Zitadel.
 *
 * Targets the leak path produced when an Arango row is purged
 * directly through the Documents model (afterDelete signal cleans
 * edges + rbac, but does NOT call Zitadel) — typically on the
 * cleanup fallback of the level-guard E2E peer in
 * `bun auth:test:users` step 16, or on a manual `usersModel->delete`
 * issued by an ops script that forgot to sync Zitadel first.
 *
 * **The matching key is `identifier` only, not the email.** The
 * Arango `users.identifier` field is pinned to the Zitadel `userId`
 * at creation and is immutable on the Arango side, whereas the
 * email can drift on the Zitadel side (a user updating their email
 * in their account settings). Comparing on `identifier` therefore
 * gives a reliable 1:1 binding regardless of email changes — no
 * legitimate user is ever flagged as orphan as long as their
 * Arango row carries the correct `identifier`.
 *
 * Algorithm :
 *
 * 1. Index every Arango user by `identifier` (full row, not just
 *    the set of keys) so the second loop can compare profiles.
 * 2. Page through every Zitadel user via `listUsers(limit, offset)`.
 * 3. For each Zitadel user, classify into one of five buckets :
 *    - **machine** : service account (presence of `$zUser->machine`)
 *      → skipped unconditionally. The API's own bearer, ops robots,
 *      etc. legitimately have no Arango row.
 *    - **bound** : Arango row exists with `identifier == userId`
 *      → kept as-is. Subject to the profile drift sanity check
 *      below ; never deleted.
 *    - **drift** : bound, but `givenName` / `familyName` / `email`
 *      diverge between Arango and Zitadel. Reported as a warning
 *      only. Resync is the operator's call (PATCH /users/{id} or
 *      Zitadel console).
 *    - **orphan-api** : human, no Arango row, AND
 *      `username == strtolower(email)` — our `createUser` enforces
 *      this convention (cf.
 *      `ZitadelClientUserTrait::createUser` line `username =
 *      strtolower(email)`), AND no administrator role. Eligible for
 *      automatic deletion under `--force`.
 *    - **admin** : the signature of an orphan-api, but the user holds
 *      at least one administrator role in Zitadel (instance,
 *      organization, project…). The signature is no proof of
 *      provenance : the first administrator of a Zitadel instance has
 *      an email as its username too. Counted through
 *      `ZitadelClient::countAdministratorRoles()`, the roles the
 *      service account may not read included. **Reported but never
 *      deleted.** When Zitadel cannot tell whether a candidate
 *      administers something, the command fails and deletes nothing.
 *    - **orphan-external** : human, no Arango row, but the
 *      username/email convention does NOT match — provisioned
 *      through another channel (Zitadel console, an unrelated
 *      script, an old import). **Reported but never deleted**
 *      automatically. The operator must handle them manually
 *      after review.
 * 4. Print a multi-bucket report (always).
 * 5. With `--force`, delete only the **orphan-api** bucket from
 *    Zitadel ; without `--force`, the run is a dry-run.
 * 6. With `--yes`, skip the interactive confirmation that gates
 *    the actual delete loop.
 *
 * Usage :
 *
 * ```shell
 * # Dry-run (default)
 * bin/console.php command:auth:zitadel:cleanup:orphan:users
 *
 * # Actually delete (interactive confirmation)
 * bin/console.php command:auth:zitadel:cleanup:orphan:users --force
 *
 * # Actually delete, skip confirmation
 * bin/console.php command:auth:zitadel:cleanup:orphan:users --force --yes
 *
 * # Larger Zitadel page size for projects with many users
 * bin/console.php command:auth:zitadel:cleanup:orphan:users --page-size 500
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthZitadelCleanupOrphanUsersCommand extends Kernel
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

        $this->initializeUsersModel    ( $init , $container )
             ->initializeZitadelClient ( $init , $container ) ;
    }

    use UsersModelTrait    ,
        ZitadelClientTrait ;

    public const string OPTION_FORCE     = 'force'     ;
    public const string OPTION_FULL      = 'full'      ;
    public const string OPTION_PAGE_SIZE = 'page-size' ;
    public const string OPTION_YES       = 'yes'       ;

    public const int DEFAULT_PAGE_SIZE  = 100 ;
    public const int REPORT_PREVIEW_CAP = 20 ;

    /**
     * The keys of a row the command builds for an orphan or a drifted user : its Arango key, the
     * fields that drift, and the number of Zitadel administrator roles it holds.
     */
    private const string ROW_ARANGO_KEY = 'arangoKey' ;
    private const string ROW_DIFF       = 'diff'      ;
    private const string ROW_ROLES      = 'roles'     ;

    /**
     * The two sides of a drifted field : the value stored in ArangoDB and the one Zitadel holds.
     */
    private const string SIDE_ARANGO  = 'arango'  ;
    private const string SIDE_ZITADEL = 'zitadel' ;

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_FORCE ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Actually delete the orphan users from Zitadel (omit for a dry-run).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_PAGE_SIZE ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Zitadel pagination page size (default 100, Zitadel max ~1000).' ,
            default     : (string) self::DEFAULT_PAGE_SIZE
        ) ;

        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the interactive confirmation prompt before deletion.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_FULL ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Print the full drift / external-orphan reports (default truncates to '
                          . self::REPORT_PREVIEW_CAP . ' rows per bucket).'
        ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Zitadel — Cleanup orphan users (Arango row missing)' ) ;

        if( !$this->zitadelClient )
        {
            $io->error( 'ZitadelClient is not configured — aborting.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( !$this->usersModel )
        {
            $io->error( 'Users model is not configured — aborting.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $force    = (bool) $input->getOption( self::OPTION_FORCE ) ;
        $yes      = (bool) $input->getOption( self::OPTION_YES ) ;
        $full     = (bool) $input->getOption( self::OPTION_FULL ) ;
        $pageSize = max( 1 , (int) $input->getOption( self::OPTION_PAGE_SIZE ) ) ;

        if( !$force )
        {
            $io->writeln( '  <comment>DRY RUN</comment> — no Zitadel user will be deleted. Re-run with --force.' ) ;
            $io->newLine() ;
        }

        try
        {
            // ---- 1. Index every Arango user by identifier. Keeping the
            //         full row (not just a set of keys) lets the second
            //         loop compare profile fields and emit drift
            //         warnings when Zitadel and Arango diverged.
            $arangoUsers = $this->usersModel->list([ Arango::LIMIT => 0 ]) ?? [] ;

            $arangoByIdentifier = [] ;

            foreach( $arangoUsers as $u )
            {
                $id = $u->identifier ?? null ;
                if( is_string( $id ) && $id !== '' )
                {
                    $arangoByIdentifier[ $id ] = $u ;
                }
            }

            $io->writeln( sprintf( '  Arango users scanned: <comment>%d</comment> (%d carry an identifier)' , count( $arangoUsers ) , count( $arangoByIdentifier ) ) ) ;

            // ---- 2. Page through Zitadel users.
            $zitadelTotal     = 0 ;
            $machineSkipped   = 0 ;
            $orphansApi       = [] ;
            $orphansExternal  = [] ;
            $administrators   = [] ;
            $drifts           = [] ;
            $offset           = 0 ;

            while( true )
            {
                try
                {
                    $page = $this->zitadelClient->listUsers( $pageSize , $offset ) ;
                }
                catch( Throwable $e )
                {
                    $io->error( 'Zitadel listUsers failed at offset ' . $offset . ' : ' . $e->getMessage() ) ;
                    return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
                }

                $count = count( $page ) ;

                if( $count === 0 )
                {
                    break ;
                }

                $zitadelTotal += $count ;

                foreach( $page as $zUser )
                {
                    $userId = $zUser->{ Zitadel::USER_ID } ?? $zUser->id ?? null ;

                    if( !is_string( $userId ) || $userId === '' )
                    {
                        continue ;
                    }

                    // Service / machine accounts have a `machine`
                    // sub-object (and no `human`). They legitimately
                    // exist without an Arango row — the API's own
                    // management bearer, ops robots, etc. Never delete.
                    if( isset( $zUser->machine ) )
                    {
                        $machineSkipped++ ;
                        continue ;
                    }

                    if( !isset( $arangoByIdentifier[ $userId ] ) )
                    {
                        // Zitadel v1 shape (the `_search` endpoint we
                        // call returns v1) : top-level field is
                        // `userName`, profile uses `firstName` /
                        // `lastName`. The v2 names (`username`,
                        // `givenName`, `familyName`) are NOT present
                        // on this response — reading them would yield
                        // empty strings and false-positive every
                        // human into the external bucket.
                        $username = (string) ( $zUser->userName ?? '' ) ;
                        $email    = (string) ( $zUser->human->email->email ?? '' ) ;

                        // Provenance check : `createUser` in our
                        // ZitadelClient sets `username = strtolower(email)`.
                        // A human Zitadel user matching this signature
                        // was provisioned by our API or our test
                        // commands ; anything else came in through
                        // another channel and must not be auto-deleted.
                        $createdByApi = $username !== ''
                                     && $email !== ''
                                     && strtolower( $username ) === strtolower( $email ) ;

                        $row =
                        [
                            Oihana::USER_ID       => $userId ,
                            Zitadel::USERNAME     => $username ,
                            Zitadel::DISPLAY_NAME => $zUser->human->profile->displayName ?? '' ,
                            Schema::EMAIL         => $email ,
                        ] ;

                        if( $createdByApi )
                        {
                            $orphansApi[] = $row ;
                        }
                        else
                        {
                            $orphansExternal[] = $row ;
                        }

                        continue ;
                    }

                    // Binding intact → run the profile drift sanity
                    // check. givenName / familyName / email are
                    // synchronised at POST /users + PATCH /users/{id} ;
                    // a divergence here means the sync regressed,
                    // someone edited Zitadel directly through its
                    // console, or a legacy user predates the sync.
                    //
                    // Zitadel v1 shape — `_search` returns v1, profile
                    // fields are `firstName` / `lastName` (NOT
                    // `givenName` / `familyName` from v2). Reading the
                    // v2 names would produce empty strings and
                    // false-positive every user into the drift bucket.
                    $arangoRow   = $arangoByIdentifier[ $userId ] ;
                    $aGiven      = (string) ( $arangoRow->givenName  ?? '' ) ;
                    $aFamily     = (string) ( $arangoRow->familyName ?? '' ) ;
                    $aEmail      = (string) ( $arangoRow->email      ?? '' ) ;
                    $zGiven      = (string) ( $zUser->human->profile->firstName ?? '' ) ;
                    $zFamily     = (string) ( $zUser->human->profile->lastName  ?? '' ) ;
                    $zEmail      = (string) ( $zUser->human->email->email       ?? '' ) ;

                    $diff = [] ;

                    if( $aGiven !== $zGiven )
                    {
                        $diff[ Schema::GIVEN_NAME ] = [ self::SIDE_ARANGO => $aGiven , self::SIDE_ZITADEL => $zGiven ] ;
                    }

                    if( $aFamily !== $zFamily )
                    {
                        $diff[ Schema::FAMILY_NAME ] = [ self::SIDE_ARANGO => $aFamily , self::SIDE_ZITADEL => $zFamily ] ;
                    }

                    if( strcasecmp( $aEmail , $zEmail ) !== 0 )
                    {
                        $diff[ Schema::EMAIL ] = [ self::SIDE_ARANGO => $aEmail , self::SIDE_ZITADEL => $zEmail ] ;
                    }

                    if( !empty( $diff ) )
                    {
                        $drifts[] =
                        [
                            Oihana::USER_ID      => $userId ,
                            self::ROW_ARANGO_KEY => $arangoRow->_key ?? '?' ,
                            self::ROW_DIFF       => $diff ,
                        ] ;
                    }
                }

                if( $count < $pageSize )
                {
                    break ;
                }

                $offset += $pageSize ;
            }

            // ---- 2 b. Keep the administrators. The username = email
            //           signature also fits an account Zitadel created,
            //           such as the first administrator of the instance :
            //           a candidate holding an administrator role is
            //           never deleted, and a candidate whose roles cannot
            //           be counted stops the command.
            $candidates = $orphansApi ;
            $orphansApi = [] ;

            foreach( $candidates as $row )
            {
                try
                {
                    $roles = $this->zitadelClient->countAdministratorRoles( $row[ Oihana::USER_ID ] ) ;
                }
                catch( Throwable $e )
                {
                    $io->error( sprintf( 'Zitadel could not tell whether userId=%s administers something — nothing deleted : %s' , $row[ Oihana::USER_ID ] , $e->getMessage() ) ) ;
                    return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
                }

                if( $roles > 0 )
                {
                    $administrators[] = [ ...$row , self::ROW_ROLES => $roles ] ;
                    continue ;
                }

                $orphansApi[] = $row ;
            }

            $io->writeln( sprintf( '  Zitadel users scanned:        <comment>%d</comment>' , $zitadelTotal ) ) ;

            if( $machineSkipped > 0 )
            {
                $io->writeln( sprintf( '  Machine accounts skipped:     <comment>%d</comment>' , $machineSkipped ) ) ;
            }

            if( count( $administrators ) > 0 )
            {
                $io->writeln( sprintf( '  Administrators kept:          <comment>%d</comment>' , count( $administrators ) ) ) ;
            }

            $io->writeln( sprintf( '  Orphans (API-provisioned):    <comment>%d</comment>' , count( $orphansApi ) ) ) ;
            $io->writeln( sprintf( '  Orphans (external — kept):    <comment>%d</comment>' , count( $orphansExternal ) ) ) ;
            $io->writeln( sprintf( '  Profile drifts (kept):        <comment>%d</comment>' , count( $drifts ) ) ) ;
            $io->newLine() ;

            // ---- Drift report (informational, never auto-fixed).
            //      Capped at REPORT_PREVIEW_CAP rows by default — with
            //      hundreds of users a flat dump is unreadable. Use
            //      `--full` to see every row.
            if( count( $drifts ) > 0 )
            {
                $io->section( sprintf( '%d profile drift(s) (binding intact, fields diverge)' , count( $drifts ) ) ) ;

                $shown = $full ? $drifts : array_slice( $drifts , 0 , self::REPORT_PREVIEW_CAP ) ;

                foreach( $shown as $row )
                {
                    $io->writeln( sprintf
                    (
                        '  <comment>·</comment> userId=<info>%s</info>  arango _key=<info>%s</info>' ,
                        $row[ Oihana::USER_ID ] ,
                        $row[ self::ROW_ARANGO_KEY ]
                    )) ;

                    foreach( $row[ self::ROW_DIFF ] as $field => $values )
                    {
                        $io->writeln( sprintf
                        (
                            '      %s : arango=<comment>%s</comment>  zitadel=<comment>%s</comment>' ,
                            $field ,
                            $values[ self::SIDE_ARANGO ]  !== '' ? $values[ self::SIDE_ARANGO ]  : '(empty)' ,
                            $values[ self::SIDE_ZITADEL ] !== '' ? $values[ self::SIDE_ZITADEL ] : '(empty)'
                        )) ;
                    }
                }

                $remaining = count( $drifts ) - count( $shown ) ;
                if( $remaining > 0 )
                {
                    $io->writeln( sprintf( '  <comment>… and %d more row(s) — re-run with --full to see them all.</comment>' , $remaining ) ) ;
                }

                $io->writeln( '' ) ;
                $io->note( 'Drifts are NEVER deleted. Re-sync manually via PATCH /users/{id} or directly through the Zitadel console.' ) ;
            }

            // ---- 3. External-orphan report (informational only).
            //      Same capping policy as the drift bucket.
            if( count( $orphansExternal ) > 0 )
            {
                $io->section( sprintf( '%d external orphan(s) — NOT created by our API, kept' , count( $orphansExternal ) ) ) ;

                $shown = $full ? $orphansExternal : array_slice( $orphansExternal , 0 , self::REPORT_PREVIEW_CAP ) ;

                foreach( $shown as $row )
                {
                    $io->writeln( sprintf
                    (
                        '  <comment>·</comment> userId=<info>%s</info>  username=<comment>%s</comment>  email=<comment>%s</comment>  name=<comment>%s</comment>' ,
                        $row[ Oihana::USER_ID ] ,
                        $row[ Zitadel::USERNAME ]     !== '' ? $row[ Zitadel::USERNAME ]     : '?' ,
                        $row[ Schema::EMAIL ]         !== '' ? $row[ Schema::EMAIL ]         : '?' ,
                        $row[ Zitadel::DISPLAY_NAME ] !== '' ? $row[ Zitadel::DISPLAY_NAME ] : '?'
                    )) ;
                }

                $remaining = count( $orphansExternal ) - count( $shown ) ;
                if( $remaining > 0 )
                {
                    $io->writeln( sprintf( '  <comment>… and %d more row(s) — re-run with --full to see them all.</comment>' , $remaining ) ) ;
                }

                $io->writeln( '' ) ;
                $io->note( 'External orphans (username ≠ lowercase(email)) are never auto-deleted. Review them in the Zitadel console — they were probably created through another channel.' ) ;
            }

            // ---- 3 b. Administrator report (informational only). The
            //           bucket stays small : every row is shown.
            if( count( $administrators ) > 0 )
            {
                $io->section( sprintf( '%d administrator(s) without an Arango row — kept' , count( $administrators ) ) ) ;

                foreach( $administrators as $row )
                {
                    $io->writeln( sprintf
                    (
                        '  <comment>·</comment> userId=<info>%s</info>  username=<comment>%s</comment>  email=<comment>%s</comment>  name=<comment>%s</comment>  administrator roles=<comment>%d</comment>' ,
                        $row[ Oihana::USER_ID ] ,
                        $row[ Zitadel::USERNAME ] ,
                        $row[ Schema::EMAIL ] ,
                        $row[ Zitadel::DISPLAY_NAME ] !== '' ? $row[ Zitadel::DISPLAY_NAME ] : '?' ,
                        $row[ self::ROW_ROLES ]
                    )) ;
                }

                $io->writeln( '' ) ;
                $io->note( 'Administrators are never deleted, even when their username is their email. Review them in the Zitadel console.' ) ;
            }

            // ---- 4. API-orphan report.
            if( count( $orphansApi ) === 0 )
            {
                $io->success( 'No API-provisioned orphan — Zitadel is in sync with Arango on every user our API created.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $io->section( sprintf( '%d API-provisioned orphan(s) (eligible for deletion)' , count( $orphansApi ) ) ) ;

            foreach( $orphansApi as $row )
            {
                $io->writeln( sprintf
                (
                    '  <comment>•</comment> userId=<info>%s</info>  username=<comment>%s</comment>  email=<comment>%s</comment>  name=<comment>%s</comment>' ,
                    $row[ Oihana::USER_ID ] ,
                    $row[ Zitadel::USERNAME ]     !== '' ? $row[ Zitadel::USERNAME ]     : '?' ,
                    $row[ Schema::EMAIL ]         !== '' ? $row[ Schema::EMAIL ]         : '?' ,
                    $row[ Zitadel::DISPLAY_NAME ] !== '' ? $row[ Zitadel::DISPLAY_NAME ] : '?'
                )) ;
            }

            // ---- 5. Dry-run gate.
            if( !$force )
            {
                $io->writeln( '' ) ;
                $io->note( 'Dry-run. Re-run with --force to delete these API-provisioned orphans from Zitadel.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            // ---- 6. Confirmation gate (skipped with --yes).
            if( !$yes && !$io->confirm( sprintf( 'Delete %d API-provisioned orphan user(s) from Zitadel? This is irreversible.' , count( $orphansApi ) ) , false ) )
            {
                $io->writeln( '  <comment>Aborted.</comment>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            // ---- 7. Deletion loop (API-provisioned bucket only).
            $io->section( 'Deleting API-provisioned orphans from Zitadel' ) ;

            $deleted = 0 ;
            $failed  = 0 ;

            foreach( $orphansApi as $row )
            {
                try
                {
                    if( $this->zitadelClient->deleteUser( $row[ Oihana::USER_ID ] ) === null )
                    {
                        $io->writeln( sprintf( '  <error>✗</error> userId=%s — refused by Zitadel (see the log)' , $row[ Oihana::USER_ID ] ) ) ;
                        $failed++ ;
                        continue ;
                    }

                    $io->writeln( sprintf( '  <info>✓</info> deleted userId=%s (%s)' , $row[ Oihana::USER_ID ] , $row[ Schema::EMAIL ] ?: $row[ Zitadel::USERNAME ] ) ) ;
                    $deleted++ ;
                }
                catch( Throwable $e )
                {
                    $io->writeln( sprintf( '  <error>✗</error> userId=%s — %s' , $row[ Oihana::USER_ID ] , $e->getMessage() ) ) ;
                    $failed++ ;
                }
            }

            $io->writeln( '' ) ;

            if( $failed > 0 )
            {
                $io->error( "Deleted $deleted, failed $failed." ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->success( "Deleted $deleted orphan user(s) from Zitadel." ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }
}
