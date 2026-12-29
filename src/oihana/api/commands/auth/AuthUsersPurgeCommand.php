<?php

namespace oihana\api\commands\auth ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\commands\traits\EagerServicesTrait ;
use oihana\api\controllers\auth\traits\EmailChangeTrait ;
use oihana\api\controllers\auth\traits\InvitationLifecycleTrait ;
use oihana\api\controllers\auth\traits\SessionsRevokerTrait ;
use oihana\api\controllers\auth\traits\SuperadminGuardTrait ;
use oihana\api\enums\AuditResource ;
use oihana\api\enums\EmailChangeResult ;
use oihana\api\middlewares\traits\AuditRetentionTrait ;

use oihana\arango\auth\traits\models\AuditLogsModelTrait ;
use oihana\arango\auth\traits\models\UsersModelTrait ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;

use oihana\commands\enums\ExitCode ;
use oihana\commands\Kernel ;

use oihana\enums\Output ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use RuntimeException ;

use Symfony\Component\Console\Input\InputInterface ;
use Symfony\Component\Console\Input\InputOption ;
use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Style\SymfonyStyle ;

use Throwable ;

use xyz\oihana\schema\auth\User ;
use xyz\oihana\schema\constants\InvitationStatus ;
use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\constants\SessionRevocationReason ;
use xyz\oihana\schema\constants\UserStatus ;
use xyz\oihana\schema\enumerations\AuditActionType ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\lessThan ;
use function oihana\arango\db\operators\lessThanOrEqual ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\env\processUserName ;
use function oihana\core\strings\key ;

/**
 * Removes what the accounts no longer need : the accounts disabled for long, and the data that waits for nothing.
 *
 * Meant to run every day. Four steps, each on its own : one that fails does not stop the others, and the command ends on a failure.
 *
 * 1. **The accounts disabled without a date** — disabled before `disabledAt` was written — receive the date of the day. The time
 *    they are kept starts then.
 * 2. **The accounts disabled for {@see self::PURGE_DISABLED_AFTER} days** are removed, as `DELETE /users/{id}` removes them : the
 *    account of Zitadel, the pending invitations, the sessions, then the account with its rights. A superadmin and a protected
 *    account are never removed : they are told as kept.
 * 3. **A new email address never confirmed**, whose code has expired, is given up, as when the person cancels it : Zitadel takes
 *    the current address back, then the pending one is emptied.
 * 4. **An account that waits for an invitation the base has removed** becomes `expired` : see {@see AuthIndexesCommand::PURGE_AFTER}.
 *
 * ⚠️ An account removed does not come back. Nothing is removed :
 *
 * - without {@see self::PURGE_DISABLED_AFTER}, or with `0` ;
 * - when the superadmin role cannot be found : nobody could tell who holds it ;
 * - when the trace cannot be written in the audit. It keeps the key of the account and the date, neither a name nor an email.
 *
 * When Zitadel refuses to remove an account, the account is removed from the base all the same — the API no longer knows it — and
 * the command ends on a failure, so that somebody looks at Zitadel.
 *
 * ```shell
 * # What would be done, nothing is written
 * bin/console.php command:auth:users:purge --dry-run
 *
 * # Done
 * bin/console.php command:auth:users:purge
 * ```
 *
 * The report names the accounts by their key alone : it may be kept in a log file.
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthUsersPurgeCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null          $name      The name of the command.
     * @param Container|null       $container The DI container.
     * @param array<string, mixed> $init      The options :
     *                                        - {@see self::AUDIT_LOGS_MODEL}, {@see self::INVITATIONS_MODEL}, {@see self::ROLES_MODEL},
     *                                          {@see self::SESSIONS_MODEL}, {@see self::USER_HAS_ROLES}, {@see self::USERS_MODEL} ;
     *                                        - {@see self::EAGERS} the services that listen to the accounts removed ;
     *                                        - {@see self::PURGE_AFTER} the days a trace of the audit is kept ;
     *                                        - {@see self::PURGE_DISABLED_AFTER} the days a disabled account is kept ;
     *                                        - {@see self::ZITADEL_CLIENT}.
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeAuditLogsModel   ( $init , $container )
             ->initializeEagers           ( $init )
             ->initializeInvitationsModel ( $init , $container )
             ->initializePurgeAfter       ( $init )
             ->initializeRolesModel       ( $init , $container )
             ->initializeSessionsModel    ( $init , $container )
             ->initializeUserHasRoles     ( $init , $container )
             ->initializeUsersModel       ( $init , $container )
             ->initializeZitadelClient    ( $init , $container ) ;

        $days = $init[ self::PURGE_DISABLED_AFTER ] ?? 0 ;

        $this->purgeDisabledAfter = is_int( $days ) ? max( 0 , $days ) : 0 ;
    }

    use AuditLogsModelTrait      ,
        AuditRetentionTrait      ,
        EagerServicesTrait       ,
        EmailChangeTrait         ,
        InvitationLifecycleTrait ,
        SessionsRevokerTrait     ,
        SuperadminGuardTrait     ,
        UsersModelTrait          ;

    /**
     * The event of the trace of an account removed.
     */
    public const string AUDIT_EVENT = 'user.purged' ;

    /**
     * The `--dry-run` option : tells what would be done, and writes nothing.
     */
    public const string OPTION_DRY_RUN = 'dry-run' ;

    /**
     * `$init` key carrying the days a disabled account is kept ; 0, the default, keeps it for ever.
     */
    public const string PURGE_DISABLED_AFTER = 'purgeDisabledAfter' ;

    /**
     * The field of the trace that names the event.
     */
    private const string AUDIT_FIELD_EVENT = 'event' ;

    /**
     * The field of the trace that says how the removal ended.
     */
    private const string AUDIT_FIELD_OUTCOME = 'outcome' ;

    /**
     * The `method` of the trace : the removal does not go through HTTP.
     */
    private const string AUDIT_METHOD = 'CLI' ;

    /**
     * The seconds of a day.
     */
    private const int SECONDS_PER_DAY = 86400 ;

    /**
     * The outcome of a removal that stopped halfway.
     */
    private const string OUTCOME_FAILURE = 'failure' ;

    /**
     * The outcome of an account removed.
     */
    private const string OUTCOME_SUCCESS = 'success' ;

    /**
     * The days a disabled account is kept ; 0 keeps it for ever.
     */
    public int $purgeDisabledAfter = 0 ;

    /**
     * Whether the run only tells what it would do.
     */
    private bool $dryRun = false ;

    /**
     * How many things failed in the run.
     */
    private int $failures = 0 ;

    /**
     * Declares the `--dry-run` option.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_DRY_RUN ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Tell what would be done, and write nothing.'
        ) ;
    }

    /**
     * Runs the four steps.
     *
     * @param InputInterface  $input  The options of the run.
     * @param OutputInterface $output Where the report is written.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when a model is missing or when something failed.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Purge of the accounts (GDPR)' ) ;

        $this->dryRun   = (bool) $input->getOption( self::OPTION_DRY_RUN ) ;
        $this->failures = 0 ;

        if
        (
            !$this->auditLogsModel || !$this->invitationsModel || !$this->rolesModel
            || !$this->sessionsModel || !$this->userHasRoles || !$this->usersModel
        )
        {
            $io->error( 'One or more required models are not wired — check the DI definition.' ) ;

            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( $this->dryRun )
        {
            $io->writeln( '  <comment>DRY RUN</comment> — nothing is written.' ) ;
        }

        $this->step( $io , 'Accounts disabled without a date'    , $this->dateDisabledUsers( ... )     ) ;
        $this->step( $io , 'Accounts disabled for long'          , $this->purgeDisabledUsers( ... )    ) ;
        $this->step( $io , 'New email addresses never confirmed' , $this->clearExpiredEmails( ... )    ) ;
        $this->step( $io , 'Invitations that are gone'           , $this->expireGoneInvitations( ... ) ) ;

        if( $this->failures > 0 )
        {
            $io->error( sprintf( '%d failure(s) : see above.' , $this->failures ) ) ;

            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->success( $this->dryRun ? 'Nothing was written.' : 'Done.' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    /**
     * Reads the accounts that answer some conditions.
     *
     * @param list<string>         $conditions The conditions.
     * @param array<string, mixed> $binds      The bind variables.
     * @param list<string>         $fields     The fields to read, besides the key.
     *
     * @return list<object> The accounts that have a key.
     *
     * @throws Throwable
     */
    private function accounts( array $conditions , array $binds , array $fields = [] ) :array
    {
        $accounts = $this->usersModel?->list
        ([
            Arango::CONDITIONS   => $conditions ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => array_fill_keys( [ Schema::_KEY , ...$fields ] , Filter::DEFAULT ) ,
        ]) ?? [] ;

        return array_values( array_filter
        (
            $accounts ,
            static fn( object $account ) :bool => is_string( $account->_key ?? null ) && $account->_key !== ''
        )) ;
    }

    /**
     * Gives up the new addresses whose code has expired.
     *
     * @param SymfonyStyle $io Where the report is written.
     *
     * @return void
     *
     * @throws Throwable
     */
    private function clearExpiredEmails( SymfonyStyle $io ) :void
    {
        $binds    = [] ;
        $now      = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
        $accounts = $this->accounts
        (
            [
                notEqual( key( User::PENDING_EMAIL                 , AQL::DOC ) , AQL::NULL ) ,
                lessThan( key( User::PENDING_EMAIL_CODE_EXPIRES_AT , AQL::DOC ) , aqlBind( $now , $binds , 'now' ) ) ,
            ] ,
            $binds
        ) ;

        $this->each( $io , $accounts , 'the new address is given up' , function( object $account ) :void
        {
            $result = $this->cancelEmailChange( $account->_key ) ;

            if( ( $result[ EmailChangeResult::OK ] ?? false ) !== true )
            {
                throw new RuntimeException( (string) ( $result[ Output::DETAILS ] ?? 'refused' ) ) ;
            }
        }) ;
    }

    /**
     * Dates the accounts disabled before the date was written.
     *
     * @param SymfonyStyle $io Where the report is written.
     *
     * @return void
     *
     * @throws Throwable
     */
    private function dateDisabledUsers( SymfonyStyle $io ) :void
    {
        $binds    = [] ;
        $accounts = $this->accounts
        (
            [
                equal( key( User::STATUS      , AQL::DOC ) , aqlBind( UserStatus::DISABLED , $binds , 'disabled' ) ) ,
                equal( key( User::DISABLED_AT , AQL::DOC ) , AQL::NULL ) ,
            ] ,
            $binds
        ) ;

        $this->each( $io , $accounts , 'dated today' , fn( object $account ) => $this->usersModel?->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $account->_key ,
            Arango::DOC   => [ User::DISABLED_AT => gmdate( Iso8601Format::DATE_TIME_ZULU ) ] ,
        ])) ;
    }

    /**
     * Does something to each account, and tells it. One that fails does not stop the next.
     *
     * @param SymfonyStyle           $io       Where the report is written.
     * @param list<object>           $accounts The accounts.
     * @param string                 $done     What is done, in the report.
     * @param callable(object):mixed $task     What to do ; not called by a dry run.
     *
     * @return void
     */
    private function each( SymfonyStyle $io , array $accounts , string $done , callable $task ) :void
    {
        if( $accounts === [] )
        {
            $io->writeln( '  Nothing to do.' ) ;
        }

        foreach( $accounts as $account )
        {
            try
            {
                if( !$this->dryRun )
                {
                    $task( $account ) ;
                }

                $io->writeln( sprintf( '  <info>✓</info> users/%s : %s.' , $account->_key , $done ) ) ;
            }
            catch( Throwable $exception )
            {
                $this->fails( $io , sprintf( 'users/%s : %s' , $account->_key , $exception->getMessage() ) ) ;
            }
        }
    }

    /**
     * Writes `expired` on the accounts that wait for an invitation the base no longer has.
     *
     * @param SymfonyStyle $io Where the report is written.
     *
     * @return void
     *
     * @throws Throwable
     */
    private function expireGoneInvitations( SymfonyStyle $io ) :void
    {
        $binds   = [] ;
        $waiting = $this->accounts
        (
            [ equal( key( User::INVITATION_STATUS , AQL::DOC ) , aqlBind( InvitationStatus::PENDING , $binds , 'pending' ) ) ] ,
            $binds ,
            [ User::LOGINS_COUNT ]
        ) ;

        $accounts = array_values( array_filter( $waiting , function( object $account ) :bool
        {
            $target = $this->computeMirrorTarget( (int) ( $account->{ User::LOGINS_COUNT } ?? 0 ) , null , InvitationStatus::PENDING ) ;

            return $target !== null && !$this->hasInvitation( $account->_key ) ;
        })) ;

        $this->each
        (
            $io ,
            $accounts ,
            'the invitation is expired' ,
            fn( object $account ) => $this->writeUserInvitationStatus( $account->_key , InvitationStatus::EXPIRED )
        ) ;
    }

    /**
     * Tells a failure, and counts it.
     *
     * @param SymfonyStyle $io      Where the report is written.
     * @param string       $message What failed.
     *
     * @return void
     */
    private function fails( SymfonyStyle $io , string $message ) :void
    {
        $this->failures++ ;

        $io->writeln( '  <error>✗</error> ' . $message ) ;
    }

    /**
     * Tells whether an account still has an invitation, whatever its state.
     *
     * @param string $userKey The key of the account.
     *
     * @return bool
     *
     * @throws Throwable
     */
    private function hasInvitation( string $userKey ) :bool
    {
        $binds = [] ;

        return (int) $this->invitationsModel?->count
        ([
            Arango::CONDITIONS => [ equal( key( Schema::OBJECT , AQL::DOC ) , aqlBind( $userKey , $binds , 'invited' ) ) ] ,
            Arango::BINDS      => $binds ,
        ]) > 0 ;
    }

    /**
     * Removes the accounts disabled for long, save the superadmins and the protected ones.
     *
     * @param SymfonyStyle $io Where the report is written.
     *
     * @return void
     *
     * @throws Throwable
     */
    private function purgeDisabledUsers( SymfonyStyle $io ) :void
    {
        if( $this->purgeDisabledAfter === 0 )
        {
            $io->writeln( '  Kept for ever : no delay is set.' ) ;
            return ;
        }

        $role = $this->findSuperadminRole() ;

        if( $role === null || $this->superadminRoleId( $role ) === null )
        {
            throw new RuntimeException( 'the superadmin role cannot be found, nobody is removed' ) ;
        }

        $binds    = [] ;
        $limit    = gmdate( Iso8601Format::DATE_TIME_ZULU , time() - $this->purgeDisabledAfter * self::SECONDS_PER_DAY ) ;
        $accounts = $this->accounts
        (
            [
                equal          ( key( User::STATUS      , AQL::DOC ) , aqlBind( UserStatus::DISABLED , $binds , 'disabled' ) ) ,
                notEqual       ( key( User::DISABLED_AT , AQL::DOC ) , AQL::NULL ) ,
                lessThanOrEqual( key( User::DISABLED_AT , AQL::DOC ) , aqlBind( $limit , $binds , 'limit' ) ) ,
            ] ,
            $binds ,
            [ User::DISABLED_AT , Schema::IDENTIFIER , Oihana::PROTECTED ]
        ) ;

        $removable = [] ;

        foreach( $accounts as $account )
        {
            $kept = match( true )
            {
                (bool) ( $account->{ Oihana::PROTECTED } ?? false ) => 'protected'  ,
                $this->userIsSuperadmin( $account->_key , $role )   => 'superadmin' ,
                default                                             => null         ,
            } ;

            if( $kept === null )
            {
                $removable[] = $account ;
            }
            else
            {
                $io->writeln( sprintf( '  <comment>·</comment> users/%s : kept, %s.' , $account->_key , $kept ) ) ;
            }
        }

        $this->each
        (
            $io ,
            $removable ,
            sprintf( 'disabled for %d days or more, removed' , $this->purgeDisabledAfter ) ,
            fn( object $account ) => $this->remove( $io , $account )
        ) ;
    }

    /**
     * Removes an account, once its trace is written.
     *
     * @param SymfonyStyle $io      Where the report is written.
     * @param object       $account The account.
     *
     * @return void
     *
     * @throws Throwable When the account stays : no trace, no Zitadel client, or the base refused.
     */
    private function remove( SymfonyStyle $io , object $account ) :void
    {
        $userKey    = $account->_key ;
        $identifier = (string) ( $account->{ Schema::IDENTIFIER } ?? '' ) ;

        if( $identifier !== '' && $this->zitadelClient === null )
        {
            throw new RuntimeException( 'kept, the Zitadel client is not configured' ) ;
        }

        $trace = $this->trace( $userKey , (string) $account->{ User::DISABLED_AT } ) ;

        try
        {
            if( $identifier !== '' && $this->zitadelClient?->deleteUser( $identifier ) === null )
            {
                $this->fails( $io , sprintf( 'users/%s : Zitadel refused to remove its account, which may stay there (see the log).' , $userKey ) ) ;
            }

            $this->cancelPendingInvitations( $userKey ) ;
            $this->revokeActiveSessions( $userKey , reason : SessionRevocationReason::USER_DELETED , anonymize : true ) ;

            $this->loadEagers( $this->container ) ;

            $this->usersModel?->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $userKey ]) ;
        }
        catch( Throwable $exception )
        {
            $this->auditLogsModel?->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $trace ,
                Arango::DOC   =>
                [
                    self::AUDIT_FIELD_OUTCOME                              => self::OUTCOME_FAILURE ,
                    AuthSuperadminDeleteCommand::AUDIT_FIELD_ERROR_MESSAGE => $exception->getMessage() ,
                ] ,
            ]) ;

            throw $exception ;
        }
    }

    /**
     * Runs a step under its title ; a step that fails does not stop the next.
     *
     * @param SymfonyStyle                $io    Where the report is written.
     * @param string                      $title The title.
     * @param callable(SymfonyStyle):void $task  The step.
     *
     * @return void
     */
    private function step( SymfonyStyle $io , string $title , callable $task ) :void
    {
        $io->section( $title ) ;

        try
        {
            $task( $io ) ;
        }
        catch( Throwable $exception )
        {
            $this->fails( $io , $exception->getMessage() ) ;
        }
    }

    /**
     * Writes the trace of an account about to be removed.
     *
     * @param string $userKey    The key of the account.
     * @param string $disabledAt When it was disabled.
     *
     * @return string The key of the trace.
     *
     * @throws Throwable When it cannot be written : the account is then kept.
     */
    private function trace( string $userKey , string $disabledAt ) :string
    {
        $trace = $this->auditLogsModel?->insert
        ([
            Arango::DOC => $this->withPurgeAt
            ([
                Schema::ADDITIONAL_TYPE   => AuditActionType::DELETE ,
                Schema::ACTOR             => [ Schema::NAME => processUserName() ] ,
                Oihana::METHOD            => self::AUDIT_METHOD ,
                Oihana::PATH              => $this->getName() ,
                Oihana::REASON            => sprintf( 'Disabled on %s, kept %d days' , $disabledAt , $this->purgeDisabledAfter ) ,
                Oihana::RESOURCE          => AuditResource::USERS ,
                Oihana::RESOURCE_ID       => $userKey ,
                self::AUDIT_FIELD_EVENT   => self::AUDIT_EVENT ,
                self::AUDIT_FIELD_OUTCOME => self::OUTCOME_SUCCESS ,
            ]) ,
        ]) ;

        $key = is_object( $trace ) ? ( $trace->_key ?? null ) : null ;

        if( !is_string( $key ) || $key === '' )
        {
            throw new RuntimeException( 'kept, its trace cannot be written in the audit' ) ;
        }

        return $key ;
    }
}
