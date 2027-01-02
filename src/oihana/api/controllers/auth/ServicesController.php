<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Exception;

use oihana\api\controllers\auth\traits\ApiResolverTrait;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\ExpirationResolverTrait;
use oihana\api\controllers\auth\traits\JsonCreationTrait;
use oihana\api\controllers\auth\traits\LevelHierarchyGuardTrait;
use oihana\api\controllers\auth\traits\PolicyAttachmentValidationTrait;
use oihana\api\controllers\auth\traits\ServiceOwnerStatusTrait;
use oihana\api\controllers\auth\traits\ServiceProtectionTrait;
use oihana\api\controllers\auth\traits\ZitadelServiceTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\enums\ModelOperation;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\exceptions\BindException;
use oihana\exceptions\ValidationException;
use oihana\medias\controllers\traits\MediaHeldTrait;
use oihana\medias\enums\MediaRelation;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;

use Throwable;

use xyz\oihana\schema\auth\Service;

/**
 * Controller for managing Service Accounts (Zitadel Machine Users) with
 * immutability flag and IdP synchronization.
 *
 * Extends the generic DocumentsController to add business rules:
 * - Services marked `protected: true` cannot be deleted or deactivated
 *   — see {@see ServiceProtectionTrait}
 * - POST creates the Machine User + grants it audience-only on the project
 *   + mints its first User Key, and returns the keyfile (RSA private
 *   key + IdP metadata, exposed once) — see {@see ZitadelServiceTrait}
 * - POST normalizes the body's `isPartOf` field, falling back on the
 *   active API identifier (`[auth.api]`) when missing — see
 *   {@see ApiResolverTrait}
 * - DELETE removes the Service Account from Zitadel (cascades User Keys
 *   and project grants on the IdP side)
 * - rotateKey() mints a fresh User Key and deletes the earlier ones
 *   (best-effort)
 * - If body contains `policies`, they are attached after creation
 * - PATCH, DELETE and rotateKey() ask the caller to be above the account
 *   that owns the service, unless the service is their own
 *   — see {@see LevelHierarchyGuardTrait}
 * - A service read says the state of the account that owns it
 *   — see {@see ServiceOwnerStatusTrait}
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class ServicesController extends DocumentsController
{
    use ApiResolverTrait ;
    use CurrentUserTrait ;
    use ExpirationResolverTrait ;
    use JsonCreationTrait ;
    use LevelHierarchyGuardTrait ;
    use MediaHeldTrait ;
    use PolicyAttachmentValidationTrait ;
    use ServiceOwnerStatusTrait ;
    use ServiceProtectionTrait ;
    use ZitadelServiceTrait ;

    /**
     * The reason written on a service an administrator disables without giving one.
     */
    public const string DISABLED_REASON_ADMIN_REVOKED = 'admin_revoked' ;

    /**
     * The reason written on a service whose owner was removed : it never works again.
     */
    public const string DISABLED_REASON_OWNER_DELETED = 'owner_deleted' ;

    /**
     * Name of the body field that carries the parent API reference.
     */
    protected const string FIELD_IS_PART_OF = 'isPartOf' ;

    /**
     * Name of the body field that carries the optional expiration deadline.
     */
    protected const string FIELD_EXPIRES_AT = 'expiresAt' ;

    /**
     * Creates a new ServicesController instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports the parent `DocumentsController` keys plus:
     *                             - {@see ApiResolverTrait::APIS_MODEL}: service ID or instance of the `apis` Documents model
     *                             - {@see ApiResolverTrait::DEFAULT_IDENTIFIER}: identifier of the active API (from `[auth.api]`)
     *                             - {@see self::USERS_MODEL}: the `users` Documents model, for the level and the state of the owner
     *                             - {@see MediaRelation::HELD}, {@see MediaRelation::HELD_READER}: the media of the records held (optional)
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

        $this->initializeApiResolver                ( $init , $container ) ;
        $this->initializeDefaultExpiration          ( $init ) ;
        $this->initializeZitadelService             ( $init , $container ) ;
        $this->initializeUsersModel                 ( $init , $container ) ;
        $this->initializePolicyAttachmentValidation ( $init , $container ) ;
        $this->initializeMediaHeld                  ( $container , $init ) ;
    }

    /**
     * Creates a new Service Account with Zitadel sync.
     *
     * Answers 406 before anything is written when the request asks for
     * CBOR — the end of the creation reads the response back as JSON — and
     * 503 when the Zitadel client is not configured. After successful
     * creation in ArangoDB:
     * 1. The Service Account is created in Zitadel (Machine User +
     *    project grant audience-only + first User Key) — when Zitadel
     *    refuses, the row is deleted again and the answer is a 502
     * 2. If body contains `policies`, they are attached via edges
     * 3. The response includes the keyfile (RSA private key + metadata,
     *    displayed once)
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args     Route placeholders.
     * @param array         $init     Optional settings for the model layer.
     *
     * @return mixed The response with keyfile injected.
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

            if( !$this->zitadelClient )
            {
                return $this->failZitadelNotConfigured( $request , $response ) ;
            }

            if( $request !== null )
            {
                $payload = $request->getParsedBody() ;
                $payload = is_array( $payload ) ? $payload : [] ;

                $expiresAt = $payload[ self::FIELD_EXPIRES_AT ] ?? null ;

                if( $expiresAt !== null && $expiresAt !== '' && !$this->isResolvableExpiration( $expiresAt ) )
                {
                    return $this->failUnreadableExpiration( $request , $response ) ;
                }

                $resolved = $this->resolveApiKey( $payload[ self::FIELD_IS_PART_OF ] ?? null ) ;

                if( $resolved !== null )
                {
                    $payload[ self::FIELD_IS_PART_OF ] = $resolved ;
                }

                // Server-written audit field : the caller's Zitadel sub.
                // Overwrites any body-supplied value so the operator cannot
                // forge `createdBy` to point at someone else.
                $callerSub = $request->getAttribute( RequestAttribute::USER_ID ) ;

                if( is_string( $callerSub ) && $callerSub !== '' )
                {
                    $payload[ Service::CREATED_BY ] = $callerSub ;
                }

                // Dual-format expiration : the body may carry either an ISO
                // 8601 absolute datetime (e.g. `2027-01-01T00:00:00Z`) or an
                // ISO 8601 duration relative to "now" (e.g. `P30D`, `P1Y`).
                // The trait resolves either shape into a normalised UTC ISO
                // datetime and applies the configured default duration
                // (instance member `$this->defaultExpiration`, wired from
                // `[auth.services].defaultExpiration`) when the body
                // omits the field. Storage stays a single absolute datetime
                // so the M2M middleware `strtotime` comparison is unaffected.
                $resolvedExpiresAt = $this->resolveExpiresAt
                (
                    $payload[ self::FIELD_EXPIRES_AT ] ?? null
                ) ;

                if( $resolvedExpiresAt !== null )
                {
                    $payload[ self::FIELD_EXPIRES_AT ] = $resolvedExpiresAt ;
                }
                else
                {
                    unset( $payload[ self::FIELD_EXPIRES_AT ] ) ;
                }

                $request = $request->withParsedBody( $payload ) ;

                // Level hierarchy guard on the future owner. Runs before
                // parent::post() so the row never lands when the level
                // check denies the action ; the body validation rules
                // (REQUIRED + USERS_HAS_USER) still surface a 422 if the
                // owner is missing or unknown — the guard short-circuits
                // only when the owner exists AND outranks the caller.
                $ownerKey = $payload[ Schema::OWNER ] ?? null ;

                if( is_string( $ownerKey ) && $ownerKey !== '' )
                {
                    $owner = $this->resolveLevelHierarchyTarget( $ownerKey ) ;

                    if( $owner !== null )
                    {
                        $denied = $this->ensureLevelHierarchy( $request , $response , $owner ) ;

                        if( $denied !== null )
                        {
                            return $denied ;
                        }
                    }
                }

                // MODE_POLICY anti-escalation guard on inline policies. The
                // admin must hold every (object, action) contained in each
                // policy they attach via the body — otherwise the freshly
                // created M2M token would inherit permissions the admin
                // does not personally hold (indirect escalation).
                // Mirrors the AuthEdgesController MODE_POLICY check that
                // already protects POST /services/{id}/policies/{targetId}.
                $inlinePolicies = $payload[ Service::POLICIES ] ?? null ;

                if
                (
                       is_array( $inlinePolicies )
                    && !empty( $inlinePolicies )
                    && is_string( $callerSub )
                    && $callerSub !== ''
                )
                {
                    $policyRefusal = $this->validatePolicyAttachmentPermissions
                    (
                        $callerSub ,
                        $inlinePolicies
                    ) ;

                    if( $policyRefusal !== null )
                    {
                        return $this->fail
                        (
                            request  : $request ,
                            response : $response ,
                            code     : HttpStatusCode::FORBIDDEN ,
                            details  : $policyRefusal->details ,
                            options  : $policyRefusal->options()
                        ) ;
                    }
                }
            }

            $body = $request?->getParsedBody() ;

            // The policies are attached through edges once the service exists :
            // they are not a field of its row, whatever the payload whitelist says.
            if( $request !== null && is_array( $body ) && array_key_exists( Service::POLICIES , $body ) )
            {
                $row = $body ;
                unset( $row[ Service::POLICIES ] ) ;
                $request = $request->withParsedBody( $row ) ;
            }

            $result = parent::post( $request , $response , $args , $init ) ;

            if
            (
                   $result instanceof Response
                && $result->getStatusCode() >= HttpStatusCode::OK
                && $result->getStatusCode() <  HttpStatusCode::MULTIPLE_CHOICES
            )
            {
                $body = is_array( $body ) ? $body : [] ;

                $result = $this->completeServiceCreation
                (
                    $request ,
                    $result ,
                    is_string( $body[ Schema::NAME ] ?? null ) ? $body[ Schema::NAME ] : self::UNNAMED_SERVICE ,
                    is_array( $body[ Service::POLICIES ] ?? null ) ? $body[ Service::POLICIES ] : []
                ) ;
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

    /**
     * Deletes one or more services with protection check and Zitadel sync.
     *
     * Answers 503 and deletes nothing when one of the services has a
     * Zitadel account and the Zitadel client is not configured : the
     * account would stay on Zitadel with no row left to find it by. A
     * service with no Zitadel account is deleted as usual.
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args     Route placeholders (expects 'id' key).
     * @param array         $init     Optional settings for the model layer.
     *
     * @return mixed A 403 response if the service is protected or its owner is not below the caller,
     *               a 503 if Zitadel is needed and not configured, otherwise the parent result.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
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
            $refusal = $this->refuseProtectedService( $request , $response , $args , self::VERB_DELETE )
                    ?? $this->refuseOwnerOutOfReach ( $request , $response , $args ) ;

            if( $refusal !== null )
            {
                return $refusal ;
            }

            // Delete from Zitadel before ArangoDB
            $id       = $args[ Arango::ID ] ?? null ;
            $services = [] ;

            if( $id )
            {
                $ids = is_array( $id ) ? $id : [ $id ] ;

                foreach( $ids as $serviceId )
                {
                    $service = $this->model->get([ Arango::VALUE => $serviceId ]) ;

                    if( is_object( $service ) )
                    {
                        $services[] = $service ;
                    }
                }
            }

            if( !$this->zitadelClient && array_any( $services , fn( object $service ) :bool => $this->isLinkedToZitadel( $service ) ) )
            {
                return $this->failZitadelNotConfigured( $request , $response ) ;
            }

            foreach( $services as $service )
            {
                $this->deleteServiceFromZitadel( $service ) ;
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
     * Updates a service with protection check on deactivation.
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args     Route placeholders (expects 'id' key).
     * @param array         $init     Optional settings for the model layer.
     *
     * @return mixed A 403 response if trying to deactivate a protected service or if its owner is not below the caller,
     *               otherwise the parent result.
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
            $body         = $request?->getParsedBody() ;
            $isDeactivate = $this->isDeactivation( $body ) ;
            $refusal      = $isDeactivate
                          ? $this->refuseProtectedService( $request , $response , $args , self::VERB_DEACTIVATE )
                          : null ;
            $refusal    ??= $this->refuseOwnerOutOfReach( $request , $response , $args ) ;

            if( $refusal !== null )
            {
                return $refusal ;
            }

            if( is_array( $body ) && array_key_exists( self::FIELD_EXPIRES_AT , $body ) )
            {
                $expiresAt = $body[ self::FIELD_EXPIRES_AT ] ;

                if( $expiresAt !== null && $expiresAt !== '' && !$this->isResolvableExpiration( $expiresAt ) )
                {
                    return $this->failUnreadableExpiration( $request , $response ) ;
                }

                $body    = $this->prepareExpirationPatch( $body ) ;
                $request = $request->withParsedBody( $body ) ;
            }

            $before = $this->serviceBeforeChange( $args ) ;
            $result = parent::patch( $request , $response , $args , $init ) ;

            $this->alertServiceChange( $args , $before , $result ) ;

            // Server-written audit fields when the admin deactivates a service.
            // Runs only when parent::patch succeeded (no audit row on 4xx)
            // and only when the body actually carries `active: false` —
            // a rename of an already-inactive service does not retag the audit.
            if
            (
                   $isDeactivate
                && $result instanceof Response
                && $result->getStatusCode() < HttpStatusCode::BAD_REQUEST
            )
            {
                $serviceKey = $args[ Arango::ID ] ?? null ;

                if( is_string( $serviceKey ) && $serviceKey !== '' )
                {
                    $callerSub = $request->getAttribute( RequestAttribute::USER_ID ) ;
                    $reason    = is_string( $body[ Service::DISABLED_REASON ] ?? null )
                        ? $body[ Service::DISABLED_REASON ]
                        : self::DISABLED_REASON_ADMIN_REVOKED ;

                    try
                    {
                        $this->model->update
                        ([
                            Arango::KEY   => Schema::_KEY ,
                            Arango::VALUE => $serviceKey ,
                            Arango::DOC   =>
                            [
                                Service::DISABLED_AT     => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
                                Service::DISABLED_BY     => is_string( $callerSub ) ? $callerSub : null ,
                                Service::DISABLED_REASON => $reason ,
                            ] ,
                        ]) ;
                    }
                    catch( Throwable $e )
                    {
                        $this->logger?->warning( "Failed to write disable audit fields on service $serviceKey: " . $e->getMessage() ) ;
                    }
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

    /**
     * Rotates the keyfile for a service.
     *
     * Mints a fresh User Key on the underlying Machine User and deletes
     * the earlier ones (best-effort — the new key is served even when one
     * of them could not be deleted, and the answer tells it). Service
     * Accounts rotate a JSON keyfile, not a `client_secret`. The failure
     * statuses (404, 503, 409, 502) are those of
     * {@see ZitadelServiceTrait::performKeyRotation()}.
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args     Route placeholders (expects 'id' key).
     * @param array         $init     Optional settings.
     *
     * @return mixed A response with the new keyfile, or a 403 if the owner of the service is not below the caller.
     */
    public function rotateKey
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
            return $this->refuseOwnerOutOfReach( $request , $response , $args )
                ?? $this->performKeyRotation   ( $request , $response , $args ) ;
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
     * Completes the services the model gave, before they are shown : the media of the policies they hold, and the state of the
     * account that owns them.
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

        if( in_array( $init[ Arango::OPERATION ] ?? null , [ ModelOperation::GET , ModelOperation::LIST ] , true ) )
        {
            $this->showOwnerStatus( $result ) ;
        }
    }

    /**
     * Prepares the `expiresAt` of a PATCH body : a date or a duration is
     * resolved, an explicit null is kept, an empty value leaves the field out.
     *
     * An unreadable value never reaches this method : `patch()` refuses it first.
     *
     * - `null` : kept as is. The field is flagged `Arango::KEEP_NULL` in the
     *   PATCH payload, so the null reaches the document and removes the
     *   expiration — the service is then valid until disabled or deleted.
     * - An ISO 8601 date or duration : resolved to an absolute UTC datetime,
     *   as on POST.
     * - An empty string : removed from the body, the stored value stays.
     *
     * No fallback to the configured default duration here : a PATCH is
     * partial, a body omitting `expiresAt` must leave the stored value
     * untouched. The empty string passed to the resolver disables that
     * fallback for this call.
     *
     * @param array<array-key, mixed> $body A PATCH body carrying the `expiresAt` key.
     *
     * @return array<array-key, mixed> The body, its `expiresAt` resolved, kept null or removed.
     */
    protected function prepareExpirationPatch( array $body ) :array
    {
        if( $body[ self::FIELD_EXPIRES_AT ] === null )
        {
            return $body ;
        }

        $resolvedExpiresAt = $this->resolveExpiresAt( $body[ self::FIELD_EXPIRES_AT ] , '' ) ;

        if( $resolvedExpiresAt !== null )
        {
            $body[ self::FIELD_EXPIRES_AT ] = $resolvedExpiresAt ;
        }
        else
        {
            unset( $body[ self::FIELD_EXPIRES_AT ] ) ;
        }

        return $body ;
    }

    /**
     * The 403 answered when one of the targeted services belongs to an account the caller is not above.
     *
     * The caller keeps their own services in hand. A service without an owner, or whose owner is gone, is not judged.
     *
     * @param Request|null            $request  The PSR-7 request, whose `id` query parameter lists the ids without a route id.
     * @param Response|null           $response The PSR-7 response the route received.
     * @param array<array-key, mixed> $args     Route arguments (expects `Arango::ID`, scalar or list).
     *
     * @return Response|null The refusal, or null when every targeted service is within reach.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function refuseOwnerOutOfReach( ?Request $request , ?Response $response , array $args ) :?Response
    {
        foreach( $this->deletedIds( $request , $args ) as $serviceId )
        {
            $service = $this->model->get([ Arango::VALUE => $serviceId ]) ;
            $owner   = is_object( $service ) ? ( $service->{ Schema::OWNER } ?? null ) : null ;

            if( !is_string( $owner ) || $owner === '' )
            {
                continue ;
            }

            $refusal = $this->ensureAccountHierarchy( $request , $response , $owner ) ;

            if( $refusal !== null )
            {
                return $refusal ;
            }
        }

        return null ;
    }
}
