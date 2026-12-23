<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\RolesController;
use oihana\api\enums\CasbinPolicyType;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\arango\auth\traits\models\ServicesModelTrait;
use oihana\arango\auth\traits\edges\UserHasRolesTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\casbin\ArangoCasbinAdapter;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\auth\enums\CasbinSubject;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

use function oihana\core\container\resolveDependency;
use function oihana\auth\helpers\casbinSafeSubject;

/**
 * Detects and optionally deletes orphan rows in the Casbin `rbac` collection.
 *
 * A row is considered orphan when one of the entities it references no
 * longer exists, or — in the case of role groupings — when the
 * corresponding edge is no longer present in the auth graph.
 *
 * Two row shapes are inspected:
 *
 * 1. **Groupings** (`ptype = "g"`, format `g, holder, roleSubject, domain`).
 *    The holder is a user, or a role that inherits from the base role.
 *    - the role pinned in `v1` no longer maps to a vertex in `roles`;
 *    - the holder in `v0` no longer maps to a vertex in `users` nor in `roles`;
 *    - the user and the role exist but the matching `user_has_roles` edge is
 *      gone (the exact silent-survival pattern fixed by the Casbin
 *      removePolicy patch landed alongside this command).
 *
 *    The row that makes a live role inherit from another live role is kept :
 *    no edge backs it, `auth:sync:policies` writes it for every role.
 *
 * 2. **Policies** (`ptype = "p"`, format `p, subject, domain, object, action, effect`).
 *    A subject that maps to a live role (by `role_<key>` or by name), a live
 *    user or a live service is kept. Otherwise :
 *    - `role_<key>` whose role vertex is gone → orphan;
 *    - `service:<key>` whose service vertex is gone → orphan;
 *    - `n_<identifier>` whose user vertex is gone → orphan.
 *
 * Rows whose subject does not match any known shape are listed as
 * "unrecognised" and never deleted — the command is conservative on
 * purpose : a system role is keyed on its name, so an unknown subject may
 * well be a live rule. `auth:sync:policies` rebuilds rbac from the graph
 * and drops whatever the graph no longer justifies.
 *
 * Dry-run by default. Pass `--force` to actually issue the AQL REMOVE —
 * refused when the orphans exceed {@see self::FORCE_MAX_ORPHAN_RATIO} of the
 * rows, which points to a classification error rather than to real orphans.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:rbac:purge:orphans              # dry-run
 * bin/console.php command:auth:rbac:purge:orphans --force      # actually delete
 * ```
 *
 * Note: the command preloads `rbac` and the relevant edge / vertex
 * collections in memory. On a very large rbac collection (>100k rows)
 * paginated streaming would be preferable — adapt before running on
 * such datasets.
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthRbacPurgeOrphansCommand extends Kernel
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

        $this->rbacModel = resolveDependency( $init[ self::RBAC_MODEL ] ?? null , $container ) ;

        $this->initializeRolesModel    ( $init , $container )
             ->initializeServicesModel ( $init , $container )
             ->initializeUsersModel    ( $init , $container )
             ->initializeUserHasRoles  ( $init , $container ) ;
    }

    use RolesModelTrait    ,
        ServicesModelTrait ,
        UserHasRolesTrait  ,
        UsersModelTrait    ;

    /**
     * Above this share of orphans among the rows, `--force` deletes nothing :
     * that many orphans at once points to a classification error.
     */
    public const float FORCE_MAX_ORPHAN_RATIO = 0.05 ;

    public const string OPTION_FORCE = 'force' ;

    public const string RBAC_MODEL = 'rbacModel' ;

    private const string BUCKET_G_EDGE_MISSING    = 'g_edge_missing'    ;
    private const string BUCKET_G_HOLDER_MISSING  = 'g_holder_missing'  ;
    private const string BUCKET_G_ROLE_MISSING    = 'g_role_missing'    ;
    private const string BUCKET_P_ROLE_MISSING    = 'p_role_missing'    ;
    private const string BUCKET_P_SERVICE_MISSING = 'p_service_missing' ;
    private const string BUCKET_P_USER_MISSING    = 'p_user_missing'    ;
    private const string BUCKET_UNRECOGNISED      = 'unrecognised'      ;

    /**
     * The keys of an orphan row of a bucket : the `_key` of the `rbac` row, and what it points to.
     */
    private const string ROW_CONTEXT = 'context' ;
    private const string ROW_KEY     = 'key'     ;

    protected ?Documents $rbacModel = null ;

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_FORCE ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Actually delete the detected orphan rows (omit for a dry-run that prints only).'
        ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Casbin rbac — purge orphans' ) ;

        if( !$this->rbacModel || !$this->rolesModel || !$this->servicesModel || !$this->usersModel || !$this->userHasRoles )
        {
            $io->error( 'Required models are not configured — aborting.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $force = (bool) $input->getOption( self::OPTION_FORCE ) ;

        try
        {
            // ----------------------------------------------------------
            // Index every entity Casbin can reference.
            // ----------------------------------------------------------

            $roleSubjectToKey = [] ; // 'role_<key>' or legacy name → role _key
            $roleKeys         = [] ; // role _key → true
            $serviceKeys      = [] ; // service _key → true
            $userIdToKey      = [] ; // safeSubject(user.identifier) → user _key
            $userRoleEdges    = [] ; // 'users/<userKey>:roles/<roleKey>' → true

            foreach( $this->rolesModel->list([ Arango::RAW => true ]) as $role )
            {
                $key        = $role->_key ?? null ;
                $identifier = $role->identifier ?? $role->name ?? null ;

                if( $key !== null )
                {
                    $roleKeys[ (string) $key ] = true ;
                }

                if( $identifier !== null && $key !== null )
                {
                    $roleSubjectToKey[ casbinSafeSubject( (string) $identifier ) ] = (string) $key ;
                }
            }

            foreach( $this->servicesModel->list([ Arango::RAW => true ]) as $service )
            {
                $key = is_object( $service ) ? ( $service->_key ?? null ) : null ;

                if( is_string( $key ) )
                {
                    $serviceKeys[ $key ] = true ;
                }
            }

            foreach( $this->usersModel->list([ Arango::RAW => true ]) as $user )
            {
                $key        = $user->_key ?? null ;
                $identifier = $user->identifier ?? null ;

                if( $identifier !== null && $key !== null )
                {
                    $userIdToKey[ casbinSafeSubject( (string) $identifier ) ] = (string) $key ;
                }
            }

            foreach( $this->userHasRoles->list([ Arango::RAW => true ]) as $edge )
            {
                $from = $edge->_from ?? null ;
                $to   = $edge->_to   ?? null ;

                if( $from !== null && $to !== null )
                {
                    $userRoleEdges[ $from . ':' . $to ] = true ;
                }
            }

            $io->writeln( sprintf
            (
                "  Indexed %d role(s), %d service(s), %d user(s), %d user_has_roles edge(s).\n" ,
                count( $roleKeys ) ,
                count( $serviceKeys ) ,
                count( $userIdToKey ) ,
                count( $userRoleEdges )
            )) ;

            // ----------------------------------------------------------
            // Walk the rbac collection and bucket each row.
            // ----------------------------------------------------------

            $buckets =
            [
                self::BUCKET_G_ROLE_MISSING    => [] ,
                self::BUCKET_G_HOLDER_MISSING  => [] ,
                self::BUCKET_G_EDGE_MISSING    => [] ,
                self::BUCKET_P_ROLE_MISSING    => [] ,
                self::BUCKET_P_SERVICE_MISSING => [] ,
                self::BUCKET_P_USER_MISSING    => [] ,
                self::BUCKET_UNRECOGNISED      => [] ,
            ] ;

            $totalRows = 0 ;

            foreach( $this->rbacModel->list([ Arango::RAW => true ]) as $row )
            {
                $totalRows++ ;

                $rowKey = $row->_key  ?? null ;
                $ptype  = $row->ptype ?? null ;

                if( $rowKey === null )
                {
                    continue ;
                }

                $context = $this->describeRow( $row ) ;

                if( $ptype === CasbinPolicyType::GROUPING )
                {
                    $holder      = (string) ( $row->v0 ?? '' ) ;
                    $roleSubject = (string) ( $row->v1 ?? '' ) ;

                    $roleKey = $roleSubjectToKey[ $roleSubject ] ?? null ;
                    $userKey = $userIdToKey[ $holder ] ?? null ;

                    if( $roleKey === null )
                    {
                        $buckets[ self::BUCKET_G_ROLE_MISSING ][] = [ self::ROW_KEY => (string) $rowKey , self::ROW_CONTEXT => $context ] ;
                        continue ;
                    }

                    if( isset( $roleSubjectToKey[ $holder ] ) )
                    {
                        continue ; // a live role that inherits from a live role
                    }

                    if( $userKey === null )
                    {
                        $buckets[ self::BUCKET_G_HOLDER_MISSING ][] = [ self::ROW_KEY => (string) $rowKey , self::ROW_CONTEXT => $context ] ;
                        continue ;
                    }

                    if( !isset( $userRoleEdges[ "users/$userKey:roles/$roleKey" ] ) )
                    {
                        $buckets[ self::BUCKET_G_EDGE_MISSING ][] = [ self::ROW_KEY => (string) $rowKey , self::ROW_CONTEXT => $context ] ;
                    }
                }
                elseif( $ptype === CasbinPolicyType::POLICY )
                {
                    $bucket = $this->policyBucket( (string) ( $row->v0 ?? '' ) , $roleSubjectToKey , $userIdToKey , $serviceKeys ) ;

                    if( $bucket !== null )
                    {
                        $buckets[ $bucket ][] = [ self::ROW_KEY => (string) $rowKey , self::ROW_CONTEXT => $context ] ;
                    }
                }
                else
                {
                    $buckets[ self::BUCKET_UNRECOGNISED ][] = [ self::ROW_KEY => (string) $rowKey , self::ROW_CONTEXT => $context ] ;
                }
            }

            $io->writeln( sprintf( "  Inspected <comment>%d</comment> row(s) in rbac.\n" , $totalRows ) ) ;

            // ----------------------------------------------------------
            // Report.
            // ----------------------------------------------------------

            $labels =
            [
                self::BUCKET_G_ROLE_MISSING    => 'Groupings (g) — role vertex missing'     ,
                self::BUCKET_G_HOLDER_MISSING  => 'Groupings (g) — holder missing, a user or a role' ,
                self::BUCKET_G_EDGE_MISSING    => 'Groupings (g) — user_has_roles edge missing (the canonical orphan)' ,
                self::BUCKET_P_ROLE_MISSING    => 'Policies   (p) — role vertex missing'    ,
                self::BUCKET_P_SERVICE_MISSING => 'Policies   (p) — service vertex missing' ,
                self::BUCKET_P_USER_MISSING    => 'Policies   (p) — user vertex missing'    ,
                self::BUCKET_UNRECOGNISED      => 'Unrecognised rows (kept as-is, never deleted)' ,
            ] ;

            $orphanCount = 0 ;

            foreach( $buckets as $bucket => $rows )
            {
                $count = count( $rows ) ;

                if( $count === 0 )
                {
                    continue ;
                }

                if( $bucket !== self::BUCKET_UNRECOGNISED )
                {
                    $orphanCount += $count ;
                }

                $io->section( sprintf( '%s — %d', $labels[ $bucket ] , $count ) ) ;

                foreach( $rows as $row )
                {
                    $io->writeln( sprintf( '  <comment>•</comment> _key=<info>%s</info>  %s' , $row[ self::ROW_KEY ] , $row[ self::ROW_CONTEXT ] ) ) ;
                }
            }

            if( $orphanCount === 0 )
            {
                $io->success( 'No orphan rows detected — rbac is clean.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $tooMany = $orphanCount > $totalRows * self::FORCE_MAX_ORPHAN_RATIO ;

            if( $tooMany )
            {
                $io->warning( sprintf
                (
                    '%d of %d rows look orphan, more than %d%% : --force refuses to delete that many at once. A classification error is more likely than that many orphans — rebuild rbac with the command that syncs the policies instead.' ,
                    $orphanCount ,
                    $totalRows ,
                    self::FORCE_MAX_ORPHAN_RATIO * 100
                )) ;
            }

            if( !$force )
            {
                $io->writeln( '' ) ;
                $io->note( sprintf( 'Dry-run. Re-run with --force to delete the %d orphan row(s).' , $orphanCount ) ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( $tooMany )
            {
                $io->error( 'Nothing deleted.' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            // ----------------------------------------------------------
            // Delete (--force).
            // ----------------------------------------------------------

            $io->section( 'Deleting orphans' ) ;

            $keysToDelete = [] ;

            foreach( $buckets as $bucket => $rows )
            {
                if( $bucket === self::BUCKET_UNRECOGNISED )
                {
                    continue ;
                }

                foreach( $rows as $row )
                {
                    $keysToDelete[] = $row[ self::ROW_KEY ] ;
                }
            }

            try
            {
                $this->rbacModel->delete([ Arango::VALUE => $keysToDelete ]) ;
                $io->success( sprintf( 'Deleted %d orphan row(s) from rbac.' , count( $keysToDelete ) ) ) ;
            }
            catch( Throwable $e )
            {
                $io->error( 'Delete failed: ' . $e->getMessage() ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    /**
     * Renders a one-line context for a rbac row, suitable for the report.
     */
    private function describeRow( object $row ) :string
    {
        $parts = [] ;

        foreach( ArangoCasbinAdapter::KEYS as $field )
        {
            $value = $row->{ $field } ?? null ;

            if( $value === null || $value === '' )
            {
                continue ;
            }

            $parts[] = $field . '=' . $value ;
        }

        return implode( ' ' , $parts ) ;
    }

    /**
     * Classifies the subject of a `p` row.
     *
     * A subject that maps to a live role (by `role_<key>` or by name), a live
     * user or a live service is kept. A subject with a known shape whose entity
     * is gone is an orphan. Any other subject is unrecognised, and never deleted.
     *
     * @param string                $subject          The Casbin subject (`v0`).
     * @param array<string, string> $roleSubjectToKey The live roles, by Casbin subject.
     * @param array<string, string> $userIdToKey      The live users, by Casbin subject.
     * @param array<string, true>   $serviceKeys      The live services, by `_key`.
     *
     * @return string|null The bucket of an orphan or unrecognised row, null for a live one.
     */
    private function policyBucket( string $subject , array $roleSubjectToKey , array $userIdToKey , array $serviceKeys ) :?string
    {
        if( isset( $roleSubjectToKey[ $subject ] ) || isset( $userIdToKey[ $subject ] ) )
        {
            return null ;
        }

        if( str_starts_with( $subject , CasbinSubject::SERVICE_PREFIX ) )
        {
            return isset( $serviceKeys[ substr( $subject , strlen( CasbinSubject::SERVICE_PREFIX ) ) ] ) ? null : self::BUCKET_P_SERVICE_MISSING ;
        }

        if( str_starts_with( $subject , RolesController::IDENTIFIER_PREFIX ) )
        {
            return self::BUCKET_P_ROLE_MISSING ;
        }

        if( str_starts_with( $subject , CasbinSubject::NUMERIC_PREFIX ) )
        {
            return self::BUCKET_P_USER_MISSING ;
        }

        return self::BUCKET_UNRECOGNISED ;
    }
}
