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
use oihana\api\controllers\auth\traits\PolicyAttachmentValidationTrait;
use oihana\api\controllers\auth\traits\ServiceProtectionTrait;
use oihana\api\controllers\auth\traits\ZitadelServiceTrait;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\api\http\Refusal;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\traits\inject\InjectFilterTrait;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\medias\controllers\traits\MediaHeldDocumentsTrait;
use oihana\medias\enums\MediaRelation;

use oihana\exceptions\ValidationException;
use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\operators\equal;
use function oihana\core\strings\key;

use oihana\exceptions\BindException;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use xyz\oihana\schema\auth\Service;

use function oihana\auth\helpers\casbinSafeSubject;

/**
 * Controller for user self-service Service Account management.
 *
 * Allows authenticated users to create, list, view, delete, and rotate
 * keys of their own M2M Service Accounts.
 *
 * Creation flow: body contains `policies` array → the controller validates
 * that the caller possesses every permission contained in the requested
 * policies before proceeding. Requires permission `me.services:create`.
 *
 * All operations are scoped to the current user's services (owner filter).
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MeServicesController extends DocumentsController
{
    use ApiResolverTrait ;
    use CurrentUserTrait ;
    use ExpirationResolverTrait ;
    use InjectFilterTrait ;
    use JsonCreationTrait ;
    use MediaHeldDocumentsTrait ;
    use PolicyAttachmentValidationTrait ;
    use ServiceProtectionTrait ;
    use ZitadelServiceTrait ;

    /**
     * Initialization key for the self-service quota — the maximum number
     * of M2M services a user may own through `POST /me/services`.
     * Counts BOTH active and inactive services and includes the protected
     * ones (so a `protect` flip cannot bypass the cap). Wired from the
     * `[auth.services].selfServiceQuota` config entry. Default `5`.
     */
    public const string SELF_SERVICE_QUOTA = 'selfServiceQuota' ;

    /**
     * The materialised self-service quota.
     */
    protected int $selfServiceQuota = 5 ;

    /**
     * Creates a new MeServicesController instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports USERS_MODEL, ZITADEL_CLIENT, POLICIES_MODEL,
     *                             SERVICE_HAS_POLICIES, ENFORCER, DOMAIN,
     *                             SELF_SERVICE_QUOTA, APIS_MODEL, DEFAULT_IDENTIFIER,
     *                             DEFAULT_EXPIRATION, and {@see MediaRelation::HELD}
     *                             with {@see MediaRelation::HELD_READER} (optional).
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
        $this->initializeUsersModel                 ( $init , $container ) ;
        $this->initializeZitadelService             ( $init , $container ) ;
        $this->initializePolicyAttachmentValidation ( $init , $container ) ;
        $this->initializeMediaHeld                  ( $container , $init ) ;

        $quota = $init[ self::SELF_SERVICE_QUOTA ] ?? null ;

        if( is_int( $quota ) && $quota > 0 )
        {
            $this->selfServiceQuota = $quota ;
        }
    }

    /**
     * Lists the current user's services.
     *
     * Injects an owner filter to scope results to the authenticated user.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders.
     * @param array $init Optional settings for the model layer.
     *
     * @return mixed The filtered list result.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    public function list
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        $userKey = $this->resolveUserKey( $this->getCurrentUserId( $request ) ) ;

        if( !$userKey )
        {
            return $this->fail( request: $request , response: $response , code: HttpStatusCode::UNAUTHORIZED , details: 'User not found' ) ;
        }

        $this->injectFilter( $init , Schema::OWNER , $userKey ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }

    /**
     * Gets a single service with ownership check.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders (expects 'id' key).
     * @param array $init Optional settings.
     *
     * @return mixed The service or 403 if not owned.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    public function get
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        $error = $this->checkOwnership( $request , $response , $args ) ;

        if( $error !== null )
        {
            return $error ;
        }

        return parent::get( $request , $response , $args , $init ) ;
    }

    /**
     * Creates a new M2M Service Account for the current user.
     *
     * Body shape: `{ name, policies: [42, 67] }`. The controller validates
     * that the caller possesses every permission contained in the requested
     * policies before proceeding. Requires permission `me.services:create`.
     *
     * An optional `expiresAt` is read as on `POST /services` : an ISO 8601
     * date-time or duration, a 400 when it is neither, the default duration
     * when it is missing. The service belongs to the active API, whatever
     * `isPartOf` the body names.
     *
     * Answers 406 before anything is written when the request asks for CBOR,
     * 503 when the Zitadel client is not configured, and 502 when Zitadel
     * refuses the creation — the row is then deleted again (see
     * {@see ZitadelServiceTrait::completeServiceCreation()}).
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders.
     * @param array $init Optional settings.
     *
     * @return mixed The response with keyfile injected (once).
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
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

            $userId  = $this->getCurrentUserId( $request ) ;
            $userKey = $this->resolveUserKey( $userId ) ;

            if( !$userKey )
            {
                return $this->fail( request: $request , response: $response , code: HttpStatusCode::UNAUTHORIZED , details: 'User not found' ) ;
            }

            if( !$this->zitadelClient )
            {
                return $this->failZitadelNotConfigured( $request , $response ) ;
            }

            $body     = $request?->getParsedBody() ?? [] ;
            $policies = $body[ Service::POLICIES ] ?? null ;

            if( empty( $policies ) || !is_array( $policies ) )
            {
                return $this->fail( request: $request , response: $response , code: HttpStatusCode::BAD_REQUEST , details: 'Request must contain a non-empty "policies" array' ) ;
            }

            if( $this->enforcer && !$this->enforcer->enforce( casbinSafeSubject( (string) $userId ) , $this->domain , '/me/services' , HttpMethod::POST ) )
            {
                return $this->fail( request: $request , response: $response , code: HttpStatusCode::FORBIDDEN , details: 'Permission denied for service creation' , options: [ Output::REASON => ApiReason::PERMISSION_DENIED ] ) ;
            }

            $expiresAt = $body[ Service::EXPIRES_AT ] ?? null ;

            if( $expiresAt !== null && $expiresAt !== '' && !$this->isResolvableExpiration( $expiresAt ) )
            {
                return $this->failUnreadableExpiration( $request , $response ) ;
            }

            // Self-service quota — caps the number of M2M services a
            // single user can own through this endpoint. Counts BOTH active
            // and inactive services, including protected ones, so an admin
            // who protects a service on the user's behalf cannot bypass the
            // quota. Admins bypass this guard entirely by going through
            // POST /services (a different controller).
            $quotaRefusal = $this->checkSelfServiceQuota( $userKey ) ;

            if( $quotaRefusal !== null )
            {
                return $this->fail
                (
                    request  : $request ,
                    response : $response ,
                    code     : HttpStatusCode::FORBIDDEN ,
                    details  : $quotaRefusal->details ,
                    options  : $quotaRefusal->options()
                ) ;
            }

            $policyRefusal = $this->validatePolicyAttachmentPermissions( (string) $userId , $policies ) ;

            if( $policyRefusal !== null )
            {
                return $this->fail( request: $request , response: $response , code: HttpStatusCode::FORBIDDEN , details: $policyRefusal->details , options: $policyRefusal->options() ) ;
            }

            $policyKeys = $policies ;

            // Force owner, active and the createdBy audit field. The Zitadel
            // sub of the current user is used as createdBy so the audit trail
            // is consistent with the admin path (which also writes the
            // caller's sub) — see ServicesController::post().
            $body[ Schema::OWNER       ] = $userKey ;
            $body[ Schema::ACTIVE      ] = true ;
            $body[ Service::CREATED_BY ] = (string) $userId ;

            // The deadline and the parent API are written by the server : an absolute UTC date, and the key of the active API.
            // Without one, the field is left out : what the body says is never stored as is.
            unset( $body[ Service::EXPIRES_AT ] , $body[ Schema::IS_PART_OF ] ) ;

            $resolvedExpiresAt = $this->resolveExpiresAt( $expiresAt ) ;

            if( $resolvedExpiresAt !== null )
            {
                $body[ Service::EXPIRES_AT ] = $resolvedExpiresAt ;
            }

            $apiKey = $this->resolveApiKey( null ) ;

            if( $apiKey !== null )
            {
                $body[ Schema::IS_PART_OF ] = $apiKey ;
            }

            // Remove policies from body (not stored as document fields — attached via edges)
            unset( $body[ Service::POLICIES ] ) ;

            $request = $request->withParsedBody( $body ) ;

            // Create in ArangoDB
            $result = parent::post( $request , $response , $args , $init ) ;

            if
            (
                   $result instanceof Response
                && $result->getStatusCode() >= HttpStatusCode::OK
                && $result->getStatusCode() <  HttpStatusCode::MULTIPLE_CHOICES
            )
            {
                $result = $this->completeServiceCreation
                (
                    $request ,
                    $result ,
                    is_string( $body[ Schema::NAME ] ?? null ) ? $body[ Schema::NAME ] : self::UNNAMED_SERVICE ,
                    $policyKeys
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
     * Deletes a service with ownership check and Zitadel sync.
     *
     * Answers 503 and deletes nothing when the service has a Zitadel
     * account and the Zitadel client is not configured.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders.
     * @param array $init Optional settings.
     *
     * @return mixed 403 if not owned, 503 if Zitadel is needed and not
     *               configured, otherwise the parent result.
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
            $error = $this->checkOwnership( $request , $response , $args ) ;

            if( $error !== null )
            {
                return $error ;
            }

            $refusal = $this->refuseProtectedService( $request , $response , $args , self::VERB_DELETE ) ;

            if( $refusal !== null )
            {
                return $refusal ;
            }

            // Delete from Zitadel
            $id      = $args[ Arango::ID ] ?? null ;
            $service = $id ? $this->model->get([ Arango::VALUE => $id ]) : null ;

            if( is_object( $service ) )
            {
                if( !$this->zitadelClient && $this->isLinkedToZitadel( $service ) )
                {
                    return $this->failZitadelNotConfigured( $request , $response ) ;
                }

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
     * Updates one of the current user's M2M services.
     *
     * Gated by the dedicated permission `me.services:update`, which is
     * NOT granted by default to user-base / guest — an operator must
     * explicitly attribute it. Body fields are limited by the PATCH
     * payload whitelist in {@see meServices.php} : `name`, `description`,
     * `additionalType`, `allowedIPs`, `metadata`, `active`. Server-written
     * audit fields (`createdBy`, `disabledAt`, `disabledBy`,
     * `disabledReason`, `lastSeenIP`, `lastUsedAt`), the immutable
     * `owner`, and the protected flag are silently dropped by `PayloadsTrait`.
     *
     * Ownership is enforced first ; protected services cannot be
     * deactivated even by their owner (matching the admin path semantics).
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array         $args     Route placeholders (expects 'id' key).
     * @param array         $init     Optional settings for the model layer.
     *
     * @return mixed 403 on ownership / protection failure, otherwise the
     *               parent patch result.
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
            $error = $this->checkOwnership( $request , $response , $args ) ;

            if( $error !== null )
            {
                return $error ;
            }

            $refusal = $this->isDeactivation( $request?->getParsedBody() )
                     ? $this->refuseProtectedService( $request , $response , $args , self::VERB_DEACTIVATE )
                     : null ;

            if( $refusal !== null )
            {
                return $refusal ;
            }

            $before = $this->serviceBeforeChange( $args ) ;
            $result = parent::patch( $request , $response , $args , $init ) ;

            $this->alertServiceChange( $args , $before , $result ) ;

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
     * Rotates the keyfile for a service with ownership check.
     *
     * @param Request|null $request The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     * @param array $args Route placeholders.
     * @param array $init Optional settings.
     *
     * @return mixed A response with the new keyfile.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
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
            $error = $this->checkOwnership( $request , $response , $args ) ;

            if( $error !== null )
            {
                return $error ;
            }

            return $this->performKeyRotation( $request , $response , $args ) ;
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
     * Counts the M2M services owned by the user and returns a 403-
     * suitable reason when the self-service quota would be exceeded.
     *
     * Uses LIMIT $quota + 1 so the query short-circuits as soon as the
     * threshold is reached — the count never has to load the whole
     * collection. Counts every owned service (active OR inactive,
     * protected OR not) so a `protect` flip cannot be used to bypass
     * the cap.
     *
     * Returns null silently when the quota is set to a non-positive
     * value (effectively disabled).
     *
     * @param string $userKey The owner's `_key`.
     *
     * @return Refusal|null Why the service is refused, or null when free to proceed.
     *
     * @throws BindException
     */
    private function checkSelfServiceQuota( string $userKey ) :?Refusal
    {
        if( $this->selfServiceQuota <= 0 )
        {
            return null ;
        }

        $binds = [] ;
        $owned = $this->model->list
        ([
            AQL::CONDITIONS =>
            [
                equal( key( Schema::OWNER , AQL::DOC ) , aqlBind( $userKey , $binds , 'quotaOwnerKey' ) ) ,
            ] ,
            AQL::BINDS => $binds ,
            AQL::LIMIT => $this->selfServiceQuota + 1 ,
        ]) ?? [] ;

        if( count( $owned ) < $this->selfServiceQuota )
        {
            return null ;
        }

        return new Refusal
        (
            ApiReason::SERVICE_LIMIT_REACHED ,
            sprintf( 'Maximum services limit reached (%d). Delete an existing service before creating a new one.' , $this->selfServiceQuota ) ,
            [ ApiRefusalField::LIMIT => $this->selfServiceQuota ]
        ) ;
    }

    /**
     * Checks that the service belongs to the current user.
     *
     * Every refusal is written on the response the route received : 401 without a
     * known caller, 400 without a service id, 404 for an unknown service, 403 for
     * the service of someone else.
     *
     * @param Request|null $request The PSR-7 request.
     * @param Response|null $response The PSR-7 response the route received.
     * @param array $args Route arguments (expects the `id` key).
     *
     * @return Response|null The refusal, or null when the caller owns the service.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function checkOwnership( ?Request $request , ?Response $response , array $args ) :?Response
    {
        $userKey = $this->resolveUserKey( $this->getCurrentUserId( $request ) ) ;

        if( !$userKey )
        {
            return $this->fail( request: $request , response: $response , code: HttpStatusCode::UNAUTHORIZED , details: 'User not found' ) ;
        }

        $id = $args[ Arango::ID ] ?? null ;

        if( !$id )
        {
            return $this->fail( request: $request , response: $response , code: HttpStatusCode::BAD_REQUEST , details: 'Missing service id' ) ;
        }

        $service = $this->model->get([ Arango::VALUE => $id ]) ;

        if( !$service )
        {
            return $this->fail( request: $request , response: $response , code: HttpStatusCode::NOT_FOUND , details: 'Service not found' ) ;
        }

        if( ( $service->owner ?? null ) !== $userKey )
        {
            return $this->fail( request: $request , response: $response , code: HttpStatusCode::FORBIDDEN , details: 'This service does not belong to you' , options: [ Output::REASON => ApiReason::SERVICE_NOT_OWNED ] ) ;
        }

        return null ;
    }
}
