<?php

namespace oihana\api\controllers\auth;

use Closure;
use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Exception;
use ReflectionException;
use Throwable;

use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\DisabledAccountRetentionTrait;
use oihana\api\controllers\auth\traits\JsonCreationTrait;
use oihana\api\controllers\auth\traits\LevelHierarchyGuardTrait;
use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\api\controllers\auth\traits\UsersInvitationTrait;
use oihana\api\controllers\auth\traits\UsersProfileCreationTrait;
use oihana\api\controllers\auth\traits\UsersRoleAssignmentTrait;
use oihana\api\controllers\auth\traits\UsersZitadelSyncTrait;
use oihana\api\enums\ApiReason;
use oihana\arango\auth\traits\models\InvitationsModelTrait;
use oihana\enums\http\RequestAttribute;
use oihana\medias\controllers\traits\MediaHeldTrait;
use oihana\medias\controllers\traits\MediaPortraitTrait;
use oihana\medias\enums\MediaRelation;

use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\enums\ModelOperation;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;

use oihana\controllers\enums\Skin;

use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use oihana\exceptions\BindException;

use oihana\zitadel\traits\ZitadelClientTrait;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\constants\SessionRevocationReason;
use xyz\oihana\schema\constants\UserStatus;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use function oihana\api\helpers\zitadel\zitadelStateIsActive;
use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\operators\equal;
use function oihana\core\strings\key;
use function oihana\masking\maskEmailPartially;

/**
 * Controller for managing users with Zitadel synchronization and role assignment.
 *
 * Extends the generic DocumentsController to add:
 * - **POST**: Creates the user in Zitadel (if available), sets the `identifier` field
 *   from the Zitadel user ID, and assigns roles with level enforcement.
 * - **DELETE**: Optionally deletes the user from Zitadel before removing from ArangoDB.
 *
 * Role assignment on creation:
 * - If `roles` is provided in the body (array of role _keys), each role is validated
 *   against the current user's maximum level before assignment.
 * - If `roles` is empty or not provided, the default role (guest) is assigned.
 *
 * All Zitadel operations are optional: if the ZitadelClient is null (e.g. in
 * development), the controller works against ArangoDB only.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UsersController extends DocumentsController
{
    /**
     * Creates a new UsersController instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Initialization properties. Supports:
     *                             - {@see self::ZITADEL_CLIENT}: ZitadelClient service ID or instance
     *                             - {@see self::USER_HAS_ROLES}: Edges service ID or instance
     *                             - {@see self::ROLES_MODEL}: Documents service ID or instance
     *                             - {@see self::USERS_MODEL}: Documents service ID or instance (for level resolution)
     *                             - {@see self::SESSIONS_MODEL}: Sessions Documents model (used by the DELETE cascade to revoke + anonymise the user's sessions).
     *                             - {@see self::DEFAULT_ROLE}: Default role name (default: 'guest')
     *                             - {@see self::PURGE_DISABLED_AFTER}: The days a disabled account is kept (optional).
     *                               With it, a user read alone says from when the account may be removed.
     *                             - {@see MediaRelation::HELD}, {@see MediaRelation::HELD_READER}: the media of the records held (optional)
     *                             - {@see MediaRelation::PORTRAITS}: the photo of the users (optional)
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

        $this->initializeInvitationsModel ( $init , $container )
             ->initializeRolesModel       ( $init , $container )
             ->initializeSessionsModel    ( $init , $container )
             ->initializeUserHasRoles     ( $init , $container )
             ->initializeUsersModel       ( $init , $container )
             ->initializeZitadelClient    ( $init , $container ) ;

        $this->initializePurgeDisabledAfter   ( $init )
             ->initializeRoleAssignment       ( $init )
             ->initializeUsersInvite          ( $init , $container )
             ->initializeUsersProfileCreation ( $init , $container )
             ->initializeMediaHeld            ( $container , $init )
             ->initializeMediaPortraits       ( $container , $init ) ;
    }

    use CurrentUserTrait              ,
        DisabledAccountRetentionTrait ,
        InvitationsModelTrait         ,
        JsonCreationTrait             ,
        LevelHierarchyGuardTrait      ,
        MediaHeldTrait                ,
        MediaPortraitTrait            ,
        SessionsRevokerTrait          ,
        UsersInvitationTrait          ,
        UsersProfileCreationTrait     ,
        UsersRoleAssignmentTrait      ,
        UsersZitadelSyncTrait         ,
        ZitadelClientTrait            ;

    /**
     * Creates a new user with Zitadel synchronization and role assignment.
     *
     * This method extends the standard POST flow with additional steps:
     *
     * 1. **Role validation**: If `roles` is provided in the body, each role is
     *    checked against the current user's maximum level.
     * 2. **Zitadel sync**: Links the user to an existing Zitadel account
     *    matched by email, or creates one. A user without a Zitadel id could
     *    never log in, so nothing is written when the Zitadel client is not
     *    configured (503) or when Zitadel gives no user id (502).
     * 3. **Role assignment**: Assigns the specified roles (or the default role
     *    if none specified) after creation.
     *
     * The steps after the insert read the new `_key` back from the JSON
     * response : a request asking for CBOR is refused with a 406 before
     * anything is written.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders.
     * @param array $init Optional settings for the model layer.
     *
     * @return mixed The created user document or an error response.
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
            $roleKeys = is_array( $body ) ? ( $body[ self::ROLES_KEY ] ?? null ) : null ;

            // sendInvitation defaults to true. To create a "dormant" user
            // (no invitation mail), the caller MUST send the key explicitly
            // as a JSON boolean false. A missing key or a coerced-falsy
            // shape (string "false", null, 0, ...) is a UI-side
            // serialisation bug — common JS patterns like
            // `sendInvitation: form.flag || undefined` silently drop the
            // false value, and `JSON.stringify` then omits the key, so
            // the API sees nothing and defaults to true.
            $sendInvitation = true ;

            if( is_array( $body ) && array_key_exists( self::SEND_INVITATION_KEY , $body ) )
            {
                if( !is_bool( $body[ self::SEND_INVITATION_KEY ] ) )
                {
                    return $this->fail
                    (
                        request  : $request ,
                        response : $response ,
                        code     : HttpStatusCode::UNPROCESSABLE_ENTITY ,
                        details  : self::SEND_INVITATION_KEY . ' must be a boolean'
                    ) ;
                }

                $sendInvitation = $body[ self::SEND_INVITATION_KEY ] ;
            }

            // ---- Step 0: Profile-based creation. When the body carries a
            // `profile` (+ `owner`), the profile drives the role and `owner`
            // is the person to link as the account's business identity. Both
            // go together — only one of the two is a 422.
            [ $profileRoleKeys , $ownerKey , $profileError ] = $this->resolveProfile( $body , $request , $response ) ;

            if( $profileError !== null )
            {
                return $profileError ;
            }

            if( $profileRoleKeys !== null )
            {
                // The profile already sets the role — refuse a competing roles[].
                if( is_array( $roleKeys ) && !empty( $roleKeys ) )
                {
                    return $this->fail
                    (
                        request  : $request ,
                        response : $response ,
                        code     : HttpStatusCode::UNPROCESSABLE_ENTITY ,
                        details  : '"profile" and "roles" are mutually exclusive — the profile already sets the role.' ,
                        options  : [ Output::REASON => ApiReason::PROFILE_SETS_THE_ROLE ]
                    ) ;
                }

                $roleKeys = $profileRoleKeys ;
            }

            // ---- Step 1: Validate requested roles against current user's level
            if( is_array( $roleKeys ) && !empty( $roleKeys ) )
            {
                $refusal = $this->validateRoleAssignment( $roleKeys , $request ) ;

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
            }

            // ---- Step 1b: Reject email collisions early.
            //
            // Without this, a duplicate email POST would either reach the
            // unique index on users.email and surface a generic 409 from
            // ArangoDB, or worse — bypass the index when sparse and create
            // a second Arango doc that points to the same Zitadel user
            // (Zitadel itself dedupes via findUserByEmail, but Arango does
            // not). Catching it here gives the UI a clear, actionable
            // message ("re-invite the existing user instead").
            $candidateEmail = is_array( $body ) ? ( $body[ Schema::EMAIL ] ?? null ) : null ;

            if( !empty( $candidateEmail ) )
            {
                $existing = $this->resolveExistingUserByEmail( (string) $candidateEmail ) ;

                if( $existing !== null )
                {
                    return $this->fail
                    (
                        request  : $request ,
                        response : $response ,
                        code     : HttpStatusCode::CONFLICT ,
                        details  : "A user already exists with email \"$candidateEmail\". Use POST /users/{id}/invite to re-send an invitation to that account instead of creating a new one." ,
                        options  : [ Output::REASON => ApiReason::EMAIL_ALREADY_USED ]
                    ) ;
                }
            }

            // ---- Step 1c: Reject a person who already has an account, before one is made in Zitadel.
            $ownerTaken = $this->failWhenOwnerIsTaken( $ownerKey , $request , $response ) ;

            if( $ownerTaken !== null )
            {
                return $ownerTaken ;
            }

            // Strip controller-only flags before delegating to the parent.
            // Neither key is a document field, leaving them in would trip
            // the payload validator and pollute the inserted document.
            if( is_array( $body ) && ( isset( $body[ self::ROLES_KEY ] ) || array_key_exists( self::SEND_INVITATION_KEY , $body ) || isset( $body[ self::PROFILE_KEY ] ) || isset( $body[ self::OWNER_KEY ] ) ) )
            {
                unset( $body[ self::ROLES_KEY ] , $body[ self::SEND_INVITATION_KEY ] , $body[ self::PROFILE_KEY ] , $body[ self::OWNER_KEY ] ) ;
                $request = $request->withParsedBody( $body ) ;
            }

            // ---- Step 2: Enrich the request with Zitadel data.
            // Comes after the checks above, so that a request the caller must
            // fix anyway gets its own 4xx first.
            if( !$this->zitadelClient )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::SERVICE_UNAVAILABLE ,
                    details  : 'Zitadel client is not configured' ,
                    options  : [ Output::REASON => ApiReason::ZITADEL_NOT_CONFIGURED ]
                ) ;
            }

            // `$zitadelState` is the state of an already-existing Zitadel
            // account that was matched by email (null when none was found
            // or a fresh account was just created).
            [ $request , $zitadelState , $zitadelRefused ] = $this->enrichWithZitadel( $request ) ;

            if( $zitadelRefused )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::BAD_GATEWAY ,
                    details  : 'Zitadel refused the user creation' ,
                    options  : [ Output::REASON => ApiReason::ZITADEL_REFUSED ]
                ) ;
            }

            // ---- Step 2b: Skip the auto-invitation when the matched Zitadel
            // account is already ACTIVE. Such a user has set their password
            // and can log in immediately, so an invitation (which drives the
            // first-password flow) would be redundant and confusing. This
            // overrides a defaulted/`true` sendInvitation; an explicit
            // sendInvitation:false has already opted out above.
            if( $sendInvitation && zitadelStateIsActive( $zitadelState ) )
            {
                $sendInvitation = false ;
                $this->logger?->info( 'POST /users: "' . maskEmailPartially( $candidateEmail ) . '" is already ACTIVE in Zitadel — auto-invitation skipped.' ) ;
            }

            // ---- Step 3: Delegate to parent POST (validation + insert)
            $result = parent::post( $request , $response , $args , $init ) ;

            // ---- Step 4: Assign roles if creation succeeded
            if( $result->getStatusCode() >= HttpStatusCode::OK && $result->getStatusCode() < HttpStatusCode::MULTIPLE_CHOICES )
            {
                $responseBody = json_decode( (string) $result->getBody() , false ) ;
                $userKey      = $responseBody->result->_key ?? null ;

                if( $userKey )
                {
                    if( is_array( $roleKeys ) && !empty( $roleKeys ) )
                    {
                        $this->assignRoles( $userKey , $roleKeys ) ;
                    }
                    else
                    {
                        $this->assignDefaultRole( $userKey ) ;
                    }

                    // ---- Step 4b: Attach the business identity when the user
                    // was created from a profile (`owner` = the linked person).
                    if( $ownerKey !== null )
                    {
                        $this->attachIdentity( $userKey , $ownerKey ) ;
                    }

                    // ---- Step 5: Auto-invitation (default, opt-out via sendInvitation:false)
                    if( $sendInvitation )
                    {
                        $this->dispatchAutoInvitation( $request , $response , $userKey ) ;
                    }

                    // ---- Step 6: Rebuild the response with the FULL-skin user.
                    // Refetched because `parent::post()` returns the raw insert
                    // payload (no `roles[]` / `permissions[]` yet — edges are
                    // attached only one step later) and the auto-invitation may
                    // have polluted the shared PSR-7 body. `successWithNewBody`
                    // swaps the body for a fresh stream then writes a single
                    // clean envelope.
                    $hydrated = $this->refetchHydratedUser( $userKey ) ;

                    if( $hydrated !== null )
                    {
                        $this->showMediaHeld( $request , $hydrated ) ;
                        $this->showMediaPortraits( $hydrated ) ;

                        return $this->successWithNewBody
                        (
                            $request ,
                            $result  ,
                            $hydrated ,
                            [ Output::URL => (string) $request?->getUri() ]
                        ) ;
                    }
                }
            }

            return $result ;
        }
        catch( Exception $e )
        {
            return $this->failFromException( $request , $response , $e ) ;
        }
    }

    /**
     * Updates a user, layering the auth-specific guards on top of the
     * generic `DocumentsController::patch` :
     *
     * - **superadmin immutability** : a user holding the canonical
     *   `superadmin` role cannot be mutated through the API except by
     *   themselves on their own record (PATCH `/me` or PATCH
     *   `/users/{moi}`). Destructive operations are reserved for the
     *   dedicated `bun auth:superadmin:*` CLI commands.
     * - **level hierarchy** : an actor whose `maxLevel` is not strictly
     *   greater than the target's `maxLevel` cannot mutate the target.
     *   Self-edits are exempt — without this exemption every
     *   self-PATCH would 403 because an actor is never strictly above
     *   themselves.
     * - **Zitadel identity sync** : when the body changes
     *   `givenName` / `familyName`, the OIDC profile is synced first.
     *   If Zitadel refuses, the parent PATCH is never executed and
     *   the caller gets a `502 zitadel_sync_failed`.
     *
     * The `status` field is rejected with a 400 at the validation rule layer
     * (`Rules::PROHIBITED` in `users.php` DI, which also lists `status` in the
     * PATCH payload so the rule can see it). Lifecycle changes go
     * through the dedicated `PATCH /users/{id}/status` route handled by {@see UserStatusController}.
     * The `email` field is rejected the same way ; email change is
     * handled by the dedicated routes `POST /me/email` and
     * `POST /users/{id}/email` (U3, shipped 2026-05-01 — see
     * `docs/fr/auth/email-change.md`).
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args     Route placeholders (expects 'id' key).
     * @param array         $init     Optional settings for the model layer.
     *
     * @return mixed The parent patch result.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable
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
            $id        = $args[ Arango::ID ] ?? null ;
            $body      = $request?->getParsedBody() ;
            $callerSub = $request?->getAttribute( RequestAttribute::USER_ID ) ;

            // Resolve the target with FULL skin once — used by the
            // superadmin immutability guard, the level hierarchy guard,
            // and the Zitadel identity sync. A missing target is left
            // to the parent PATCH so the standard 404 path is preserved.
            $current = $id !== null
                ? $this->resolveLevelHierarchyTarget( (string) $id )
                : null ;

            // Self-edit short-circuit: a user editing their own document
            // is exempt from the strict hierarchy rule (an actor's level
            // is never strictly above their own — without this exemption
            // every self-PATCH would 403). Lifecycle changes
            // (`status: disabled`) go through the dedicated
            // `PATCH /users/{id}/status` route, whose own anti-lockout
            // guard rejects self-disable.
            $isSelf =
                   $current !== null
                && $callerSub !== null
                && (string) ( $current->identifier ?? '' ) === (string) $callerSub ;

            // Superadmin immutability guard: a user that holds the
            // `superadmin` role is immutable through the public API,
            // even for another superadmin. The self-edit branch is
            // exempt — the owner of the account always retains write
            // access via PATCH `/me` (or PATCH `/users/{id}` on their
            // own record). Hard rule, not gated by permissions.
            if( !$isSelf && $current !== null )
            {
                if
                (
                    ( $denied = $this->ensureNotSuperadmin
                    (
                        $request ,
                        $response ,
                        $id ,
                        'Superadmin users cannot be modified via the API. The owner can edit through PATCH `/me`; destructive operations are reserved for the superadmin console commands.'
                    ) ) !== null
                )
                {
                    return $denied ;
                }
            }

            if( !$isSelf && ( $denied = $this->ensureLevelHierarchy( $request , $response , $current ) ) !== null )
            {
                return $denied ;
            }

            // Email is intentionally rejected by `Rules::PROHIBITED` in
            // the model PATCH rules block (see users.php DI) — the
            // standard 400 + body.errors.email will surface the
            // refusal. Email change goes through the dedicated routes
            // POST /me/email and POST /users/{id}/email (U3, shipped
            // 2026-05-01 — see docs/fr/auth/email-change.md).

            // Synchronise givenName / familyName to Zitadel before the
            // Arango update so the OIDC profile (login screen, mails,
            // claims) stays aligned with what the admin UI shows.
            //
            // Detection is a strict diff against the FULL-skin `$current`
            // already loaded above — no second model round-trip. We only
            // call Zitadel when a name field actually changed, the body
            // value passes basic length validation (1-100 chars, same
            // bound as the model `RULES` block), and the target carries
            // a Zitadel identifier (skip silently for legacy / synthetic
            // users provisioned without an OIDC counterpart).
            //
            // Failure ordering : Zitadel first ; if it refuses the update
            // we return 502 + `zitadel_sync_failed` and Arango is never
            // touched. The caller can retry once the OIDC layer recovers.
            $identityDenied = $this->syncIdentityToZitadel
            (
                request  : $request ,
                response : $response ,
                body     : $body ,
                current  : $current
            ) ;

            if( $identityDenied !== null )
            {
                return $identityDenied ;
            }

            return parent::patch( $request , $response , $args , $init ) ;
        }
        catch( Exception $e )
        {
            return $this->failFromException( $request , $response , $e ) ;
        }
    }

    /**
     * Deletes a user with Zitadel synchronization.
     *
     * Before delegating to the parent delete logic, this method retrieves the user
     * document to get the Zitadel identifier, and deletes the user from Zitadel
     * too. A user linked to Zitadel is not deleted at all when the Zitadel client
     * is not configured (503) : the account would stay on Zitadel with no row
     * left to find it by. A user never linked to Zitadel is deleted from Arango
     * alone.
     *
     * The Zitadel deletion is best-effort : when Zitadel refuses — or the account
     * is already gone — the Arango deletion goes on, which already cuts the
     * account off the API, and a warning says the account may stay on Zitadel.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders (expects 'id' key).
     * @param array $init Optional settings for the model layer.
     *
     * @return mixed The parent delete result.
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
            $id        = $args[ Arango::ID ] ?? null ;
            $callerSub = $request?->getAttribute( RequestAttribute::USER_ID ) ;

            // Resolve the target user once with FULL skin — used by the
            // self-delete guard, the level hierarchy guard and the
            // Zitadel cascade below. Goes through `$this->model` (the
            // users Documents model on this controller) so unit tests
            // can mock it like every other UsersController operation.
            $user = $id
                ? $this->model->get
                ([
                    Arango::VALUE => $id ,
                    Arango::SKIN  => Skin::FULL ,
                ])
                : null ;
            $identifier = $user->identifier ?? null ;

            // Self-delete guard: a user must not be able to delete their
            // own account — same lockout protection as the self-disable
            // guard on patch(). DELETE is irreversible, so this is even
            // more critical than the disable case.
            if
            (
                   $user !== null
                && $callerSub !== null
                && (string) ( $identifier ?? '' ) === (string) $callerSub
            )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : 'You cannot delete your own account' ,
                    options  : [ Output::REASON => ApiReason::CANNOT_DELETE_SELF ]
                ) ;
            }

            // Protected-user guard: refuse any DELETE on a user explicitly
            // flagged `protected: true`. Reserved for the bootstrap
            // superadmin and any future system account materialised via
            // the `auth:protect:user` command. Hard rule, not gated by
            // permissions.
            if( is_object( $user ) && isset( $user->protected ) && (bool) $user->protected === true )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : 'This user is protected and cannot be deleted' ,
                    options  : [ Output::REASON => ApiReason::PROTECTED_USER ]
                ) ;
            }

            // Superadmin immutability guard: a user that holds the
            // `superadmin` role can never be deleted through the public
            // API, even by another superadmin. The self-delete branch
            // is already rejected above, so we never apply this guard
            // to the caller's own document. Destructive operations on
            // a superadmin are reserved for the dedicated CLI command
            // `bun auth:superadmin:delete`.
            if( $user !== null )
            {
                if
                (
                    ( $denied = $this->ensureNotSuperadmin
                    (
                        $request ,
                        $response ,
                        $id ,
                        'Superadmin users cannot be deleted via the API. Use the superadmin delete console command.'
                    ) ) !== null
                )
                {
                    return $denied ;
                }
            }

            // Strict role-level hierarchy guard. Self-delete is already
            // rejected above, so we never run the comparison on the
            // caller's own document.
            if( ( $denied = $this->ensureLevelHierarchy( $request , $response , $user ) ) !== null )
            {
                return $denied ;
            }

            // Sync deletion with Zitadel before removing from ArangoDB. Comes
            // after the guards above, so that a request refused anyway gets
            // its own 4xx first.
            if( is_string( $identifier ) && $identifier !== '' )
            {
                if( !$this->zitadelClient )
                {
                    return $this->fail
                    (
                        request  : $request ,
                        response : $response ,
                        code     : HttpStatusCode::SERVICE_UNAVAILABLE ,
                        details  : 'Zitadel client is not configured' ,
                        options  : [ Output::REASON => ApiReason::ZITADEL_NOT_CONFIGURED ]
                    ) ;
                }

                // `deleteUser()` answers null on any failure, a 404 included :
                // the client has just logged the HTTP status of the refusal.
                if( $this->zitadelClient->deleteUser( $identifier ) === null )
                {
                    $this->logger?->warning( "Zitadel deleteUser($identifier) failed — the account may stay on Zitadel (already gone on a 404 : see the preceding `ZitadelClient: DELETE … → HTTP …` line). The Arango deletion goes on ; the cleanup command of the orphan Zitadel users removes a leftover account." ) ;
                }
            }

            // Cascade: soft-cancel any pending invitation targeting this user,
            // then revoke + anonymise every active session row.
            // Runs before the parent delete so a later ArangoDB failure still
            // leaves the invitation + session docs in a coherent state for
            // audit. No `revokeAllUserTokens` here : a deleted Zitadel account
            // has its IdP-side sessions terminated and cannot log in again, and
            // the `tokensInvalidBefore` cutoff is moot because the Arango user
            // row is removed in the next step. When Zitadel refused the deletion
            // the account may survive there, but without its Arango row the API
            // no longer resolves its `sub`.
            if( $id )
            {
                $this->cancelPendingInvitations( (string) $id ) ;
                $this->revokeActiveSessions
                (
                    (string) $id ,
                    reason    : SessionRevocationReason::USER_DELETED ,
                    anonymize : true
                ) ;
            }

            return parent::delete( $request , $response , $args , $init ) ;
        }
        catch( Exception $e )
        {
            return $this->failFromException( $request , $response , $e ) ;
        }
    }

    /**
     * Public proxy over the inherited
     * {@see \oihana\auth\controllers\traits\PermissionAuthorizerTrait::buildPermissionAuthorizer()}.
     *
     * The trait method is `protected` because most consumers stick to the
     * `beforeModelCall` hook (called by the framework, internal to the
     * controller). {@see MeController} however reaches through this
     * controller via DI delegation — same pattern as `PATCH /me` reusing
     * the Zitadel sync + payload validation pipeline of `PATCH /users/{id}`.
     *
     * Exposing the closure publicly lets `MeController::get()` apply the
     * exact same field-level gating to `GET /me` (so `me.roles:list` and
     * `me.permissions:list` work consistently with `users.roles:list` /
     * `users.permissions:list` on `GET /users/{id}`) without duplicating
     * the resolver / enforcer wiring on `MeController`.
     *
     * @param Request|null $request
     *
     * @return Closure|null
     */
    public function authorizerForRequest( ?Request $request ) : ?Closure
    {
        return $this->buildPermissionAuthorizer( $request ) ;
    }

    // =========================================================================
    // Protected
    // =========================================================================

    /**
     * Completes the users the model gave, before they are shown : the media of the records they hold, and their photo. A user read
     * alone also says from when the account may be removed.
     *
     * @param Request|null            $request The current request.
     * @param array<array-key, mixed> $init    The init array given to the model (by reference).
     * @param mixed                   $result  What the model gave (by reference).
     *
     * @return void
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) :void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        $this->showMediaHeld( $request , $result ) ;
        $this->showMediaPortraits( $result ) ;

        if( ( $init[ Arango::OPERATION ] ?? null ) === ModelOperation::GET )
        {
            $this->showPurgeAt( $result ) ;
        }
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Maps a caught exception to a {@see fail()} response while
     * preserving the HTTP status code carried by oihana `Error4xx` /
     * `Error5xx` exceptions (each passes its code to
     * `parent::__construct( $message , $code )`).
     *
     * Without this mapping, a `Error403` thrown by
     * {@see CapabilityFieldsTrait::filterCapabilityFields()} on a
     * forbidden field would be collapsed by the generic
     * `catch( Exception )` blocks into a 500 — masking the real
     * authorisation outcome from the client and from the audit log.
     *
     * Exceptions whose code falls outside the 4xx/5xx range
     * (typically `0` — the PHP `Exception` default) fall back to 500
     * so unexpected runtime failures still surface as Internal Server
     * Error.
     *
     * @param Request|null  $request  The request that failed.
     * @param Response|null $response The response to write.
     * @param Throwable     $e        What was thrown.
     *
     * @return Response|null The failure, with the status of the exception.
     */
    private function failFromException( ?Request $request , ?Response $response , Throwable $e ) :?Response
    {
        return $this->fail
        (
            request  : $request ,
            response : $response ,
            code     : HttpStatusCode::fromException( $e ) ,
            details  : $e->getMessage() ,
        ) ;
    }

    /**
     * Re-reads the freshly created user with FULL skin so the POST response
     * matches what the UI gets from GET /users/{id}.
     *
     * The vertex returned by `parent::post()` is the raw insert payload :
     * `roles[]` is empty because the `user_has_roles` edge is wired AFTER
     * the parent post, and `permissions[]` similarly. Re-fetching here
     * delivers the complete document the admin UI actually consumes — so a
     * "create user" flow can populate its details panel from the POST
     * response without an additional round trip.
     *
     * Failures fall back to null ; the caller then keeps the original
     * parent::post body, which is still a valid (if leaner) user document.
     *
     * @param string $userKey The `_key` of the user just created.
     *
     * @return object|null The hydrated user, or null on failure.
     */
    private function refetchHydratedUser( string $userKey ) :?object
    {
        try
        {
            return $this->model?->get
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $userKey ,
                Arango::SKIN  => Skin::FULL ,
            ]) ;
        }
        catch( Exception $e )
        {
            $this->logger?->warning( "refetchHydratedUser($userKey) failed: " . $e->getMessage() ) ;
            return null ;
        }
    }

    /**
     * Looks up an existing user by email. Returns the matching document (or
     * null when none) for the unicity pre-check on POST /users.
     *
     * Goes straight through the users model's `list` rather than `get` so we
     * stay independent of the controller's facet configuration. Anonymised
     * users (`email` cleared) are sparse-indexed and never match, which is
     * the desired behaviour : a re-creation after an anonymisation should
     * succeed (re-using the freed email slot) — though in practice the
     * anonymised user vertex typically holds the user's `_key` ownership
     * forever for audit and the email slot is intentionally re-usable.
     *
     * @param string $email
     * @return object|null The first matching user document, or null.
     *
     * @throws BindException
     */
    private function resolveExistingUserByEmail( string $email ) :?object
    {
        if( !$this->model || $email === '' )
        {
            return null ;
        }

        $binds   = [] ;
        $matches = $this->model->list
        ([
            AQL::CONDITIONS =>
            [
                equal( key( Schema::EMAIL , AQL::DOC ) , aqlBind( $email , $binds , 'candidateEmail' ) ) ,
            ] ,
            AQL::BINDS => $binds ,
            AQL::LIMIT => 1 ,
        ]) ;

        return $matches[ 0 ] ?? null ;
    }

    /**
     * Writes {@see User::$purgeAt} on a user : the date from which the account may be removed, null when no removal is planned.
     *
     * The user is left as it is when nothing can be said : the days are not configured, the answer did not read what tells it, or
     * the roles cannot be read. The answer is never refused for it.
     *
     * @param mixed $user The user. Anything but an object is left as it is.
     *
     * @return void
     */
    private function showPurgeAt( mixed $user ) :void
    {
        if( $this->purgeDisabledAfter === null || !is_object( $user ) )
        {
            return ;
        }

        $read     = get_object_vars( $user ) ;
        $disabled = ( $read[ User::STATUS ] ?? null ) === UserStatus::DISABLED ;
        $needed   = $disabled ? [ User::DISABLED_AT , Oihana::PROTECTED ] : [ User::STATUS ] ;

        if( array_any( $needed , static fn( string $field ) :bool => !array_key_exists( $field , $read ) ) )
        {
            return ;
        }

        try
        {
            $user->{ User::PURGE_AT } = $this->disabledAccountPurgeAt( $user ) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->warning( 'From when a disabled account may be removed cannot be told : ' . $exception->getMessage() ) ;
        }
    }
}
