<?php

namespace oihana\api\controllers\auth\traits;

use Throwable;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\api\enums\ApiReason;
use oihana\arango\auth\traits\edges\UserHasRolesTrait;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\arango\enums\Arango;
use oihana\enums\Char;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use org\schema\constants\Schema;

/**
 * Shared "is the target a superadmin?" lookup for controllers and
 * commands that need to enforce the superadmin-immutability invariant.
 *
 * Two protected methods :
 *
 * - {@see self::findSuperadminRole()} resolves the canonical
 *   `superadmin` role document (matched by `name`).
 * - {@see self::userIsSuperadmin()} checks whether a given user is
 *   bound to that role via an active `user_has_roles` edge.
 *
 * 🚨 **A guard that cannot check does not let through.** A read that
 * fails is not « no superadmin role », « not a superadmin » or « others
 * remain » : it is let through, and the request it guards answers an
 * error instead of going on. Refusing a deletion while the database is
 * down costs a retry ; removing the last superadmin costs the
 * administration.
 *
 * What stays an answer, and not a failure : a model that is not wired,
 * and a `superadmin` role the collection does not hold — a seed not
 * imported yet. Those are a state of the installation, read as « the
 * guard does not apply ».
 *
 * ## Required state on the consumer
 *
 * The trait does NOT initialise its dependencies — the consumer must
 * compose with {@see RolesModelTrait} and {@see UserHasRolesTrait}
 * and wire `$rolesModel` + `$userHasRoles` through the standard
 * `initialize*` helpers.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait SuperadminGuardTrait
{
    use RolesModelTrait    ,
        UserHasRolesTrait  ;

    /**
     * The canonical name of the superadmin role in the seed. Matches
     * `auth-seed.toml` `[[roles]] name = "superadmin"`.
     */
    protected const string SUPERADMIN_ROLE_NAME = 'superadmin' ;

    /**
     * Counts how many distinct users currently hold the bootstrap
     * `superadmin` role through `user_has_roles` edges. Used by the
     * last-superadmin lockout guard on `DELETE /users/{id}` (and, in
     * follow-up commits, by the matching guards on PATCH `status` and
     * the role-removal route).
     *
     * 🚨 **A count that fails is not a count.** It used to answer
     * `PHP_INT_MAX`, which the caller reads as « plenty remain » and
     * lets the deletion through — the opposite of what the guard is for.
     * The failure travels.
     *
     * Without the edges model, or a role whose id cannot be built, the
     * answer stays `PHP_INT_MAX` : nothing can be counted on an
     * installation that is not wired for it.
     *
     * @param object $superadminRole The `superadmin` Role document returned by
     *                               {@see self::findSuperadminRole()}.
     *
     * @return int The number of distinct users bound to the role.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable When the count cannot be read.
     */
    protected function countSuperadminUsers( object $superadminRole ) :int
    {
        $roleId = $this->superadminRoleId( $superadminRole ) ;

        if( !$this->userHasRoles || $roleId === null )
        {
            return PHP_INT_MAX ;
        }

        return $this->userHasRoles->count
        ([
            Arango::CONDITIONS => [ 'doc._to == @roleId' ] ,
            Arango::BINDS      => [ 'roleId' => $roleId ] ,
        ]) ;
    }

    /**
     * Returns a 403 `Forbidden` response when the target user holds the
     * canonical `superadmin` role, or `null` when the operation is allowed
     * to proceed.
     *
     * Wraps the {@see self::findSuperadminRole()} + {@see self::userIsSuperadmin()}
     * pair so every endpoint enforcing superadmin immutability can do it
     * in one line, with a consistent reason
     * ({@see ApiReason::SUPERADMIN_IMMUTABLE_VIA_API}) and a contextual
     * `details` message provided by the caller (the verb varies between
     * "modified", "deleted", "disabled", …).
     *
     * Returns `null` when the guard is irrelevant : empty / non-string
     * `$id`, missing `rolesModel`, missing or unresolvable `superadmin`
     * role document, or target user not bound to the role. Returns the
     * 403 {@see Response} otherwise. Designed to be plugged early in
     * `patch()` / `delete()` / etc. :
     *
     * ```php
     * if ( ( $denied = $this->ensureNotSuperadmin( $request , $response , $id , 'Superadmin users cannot be modified ...' ) ) !== null )
     * {
     *     return $denied ;
     * }
     * ```
     *
     * @param Request|null  $request  The current PSR-7 request.
     * @param Response|null $response The current PSR-7 response.
     * @param mixed         $id       Arango `_key` of the target user. Non-string
     *                                or empty values short-circuit to `null`.
     * @param string        $details  Human-readable explanation included in
     *                                the response body.
     *
     * @return Response|null `null` when allowed, a 403 Response otherwise.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable When the role or the bond cannot be read — the guard never
     *                   answers « allowed » for a check it could not make.
     */
    protected function ensureNotSuperadmin
    (
        ?Request  $request  ,
        ?Response $response ,
        mixed     $id       ,
        string    $details
    )
    :?Response
    {
        if( !is_string( $id ) || $id === '' )
        {
            return null ;
        }

        $superadminRole = $this->findSuperadminRole() ;

        if( $superadminRole === null || !$this->userIsSuperadmin( $id , $superadminRole ) )
        {
            return null ;
        }

        return $this->fail
        (
            request  : $request ,
            response : $response ,
            code     : HttpStatusCode::FORBIDDEN ,
            details  : $details ,
            options  : [ Output::REASON => ApiReason::SUPERADMIN_IMMUTABLE_VIA_API ]
        ) ;
    }

    /**
     * Returns the `superadmin` role document, or null when there is none to
     * return : the model is not wired, or the seed is not imported yet.
     *
     * 🚨 A read that fails is not a role that is missing : it travels.
     *
     * @return ?object
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable When the role cannot be read.
     */
    protected function findSuperadminRole() :?object
    {
        return $this->rolesModel?->get
        ([
            Arango::KEY   => Schema::NAME ,
            Arango::VALUE => self::SUPERADMIN_ROLE_NAME ,
        ]) ;
    }

    /**
     * Returns the ArangoDB id (`collection/key`) of the superadmin role, or null when it cannot be built.
     *
     * 🚨 Built from `_key`, never read from `_id` : the roles model does not project `_id`, so the
     * document {@see self::findSuperadminRole()} returns never carries one. The collection is the one
     * the `user_has_roles` edges point into.
     *
     * @param object $superadminRole The role document returned by {@see self::findSuperadminRole()}.
     *
     * @return string|null The role id, e.g. `roles/1234`.
     */
    protected function superadminRoleId( object $superadminRole ) :?string
    {
        $collection = $this->userHasRoles?->to?->collection ;
        $key        = $superadminRole->_key ?? null ;

        if( !is_string( $collection ) || $collection === Char::EMPTY || !is_string( $key ) || $key === Char::EMPTY )
        {
            return null ;
        }

        return $collection . Char::SLASH . $key ;
    }

    /**
     * Returns true when the target user is bound to the given
     * superadmin role by an active `user_has_roles` edge.
     *
     * @param string $userKey The `_key` of the user document.
     * @param object $superadminRole The role document returned by
     *                               {@see self::findSuperadminRole()}.
     *
     * @return bool
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable When the bond cannot be read — never answered as « not a superadmin ».
     */
    protected function userIsSuperadmin( string $userKey , object $superadminRole ) :bool
    {
        $roleId         = $this->superadminRoleId( $superadminRole ) ;
        $userCollection = $this->userHasRoles?->from?->collection ;

        if( !$this->userHasRoles || $roleId === null || !is_string( $userCollection ) || $userCollection === Char::EMPTY )
        {
            return false ;
        }

        $count = $this->userHasRoles->count
        ([
            Arango::CONDITIONS => [ 'doc._from == @userId AND doc._to == @roleId' ] ,
            Arango::BINDS      =>
            [
                'userId' => $userCollection . Char::SLASH . $userKey ,
                'roleId' => $roleId ,
            ],
        ]) ;

        return $count > 0 ;
    }
}
