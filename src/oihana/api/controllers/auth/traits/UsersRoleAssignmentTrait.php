<?php

namespace oihana\api\controllers\auth\traits;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use DI\DependencyException;
use DI\NotFoundException;

use ReflectionException;
use Throwable;

use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\api\enums\RoleName;
use oihana\api\http\Refusal;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;

use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;
use oihana\exceptions\UnsupportedOperationException;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Role assignment on user creation for {@see \oihana\api\controllers\auth\UsersController}.
 *
 * Groups the two role helpers used by the `POST /users` flow : validating the
 * requested roles against the current user's level ({@see self::validateRoleAssignment()})
 * and falling back to the configured default role when none is requested
 * ({@see self::assignDefaultRole()}).
 *
 * Relies on the host class exposing `$this->rolesModel` + `$this->userHasRoles`
 * (see {@see \oihana\arango\auth\traits\models\RolesModelTrait} and
 * {@see \oihana\arango\auth\traits\edges\UserHasRolesTrait}), the
 * `getCurrentUserMaxLevel()` resolver (see
 * {@see CurrentUserTrait}), and `$this->logger`.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait UsersRoleAssignmentTrait
{
    /**
     * Initialization key for the default role name.
     */
    public const string DEFAULT_ROLE = 'defaultRole' ;

    /**
     * Body key for optional role assignment during user creation.
     */
    public const string ROLES_KEY = 'roles' ;

    /**
     * The name of the default role to assign to new users.
     */
    protected string $defaultRole = RoleName::GUEST ;

    /**
     * Resolves the default role name from the init array.
     *
     * @param array $init The controller init properties.
     *
     * @return static
     */
    protected function initializeRoleAssignment( array $init ) :static
    {
        $this->defaultRole = $init[ self::DEFAULT_ROLE ] ?? RoleName::GUEST ;

        return $this ;
    }

    /**
     * Assign the default role to a newly created user.
     *
     * Searches for the configured default role by name and creates a
     * user-has-role edge. The grouping is then materialized into Casbin
     * by the model-layer signals.
     *
     * @param string $userKey The ArangoDB _key of the created user.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    private function assignDefaultRole( string $userKey ) :void
    {
        if( !$this->userHasRoles || !$this->rolesModel || empty( $this->defaultRole ) )
        {
            return ;
        }

        $role = $this->rolesModel->get
        ([
            Arango::KEY   => Schema::NAME ,
            Arango::VALUE => $this->defaultRole ,
        ]) ;

        if( !$role )
        {
            $this->logger?->warning( "Default role \"$this->defaultRole\" not found for auto-assignment" ) ;
            return ;
        }

        try
        {
            $this->userHasRoles->insertEdge( $userKey , $role->_key ) ;
        }
        catch( Error409 )
        {
            // Edge already exists, ignore
        }
    }

    /**
     * Validate that the current user can assign all the requested roles.
     *
     * Checks that each role exists and has a level equal to or lower than
     * the current user's maximum role level.
     *
     * @param array $roleKeys The list of role _keys to assign.
     * @param Request|null $request The current request (for user level resolution).
     *
     * @return Refusal|null Why a role is out of reach, null when all can be assigned.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function validateRoleAssignment( array $roleKeys , ?Request $request ) :?Refusal
    {
        if( !$this->rolesModel )
        {
            return null ;
        }

        $maxLevel = $this->getCurrentUserMaxLevel( $request ) ;

        foreach( $roleKeys as $roleKey )
        {
            $role = $this->rolesModel->get([ Arango::VALUE => $roleKey ]) ;

            if( !$role )
            {
                return new Refusal( ApiReason::ROLE_UNKNOWN , "Role \"$roleKey\" not found" , [ ApiRefusalField::ROLE => $roleKey ] ) ;
            }

            $roleLevel = (int) ( $role->level ?? 0 ) ;

            if( $roleLevel > $maxLevel )
            {
                return new Refusal
                (
                    ApiReason::ROLE_LEVEL_TOO_HIGH ,
                    "Cannot assign role \"$role->name\" (level $roleLevel exceeds your maximum $maxLevel)" ,
                    [
                        ApiRefusalField::ACTOR_LEVEL => $maxLevel ,
                        ApiRefusalField::ROLE        => $role->name ,
                        ApiRefusalField::ROLE_LEVEL  => $roleLevel ,
                    ]
                ) ;
            }
        }

        return null ;
    }
}
