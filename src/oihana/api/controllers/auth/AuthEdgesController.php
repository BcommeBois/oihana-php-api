<?php

namespace oihana\api\controllers\auth;

use Casbin\Exceptions\CasbinException;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Exception;
use InvalidArgumentException;
use oihana\exceptions\ValidationException;
use oihana\reflect\exceptions\ConstantException;
use ReflectionException;
use Throwable;

use oihana\auth\casbin\traits\EnforcerTrait;
use oihana\api\auth\ServiceAlerter;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\LevelHierarchyGuardTrait;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\api\enums\RoleName;
use oihana\api\http\Refusal;
use oihana\enums\http\RequestAttribute;
use oihana\arango\controllers\EdgesController;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\enums\Char;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use org\schema\constants\Schema;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\exceptions\BindException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use xyz\oihana\schema\constants\Oihana;

use function oihana\auth\helpers\casbinSafeSubject;
use function oihana\core\container\resolveDependency;

/**
 * Edge controller with authentication and authorization validation.
 *
 * Extends the generic EdgesController to add security checks before
 * creating or removing edges. Supports three validation modes:
 *
 * - `'permission'`: validates that the current user possesses the permission
 *   being assigned (via Casbin getImplicitPermissionsForUser).
 * - `'policy'`: validates that the current user possesses every permission
 *   contained in the policy being assigned (traverses POLICY_HAS_PERMISSIONS).
 * - `'role_level'`: validates that the target role's level is less than or
 *   equal to the current user's maximum role level, and that the account the
 *   role is given to, or taken from, is below the current user — unless it is
 *   their own.
 *
 * The level of who the edge starts from is compared too, once {@see self::SOURCE} says what it is : an account, a service —
 * its owner is compared — or a role. What a caller cannot change, they cannot give rights to, nor take rights from.
 *
 * The `'policy'` mode prevents privilege escalation through indirect channels:
 * a user with permission to manage roles or policies must still own every
 * underlying permission being granted.
 *
 * Two hard rules protect the `superadmin` role, whatever the permissions of the caller : in the `'role_level'` mode,
 * the role is never removed from a user ; with {@see self::PROTECT_SUPERADMIN_ROLE}, no edge leaves that role through
 * the API — its permissions stay. Both answer `403` with the reason {@see ApiReason::SUPERADMIN_IMMUTABLE_VIA_API}.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class AuthEdgesController extends EdgesController
{
    use CurrentUserTrait         ,
        EnforcerTrait            ,
        LevelHierarchyGuardTrait ;

    /**
     * Creates a new AuthEdgesController instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports parent keys plus:
     *                             - {@see self::ENFORCER}: Casbin Enforcer service ID or instance
     *                             - {@see self::USERS_MODEL}: Documents model for user resolution
     *                             - {@see self::DOMAIN}: API domain for Casbin queries
     *                             - {@see self::VALIDATION_MODE}: 'permission', 'policy' or 'role_level'
     *                             - {@see self::POLICY_PERMISSIONS_EDGES}: POLICY_HAS_PERMISSIONS Edges service (required for MODE_POLICY)
     *                             - {@see self::PROTECT_SUPERADMIN_ROLE}: `true` to refuse the removal of an edge whose source is the `superadmin` role
     *                             - {@see self::SOURCE}: what the edge starts from, whose level is compared : 'account', 'role' or 'service'
     *                             - {@see self::SERVICE_ALERTER}: what tells the team that a service received a right (optional)
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If the source is unknown, or if its level could not be compared without a model.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->domain         = $init[ self::DOMAIN          ] ?? '' ;
        $this->validationMode = $init[ self::VALIDATION_MODE ] ?? self::MODE_PERMISSION ;

        $this->protectSuperadminRole = ( $init[ self::PROTECT_SUPERADMIN_ROLE ] ?? false ) === true ;

        $this->initializeEnforcer   ( $init , $container )
             ->initializeUsersModel ( $init , $container ) ;

        $this->policyPermissionsEdges = resolveDependency( $init[ self::POLICY_PERMISSIONS_EDGES ] ?? null , $container ) ;

        $this->serviceAlerter = resolveDependency( $init[ self::SERVICE_ALERTER ] ?? null , $container ) ;

        $this->source = $this->sourceOf( $init[ self::SOURCE ] ?? null ) ;
    }

    /**
     * Initialization key for the API domain identifier.
     */
    public const string DOMAIN = 'domain' ;

    /**
     * Initialization key for the validation mode.
     */
    public const string VALIDATION_MODE = 'validationMode' ;

    /**
     * Initialization key for the POLICY_HAS_PERMISSIONS Edges dependency.
     *
     * Required for MODE_POLICY to traverse a policy's permissions.
     */
    public const string POLICY_PERMISSIONS_EDGES = 'policyPermissionsEdges' ;

    /**
     * Initialization key : `true` refuses, through the API, the removal of an edge whose **source** is the `superadmin`
     * role — the permissions of that role. `false` by default : the same class serves the edges of the policies, the
     * users and the services, whose source is not a role. Only the definition of the edges role → permission sets it.
     */
    public const string PROTECT_SUPERADMIN_ROLE = 'protectSuperadminRole' ;

    /**
     * Validation mode: check that the user possesses the permission being assigned.
     */
    public const string MODE_PERMISSION = 'permission' ;

    /**
     * Validation mode: check that the user possesses every permission contained in the policy being assigned.
     */
    public const string MODE_POLICY = 'policy' ;

    /**
     * Validation mode: check that the role level is within the user's range, and that the account is below the user.
     */
    public const string MODE_ROLE_LEVEL = 'role_level' ;

    /**
     * Initialization key for the {@see ServiceAlerter}, which tells the team that a service received a permission or a policy.
     * It serves with {@see self::SOURCE_SERVICE} only. Without it, nobody is told.
     */
    public const string SERVICE_ALERTER = 'serviceAlerter' ;

    /**
     * Initialization key : what the edge starts from, whose level is compared before the edge is written or removed. One of
     * {@see self::SOURCE_ACCOUNT}, {@see self::SOURCE_ROLE} and {@see self::SOURCE_SERVICE}.
     *
     * Without it, nothing is compared — a policy belongs to nobody —, except in the mode `role_level`, whose source is an account.
     */
    public const string SOURCE = 'source' ;

    /**
     * The edge starts from an account : it must be below the caller, unless it is their own.
     */
    public const string SOURCE_ACCOUNT = 'account' ;

    /**
     * The edge starts from a role : its level must not be above that of the caller.
     */
    public const string SOURCE_ROLE = 'role' ;

    /**
     * The edge starts from a service : its owner must be below the caller, unless it is the caller.
     */
    public const string SOURCE_SERVICE = 'service' ;

    /**
     * The API domain identifier for Casbin queries.
     */
    protected string $domain = '' ;

    /**
     * The POLICY_HAS_PERMISSIONS Edges model for traversing a policy's permissions.
     */
    protected ?Edges $policyPermissionsEdges = null ;

    /**
     * Whether the removal of an edge whose source is the `superadmin` role is refused ({@see self::PROTECT_SUPERADMIN_ROLE}).
     */
    protected bool $protectSuperadminRole = false ;

    /**
     * What tells the team that a service received a right, if anything does.
     */
    protected ?ServiceAlerter $serviceAlerter = null ;

    /**
     * What the edge starts from, whose level is compared ({@see self::SOURCE}), or null when nothing is.
     */
    protected ?string $source = null ;

    /**
     * The validation mode ('permission', 'policy' or 'role_level').
     */
    protected string $validationMode = self::MODE_PERMISSION ;

    /**
     * Removes an edge with authorization validation.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders.
     * @param array $init Optional settings.
     *
     * @return mixed 403 if validation fails, otherwise the parent result.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     */
    public function delete
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        try
        {
            $sourceKey = $args[ Arango::ID      ] ?? null ;
            $targetKey = $args[ self::TARGET_ID ] ?? null ;

            // The permissions of the `superadmin` role are not taken away through the API : Casbin grants that
            // role nothing by itself, and a permission removed could not always be given back — giving one asks
            // to hold it. The console only (`auth:import`, a catalogue's `grant`) puts them back.
            if
            (
                   $this->protectSuperadminRole
                && is_string( $sourceKey )
                && $sourceKey !== ''
                && $this->isSuperadminRoleKey( $sourceKey , $this->from )
            )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : 'The permissions of the superadmin role cannot be removed via the API.' ,
                    options  : [ Output::REASON => ApiReason::SUPERADMIN_IMMUTABLE_VIA_API ]
                ) ;
            }

            // Superadmin immutability guard (mode `role_level` only):
            // refuse to remove the `superadmin` role from any user via
            // the public API. Detaching the role from the last
            // superadmin would lock the system out, and detaching it
            // from any superadmin is itself reserved for the dedicated
            // CLI command `bun auth:superadmin:delete`. Hard rule, not
            // gated by permissions.
            if
            (
                   $this->validationMode === self::MODE_ROLE_LEVEL
                && is_string( $targetKey )
                && $targetKey !== ''
                && $this->isSuperadminRoleKey( $targetKey , $this->to )
            )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : 'The superadmin role cannot be removed via the API. Use the superadmin delete console command.' ,
                    options  : [ Output::REASON => ApiReason::SUPERADMIN_IMMUTABLE_VIA_API ]
                ) ;
            }

            $refusal = $this->validateAssignment( $request , $targetKey ) ;

            if( $refusal !== null )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : $refusal->details ,
                    options  : $refusal->options()
                ) ;
            }

            return $this->refuseSourceOutOfReach( $request , $response , $args )
                ?? parent::delete( $request , $response , $args , $init ) ;
        }
        catch( Exception $e )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::INTERNAL_SERVER_ERROR ,
                details  : $e->getMessage()
            ) ;
        }
    }

    /**
     * Returns `true` when the given role `_key`, read in the given model,
     * resolves to the bootstrap `superadmin` role. Used by the immutability
     * guards : on `DELETE /users/{id}/roles/{targetId}` (the role is the
     * target, read in `to`) to refuse any role-removal that would detach
     * `superadmin` from a user, and on `DELETE /roles/{id}/permissions/{targetId}`
     * (the role is the source, read in `from`) to keep its permissions. The
     * role is seeded as `protected: true` so its name is immutable, which
     * makes it a stable anchor.
     *
     * Returns `false` when the model is missing, when the role
     * does not exist (the parent's `exist` check will surface the 404
     * in that case) or when its name is not `superadmin`.
     *
     * 🚨 A read that fails is not a role that is not `superadmin` : it
     * travels, and the removal it guards answers an error instead of
     * going on.
     *
     * @param string         $roleKey The role `_key` carried by the route.
     * @param Documents|null $roles   The model the role is read in.
     *
     * @return bool
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     */
    private function isSuperadminRoleKey( string $roleKey , ?Documents $roles ) :bool
    {
        if( !$roles )
        {
            return false ;
        }

        $role = $roles->get([ Arango::VALUE => $roleKey ]) ;

        if
        (
               !is_object( $role )
            || !isset( $role->{Schema::NAME} )
            || !is_string( $role->{Schema::NAME} )
        )
        {
            return false ;
        }

        return $role->{Schema::NAME} === RoleName::SUPERADMIN ;
    }

    /**
     * Creates an edge with authorization validation.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders.
     * @param array $init Optional settings.
     *
     * @return mixed 403 if validation fails, otherwise the parent result.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     *
     * @throws Throwable
     */
    public function post
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        try
        {
            $targetKey = $args[ self::TARGET_ID ] ?? null ;

            $refusal = $this->validateAssignment( $request , $targetKey ) ;

            if( $refusal !== null )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : $refusal->details ,
                    options  : $refusal->options()
                ) ;
            }

            $outOfReach = $this->refuseSourceOutOfReach( $request , $response , $args ) ;

            if( $outOfReach !== null )
            {
                return $outOfReach ;
            }

            $result = parent::post( $request , $response , $args , $init ) ;

            $this->alertServiceRight( $args , $result ) ;

            return $result ;
        }
        catch( Exception $e )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::INTERNAL_SERVER_ERROR ,
                details  : $e->getMessage()
            ) ;
        }
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Tells the team that a service just received a permission or a policy.
     *
     * @param array<array-key, mixed> $args   Route placeholders.
     * @param mixed                   $result What the creation of the edge answers.
     *
     * @return void
     */
    private function alertServiceRight( array $args , mixed $result ) :void
    {
        $serviceKey = $args[ Arango::ID      ] ?? null ;
        $targetKey  = $args[ self::TARGET_ID ] ?? null ;

        if
        (
               $this->source !== self::SOURCE_SERVICE
            || !is_string( $serviceKey )
            || !is_string( $targetKey )
            || !$result instanceof Response
            || $result->getStatusCode() >= HttpStatusCode::BAD_REQUEST
        )
        {
            return ;
        }

        if( $this->validationMode === self::MODE_POLICY )
        {
            $this->serviceAlerter?->onPolicyGiven( $serviceKey , $targetKey ) ;
        }
        else
        {
            $this->serviceAlerter?->onPermissionGiven( $serviceKey , $targetKey ) ;
        }
    }

    /**
     * The 403 answered when the level of a role is above that of the caller.
     *
     * A role of the same level stays within reach, as it is to change the role itself. A role that does not exist is left to the parent.
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param string        $roleKey  The key of the role.
     *
     * @return Response|null The refusal, or null when the role is within reach.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function refuseRoleOutOfReach( ?Request $request , ?Response $response , string $roleKey ) :?Response
    {
        $role = $this->from?->get([ Arango::VALUE => $roleKey ]) ;

        if( !is_object( $role ) )
        {
            return null ;
        }

        $refusal = $this->roleLevelRefusal( $request , $role , 'change what is given to the' ) ;

        return $refusal === null ? null : $this->fail
        (
            request  : $request ,
            response : $response ,
            code     : HttpStatusCode::FORBIDDEN ,
            details  : $refusal->details ,
            options  : $refusal->options()
        ) ;
    }

    /**
     * The 403 answered when the owner of a service is not below the caller.
     *
     * The callers still change their own services. A service that does not exist is left to the parent ; one without an owner,
     * or whose owner is gone, is not judged.
     *
     * @param Request|null  $request    The PSR-7 request object.
     * @param Response|null $response   The PSR-7 response object.
     * @param string        $serviceKey The key of the service.
     *
     * @return Response|null The refusal, or null when the owner is within reach.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function refuseServiceOutOfReach( ?Request $request , ?Response $response , string $serviceKey ) :?Response
    {
        $service = $this->from?->get([ Arango::VALUE => $serviceKey ]) ;
        $owner   = is_object( $service ) ? ( $service->{ Schema::OWNER } ?? null ) : null ;

        return is_string( $owner ) && $owner !== '' ? $this->ensureAccountHierarchy( $request , $response , $owner ) : null ;
    }

    /**
     * The 403 answered when what the edge starts from is out of reach of the caller ({@see self::SOURCE}).
     *
     * @param Request|null            $request  The PSR-7 request object.
     * @param Response|null           $response The PSR-7 response object.
     * @param array<array-key, mixed> $args     Route placeholders.
     *
     * @return Response|null The refusal, or null when nothing is compared, or when the source is within reach.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function refuseSourceOutOfReach( ?Request $request , ?Response $response , array $args ) :?Response
    {
        $sourceKey = $args[ Arango::ID ] ?? null ;

        if( !is_string( $sourceKey ) || $sourceKey === '' )
        {
            return null ;
        }

        return match( $this->source )
        {
            self::SOURCE_ACCOUNT => $this->ensureAccountHierarchy ( $request , $response , $sourceKey ) ,
            self::SOURCE_ROLE    => $this->refuseRoleOutOfReach   ( $request , $response , $sourceKey ) ,
            self::SOURCE_SERVICE => $this->refuseServiceOutOfReach( $request , $response , $sourceKey ) ,
            default              => null ,
        } ;
    }

    /**
     * Why a role is out of reach : its level is above that of the caller.
     *
     * @param Request|null $request The current request.
     * @param object       $role    The role.
     * @param string       $action  What the caller asked to do, for the sentence.
     *
     * @return Refusal|null Null when the level is within reach.
     */
    private function roleLevelRefusal( ?Request $request , object $role , string $action ) :?Refusal
    {
        $maxLevel  = $this->getCurrentUserMaxLevel( $request ) ;
        $roleLevel = (int) ( $role->level ?? 0 ) ;

        if( $roleLevel <= $maxLevel )
        {
            return null ;
        }

        $name = $this->readField( $role , Schema::NAME ) ;

        return new Refusal
        (
            ApiReason::ROLE_LEVEL_TOO_HIGH ,
            "Cannot $action role \"$name\" (level $roleLevel exceeds your maximum $maxLevel)" ,
            [
                ApiRefusalField::ACTOR_LEVEL => $maxLevel ,
                ApiRefusalField::ROLE        => $name ,
                ApiRefusalField::ROLE_LEVEL  => $roleLevel ,
            ]
        ) ;
    }

    /**
     * Reads what the edge starts from, and refuses a definition that would compare nothing without a word.
     *
     * @param mixed $source The option {@see self::SOURCE}, or null.
     *
     * @return string|null
     *
     * @throws InvalidArgumentException If the source is unknown, or if its level could not be compared without a model.
     */
    private function sourceOf( mixed $source ) :?string
    {
        if( $source === null )
        {
            return $this->validationMode === self::MODE_ROLE_LEVEL ? self::SOURCE_ACCOUNT : null ;
        }

        if( !in_array( $source , [ self::SOURCE_ACCOUNT , self::SOURCE_ROLE , self::SOURCE_SERVICE ] , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s does not know this source : "account", "role" and "service" are the ones it compares.' , static::class ) ) ;
        }

        if( $this->usersModel === null || ( $source !== self::SOURCE_ACCOUNT && $this->from === null ) )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s compares the level of the %s an edge starts from : it needs the model of the users, and the one of the source.' , static::class , $source ) ) ;
        }

        return $source ;
    }

    /**
     * Validate that the current user is authorized to assign or remove the target.
     *
     * @param Request|null $request The current request (for user resolution).
     * @param string|null $targetKey The target vertex _key to validate.
     *
     * @return Refusal|null Why the link is refused, null otherwise.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function validateAssignment( ?Request $request , ?string $targetKey ) :?Refusal
    {
        if( empty( $targetKey ) )
        {
            return null ;
        }

        if( $this->validationMode === self::MODE_PERMISSION )
        {
            return $this->validatePermissionAssignment( $request , $targetKey ) ;
        }

        if( $this->validationMode === self::MODE_POLICY )
        {
            return $this->validateScopeAssignment( $request , $targetKey ) ;
        }

        if( $this->validationMode === self::MODE_ROLE_LEVEL )
        {
            return $this->validateRoleLevelAssignment( $request , $targetKey ) ;
        }

        return null ;
    }

    /**
     * Validate that the current user possesses the permission being assigned.
     *
     * Checks that the permission's {object, action} pair exists in the user's
     * implicit Casbin permissions.
     *
     * @param Request|null $request The current request.
     * @param string $permissionKey The permission _key to validate.
     *
     * @return Refusal|null Why the link is refused when the user lacks the permission, null otherwise.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function validatePermissionAssignment( ?Request $request , string $permissionKey ) :?Refusal
    {
        if( !$this->enforcer || !$this->to )
        {
            return null ;
        }

        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        if( !$userId )
        {
            return new Refusal( ApiReason::PERMISSION_DENIED , 'Authentication required' ) ;
        }

        // Fetch the target permission
        $permission = $this->to->get([ Arango::VALUE => $permissionKey ]) ;

        if( !$permission )
        {
            return null ; // Will be caught by parent's exist check
        }

        $targetObject = $permission->object ?? '' ;
        $targetAction = $permission->action ?? '' ;

        // Get the current user's implicit permissions
        $userPermissions = $this->enforcer->getImplicitPermissionsForUser( casbinSafeSubject( (string) $userId ) , $this->domain ) ;

        // Check if the user possesses this permission (match on object + action)
        foreach( $userPermissions as $p )
        {
            $object = $p[2] ?? '' ;
            $action = $p[3] ?? '' ;

            if( $object === $targetObject && $action === $targetAction )
            {
                return null ; // User possesses this permission
            }
        }

        return new Refusal
        (
            ApiReason::PERMISSION_NOT_HELD ,
            "Cannot assign permission \"$permissionKey\" — you do not possess it" ,
            [ ApiRefusalField::PERMISSION => $this->readField( $permission , Oihana::SUBJECT ) ?: $permissionKey ]
        ) ;
    }

    /**
     * Validate that the current user possesses every permission contained in a policy.
     *
     * Traverses `POLICY_HAS_PERMISSIONS` outbound from the target policy and ensures
     * that each permission's {object, action} pair is present in the caller's
     * implicit Casbin permissions. A policy assignment that would grant a capability
     * the caller does not already hold is refused.
     *
     * @param Request|null $request The current request.
     * @param string $policyKey The policy _key to validate.
     *
     * @return Refusal|null Why the link is refused when the user lacks a permission of the policy, null otherwise.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws CasbinException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function validateScopeAssignment( ?Request $request , string $policyKey ) :?Refusal
    {
        if( !$this->enforcer || !$this->policyPermissionsEdges )
        {
            return null ;
        }

        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        if( !$userId )
        {
            return new Refusal( ApiReason::PERMISSION_DENIED , 'Authentication required' ) ;
        }

        $userPermissions = $this->enforcer->getImplicitPermissionsForUser( casbinSafeSubject( (string) $userId ) , $this->domain ) ;

        $missing = $this->findMissingScopePermission( $policyKey , $userPermissions ) ;

        if( $missing !== null )
        {
            $permissionKey = $this->readField( $missing , Schema::_KEY )
                          ?: $this->readField( $missing , Oihana::OBJECT ) . Char::COLON . $this->readField( $missing , Oihana::ACTION ) ;

            return new Refusal
            (
                ApiReason::PERMISSION_NOT_HELD ,
                "Cannot assign policy \"$policyKey\" — you do not possess the contained permission \"$permissionKey\"" ,
                [
                    ApiRefusalField::PERMISSION => $this->readField( $missing , Oihana::SUBJECT ) ?: $permissionKey ,
                    ApiRefusalField::POLICY     => $policyKey ,
                ]
            ) ;
        }

        return null ;
    }

    /**
     * Find a permission contained in the given policy that the user does not possess.
     *
     * @param string $policyKey The policy _key whose permissions are traversed.
     * @param array $userPermissions The caller's implicit Casbin permissions.
     *
     * @return object|array<mixed>|null The missing permission, or null if the user owns all of them.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ConstantException
     */
    private function findMissingScopePermission( string $policyKey , array $userPermissions ) :object|array|null
    {
        $permissions = $this->policyPermissionsEdges->getOutboundVertices( $policyKey , [ AQL::RAW => true ] ) ;

        if( !is_array( $permissions ) )
        {
            return null ;
        }

        foreach( $permissions as $permission )
        {
            if( !is_array( $permission ) && !is_object( $permission ) )
            {
                continue ;
            }

            $object = $this->readField( $permission , Oihana::OBJECT ) ;
            $action = $this->readField( $permission , Oihana::ACTION ) ;

            if( $object === '' || $action === '' )
            {
                continue ;
            }

            if( !$this->userHasPermission( $userPermissions , $object , $action ) )
            {
                return $permission ;
            }
        }

        return null ;
    }

    /**
     * Read a field from a document that can be either an object or an associative array.
     */
    private function readField( object|array|null $document , string $field ) :string
    {
        if( is_object( $document ) )
        {
            return (string) ( $document->{$field} ?? '' ) ;
        }

        if( is_array( $document ) )
        {
            return (string) ( $document[ $field ] ?? '' ) ;
        }

        return '' ;
    }

    /**
     * Check whether the caller's Casbin permissions contain a matching {object, action} pair.
     */
    private function userHasPermission( array $userPermissions , string $object , string $action ) :bool
    {
        return array_any( $userPermissions , fn( $p ) => ( $p[2] ?? '' ) === $object && ( $p[3] ?? '' ) === $action ) ;

    }

    /**
     * Validate that the target role's level is within the current user's range.
     *
     * @param Request|null $request The current request.
     * @param string $roleKey The role _key to validate.
     *
     * @return Refusal|null Why the link is refused when the role level exceeds the user's, null otherwise.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function validateRoleLevelAssignment( ?Request $request , string $roleKey ) :?Refusal
    {
        if( !$this->to )
        {
            return null ;
        }

        $role = $this->to->get([ Arango::VALUE => $roleKey ]) ;

        if( !$role )
        {
            return null ; // Will be caught by parent's exist check
        }

        return $this->roleLevelRefusal( $request , $role , 'assign' ) ;
    }
}
