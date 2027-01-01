<?php

namespace oihana\api\controllers\auth\traits;

use oihana\exceptions\ValidationException;
use ReflectionException;
use Throwable;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\api\audience\AudienceMember;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\controllers\enums\Skin;
use oihana\enums\http\RequestAttribute;

use oihana\exceptions\BindException;
use oihana\models\interfaces\GetModel;
use oihana\models\interfaces\ListModel;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\business\BusinessIdentity;

use function oihana\api\helpers\audience\audienceProfiles;
use function oihana\core\accessors\getKeyValue;

/**
 * Provides current user resolution and role level helpers for auth controllers.
 *
 * Composes {@see UsersModelTrait} for the users model dependency, and exposes
 * higher-level helpers used by auth controllers and middlewares to:
 * - Extract the authenticated user ID from the JWT
 * - Resolve the ArangoDB user _key from the Zitadel identifier
 * - Get the maximum role level of the current user (for hierarchy enforcement)
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait CurrentUserTrait
{
    use UsersModelTrait ;

    /**
     * Extracts the current authenticated user ID from the request.
     *
     * @param Request|null $request The PSR-7 request.
     *
     * @return string|null The Zitadel user ID (sub claim) or null.
     */
    protected function getCurrentUserId( ?Request $request ) :?string
    {
        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        return is_string( $userId ) ? $userId : null ;
    }

    /**
     * Returns the maximum role level of the currently authenticated user.
     *
     * Resolves the user from ArangoDB using the JWT `sub` claim,
     * fetches all assigned roles with their levels, and returns the
     * highest level found.
     *
     * The user is read with the skin `default` : it holds the roles
     * and their level, without the permissions of each role. A model
     * that leaves the roles out of this skin gives 0, which refuses.
     * The materialized `maxLevel` is a copy that may lag behind the
     * roles : it never decides for the caller.
     *
     * The optional `$model` parameter lets a sub-controller pass an
     * explicit users model (typically the `$this->model` initialised
     * by its base controller — `PropertyController`,
     * `DocumentsController`, …) instead of relying on the
     * `$this->usersModel` injected by the trait composition. When
     * omitted, the fallback to `$this->usersModel` preserves the
     * historical behaviour for every existing consumer.
     *
     * @param Request|null $request The current PSR-7 request containing JWT attributes.
     * @param ?GetModel $model Optional users model override. Falls back to `$this->usersModel` when null.
     *
     * @return int The maximum role level, or 0 if the user has no roles.
     *
     */
    protected function getCurrentUserMaxLevel( ?Request $request , ?GetModel $model = null ) :int
    {
        $roles = $this->getCurrentUserRoles( $request , $model ) ;

        if( $roles === [] )
        {
            return 0 ;
        }

        // 🚨 A level that cannot be read grants nothing : this figure decides which
        // roles the caller may touch, so an unreadable one counts as zero.
        $level = fn( mixed $role ) :int => is_object( $role ) && isset( $role->level ) && is_numeric( $role->level ) ? (int) $role->level : 0 ;

        return max( array_map( $level , $roles ) ) ;
    }

    /**
     * Returns the currently authenticated user as one of the readers something is for : their account and its roles, read once.
     *
     * @param Request|null   $request  The current PSR-7 request containing JWT attributes.
     * @param ListModel|null $profiles The model of the profiles of accounts, for what may be for one of them. Without it, none is read.
     *
     * @return AudienceMember Without a key and without a role when no user asks : they read what is for everybody.
     *
     * @throws Throwable When the base cannot be read.
     */
    protected function getCurrentUserMember( ?Request $request , ?ListModel $profiles = null ) :AudienceMember
    {
        $user  = $this->readCurrentUser( $request ) ;
        $key   = $user->{ Schema::_KEY } ?? null ;
        $roles = $user->roles            ?? null ;
        $roles = self::roleKeys( is_array( $roles ) ? $roles : [] ) ;

        return new AudienceMember
        (
            is_string( $key ) ? $key : null ,
            $roles ,
            $profiles === null ? [] : audienceProfiles( $profiles , $roles , self::identityTypes( $user->{ User::IDENTITIES } ?? null ) )
        ) ;
    }

    /**
     * Returns the keys of the roles of the currently authenticated user.
     *
     * @param Request|null $request The current PSR-7 request containing JWT attributes.
     *
     * @return list<string> Empty when no user asks, or when they have no role.
     */
    protected function getCurrentUserRoleKeys( ?Request $request ) :array
    {
        return self::roleKeys( $this->getCurrentUserRoles( $request ) ) ;
    }

    /**
     * Returns the roles of the currently authenticated user, as the skin `default` of the users model gives them.
     *
     * @param Request|null $request The current PSR-7 request containing JWT attributes.
     * @param ?GetModel    $model   Optional users model override. Falls back to `$this->usersModel` when null.
     *
     * @return array<array-key, mixed> Empty when no user asks, or when they have no role.
     */
    protected function getCurrentUserRoles( ?Request $request , ?GetModel $model = null ) :array
    {
        $roles = $this->readCurrentUser( $request , $model )->roles ?? null ;

        return is_array( $roles ) ? $roles : [] ;
    }

    /**
     * Resolves the ArangoDB user _key from the Zitadel identifier (JWT sub claim).
     *
     * A missing identifier — a request with no authenticated caller — resolves to
     * no user, so `resolveUserKey( $this->getCurrentUserId( $request ) )` answers
     * null instead of failing on the type.
     *
     * Only the `_key` is read : without fields to read, the users model answers the
     * whole account, its roles, permissions and identities included.
     *
     * @param string|null $identifier The Zitadel user ID (sub claim), or null.
     *
     * @return string|null The ArangoDB user _key or null.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function resolveUserKey( ?string $identifier ) :?string
    {
        if( $identifier === null || $identifier === '' || !$this->usersModel )
        {
            return null ;
        }

        $user = $this->usersModel->get
        ([
            Arango::KEY          => Schema::IDENTIFIER ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
            Arango::VALUE        => $identifier ,
        ]) ;

        $key = is_object( $user ) ? ( $user->_key ?? null ) : null ;

        return is_string( $key ) ? $key : null ;
    }

    /**
     * Returns the types of the persons an account is linked to, each once. A person may have several ; one that cannot be read is left
     * out.
     *
     * @param mixed $identities The identities of the account, as they were read.
     *
     * @return list<string>
     */
    private static function identityTypes( mixed $identities ) :array
    {
        $types = [] ;

        foreach( is_array( $identities ) ? $identities : [] as $identity )
        {
            $subject = is_object( $identity ) ? $identity->{ BusinessIdentity::SUBJECT } ?? null : null ;
            $type    = is_array( $subject ) || is_object( $subject ) ? getKeyValue( $subject , Schema::ADDITIONAL_TYPE ) : null ;

            array_push( $types , ...array_values( is_array( $type ) ? $type : [ $type ] ) ) ;
        }

        return array_values( array_unique( array_filter( $types , static fn( mixed $type ) :bool => is_string( $type ) && $type !== '' ) ) ) ;
    }

    /**
     * Reads the account of the currently authenticated user, with the skin `default` : it holds the roles, without their permissions.
     *
     * @param Request|null $request The current PSR-7 request containing JWT attributes.
     * @param ?GetModel    $model   Optional users model override. Falls back to `$this->usersModel` when null.
     *
     * @return object|null Null when no user asks.
     */
    private function readCurrentUser( ?Request $request , ?GetModel $model = null ) :?object
    {
        $model  = $model ?? $this->usersModel ?? null ;
        $userId = $this->getCurrentUserId( $request ) ;

        if( !$model || !$userId )
        {
            return null ;
        }

        $user = $model->get
        ([
            Arango::KEY   => Schema::IDENTIFIER ,
            Arango::VALUE => $userId ,
            Arango::SKIN  => Skin::DEFAULT ,
        ]) ;

        return is_object( $user ) ? $user : null ;
    }

    /**
     * Returns the keys of some roles. A role without a key is left out.
     *
     * @param array<array-key, mixed> $roles The roles, as they were read.
     *
     * @return list<string>
     */
    private static function roleKeys( array $roles ) :array
    {
        $key = static fn( mixed $role ) :?string => is_object( $role ) && is_string( $role->_key ?? null ) ? $role->_key : null ;

        return array_values( array_filter( array_map( $key , $roles ) ) ) ;
    }
}
