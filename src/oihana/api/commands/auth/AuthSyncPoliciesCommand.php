<?php

namespace oihana\api\commands\auth ;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use DI\Container;

use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\enums\CasbinPolicyType;
use oihana\api\enums\CasbinRuleField;
use oihana\arango\auth\traits\models\PermissionsModelTrait;
use oihana\arango\auth\traits\models\PoliciesModelTrait;
use oihana\arango\auth\traits\edges\PolicyHasPermissionsTrait;
use oihana\arango\auth\traits\edges\RoleHasPoliciesTrait;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\arango\auth\traits\edges\ServiceHasPermissionsTrait;
use oihana\arango\auth\traits\edges\ServiceHasPoliciesTrait;
use oihana\arango\auth\traits\models\ServicesModelTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Operator;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\auth\enums\CasbinSubject;
use oihana\auth\enums\PermissionEffect;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\commands\traits\LockCommandTrait;
use oihana\controllers\enums\Skin;

use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;
use oihana\interfaces\Invalidable;
use oihana\reflect\exceptions\ConstantException;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use function oihana\auth\helpers\casbinSafeSubject;
use function oihana\arango\db\helpers\aqlInsertExpression;
use function oihana\arango\db\operations\aqlFor;
use function oihana\arango\helpers\edgeEndKeys;
use function oihana\core\container\resolveDependency;
use function oihana\core\strings\compile;

/**
 * Rebuilds the Casbin RBAC `rbac` collection from scratch from the
 * ArangoDB authorization graph.
 *
 * Reads every source first, then empties `rbac` and re-emits one row
 * per edge in a single streaming transaction, across the sources of
 * authority :
 *
 *   1. `role_has_permissions` (direct)      — keyed on `role.identifier`
 *   2. `role_has_policies`    (policy-derived, expanded permission-by-permission)
 *   3. `user_has_permissions` (direct)      — keyed on `user.identifier`
 *   4. `user_has_roles`       (g groupings) — keyed on `user.identifier` ↔ `role.identifier`
 *   5. `service_has_permissions` (direct)   — keyed on `service:{service._key}`
 *   6. `service_has_policies`    (policy-derived, expanded permission-by-permission)
 *   7. the base role             (g groupings) — every role under the base role, `role.identifier` ↔ base role
 *
 * The base role ({@see self::BASE_ROLE}) is the role every other role inherits from : one grouping row per role,
 * `g, <role>, <base role>, <domain>`, and Casbin gives the role every permission of the base role. A base role named
 * but held by no role stops the command before `rbac` is touched : no role is tied to a role that does not exist.
 *
 * A read that fails stops the command before `rbac` is touched, and a
 * write that fails aborts the transaction : in both cases the command
 * exits in failure and the API keeps the rules in place.
 *
 * The policy-derived paths (2) and (6) both go through
 * {@see self::resolvePolicyPermissions()} which reads
 * `policy_has_permissions` edges + loads each permission via the
 * permissions model — bypasses the field-level gating on the policies
 * model that would silently drop the `permissions` projection in CLI
 * context.
 *
 * M2M services use the namespaced Casbin subject `service:{_key}` —
 * mirrors the convention enforced runtime-side by
 * {@see \oihana\arango\auth\traits\CasbinPolicySyncServiceTrait::resolveServiceSubject()}
 * and {@see \oihana\api\middlewares\CheckJwtAuthentication::process()}.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:sync:policies
 * bun auth:sync:policies
 * ```
 */
class AuthSyncPoliciesCommand extends Kernel
{
    /**
     * Creates a new AuthSyncPoliciesCommand instance.
     * @param string|null $name
     * @param Container|null $container
     * @param array $init
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeRolesModel             ( $init , $container )
             ->initializeUsersModel             ( $init , $container )
             ->initializePoliciesModel          ( $init , $container )
             ->initializePermissionsModel       ( $init , $container )
             ->initializePolicyHasPermissions   ( $init , $container )
             ->initializeRoleHasPolicies        ( $init , $container )
             ->initializeServicesModel          ( $init , $container )
             ->initializeServiceHasPolicies     ( $init , $container )
             ->initializeServiceHasPermissions  ( $init , $container ) ;

        $this->rbacModel = resolveDependency( $init[ self::RBAC_MODEL ] ?? null , $container ) ;
        $this->baseRole  = (string) ( $init[ self::BASE_ROLE ] ?? '' ) ;
        $this->domain    = (string) ( $init[ self::DOMAIN ] ?? 'default-api' ) ;

        $versionId = $init[ self::POLICY_VERSION ] ?? null ;
        $version   = is_string( $versionId ) ? resolveDependency( $versionId , $container ) : null ;

        $this->policyVersion = $version instanceof Invalidable ? $version : null ;

        $scope = $init[ self::LOCK_SCOPE ] ?? null ;

        $this->lockScope = is_string( $scope ) && $scope !== '' ? $scope : null ;
    }

    use LockCommandTrait             ,
        PermissionsModelTrait        ,
        PoliciesModelTrait           ,
        PolicyHasPermissionsTrait    ,
        RoleHasPoliciesTrait         ,
        RolesModelTrait              ,
        ServiceHasPermissionsTrait   ,
        ServiceHasPoliciesTrait      ,
        ServicesModelTrait           ,
        UsersModelTrait              ;

    /**
     * `$init` key carrying the name of the base role, the role every other role inherits from ; empty or absent, no
     * role inherits.
     */
    public const string BASE_ROLE = 'baseRole' ;

    /**
     * `$init` key carrying the Casbin domain (= the API identifier
     * that scopes every policy / grouping row). Defaults to
     * `'default-api'` when the auth config is missing.
     */
    public const string DOMAIN = 'domain' ;

    /**
     * The name of the lock the rebuild and the doctor of the Casbin rules share :
     * they never write `rbac` together.
     */
    public const string LOCK = 'auth:policies' ;

    /**
     * The init key of what makes the lock this instance's own (its directory) :
     * production and staging share the machine, each keeps its own lock.
     */
    public const string LOCK_SCOPE = 'lockScope' ;

    /**
     * The init key of the policy version to raise once `rbac` is rewritten.
     *
     * Without it, the rules are still written, but the decisions the API cached on the
     * previous rules stay served until the cache lifetime ends : the command says so in a
     * warning, and still exits in success.
     */
    public const string POLICY_VERSION = 'policyVersion' ;

    public const string RBAC_MODEL = 'rbac' ;

    /**
     * The Casbin domain used as `v2` (policies) / `v3` (groupings).
     * Hydrated from `$init[ self::DOMAIN ]`.
     */
    public string $domain = 'default-api' ;

    /**
     * The auth models references.
     */
    /**
     * The name of the base role every other role inherits from ; empty, none.
     */
    protected string $baseRole = '' ;

    /**
     * What makes the lock this instance's own, or null for a lock shared by every instance.
     */
    protected ?string $lockScope = null ;

    /**
     * The policy version the cached decisions are keyed on, raised once `rbac` is
     * rewritten so that no worker keeps a decision of the previous rules.
     */
    protected ?Invalidable $policyVersion = null ;

    protected ?Documents $rbacModel = null ;

    // =========================================================================
    // Protected
    // =========================================================================

    /**
     * Appends one Casbin `p` row per permission to the `$policies`
     * accumulator, deduplicated on the whole rule — subject, domain,
     * object, action and effect — as `Enforcer::addPolicy()` compares it
     * on the runtime path.
     *
     * Centralises the permission → rbac row conversion shared by every
     * subject path : role direct, role → policy, user direct. Keeps the
     * dedup state externalised
     * (caller owns `$seen`) so a single subject can mix multiple sources
     * without writing the same row twice — e.g. a permission attached
     * to a role both directly AND through a policy lands in rbac once.
     *
     * @param array<int, array<string, mixed>> $policies The accumulator the caller will pass
     *                                to the rbac collection. Mutated in
     *                                place.
     * @param array<string, true> $seen The dedup state for the rules already
     *                                emitted for the current subject.
     *                                Mutated in place.
     * @param string      $subject   The Casbin subject (`v0`).
     * @param iterable    $permissions The permissions to convert. Each
     *                                  item must expose `object`,
     *                                  `action`, `effect`, `domain`.
     * @param string      $defaultDomain Fallback domain when the
     *                                    permission has no `domain`.
     *
     * @return int The number of rows actually appended.
     */
    protected function appendPermissionPolicies
    (
        array    &$policies ,
        array    &$seen ,
        string   $subject ,
        iterable $permissions ,
        string   $defaultDomain
    )
    :int
    {
        $count = 0 ;

        foreach( $permissions as $permission )
        {
            $policy =
            [
                CasbinRuleField::PTYPE => CasbinPolicyType::POLICY ,
                CasbinRuleField::V0    => $subject ,
                CasbinRuleField::V1    => $permission->domain ?? $defaultDomain ,
                CasbinRuleField::V2    => $permission->object ?? '' ,
                CasbinRuleField::V3    => $permission->action ?? '' ,
                CasbinRuleField::V4    => $permission->effect ?? PermissionEffect::ALLOW ,
            ] ;

            $key = serialize( $policy ) ;

            if( isset( $seen[ $key ] ) )
            {
                continue ;
            }

            $seen[ $key ] = true ;
            $policies[]   = $policy ;

            $count++ ;
        }

        return $count ;
    }

    /**
     * Builds the grouping rows that make every role inherit from the base role : `g, <role>, <base role>, <domain>`,
     * each role keyed on its `identifier` (its `name` for a legacy role), the base role left out.
     *
     * @param SymfonyStyle $io     Where the step prints what it wrote.
     * @param string       $domain The Casbin domain of the rows.
     *
     * @return array<int, array<string, mixed>> The rows, as `rbac` stores them ; none without a base role.
     *
     * @throws RuntimeException When no role bears the name of the base role.
     * @throws Throwable        When the roles cannot be read.
     */
    protected function buildBaseRoleGroupings( SymfonyStyle $io , string $domain ) :array
    {
        if( $this->baseRole === '' )
        {
            $io->writeln( '  <comment>·</comment> no base role : no role inherits' ) ;
            return [] ;
        }

        $subjects = [] ;
        $base     = null ;

        foreach( $this->rolesModel?->list([ Arango::LIMIT => 0 ]) ?? [] as $role )
        {
            if( !is_object( $role ) )
            {
                continue ;
            }

            $subject = $role->{ Schema::IDENTIFIER } ?? $role->{ Schema::NAME } ?? null ;

            if( !is_string( $subject ) || $subject === '' )
            {
                continue ;
            }

            $subject = casbinSafeSubject( $subject ) ;

            if( ( $role->{ Schema::NAME } ?? null ) === $this->baseRole )
            {
                $base = $subject ;
                continue ;
            }

            $subjects[] = $subject ;
        }

        if( $base === null )
        {
            throw new RuntimeException( sprintf( 'No role is named "%s", the base role : no role can inherit from it.' , $this->baseRole ) ) ;
        }

        $policies = [] ;

        foreach( $subjects as $subject )
        {
            $policies[] =
            [
                CasbinRuleField::PTYPE => CasbinPolicyType::GROUPING ,
                CasbinRuleField::V0    => $subject ,
                CasbinRuleField::V1    => $base ,
                CasbinRuleField::V2    => $domain ,
            ] ;
        }

        $count = count( $policies ) ;
        $io->writeln( "  <info>✓</info> <comment>$count</comment> role(s) inherit from <comment>$base</comment>" ) ;

        return $policies ;
    }

    /**
     * Builds every Casbin row the authorization graph gives : the `p` rules of the
     * roles, the users and the services, the `g` groupings of the users, and those of the roles under the base role.
     *
     * The graph is the truth, `rbac` its copy : {@see self::execute()} writes these
     * rows, {@see AuthPoliciesDoctorCommand} compares them with `rbac`.
     *
     * @param SymfonyStyle $io Where each step prints what it read.
     *
     * @return array<int, array<string, mixed>> The rows, as `rbac` stores them.
     *
     * @throws RuntimeException When an edge cannot be read.
     * @throws Throwable
     */
    protected function buildPolicies( SymfonyStyle $io ) :array
    {
        $domain   = $this->domain ;
        $policies = [] ;

        // ---- Step 1 : Build policies from role_has_permissions

        $io->section( 'Building policies from role permissions' ) ;

        $rolePolicies = $this->buildRolePolicies( $io , $domain ) ;
        $policies     = [ ...$policies , ...$rolePolicies ] ;

        // ---- Step 2 : Build policies from user_has_permissions (direct)

        $io->section( 'Building policies from user direct permissions' ) ;

        $userPermPolicies = $this->buildUserPermissionPolicies( $io , $domain ) ;
        $policies         = [ ...$policies , ...$userPermPolicies ] ;

        // ---- Step 3 : Build grouping policies from user_has_roles

        $io->section( 'Building role groupings from user roles' ) ;

        $groupPolicies = $this->buildUserRoleGroupings( $io , $domain ) ;
        $policies      = [ ...$policies , ...$groupPolicies ] ;

        // ---- Step 4 : Build policies from service_has_permissions (direct)
        //
        // Without this step, a service holding direct permissions via
        // the `service_has_permissions` edge sees its Casbin tuples
        // wiped on every sync (truncate without rebuild).

        $io->section( 'Building policies from service direct permissions' ) ;

        $servicePermPolicies = $this->buildServicePermissionPolicies( $io , $domain ) ;
        $policies            = [ ...$policies , ...$servicePermPolicies ] ;

        // ---- Step 5 : Build policies from service_has_policies (policy-derived)
        //
        // Mirrors the role → policy → permission expansion of step 1
        // for M2M Service Accounts. A service attached to a policy via
        // `service_has_policies` inherits every permission of that
        // policy, materialised as a Casbin row keyed on the namespaced
        // subject `service:{_key}`.

        $io->section( 'Building policies from service policy attachments' ) ;

        $servicePolicyPolicies = $this->buildServicePolicyPolicies( $io , $domain ) ;
        $policies              = [ ...$policies , ...$servicePolicyPolicies ] ;

        // ---- Step 6 : Build the groupings of the roles under the base role

        $io->section( 'Building the inheritance of the base role' ) ;

        $baseRoleGroupings = $this->buildBaseRoleGroupings( $io , $domain ) ;
        $policies          = [ ...$policies , ...$baseRoleGroupings ] ;

        return $policies ;
    }

    /**
     * Builds 'p' policies from role_has_permissions edges.
     *
     * For each role that has permissions, generates:
     *   p, role_name, domain, object, action, effect
     *
     * @param SymfonyStyle $io
     * @param string $domain
     *
     * @return array<int, array<string, mixed>>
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
    protected function buildRolePolicies( SymfonyStyle $io , string $domain ) :array
    {
        $policies = [] ;

        $roles = $this->rolesModel->list([ Arango::LIMIT => 0 , Arango::SKIN => Skin::FULL ]) ;

        foreach( $roles as $role )
        {
            // Role-level policies are keyed on the stable `identifier`
            // (Zitadel role key = Arango `_key`) so that a PATCH rename
            // doesn't require rewriting the rbac collection. Legacy roles
            // created before the pin convention landed fall back on `name`,
            // which is also their Zitadel key — safe until the
            // `auth:roles:backfill-identifiers` command has run.
            //
            // Apply `safeSubject` to sidestep PHP's automatic coercion of
            // purely-numeric strings to int when used as array keys — see
            // casbinSafeSubject() for the full rationale.
            $roleSubject = $role->identifier ?? $role->name ?? null ;
            $roleSubject = $roleSubject !== null ? casbinSafeSubject( (string) $roleSubject ) : null ;

            if( !$roleSubject )
            {
                continue ;
            }

            $count = 0 ;
            $seen  = [] ;

            // Direct permissions (role_has_permissions edges).
            $count += $this->appendPermissionPolicies
            (
                $policies , $seen , $roleSubject , $role->permissions ?? [] , $domain
            ) ;

            // Policy-derived permissions (role_has_policies edges) —
            // expands the chain `user → role → policy → permission`
            // for the human RBAC branch. The M2M counterpart lives in
            // {@see self::buildServicePolicyPolicies()} and mirrors the
            // exact same shape on the service path. Without this loop,
            // a permission granted to a role only via a policy would
            // never reach rbac and effective-permission checks would
            // silently miss it. Dedup is shared with the direct loop
            // above so a permission present in BOTH a direct edge and
            // a policy results in exactly one rbac row.
            //
            // We read the `role_has_policies` edge collection directly
            // (rather than relying on `$role->policies` projection) so
            // the rebuild does not depend on field-level hydration of
            // nested permissions in CLI context — same approach the
            // runtime listener {@see CasbinPolicySync::cleanupPolicyDerivedPolicies}
            // uses for symmetric cleanup.
            $policyKeys = $this->resolveRolePolicyKeys( $role->_key ?? null ) ;

            foreach( $policyKeys as $policyKey )
            {
                $permissions = $this->resolvePolicyPermissions( $policyKey ) ;

                if( empty( $permissions ) )
                {
                    continue ;
                }

                $count += $this->appendPermissionPolicies
                (
                    $policies , $seen , $roleSubject , $permissions , $domain
                ) ;
            }

            $io->writeln( "  <info>✓</info> Role <comment>$roleSubject</comment>: $count policies" ) ;
        }

        return $policies ;
    }

    /**
     * Builds 'p' policies from `service_has_permissions` edges (direct
     * permissions attached to a Service Account, hors policies).
     *
     * For each service that holds direct permissions, generates :
     *   p, service:{_key}, domain, object, action, effect
     *
     * The `service:` prefix on `v0` matches the namespaced subject
     * resolved by {@see \oihana\arango\auth\traits\CasbinPolicySyncServiceTrait::resolveServiceSubject()}
     * and by {@see \oihana\api\middlewares\CheckJwtAuthentication::process()}
     * when the JWT carries an M2M `client_id`. Without this method,
     * any direct permission attached to a service is silently wiped
     * on the next `bun auth:sync:policies` run.
     *
     * @param SymfonyStyle $io
     * @param string $domain
     *
     * @return array<int, array<string, mixed>>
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
    protected function buildServicePermissionPolicies( SymfonyStyle $io , string $domain ) :array
    {
        $policies = [] ;

        if( !$this->servicesModel )
        {
            return $policies ;
        }

        $services = $this->servicesModel->list([ Arango::LIMIT => 0 , Arango::SKIN => Skin::FULL ]) ;

        foreach( $services as $service )
        {
            $serviceKey  = $service->_key ?? null ;
            $permissions = $service->permissions ?? [] ;

            if( !$serviceKey || empty( $permissions ) )
            {
                continue ;
            }

            $subject = casbinSafeSubject( CasbinSubject::SERVICE_PREFIX . $serviceKey ) ;
            $seen    = [] ;
            $count   = $this->appendPermissionPolicies( $policies , $seen , $subject , $permissions , $domain ) ;

            $io->writeln( "  <info>✓</info> Service <comment>$subject</comment>: $count direct policies" ) ;
        }

        return $policies ;
    }

    /**
     * Builds 'p' policies from `service_has_policies` edges, deroulant
     * the permissions of each policy attached to a Service Account.
     *
     * Mirrors the role → policy → permission expansion of
     * {@see self::buildRolePolicies()} for the M2M path.
     *
     * For each `(service, policy)` pair, expands every permission of
     * the policy as :
     *   p, service:{_key}, domain, object, action, effect
     *
     * Dedup against direct permissions ({@see self::buildServicePermissionPolicies()})
     * is per-service local (each call manages its own `$seen` map),
     * which means a permission present BOTH on a direct edge AND on a
     * policy currently lands as two separate rbac rows. Casbin tolerates
     * that gracefully (idempotent at evaluation time) — full
     * deduplication across both sources would require a shared `$seen`
     * accumulator across the two build methods, deferred to a later
     * refactor.
     *
     * @param SymfonyStyle $io
     * @param string $domain
     *
     * @return array<int, array<string, mixed>>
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
    protected function buildServicePolicyPolicies( SymfonyStyle $io , string $domain ) :array
    {
        $policies = [] ;

        if( !$this->servicesModel )
        {
            return $policies ;
        }

        $services = $this->servicesModel->list([ Arango::LIMIT => 0 , Arango::SKIN => Skin::FULL ]) ;

        foreach( $services as $service )
        {
            $serviceKey = $service->_key ?? null ;

            if( !$serviceKey )
            {
                continue ;
            }

            $policyKeys = $this->resolveServicePolicyKeys( $serviceKey ) ;

            if( empty( $policyKeys ) )
            {
                continue ;
            }

            $subject = casbinSafeSubject( CasbinSubject::SERVICE_PREFIX . $serviceKey ) ;
            $seen    = [] ;
            $count   = 0 ;

            foreach( $policyKeys as $policyKey )
            {
                $permissions = $this->resolvePolicyPermissions( $policyKey ) ;

                if( empty( $permissions ) )
                {
                    continue ;
                }

                $count += $this->appendPermissionPolicies
                (
                    $policies , $seen , $subject , $permissions , $domain
                ) ;
            }

            $io->writeln( "  <info>✓</info> Service <comment>$subject</comment>: $count policies via " . count( $policyKeys ) . ' attached policy(ies)' ) ;
        }

        return $policies ;
    }

    /**
     * Builds 'p' policies from user_has_permissions edges (direct permissions).
     *
     * @param SymfonyStyle $io
     * @param string $domain
     *
     * @return array<int, array<string, mixed>>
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
    protected function buildUserPermissionPolicies( SymfonyStyle $io , string $domain ) :array
    {
        $policies = [] ;

        $users = $this->usersModel->list([ Arango::LIMIT => 0 , Arango::SKIN => Skin::FULL ]) ;

        foreach( $users as $user )
        {
            $userId      = $user->identifier ?? null ;
            $userId      = $userId !== null ? casbinSafeSubject( (string) $userId ) : null ;
            $permissions = $user->permissions ?? [] ;

            if( !$userId || empty( $permissions ) )
            {
                continue ;
            }

            $seen  = [] ;
            $count = $this->appendPermissionPolicies( $policies , $seen , $userId , $permissions , $domain ) ;

            $io->writeln( "  <info>✓</info> User <comment>$userId</comment>: $count direct policies" ) ;
        }

        return $policies ;
    }

    /**
     * Builds 'g' grouping policies from user_has_roles edges.
     *
     * For each user that has roles, generates:
     *   g, user_key, role_name, domain
     *
     * @param SymfonyStyle $io
     * @param string $domain
     *
     * @return array<int, array<string, mixed>>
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
    protected function buildUserRoleGroupings( SymfonyStyle $io , string $domain ) :array
    {
        $policies = [] ;

        $users = $this->usersModel->list([ Arango::LIMIT => 0 , Arango::SKIN => Skin::FULL ]) ;

        foreach( $users as $user )
        {
            $userId = $user->identifier ?? null ;
            $userId = $userId !== null ? casbinSafeSubject( (string) $userId ) : null ;
            $roles  = $user->roles ?? [] ;

            if( !$userId || empty( $roles ) )
            {
                continue ;
            }

            foreach( $roles as $role )
            {
                // Same convention as `buildRolePolicies`: groupings reference
                // the stable role identifier so a rename doesn't break
                // user→role links. Fallback on `name` for legacy roles.
                // Apply `safeSubject` (see CasbinPolicySync) to guarantee
                // the subject is not coerced to int by PHP array keys.
                $roleSubject = $role->identifier ?? $role->name ?? null ;
                $roleSubject = $roleSubject !== null ? casbinSafeSubject( (string) $roleSubject ) : null ;

                if( $roleSubject )
                {
                    $policies[] =
                    [
                        CasbinRuleField::PTYPE => CasbinPolicyType::GROUPING ,
                        CasbinRuleField::V0    => $userId ,
                        CasbinRuleField::V1    => $roleSubject ,
                        CasbinRuleField::V2    => $domain ,
                    ] ;
                }
            }

            $count = count( $roles ) ;
            $io->writeln( "  <info>✓</info> User <comment>$userId</comment>: $count role(s)" ) ;
        }

        return $policies ;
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
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth Sync Policies' ) ;

        if( !$this->acquireLock( $input , $output , self::LOCK , env : $this->lockScope ) )
        {
            $io->error( 'A doctor or another rebuild of the Casbin rules is running : run it again in a minute.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        try
        {
            $policies = $this->buildPolicies( $io ) ;

            $io->section( 'Writing policies to rbac collection' ) ;

            $this->writePolicies( $policies ) ;
        }
        catch( Throwable $exception )
        {
            $io->error( 'Casbin policies not synchronized, rbac keeps its previous rules: ' . $exception->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }
        finally
        {
            $this->unlock() ;
        }

        $total = count( $policies ) ;

        $io->writeln( "  <info>✓</info> <comment>$total</comment> policies written" ) ;

        $this->raisePolicyVersion( $io ) ;

        $io->success( 'Casbin policies synchronized!' ) ;

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    /**
     * Raises the policy version, so that no worker keeps a decision cached on the
     * previous rules.
     *
     * 🚨 The rows never go through the write signals of the rbac model : truncate()
     * and one AQL query write them. Raising the version here is the only thing that
     * orphans the decisions the enforcer cached on the previous rules (ANOMALIES A-056).
     *
     * @param SymfonyStyle $io Where a missing version is reported.
     *
     * @return void
     */
    protected function raisePolicyVersion( SymfonyStyle $io ) :void
    {
        if( $this->policyVersion === null )
        {
            $io->warning( 'The decision cache was not invalidated: the API may serve the previous rules until the cache lifetime ends.' ) ;
        }
        else
        {
            $this->policyVersion->invalidate() ;
        }
    }

    /**
     * Hydrates the permissions attached to a policy via the
     * `policy_has_permissions` edges + direct `permissionsModel->get()`
     * lookups.
     *
     * Bypasses the model's field-level hydration on purpose : in CLI
     * context, `policiesModel->get([SKIN => 'full'])` returns a policy
     * with an EMPTY `permissions` field because the model's
     * `Prop::PERMISSIONS` projection carries
     * `Field::REQUIRES => POLICIES_PERMISSIONS_LIST` and there is no
     * HTTP request to anchor the Casbin caller — the field-level gating
     * silently drops the projection. Reading the edges directly
     * sidesteps the gate.
     *
     * This helper feeds both {@see self::buildRolePolicies()} (role →
     * policy → permission path) and {@see self::buildServicePolicyPolicies()}
     * (service → policy → permission path).
     *
     * @param string|null $policyKey The policy ArangoDB `_key`.
     *
     * @return array<int, object> Permission documents with the fields
     *                            consumed by {@see self::appendPermissionPolicies()}
     *                            (`object`, `action`, `effect`, `domain`).
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    protected function resolvePolicyPermissions( ?string $policyKey ) :array
    {
        if( !$this->policyHasPermissions || !$this->permissionsModel || !$policyKey )
        {
            return [] ;
        }

        try
        {
            $edges = $this->policyHasPermissions->list
            ([
                Arango::CONDITIONS => [ 'doc._from == @policyId' ] ,
                Arango::BINDS      => [ 'policyId' => 'policies/' . $policyKey ] ,
                Arango::LIMIT      => 0 ,
            ]) ;
        }
        catch( Throwable $exception )
        {
            throw new RuntimeException( "The permissions of the policy $policyKey could not be read: " . $exception->getMessage() , 0 , $exception ) ;
        }

        $permissions = [] ;

        foreach( edgeEndKeys( $edges , Schema::_TO ) as $permKey )
        {
            $permission = $this->permissionsModel->get([ Arango::VALUE => $permKey ]) ;

            if( $permission )
            {
                $permissions[] = $permission ;
            }
        }

        return $permissions ;
    }

    /**
     * Lists every policy `_key` currently attached to the given role via
     * the `role_has_policies` edge collection.
     *
     * Reads the edges directly rather than relying on the role's
     * `policies` field projection : the projection only carries flat
     * fields (description, color) and never the nested `permissions`,
     * AND the projection-based traversal can be silently truncated in
     * CLI context for reasons unrelated to authorization (no HTTP
     * request to anchor field-level hydration). Going edge-direct keeps
     * the rebuild consistent with the runtime listener
     * {@see \oihana\arango\auth\CasbinPolicySync::addRolePolicyPolicies},
     * which is also keyed on the edge.
     *
     * Returns an empty array when the edge model is not wired or when the
     * role has no policies attached.
     *
     * @param string|null $roleKey The role ArangoDB `_key`.
     *
     * @return string[] Distinct policy `_key`s, deduplicated.
     *
     * @throws RuntimeException When the edges of the role cannot be read : the sync stops before `rbac` is written.
     */
    protected function resolveRolePolicyKeys( ?string $roleKey ) :array
    {
        if( !$this->roleHasPolicies || !$roleKey )
        {
            return [] ;
        }

        try
        {
            $edges = $this->roleHasPolicies->list
            ([
                Arango::CONDITIONS => [ 'doc._from == @roleId' ] ,
                Arango::BINDS      => [ 'roleId' => 'roles/' . $roleKey ] ,
                Arango::LIMIT      => 0 ,
            ]) ;
        }
        catch( Throwable $exception )
        {
            throw new RuntimeException( "The policies of the role $roleKey could not be read: " . $exception->getMessage() , 0 , $exception ) ;
        }

        return edgeEndKeys( $edges , Schema::_TO ) ;
    }

    /**
     * Lists every policy `_key` currently attached to the given service
     * via the `service_has_policies` edge collection.
     *
     * Reads the edges directly for the same reason
     * {@see self::resolveRolePolicyKeys()} does : projection-based
     * traversal can be silently truncated in CLI context, and going
     * edge-direct keeps the rebuild consistent with the runtime
     * listener {@see \oihana\arango\auth\traits\CasbinPolicySyncServiceTrait::addServicePolicyPolicies()}.
     *
     * @param string|null $serviceKey The service ArangoDB `_key`.
     *
     * @return string[] Distinct policy `_key`s, deduplicated.
     *
     * @throws RuntimeException When the edges of the service cannot be read : the sync stops before `rbac` is written.
     */
    protected function resolveServicePolicyKeys( ?string $serviceKey ) :array
    {
        if( !$this->serviceHasPolicies || !$serviceKey )
        {
            return [] ;
        }

        try
        {
            $edges = $this->serviceHasPolicies->list
            ([
                Arango::CONDITIONS => [ 'doc._from == @serviceId' ] ,
                Arango::BINDS      => [ 'serviceId' => 'services/' . $serviceKey ] ,
                Arango::LIMIT      => 0 ,
            ]) ;
        }
        catch( Throwable $exception )
        {
            throw new RuntimeException( "The policies of the service $serviceKey could not be read: " . $exception->getMessage() , 0 , $exception ) ;
        }

        return edgeEndKeys( $edges , Schema::_TO ) ;
    }

    /**
     * Replaces the rows of `rbac` with the given policies, in a single
     * streaming transaction : a truncate, then one AQL query that inserts
     * every row.
     *
     * The API builds its Casbin enforcer on every request and loads the
     * whole collection : until the commit it keeps reading the previous
     * rows, never an empty or half-written collection. A failure aborts
     * the transaction and the previous rows stay.
     *
     * The collection is held exclusively : a rule the API writes during
     * the sync waits for the commit instead of racing the truncate.
     *
     * @param array<int, array<string, mixed>> $policies The Casbin rows to write.
     *
     * @return void
     *
     * @throws BindException    When a bind variable cannot be registered.
     * @throws RuntimeException When the rbac model is not set, or when the collection is not truncated.
     * @throws Throwable        Whatever the transaction throws, once it has been aborted.
     */
    protected function writePolicies( array $policies ) :void
    {
        $rbac = $this->rbacModel ;

        if( $rbac === null || !is_string( $rbac->collection ) )
        {
            throw new RuntimeException( 'The rbac model is not set.' ) ;
        }

        // 🚨 One query for every rule : inside a streaming transaction each query costs
        // several times its price outside, and one insert per rule held `rbac` for seconds.
        $binds = [] ;
        $query = compile
        ([
            aqlFor              ([ AQL::IN     => $rbac->bind( $policies , $binds ) ]) ,
            aqlInsertExpression ([ AQL::INSERT => AQL::DOC ]) ,
            compile             ([ Operator::INTO , $rbac->bindCollection( $binds ) ]) ,
        ]) ;

        $rbac->getDatabase()->database()->withTransaction
        (
            callback  : function() use ( $rbac , $query , $binds ) :void
            {
                // 🚨 truncate() answers false instead of throwing when the call fails :
                // inserting on top of the previous rows would write every rule twice.
                if( !$rbac->truncate() )
                {
                    throw new RuntimeException( 'The rbac collection could not be truncated.' ) ;
                }

                $rbac->prepareAndExecute( $query , $binds ) ;
            } ,
            exclusive : [ $rbac->collection ] ,
        ) ;
    }
}
