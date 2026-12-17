<?php

namespace oihana\api\controllers\auth;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use Exception;
use ReflectionException;
use Throwable;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\CasbinSyncTrait;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\JsonCreationTrait;
use oihana\api\controllers\traits\DeletedIdsTrait;
use oihana\api\enums\RoleName;
use oihana\arango\auth\traits\edges\RoleHasPermissionsTrait;

use oihana\arango\controllers\DocumentsController;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;

use oihana\auth\enums\RoleLevel;

use oihana\controllers\enums\Skin;

use oihana\enums\http\HttpStatusCode;

use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;
use oihana\exceptions\UnsupportedOperationException;

use org\schema\constants\Schema;

use xyz\oihana\schema\constants\Oihana;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Controller for managing roles with protection and level enforcement.
 *
 * Extends the generic DocumentsController to add business rules:
 * - Roles marked as `protected: true` cannot be deleted
 * - Roles marked as `system: true` cannot be deleted or renamed
 * - A user cannot create, modify, or delete a role with a level higher than their own
 * - A user cannot set a role level higher than their own
 * - New roles inherit the default role's permissions (guest)
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class RolesController extends DocumentsController
{
    /**
     * Creates a new RolesController instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports:
     *                             - {@see self::CASBIN_SYNC}
     *                             - {@see self::USERS_MODEL}
     *                             - {@see self::ROLE_HAS_PERMISSIONS}
     *                             - {@see self::DEFAULT_ROLE}
     *                             - {@see self::MAX_LEVEL} (highest allowed role level — defaults to {@see RoleLevel::MAX_DEFAULT})
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeCasbinSync         ( $init , $container ) ;
        $this->initializeRoleHasPermissions ( $init , $container ) ;
        $this->initializeUsersModel         ( $init , $container ) ;

        $this->defaultRole = $init[ self::DEFAULT_ROLE ] ?? RoleName::GUEST ;
        $this->maxLevel    = (int) ( $init[ self::MAX_LEVEL ] ?? RoleLevel::MAX_DEFAULT ) ;
    }

    use CasbinSyncTrait         ,
        CurrentUserTrait        ,
        DeletedIdsTrait         ,
        JsonCreationTrait       ,
        RoleHasPermissionsTrait ;

    /**
     * Initialization key for the default role name (permissions template).
     */
    public const string DEFAULT_ROLE = 'defaultRole' ;

    /**
     * Prefix applied to every new role identifier (Casbin subject).
     *
     * The identifier is the Arango `_key` with this prefix prepended. The
     * prefix defeats PHP's automatic coercion of purely numeric strings to
     * int when they are used as associative-array keys: Casbin's in-memory
     * role manager stores subjects as map keys, and without the prefix
     * `"73478334"` becomes `73478334` and downstream `getRoles()` calls
     * fail their strict `string` type check.
     */
    public const string IDENTIFIER_PREFIX = 'role_' ;

    /**
     * Initialization key for the highest allowed role level. Defaults to
     * {@see RoleLevel::MAX_DEFAULT}. This value doubles as the *reserved* top
     * tier: only a user whose own maxLevel reaches it can create or assign a
     * role at this level — a single-tier reservation that keeps `superadmin`
     * (or whatever sits at the top) immune to peer cloning.
     */
    public const string MAX_LEVEL = 'maxLevel' ;

    /**
     * The highest allowed role level (also the reserved top tier).
     */
    protected int $maxLevel = RoleLevel::MAX_DEFAULT ;

    /**
     * The name of the default role whose permissions are copied to new roles.
     */
    protected string $defaultRole = RoleName::GUEST ;

    /**
     * Deletes one or more roles with protection and level enforcement.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders (expects 'id' key).
     * @param array $init Optional settings for the model layer.
     *
     * @return mixed A 403 response if any role is restricted, otherwise the parent result.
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
            $maxLevel = $this->getCurrentUserMaxLevel( $request ) ;
            $error    = $this->checkProtection( $request , $args , $maxLevel ) ;

            if( $error !== null )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : $error
                ) ;
            }

            return parent::delete( $request , $response , $args , $init ) ;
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
     * Updates a role with protection and level enforcement.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders (expects 'id' key).
     * @param array $init Optional settings for the model layer.
     *
     * @return mixed A 403 response if restricted, otherwise the parent result.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function patch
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
            $id = $args[ Arango::ID ] ?? null ;

            if( $id )
            {
                $role     = $this->model->get([ Arango::VALUE => $id ]) ;
                $maxLevel = $this->getCurrentUserMaxLevel( $request ) ;

                if( $role )
                {
                    // Cannot modify a role with a higher level than your own
                    $roleLevel = (int) ( $role->level ?? 0 ) ;

                    if( $roleLevel > $maxLevel )
                    {
                        return $this->fail
                        (
                            request  : $request ,
                            response : $response ,
                            code     : HttpStatusCode::FORBIDDEN ,
                            details  : "Cannot modify the role \"$role->name\" (level $roleLevel exceeds your maximum $maxLevel)"
                        ) ;
                    }

                    $body = $request?->getParsedBody() ;

                    // Canonicalise the role name in the body before any
                    // downstream check (system rename, uniqueness lookup,
                    // payload validation). Single transformation point —
                    // see post() for the same reasoning.
                    if( is_array( $body ) && array_key_exists( Schema::NAME , $body ) && is_string( $body[ Schema::NAME ] ) )
                    {
                        $body[ Schema::NAME ] = mb_strtolower( trim( $body[ Schema::NAME ] ) ) ;
                        $request              = $request->withParsedBody( $body ) ;
                    }

                    if( is_array( $body ) )
                    {
                        // Cannot rename a system role
                        if( ( $role->system ?? false ) && array_key_exists( Schema::NAME , $body ) )
                        {
                            return $this->fail
                            (
                                request  : $request ,
                                response : $response ,
                                code     : HttpStatusCode::FORBIDDEN ,
                                details  : "Cannot rename the system role \"$role->name\""
                            ) ;
                        }

                        $isProtected = (bool) ( $role->protected ?? false ) ;

                        // Protected roles freeze `level` against HTTP edits.
                        // Cosmetic fields (color, description) remain mutable.
                        if( $isProtected && array_key_exists( Oihana::LEVEL , $body ) )
                        {
                            return $this->fail
                            (
                                request  : $request ,
                                response : $response ,
                                code     : HttpStatusCode::FORBIDDEN ,
                                details  : "Cannot change the level of the protected role \"$role->name\""
                            ) ;
                        }

                        // Protected roles also freeze the `default` flag —
                        // re-targeting which role acts as default is a CLI-only
                        // operation (`auth:roles:set-default`).
                        if( $isProtected && array_key_exists( Oihana::DEFAULT , $body ) )
                        {
                            return $this->fail
                            (
                                request  : $request ,
                                response : $response ,
                                code     : HttpStatusCode::FORBIDDEN ,
                                details  : "Cannot change the default flag of the protected role \"$role->name\""
                            ) ;
                        }

                        // Reserved top tier — same rule as POST. Must run BEFORE
                        // the generic `level > maxLevel` guard below, otherwise
                        // the latter intercepts every case where the new level
                        // equals maxLevel and the reservation never fires.
                        if( array_key_exists( Oihana::LEVEL , $body ) && (int) $body[ Oihana::LEVEL ] === $this->maxLevel && $maxLevel < $this->maxLevel )
                        {
                            return $this->fail
                            (
                                request  : $request ,
                                response : $response ,
                                code     : HttpStatusCode::FORBIDDEN ,
                                details  : "Cannot promote a role to the reserved top level " . $body[ Oihana::LEVEL ]
                            ) ;
                        }

                        // Cannot set a level higher than your own
                        if( array_key_exists( Oihana::LEVEL , $body ) && (int) $body[ Oihana::LEVEL ] > $maxLevel )
                        {
                            return $this->fail
                            (
                                request  : $request ,
                                response : $response ,
                                code     : HttpStatusCode::FORBIDDEN ,
                                details  : "Cannot set level " . $body[ Oihana::LEVEL ] . " (your maximum is $maxLevel)"
                            ) ;
                        }

                        // Silently strip the three CLI-only flags. The seed
                        // TOML and dedicated `auth:roles:set-*` commands are
                        // the sole legitimate ways to flip them — any HTTP
                        // attempt is a no-op so a sneaky `{"system": true}` in
                        // the body never escalates a regular role.
                        $sanitized = $body ;
                        unset
                        (
                            $sanitized[ Oihana::SYSTEM    ] ,
                            $sanitized[ Oihana::PROTECTED ] ,
                            $sanitized[ Oihana::DEFAULT   ]
                        ) ;

                        if( $sanitized !== $body )
                        {
                            $request = $request->withParsedBody( $sanitized ) ;
                            $body    = $sanitized ;
                        }

                        // Uniqueness check on the canonical name. Excludes
                        // the current role from the lookup so a no-op rename
                        // (PATCH with the role's existing name) does not
                        // collide with itself.
                        if( array_key_exists( Schema::NAME , $body ) && is_string( $body[ Schema::NAME ] ) )
                        {
                            $candidateName = $body[ Schema::NAME ] ;
                            $conflict      = $this->assertUniqueName( $candidateName , $role->_key ?? null ) ;

                            if( $conflict !== null )
                            {
                                return $this->fail
                                (
                                    request  : $request ,
                                    response : $response ,
                                    code     : HttpStatusCode::CONFLICT ,
                                    details  : $conflict
                                ) ;
                            }
                        }
                    }
                }
            }

            // No Casbin rewrite is necessary on rename: both role-level
            // policies and user→role groupings are keyed on the stable
            // role `identifier` (= "role_" + Arango `_key`), not on the
            // mutable `name`.
            return parent::patch( $request , $response , $args , $init ) ;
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
     * Creates a new role with level enforcement and default-permission inheritance.
     *
     * After successful creation in ArangoDB:
     * 1. The stable `identifier` ("role_" + Arango `_key`) is pinned on the vertex
     * 2. The default role's permissions (guest) are copied to the new role
     *
     * Both steps read the new `_key` back from the JSON response : a request
     * asking for CBOR is refused with a 406 before anything is written.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders.
     * @param array $init Optional settings for the model layer.
     *
     * @return mixed A 403 response if level is too high, otherwise the parent result.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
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
            $cborFailure = $this->failWhenCborIsRequested( $request , $response ) ;

            if( $cborFailure !== null )
            {
                return $cborFailure ;
            }

            $body     = $request?->getParsedBody() ;
            $level    = (int) ( $body[ Oihana::LEVEL ] ?? 0 ) ;
            $maxLevel = $this->getCurrentUserMaxLevel( $request ) ;

            // Canonicalise the role name: trim + lowercase. This single
            // transformation point ensures the value used for the uniqueness
            // lookup below matches the value finally written to Arango. The
            // RoleNameRule then validates the regex on the already-canonical
            // value (no double transformation).
            if( is_array( $body ) && array_key_exists( Schema::NAME , $body ) && is_string( $body[ Schema::NAME ] ) )
            {
                $body[ Schema::NAME ] = mb_strtolower( trim( $body[ Schema::NAME ] ) ) ;
                $request              = $request->withParsedBody( $body ) ;
            }

            // Reserved top tier — only a caller whose own ceiling matches the
            // configured maxLevel can create a role at that level. This blocks
            // peer-cloning of the top tier (e.g. an admin at the top level
            // cannot spawn a sibling at the same top level via HTTP). The
            // check MUST run before the generic `level > maxLevel` guard
            // below — otherwise the latter intercepts every case where
            // `level === maxLevel` first and the reservation never fires.
            if( $level === $this->maxLevel && $maxLevel < $this->maxLevel )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : "Cannot create a role at the reserved top level $level"
                ) ;
            }

            if( $level > $maxLevel )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : "Cannot create a role with level $level (your maximum is $maxLevel)"
                ) ;
            }

            // Uniqueness check on the canonical name. The Arango index on
            // `name` (PersistentIndexOptions, unique=true) is the
            // race-condition guardrail; this check delivers a clean 409 with
            // a human-readable message before the index even has a chance
            // to fire its 1210 conflict.
            $candidateName = is_array( $body ) && is_string( $body[ Schema::NAME ] ?? null ) ? $body[ Schema::NAME ] : null ;

            if( $candidateName !== null )
            {
                $conflict = $this->assertUniqueName( $candidateName ) ;

                if( $conflict !== null )
                {
                    return $this->fail
                    (
                        request  : $request ,
                        response : $response ,
                        code     : HttpStatusCode::CONFLICT ,
                        details  : $conflict
                    ) ;
                }
            }

            $result = parent::post( $request , $response , $args , $init ) ;

            if( $result->getStatusCode() >= HttpStatusCode::OK && $result->getStatusCode() < HttpStatusCode::MULTIPLE_CHOICES )
            {
                $responseBody = json_decode( (string) $result->getBody() , false ) ;
                $newRoleKey   = $responseBody->result->_key ?? null ;

                // Coerce to string — json_decode returns _key as int for
                // numeric values, and Casbin strictly requires a string role
                // key / subject.
                $newRoleKey = $newRoleKey !== null ? (string) $newRoleKey : null ;

                // Prefix the identifier with "role_" to sidestep PHP's
                // automatic coercion of purely numeric strings to int when
                // used as array keys. Casbin's in-memory role manager keys
                // its maps on the subject string, so without the prefix
                // `"73478334"` would silently become `73478334` and the
                // subsequent `getRoles()` call in the Enforcer would fail
                // its strict `string` type check.
                $roleIdentifier = $newRoleKey ? self::IDENTIFIER_PREFIX . $newRoleKey : null ;

                // Pin the stable identifier on the role vertex — derived from
                // the Arango `_key` but prefixed with "role_" to avoid the PHP
                // numeric-string-as-array-key pitfall (see comment above). The
                // vertex holds both its own numeric `_key` and a prefixed
                // `identifier` that doubles as the Casbin subject — Schema.org
                // convention, aligned with how users and services persist their
                // own stable identifiers.
                if( $roleIdentifier !== null )
                {
                    try
                    {
                        $this->model->update
                        ([
                            Arango::KEY   => Schema::_KEY ,
                            Arango::VALUE => $newRoleKey ,
                            Arango::DOC   => [ Schema::IDENTIFIER => $roleIdentifier ] ,
                        ]) ;
                    }
                    catch( Exception $e )
                    {
                        $this->logger?->warning( "Failed to pin identifier on role \"$newRoleKey\": " . $e->getMessage() ) ;
                    }
                }

                // Copy default role permissions
                if( $newRoleKey )
                {
                    $this->copyDefaultRolePermissions( $newRoleKey ) ;
                }
            }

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
     * Check that the candidate role name is not already in use by another role.
     *
     * The Arango persistent index on `name` is the race-condition safety net;
     * this application-level check delivers a clean 409 with a human-readable
     * message before the index even has a chance to fire its native conflict.
     *
     * @param string      $candidateName The canonical (already trimmed + lowercased) name to check.
     * @param string|null $excludeKey    The `_key` of the role being PATCHed, when applicable —
     *                                   excluded so a no-op rename does not collide with itself.
     *
     * @return string|null Null when the name is available, otherwise an explanatory error string.
     */
    private function assertUniqueName( string $candidateName , ?string $excludeKey = null ) :?string
    {
        try
        {
            $existing = $this->model->get
            ([
                Arango::KEY   => Schema::NAME ,
                Arango::VALUE => $candidateName ,
            ]) ;
        }
        catch( Exception $e )
        {
            $this->logger?->warning( "Uniqueness check failed for role name \"$candidateName\": " . $e->getMessage() ) ;
            return null ;
        }

        if( $existing === null )
        {
            return null ;
        }

        $existingKey = $existing->_key ?? null ;

        if( $excludeKey !== null && $existingKey === $excludeKey )
        {
            return null ;
        }

        return "Role name \"$candidateName\" is already in use" ;
    }

    /**
     * Check if any of the targeted roles are protected, system, or above the user's level.
     *
     * @param Request|null $request  The PSR-7 request, whose `id` query parameter lists the ids without a route id.
     * @param array        $args     Route arguments containing the document ID(s).
     * @param int          $maxLevel The current user's maximum role level.
     *
     * @return string|null An error message if a role is restricted, null otherwise.
     */
    private function checkProtection( ?Request $request , array $args , int $maxLevel ) :?string
    {
        $ids = $this->deletedIds( $request , $args ) ;

        foreach( $ids as $roleId )
        {
            $role = $this->model->get([ Arango::VALUE => $roleId ]) ;

            if( !$role )
            {
                continue ;
            }

            if( $role->protected ?? false )
            {
                return "Cannot delete the protected role \"$role->name\"" ;
            }

            if( $role->system ?? false )
            {
                return "Cannot delete the system role \"$role->name\"" ;
            }

            $roleLevel = (int) ( $role->level ?? 0 ) ;

            // Strict hierarchy: a user cannot delete a peer-level role. This
            // mirrors PATCH (which already rejects same-level edits) and
            // closes the loophole where Marie (level 100) could delete Bob's
            // role (level 100) even though she could not modify it.
            if( $roleLevel >= $maxLevel )
            {
                return "Cannot delete the role \"$role->name\" (level $roleLevel is not below your maximum $maxLevel)" ;
            }
        }

        return null ;
    }

    /**
     * Copy the default role's permissions to a newly created role.
     *
     * Fetches the default role (guest) with its full permissions list,
     * then creates role_has_permissions edges for each permission
     * on the new role.
     *
     * @param string $newRoleKey The ArangoDB _key of the newly created role.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    private function copyDefaultRolePermissions( string $newRoleKey ) :void
    {
        if( !$this->roleHasPermissions || empty( $this->defaultRole ) )
        {
            return ;
        }

        // Fetch the default role with its permissions
        $defaultRole = $this->model->get
        ([
            Arango::KEY   => Schema::NAME ,
            Arango::VALUE => $this->defaultRole ,
            Arango::SKIN  => Skin::FULL ,
        ]) ;

        if( !$defaultRole || empty( $defaultRole->permissions ) )
        {
            $this->logger?->info( "No permissions to copy from default role \"$this->defaultRole\"" ) ;
            return ;
        }

        $copied  = 0 ;
        $present = 0 ;

        foreach( $defaultRole->permissions as $permission )
        {
            $permissionKey = $permission->_key ?? null ;

            if( !$permissionKey )
            {
                continue ;
            }

            try
            {
                $this->roleHasPermissions->insertEdge( $newRoleKey , $permissionKey ) ;
                $copied++ ;
            }
            catch( Error409 )
            {
                $present++ ;
            }
        }

        $this->logger?->info( "Copied $copied permissions ($present already there) from \"$this->defaultRole\" to new role \"$newRoleKey\"" ) ;
    }
}
