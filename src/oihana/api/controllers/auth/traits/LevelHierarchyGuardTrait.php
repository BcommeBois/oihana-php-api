<?php

namespace oihana\api\controllers\auth\traits;

use ReflectionException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\controllers\enums\Skin;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\exceptions\BindException;
use oihana\models\interfaces\GetModel;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\User;

/**
 * Guard enforcing the strict role-level hierarchy on user-targeting mutations.
 *
 * Default rule, applied unconditionally :
 *
 *     actor.maxLevel > target.maxLevel  ⇒  allowed
 *     actor.maxLevel ≤ target.maxLevel  ⇒  403 (LEVEL_HIERARCHY_VIOLATION)
 *
 * Two callers with the same maximum role level cannot mutate each other —
 * peers must escalate to a higher level to act on each other. Self-edit is
 * orthogonal and remains gated by the existing self-* guards
 * (`CANNOT_DELETE_SELF`, `CANNOT_DISABLE_SELF`).
 *
 * The rule also holds what belongs to a user — their roles, permissions, identities and services :
 * {@see self::ensureAccountHierarchy()} compares the owner, and leaves to
 * everyone what is their own.
 *
 * The rule has no exception : no permission lifts it.
 *
 * Designed as an *invariant* layered on top of the capability framework
 * rather than a Casbin policy : a missing seed entry must not silently
 * disable the rule. The check is therefore hardcoded in this trait.
 *
 * Required composition on the consumer :
 * - {@see CurrentUserTrait} for `getCurrentUserMaxLevel()` and the
 *   `usersModel` dependency used to fetch the target user with
 *   `Skin::FULL` (so `roles[]` is hydrated).
 * - A status emitter exposing `fail(...)` (typically `StatusTrait`).
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait LevelHierarchyGuardTrait
{
    /**
     * Response payload key exposing the authenticated caller maximum
     * role level when the hierarchy guard denies the action.
     *
     * Included in the 403 response body for
     * {@see ApiReason::LEVEL_HIERARCHY_VIOLATION} so the client UI can
     * display a contextualised explanation without performing an extra request.
     */
    public const string ACTOR_LEVEL = ApiRefusalField::ACTOR_LEVEL ;

    /**
     * Response payload key exposing the target user maximum role level
     * when the hierarchy guard denies the action.
     *
     * Included alongside {@see self::ACTOR_LEVEL} in the 403 response
     * body for {@see ApiReason::LEVEL_HIERARCHY_VIOLATION}.
     */
    public const string TARGET_LEVEL = ApiRefusalField::TARGET_LEVEL ;

    /**
     * Computes the maximum role level held by a hydrated user document.
     *
     * Reads the materialized {@see User::MAX_LEVEL} field when present
     * (cheap path), falls back to recomputing from `roles[]` otherwise.
     * Returns 0 for a roleless user.
     *
     * @param object|null $user The hydrated user (skin FULL or with `maxLevel`).
     */
    protected function computeUserMaxLevel( ?object $user ) :int
    {
        if( $user === null )
        {
            return 0 ;
        }

        if( isset( $user->{ User::MAX_LEVEL } ) && is_numeric( $user->{ User::MAX_LEVEL } ) )
        {
            return (int) $user->{User::MAX_LEVEL} ;
        }

        if( empty( $user->roles ) || !is_array( $user->roles ) )
        {
            return 0 ;
        }

        return (int) max( array_map( fn( $r ) => (int) ( $r->level ?? 0 ) , $user->roles ) ) ;
    }

    /**
     * Enforces the level hierarchy rule on what belongs to an account : its roles, permissions, identities and services.
     *
     * The caller must be above the account, unless the account is their own : nobody is above their own level.
     * An account that does not exist is not judged.
     *
     * @param Request|null  $request    The current PSR-7 request.
     * @param Response|null $response   The current PSR-7 response.
     * @param string        $accountKey The key of the account.
     *
     * @return Response|null `null` when allowed, a 403 Response otherwise.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    protected function ensureAccountHierarchy( ?Request $request , ?Response $response , string $accountKey ) :?Response
    {
        $account = $this->resolveLevelHierarchyTarget( $accountKey ) ;
        $caller  = $this->getCurrentUserId( $request ) ;

        if( $caller !== null && ( $account->{ Schema::IDENTIFIER } ?? null ) === $caller )
        {
            return null ;
        }

        return $this->ensureLevelHierarchy( $request , $response , $account ) ;
    }

    /**
     * Enforces the strict level hierarchy rule on a user-targeting mutation.
     *
     * Returns a 403 {@see Response} when the rule denies the action,
     * `null` when the caller is allowed to proceed. Designed to be
     * plugged in early in `delete()` / `patch()` / etc. :
     *
     * ```php
     * if ( ( $denied = $this->ensureLevelHierarchy( $request , $response , $target ) ) !== null )
     * {
     *     return $denied ;
     * }
     * ```
     *
     * The 403 envelope additionally exposes `actor_level` and
     * `target_level` so the UI can display a contextualised message
     * without an extra round-trip.
     *
     * @param Request|null  $request  The current PSR-7 request.
     * @param Response|null $response The current PSR-7 response.
     * @param object|null   $target   The pre-loaded target user (must
     *                                expose `maxLevel` or `roles[]` to
     *                                compute the level).
     * @param ?GetModel     $model    Optional users model override propagated to
     *                                {@see CurrentUserTrait::getCurrentUserMaxLevel()}.
     *                                Falls back to `$this->usersModel`when null.
     *
     * @return Response|null `null` when allowed, a 403 Response otherwise.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    protected function ensureLevelHierarchy
    (
        ?Request  $request  ,
        ?Response $response ,
        ?object   $target   ,
        ?GetModel $model    = null ,
    )
    :?Response
    {
        // No target → let the parent layer surface the 404. The guard
        // intentionally stays orthogonal to existence checks.
        if( $target === null )
        {
            return null ;
        }

        // No authenticated caller attached to the request → out-of-HTTP
        // context (CLI, internal cascade, unit test). Authentication is
        // enforced upstream by `CheckJwtAuthentication` ; if a request
        // reached this controller without a `sub` claim, either the
        // route is public (rare) or we are in a synthetic call site
        // that should not be blocked by the hierarchy rule.
        if( $this->getCurrentUserId( $request ) === null )
        {
            return null ;
        }

        $targetLevel = $this->computeUserMaxLevel    ( $target  ) ;
        $actorLevel  = $this->getCurrentUserMaxLevel ( $request , $model ) ;

        // Strict rule : actor must be above the target.
        if( $actorLevel > $targetLevel )
        {
            return null ;
        }

        return $this->fail
        (
            request  : $request ,
            response : $response ,
            code     : HttpStatusCode::FORBIDDEN ,
            details  : 'Cannot act on a user whose role level is greater than or equal to yours' ,
            options  :
            [
                Output::REASON     => ApiReason::LEVEL_HIERARCHY_VIOLATION ,
                self::ACTOR_LEVEL  => $actorLevel  ,
                self::TARGET_LEVEL => $targetLevel ,
            ],
        ) ;
    }

    /**
     * Loads the target user with `Skin::FULL` so the level guard has
     * access to the hydrated `roles[]` array. Returns `null` when the
     * user does not exist — the caller usually translates that to the
     * standard 404 path.
     *
     * Convenience helper for controllers whose default `model->get`
     * call only loads the lean projection. Looks up by `_key` first ;
     * when the route argument is a Zitadel identifier, the consumer
     * can pass `Schema::IDENTIFIER` as `$keyField`.
     *
     * The optional `$model` parameter lets a sub-controller pass an
     * explicit model (typically the `$this->model` initialised by
     * its base controller — `PropertyController`, `DocumentsController`,
     * …) instead of relying on the trait-owned `$this->usersModel`.
     * When omitted, the fallback to `$this->usersModel` preserves
     * the historical behaviour, so every existing consumer remains
     * untouched.
     *
     * @param string        $targetKey The target identifier (Arango `_key` or Zitadel sub).
     * @param string        $keyField  The field to look up against (`_key` by default).
     * @param ?GetModel     $model     Optional model override. Falls back to
     *                                 `$this->usersModel` when null.
     *
     * @return object|null The hydrated target user, or null when absent.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    protected function resolveLevelHierarchyTarget
    (
        string    $targetKey ,
        string    $keyField = Schema::_KEY ,
        ?GetModel $model    = null
    )
    :?object
    {
        $model = $model ?? $this->usersModel ?? null ;
        return $model?->get
        ( [
            Arango::KEY   => $keyField ,
            Arango::VALUE => $targetKey ,
            Arango::SKIN  => Skin::FULL ,
        ] );
    }
}
