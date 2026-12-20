<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\enums\AuditResource;
use oihana\api\enums\RoleName;
use oihana\api\middlewares\AuditLog;
use oihana\arango\auth\traits\CasbinSyncTrait;
use oihana\arango\auth\traits\edges\RoleHasPermissionsTrait;
use oihana\arango\auth\traits\models\AuditLogsModelTrait;
use oihana\arango\auth\traits\models\PermissionsModelTrait;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\exceptions\http\Error409;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use ReflectionException;
use RuntimeException;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\enumerations\AuditActionType;

use function oihana\core\env\processUserName;
use function oihana\core\strings\toString;

/**
 * Lists, gives or takes away the permissions of a role, from the console — the edges `role_has_permissions` the screen
 * of the roles writes, by the same path.
 *
 * ```shell
 * # The own permissions of a role, by its name, its key or its identifier
 * bin/console.php command:auth:roles:permissions list editor
 *
 * # What would be given — nothing is written
 * bin/console.php command:auth:roles:permissions grant editor "articles:*" "comments:list"
 *
 * # Given, once confirmed ; --yes does not ask
 * bin/console.php command:auth:roles:permissions grant editor "articles:*" --apply
 *
 * # Taken away
 * bin/console.php command:auth:roles:permissions revoke editor "articles:delete" --apply --yes
 * ```
 *
 * - A permission is named by its `subject`, or by a pattern with `*` (`articles:*`, `*:list`), read as a shell pattern.
 *   `*` alone is refused : it would name every permission.
 * - Nothing is written without `--apply`, and nothing with `--apply` unless confirmed, or `--yes` : out of a terminal,
 *   `--apply` alone writes nothing.
 * - Refused before anything is written : an unknown role, a name or a pattern that names no permission, and the role
 *   `superadmin` — it holds every permission through the seeds.
 * - A permission the role holds already (`grant`), or does not hold (`revoke`), is shown, not written.
 * - With a base role ({@see self::BASE_ROLE}), every other role inherits from : a permission the base role holds is said
 *   to be received from it, and a change to the base role itself is said to reach every role.
 *
 * Each edge is written by the edges model, which tells the Casbin sync ({@see self::CASBIN_SYNC}) : the rule follows at
 * once, without `auth:sync:policies`. Without the sync, the command writes nothing. A run that wrote leaves one trace in
 * the audit ({@see self::AUDIT_LOGS_MODEL}) : the account of the server that ran it, the role, the permissions.
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthRolesPermissionsCommand extends Kernel
{
    /**
     * Creates the command.
     *
     * @param string|null    $name      The name of the command.
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      Supports :
     *                                  - {@see self::AUDIT_LOGS_MODEL}     the audit, where a run that wrote is traced ;
     *                                  - {@see self::BASE_ROLE}            the name of the role every role inherits from ;
     *                                  - {@see self::CASBIN_SYNC}          the Casbin sync the edges tell ;
     *                                  - {@see self::PERMISSIONS_MODEL}    the permissions ;
     *                                  - {@see self::PURGE_AFTER}          the days a trace is kept, 0 for ever ;
     *                                  - {@see self::ROLE_HAS_PERMISSIONS} the edges from a role to its permissions ;
     *                                  - {@see self::ROLES_MODEL}          the roles.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeAuditLogsModel    ( $init , $container )
             ->initializeCasbinSync        ( $init , $container )
             ->initializePermissionsModel  ( $init , $container )
             ->initializeRoleHasPermissions( $init , $container )
             ->initializeRolesModel        ( $init , $container ) ;

        $purgeAfter = $init[ self::PURGE_AFTER ] ?? 0 ;

        $this->baseRole   = toString( $init[ self::BASE_ROLE ] ?? '' ) ;
        $this->purgeAfter = is_int( $purgeAfter ) ? $purgeAfter : 0 ;
    }

    use AuditLogsModelTrait     ,
        CasbinSyncTrait         ,
        PermissionsModelTrait   ,
        RoleHasPermissionsTrait ,
        RolesModelTrait         ;

    /**
     * The action that gives permissions.
     */
    public const string ACTION_GRANT = 'grant' ;

    /**
     * The action that lists the own permissions of a role.
     */
    public const string ACTION_LIST = 'list' ;

    /**
     * The action that takes permissions away.
     */
    public const string ACTION_REVOKE = 'revoke' ;

    /**
     * The actions, in the order the help gives them.
     */
    public const array ACTIONS = [ self::ACTION_LIST , self::ACTION_GRANT , self::ACTION_REVOKE ] ;

    /**
     * The argument of the action.
     */
    public const string ARGUMENT_ACTION = 'action' ;

    /**
     * The argument of the permissions : subjects or patterns.
     */
    public const string ARGUMENT_PERMISSIONS = 'permissions' ;

    /**
     * The argument of the role : its name, its key or its identifier.
     */
    public const string ARGUMENT_ROLE = 'role' ;

    /**
     * The field of a trace holding who ran the command.
     */
    public const string AUDIT_ACTOR = 'actor' ;

    /**
     * The field of a trace holding what was done.
     */
    public const string AUDIT_EVENT = 'event' ;

    /**
     * The method of a trace : the console.
     */
    public const string AUDIT_METHOD = 'CLI' ;

    /**
     * `$init` key carrying the name of the role every other role inherits from ; empty, none.
     */
    public const string BASE_ROLE = 'baseRole' ;

    /**
     * The prefix of the event of a trace, before the action.
     */
    public const string EVENT_PREFIX = 'roles.permissions.' ;

    /**
     * The option that writes.
     */
    public const string OPTION_APPLY = 'apply' ;

    /**
     * The option that writes without asking.
     */
    public const string OPTION_YES = 'yes' ;

    /**
     * `$init` key carrying the days a trace is kept before it is purged ; 0 keeps it.
     */
    public const string PURGE_AFTER = 'purgeAfter' ;

    /**
     * The pattern that names every permission, refused.
     */
    public const string WILDCARD = '*' ;

    /**
     * The mark of a permission given.
     */
    protected const string MARK_ADD = '+' ;

    /**
     * The mark of a permission with nothing to do.
     */
    protected const string MARK_NONE = '·' ;

    /**
     * The mark of a permission taken away.
     */
    protected const string MARK_REMOVE = '-' ;

    /**
     * The name of the role every other role inherits from ; empty, none.
     */
    protected string $baseRole = '' ;

    /**
     * The days a trace is kept ; 0 keeps it.
     */
    protected int $purgeAfter = 0 ;

    /**
     * Declares the arguments and the options.
     */
    protected function configure() :void
    {
        $this->addArgument
        (
            name        : self::ARGUMENT_ACTION ,
            mode        : InputArgument::REQUIRED ,
            description : 'What to do : ' . implode( ', ' , self::ACTIONS ) . '.'
        ) ;

        $this->addArgument
        (
            name        : self::ARGUMENT_ROLE ,
            mode        : InputArgument::REQUIRED ,
            description : 'The role : its name, its key or its identifier.'
        ) ;

        $this->addArgument
        (
            name        : self::ARGUMENT_PERMISSIONS ,
            mode        : InputArgument::IS_ARRAY ,
            description : 'The permissions to give or take away : their subject, or a pattern with * (articles:*).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_APPLY ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Write the changes, once confirmed ; without it, nothing is written.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'With --apply, write without asking.'
        ) ;
    }

    /**
     * Lists, gives or takes away the permissions of a role.
     *
     * @param InputInterface  $input  The arguments and the options.
     * @param OutputInterface $output Where the command writes.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} on a refusal or a failure.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        try
        {
            $status = $this->perform( $io , $input ) ;
        }
        catch( Throwable $e )
        {
            $io->error( $e->getMessage() ) ;
            $status = ExitCode::FAILURE ;
        }

        return $this->endCommand( $input , $output , $status , $timestamp ) ;
    }

    /**
     * Returns the key of every permission a role holds, by its subject.
     *
     * @param string $roleKey The key of the role.
     *
     * @return array<string, string> The keys, by subject.
     *
     * @throws Throwable When the edges cannot be read.
     */
    protected function heldBy( string $roleKey ) :array
    {
        $held = [] ;

        $vertices = $this->roleHasPermissions?->getOutboundVertices( $roleKey ) ;

        foreach( is_array( $vertices ) ? $vertices : [] as $permission )
        {
            $subject = is_object( $permission ) ? ( $permission->{ Oihana::SUBJECT } ?? null ) : null ;
            $key     = is_object( $permission ) ? ( $permission->{ Schema::_KEY    } ?? null ) : null ;

            if( is_string( $subject ) && is_string( $key ) )
            {
                $held[ $subject ] = $key ;
            }
        }

        ksort( $held ) ;

        return $held ;
    }

    /**
     * Reads the arguments, refuses what cannot be done, shows the changes, then writes them when asked.
     *
     * @param SymfonyStyle   $io    Where the command writes.
     * @param InputInterface $input The arguments and the options.
     *
     * @return int The exit code.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    protected function perform( SymfonyStyle $io , InputInterface $input ) :int
    {
        $action      = toString( $input->getArgument( self::ARGUMENT_ACTION ) ) ;
        $reference   = toString( $input->getArgument( self::ARGUMENT_ROLE   ) ) ;
        $permissions = $input->getArgument( self::ARGUMENT_PERMISSIONS ) ;
        $patterns    = array_values( array_filter( array_map( toString( ... ) , is_array( $permissions ) ? $permissions : [] ) ) ) ;

        if( !in_array( $action , self::ACTIONS , true ) )
        {
            $io->error( sprintf( 'Unknown action "%s" : %s.' , $action , implode( ', ' , self::ACTIONS ) ) ) ;
            return ExitCode::FAILURE ;
        }

        if( $this->rolesModel === null || $this->permissionsModel === null || $this->roleHasPermissions === null )
        {
            throw new RuntimeException( 'The roles, the permissions and the edges between them are needed : pass ' . self::ROLES_MODEL . ', ' . self::PERMISSIONS_MODEL . ' and ' . self::ROLE_HAS_PERMISSIONS . '.' ) ;
        }

        $role = $this->role( $reference ) ;

        if( $role === null )
        {
            $io->error( sprintf( 'No role answers to "%s" : give its name, its key or its identifier.' , $reference ) ) ;
            return ExitCode::FAILURE ;
        }

        $roleKey  = toString( $role->{ Schema::_KEY } ?? '' ) ;
        $roleName = toString( $role->{ Schema::NAME } ?? $roleKey ) ;

        $io->title( sprintf( 'Role %s (%s, level %s)' , $roleName , toString( $role->{ Schema::IDENTIFIER } ?? $roleKey ) , toString( $role->{ Oihana::LEVEL } ?? '?' ) ) ) ;

        $held      = $this->heldBy( $roleKey ) ;
        $isBase    = $this->baseRole !== '' && $roleName === $this->baseRole ;
        $inherited = [] ;

        if( $this->baseRole !== '' && !$isBase )
        {
            $base      = $this->role( $this->baseRole ) ;
            $inherited = is_object( $base ) ? $this->heldBy( toString( $base->{ Schema::_KEY } ?? '' ) ) : [] ;
        }

        if( $action === self::ACTION_LIST )
        {
            foreach( array_keys( $held ) as $subject )
            {
                $io->writeln( '  ' . $subject ) ;
            }

            $io->newLine() ;
            $io->writeln( sprintf( '  %d own permission(s).' , count( $held ) ) ) ;

            if( $inherited !== [] )
            {
                $io->writeln( sprintf( '  Inherits from %s : %d permission(s) more.' , $this->baseRole , count( array_diff_key( $inherited , $held ) ) ) ) ;
            }

            return ExitCode::SUCCESS ;
        }

        if( $roleName === RoleName::SUPERADMIN )
        {
            $io->error( 'The role superadmin is not changed by this command : it holds every permission through the seeds.' ) ;
            return ExitCode::FAILURE ;
        }

        if( $patterns === [] )
        {
            $io->error( 'Name the permissions to ' . $action . ' : their subject, or a pattern with *.' ) ;
            return ExitCode::FAILURE ;
        }

        if( in_array( self::WILDCARD , $patterns , true ) )
        {
            $io->error( 'The pattern * alone would name every permission : name them, or narrow the pattern (articles:*).' ) ;
            return ExitCode::FAILURE ;
        }

        $known    = $this->subjects() ;
        $selected = [] ;

        foreach( $patterns as $pattern )
        {
            $matched = array_filter( array_keys( $known ) , fn( string $subject ) :bool => fnmatch( $pattern , $subject ) ) ;

            if( $matched === [] )
            {
                $io->error( sprintf( 'No permission answers to "%s" : nothing is written.' , $pattern ) ) ;
                return ExitCode::FAILURE ;
            }

            foreach( $matched as $subject )
            {
                $selected[ $subject ] = $known[ $subject ] ;
            }
        }

        ksort( $selected ) ;

        $grant   = $action === self::ACTION_GRANT ;
        $changes = [] ;

        foreach( $selected as $subject => $key )
        {
            $holds = isset( $held[ $subject ] ) ;

            if( $grant === $holds )
            {
                $io->writeln( sprintf( '  %s %s   %s' , self::MARK_NONE , $subject , $grant ? 'already given — nothing to do' : 'not given — nothing to do' ) ) ;
                continue ;
            }

            $note = '' ;

            if( isset( $inherited[ $subject ] ) )
            {
                $note = $grant ? '   already received from ' . $this->baseRole : '   still received from ' . $this->baseRole ;
            }

            $io->writeln( sprintf( '  %s %s%s' , $grant ? self::MARK_ADD : self::MARK_REMOVE , $subject , $note ) ) ;

            $changes[ $subject ] = $key ;
        }

        $io->newLine() ;

        if( $isBase )
        {
            $io->warning( sprintf( '%s is the role every role inherits from : the change reaches every role.' , $roleName ) ) ;
        }

        if( $changes === [] )
        {
            $io->success( 'Nothing to do.' ) ;
            return ExitCode::SUCCESS ;
        }

        $count = count( $changes ) ;
        $verb  = $grant ? 'to give' : 'to take away' ;

        if( !$input->getOption( self::OPTION_APPLY ) )
        {
            $io->note( sprintf( '%d permission(s) %s. Nothing written : run again with --apply.' , $count , $verb ) ) ;
            return ExitCode::SUCCESS ;
        }

        if( $this->casbinSync === null )
        {
            $io->error( 'The Casbin sync is not given (' . self::CASBIN_SYNC . ') : the rules would not follow the edges. Nothing is written.' ) ;
            return ExitCode::FAILURE ;
        }

        if( !$input->getOption( self::OPTION_YES ) )
        {
            if( !$input->isInteractive() )
            {
                $io->error( 'No terminal to confirm in : add --yes to write. Nothing is written.' ) ;
                return ExitCode::FAILURE ;
            }

            if( !$io->confirm( sprintf( '%s %d permission(s) %s %s?' , $grant ? 'Give' : 'Take away' , $count , $grant ? 'to' : 'from' , $roleName ) , false ) )
            {
                $io->writeln( '  Aborted : nothing is written.' ) ;
                return ExitCode::SUCCESS ;
            }
        }

        $written = $this->write( $grant , $roleKey , $changes ) ;

        $this->trace( $action , $roleKey , $written ) ;

        if( count( $written ) < $count )
        {
            $io->error( sprintf( '%d of %d permission(s) written : the others failed.' , count( $written ) , $count ) ) ;
            return ExitCode::FAILURE ;
        }

        $io->success( sprintf( '%d permission(s) %s %s.' , $count , $grant ? 'given to' : 'taken away from' , $roleName ) ) ;

        return ExitCode::SUCCESS ;
    }

    /**
     * Finds a role by its name, its key or its identifier.
     *
     * @param string $reference The name, the key or the identifier.
     *
     * @return object|null The role, or null when none answers to it.
     *
     * @throws Throwable When the roles cannot be read.
     */
    protected function role( string $reference ) :?object
    {
        foreach( [ Schema::NAME , Schema::_KEY , Schema::IDENTIFIER ] as $field )
        {
            $role = $this->rolesModel?->get([ Arango::KEY => $field , Arango::VALUE => $reference ]) ;

            if( is_object( $role ) )
            {
                return $role ;
            }
        }

        return null ;
    }

    /**
     * Returns the key of every permission, by its subject.
     *
     * @return array<string, string> The keys, by subject.
     *
     * @throws Throwable When the permissions cannot be read.
     */
    protected function subjects() :array
    {
        $subjects = [] ;

        $permissions = $this->permissionsModel?->list([ Arango::LIMIT => 0 ]) ;

        foreach( is_array( $permissions ) ? $permissions : [] as $permission )
        {
            $subject = is_object( $permission ) ? ( $permission->{ Oihana::SUBJECT } ?? null ) : null ;
            $key     = is_object( $permission ) ? ( $permission->{ Schema::_KEY    } ?? null ) : null ;

            if( is_string( $subject ) && is_string( $key ) )
            {
                $subjects[ $subject ] = $key ;
            }
        }

        return $subjects ;
    }

    /**
     * Writes the trace of a run in the audit. Never throws : what is written stays written.
     *
     * @param string       $action   The action.
     * @param string       $roleKey  The key of the role.
     * @param list<string> $subjects The permissions written.
     */
    protected function trace( string $action , string $roleKey , array $subjects ) :void
    {
        if( $this->auditLogsModel === null || $subjects === [] )
        {
            return ;
        }

        $doc =
        [
            Schema::ADDITIONAL_TYPE => $action === self::ACTION_GRANT ? AuditActionType::ADD : AuditActionType::DELETE ,
            self::AUDIT_EVENT       => self::EVENT_PREFIX . $action ,
            self::AUDIT_ACTOR       => [ Schema::NAME => processUserName() ] ,
            Oihana::METHOD          => self::AUDIT_METHOD ,
            Oihana::PATH            => trim( $this->getName() . ' ' . $action ) ,
            Oihana::RESOURCE        => AuditResource::ROLES ,
            Oihana::RESOURCE_ID     => $roleKey ,
            Schema::OBJECT          => $subjects ,
        ] ;

        if( $this->purgeAfter > 0 )
        {
            $doc[ AuditLog::PURGE_AT ] = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + ( $this->purgeAfter * 86400 ) ) ;
        }

        try
        {
            $this->auditLogsModel->insert([ Arango::DOC => $doc ]) ;
        }
        catch( Throwable $e )
        {
            $this->warning( 'The trace of ' . self::EVENT_PREFIX . $action . ' failed : ' . $e->getMessage() ) ;
        }
    }

    /**
     * Writes or removes the edges, one by one, and stops at the first that fails.
     *
     * @param bool                  $grant   Whether the edges are written, or removed.
     * @param string                $roleKey The key of the role.
     * @param array<string, string> $changes The keys of the permissions, by subject.
     *
     * @return list<string> The subjects written or removed.
     */
    protected function write( bool $grant , string $roleKey , array $changes ) :array
    {
        $written = [] ;

        foreach( $changes as $subject => $key )
        {
            try
            {
                if( $grant )
                {
                    $this->roleHasPermissions?->insertEdge( $roleKey , $key ) ;
                }
                else
                {
                    $this->roleHasPermissions?->deleteEdge( $roleKey , $key ) ;
                }
            }
            catch( Error409 )
            {
                // Written in the meantime : the edge is there, as asked.
            }
            catch( Throwable $e )
            {
                $this->error( sprintf( 'The permission %s of the role %s failed : %s' , $subject , $roleKey , $e->getMessage() ) ) ;
                break ;
            }

            $written[] = $subject ;
        }

        return $written ;
    }
}
