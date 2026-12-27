<?php

namespace oihana\api\controllers\auth\traits;

use ReflectionException;

use Casbin\Exceptions\CasbinException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\auth\casbin\CapabilityEnforcer;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\controllers\enums\Skin;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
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
 * peers must escalate to a higher level (or to the bypass capability) to
 * act on each other. Self-edit is orthogonal and remains gated by the
 * existing self-* guards (`CANNOT_DELETE_SELF`, `CANNOT_DISABLE_SELF`).
 *
 * The rule can be opted out of with a per-resource bypass capability
 * (e.g. `users:bypass.level.hierarchy`). When granted, the trait skips
 * the check entirely. The bypass subject is configured via the init key
 * {@see self::LEVEL_HIERARCHY_BYPASS_SUBJECT}.
 *
 * Designed as an *invariant* layered on top of the capability framework
 * rather than a Casbin policy : a missing seed entry must not silently
 * disable the rule. The check is therefore hardcoded in this trait and
 * only the *bypass* is data-driven.
 *
 * Required composition on the consumer :
 * - {@see CurrentUserTrait} for `getCurrentUserMaxLevel()` and the
 *   `usersModel` dependency used to fetch the target user with
 *   `Skin::FULL` (so `roles[]` is hydrated).
 * - A status emitter exposing `fail(...)` (typically `StatusTrait`).
 * - Optionally, the capability framework
 *   ({@see \oihana\auth\controllers\traits\CapabilityContextTrait})
 *   for the bypass capability check ; without it the trait still
 *   enforces the strict rule, just without the opt-out.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait LevelHierarchyGuardTrait
{
    /**
     * Initialization key for the Casbin permission subject that, when
     * granted to the caller, opts the request out of the level
     * hierarchy check. Optional ; when null the rule cannot be bypassed.
     */
    public const string LEVEL_HIERARCHY_BYPASS_SUBJECT = 'levelHierarchyBypassSubject' ;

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
     * The permission subject string used to bypass the level hierarchy
     * rule (e.g. `users:bypass.level.hierarchy`). Resolved at init time.
     */
    protected ?string $levelHierarchyBypassSubject = null ;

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
     * Enforces the strict level hierarchy rule on a user-targeting mutation.
     *
     * Returns a 403 {@see Response} when the rule denies the action,
     * `null` when the caller is allowed to proceed (rule satisfied or
     * bypass capability granted). Designed to be plugged in early in
     * `delete()` / `patch()` / etc. :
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
     * @throws CasbinException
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

        // Bypass capability — opt-in escape hatch for service / compliance
        // accounts. Reserved to a tiny set of grants ; not granted to
        // superadmin by default.
        if( $this->hasLevelHierarchyBypass( $request ) )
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
     * Reads the bypass-subject init key into the trait state.
     *
     * Called from the controller constructor so the dependency is
     * resolved exactly once per instance.
     *
     * @param array<array-key,mixed> $init The controller `$init` array.
     *
     * @return static
     */
    protected function initializeLevelHierarchy( array $init ) :static
    {
        $subject = $init[ self::LEVEL_HIERARCHY_BYPASS_SUBJECT ] ?? null ;

        $this->levelHierarchyBypassSubject = is_string( $subject ) && $subject !== '' ? $subject : null ;

        return $this ;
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

    /**
     * Extracts the discriminator from a `<resource>:<discriminator>`
     * subject — mirrors what {@see \oihana\auth\controllers\traits\CapabilityContextTrait::extractCapabilityDiscriminator()}
     * does, replicated here to keep the trait usable without the
     * capability facade (the discriminator is a static derivation, not
     * shared runtime state).
     */
    private function extractBypassDiscriminator( string $subject ) :string
    {
        $colon = strpos( $subject , ':' ) ;
        return $colon === false ? $subject : substr( $subject , $colon + 1 ) ;
    }

    /**
     * Casbin check for the configured bypass subject. Returns `false`
     * when no bypass subject is configured, no enforcer is available,
     * or no authenticated user is attached to the request — i.e. the
     * default behaviour is "no bypass".
     *
     * @throws CasbinException
     */
    private function hasLevelHierarchyBypass( ?Request $request ) :bool
    {
        if( $this->levelHierarchyBypassSubject === null || $request === null )
        {
            return false ;
        }

        $enforcer = $this->capabilityEnforcer ?? null ;

        if( !$enforcer instanceof CapabilityEnforcer )
        {
            return false ;
        }

        $userId = $request->getAttribute( RequestAttribute::USER_ID ) ;

        if( !is_string( $userId ) || $userId === '' )
        {
            return false ;
        }

        $object        = $this->capabilityObject ?? '' ;
        $discriminator = $this->extractBypassDiscriminator( $this->levelHierarchyBypassSubject ) ;

        return $enforcer->has( $userId , $object , $discriminator ) ;
    }
}
