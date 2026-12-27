<?php

namespace oihana\api\controllers\auth\traits;

use DI\Container;

use oihana\api\enums\ApiReason;
use oihana\arango\auth\traits\edges\ServiceHasPoliciesTrait;
use oihana\arango\auth\traits\models\PoliciesModelTrait;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\exceptions\http\Error409;
use oihana\zitadel\enums\ZitadelScope;
use oihana\zitadel\schema\constants\Zitadel;
use oihana\zitadel\traits\ZitadelClientTrait;

use xyz\oihana\schema\auth\Keyfile;
use xyz\oihana\schema\auth\Session;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use Slim\Psr7\Factory\StreamFactory;

use Throwable;

use xyz\oihana\schema\constants\Oihana;

/**
 * Shared trait for service Zitadel synchronization.
 *
 * Used by both ServicesController (admin) and MeServicesController (user).
 * Provides methods to create/delete Service Accounts (Machine Users) in
 * Zitadel, rotate keys, attach policies, and inject the keyfile in
 * responses.
 *
 * A Service Account is a Machine User (the OAuth client that mints
 * tokens via `private_key_jwt` + RFC 7523), not an audience validator.
 * Creation is therefore a three-call sequence — create the Machine
 * User, grant it on the project audience-only, then mint its first
 * User Key. Rotation is composed of `createUserKey` + `deleteUserKey`
 * since Zitadel does not expose a single rotate endpoint for User Keys.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait ZitadelServiceTrait
{
    use PoliciesModelTrait      ,
        ServiceHasPoliciesTrait ,
        ZitadelClientTrait      ;

    /**
     * Initialization key for the API base URL — used to enrich the
     * outgoing keyfile so the consumer side can build an
     * `M2MApiClient` from it without any additional configuration.
     */
    public const string API_BASE_URL = 'apiBaseUrl' ;

    /**
     * Initialization key for the Zitadel issuer URL — used to enrich
     * the outgoing keyfile (the consumer side targets this issuer's
     * `/oauth/v2/token` endpoint to mint its access tokens).
     */
    public const string ZITADEL_ISSUER = 'zitadelIssuer' ;

    /**
     * Initialization key for the Zitadel project id — used to build
     * the `urn:zitadel:iam:org:project:id:<projectId>:aud` scope so
     * the resulting access token carries the project id in `aud`,
     * which {@see CheckJwtAuthentication} requires before it even
     * reaches the service-resolution branch.
     */
    public const string ZITADEL_PROJECT_ID = 'zitadelProjectId' ;

    /**
     * The zitadel service prefix.
     */
    public const string ZITADEL_SERVICE_PREFIX = 'service-' ;

    /**
     * The name a service takes in the audit and on Zitadel when its body gives none.
     */
    public const string UNNAMED_SERVICE = 'unnamed' ;

    /**
     * How much of a Zitadel error body a log line keeps.
     */
    protected const int ZITADEL_ERROR_EXCERPT = 600 ;

    /**
     * The resolved API base URL, mirrored on the keyfile so a
     * third-party consumer can build an {@see M2MApiClient} from it
     * without external configuration.
     */
    protected ?string $apiBaseUrl = null ;

    /**
     * The resolved Zitadel issuer URL, mirrored on the keyfile.
     */
    protected ?string $zitadelIssuer = null ;

    /**
     * The resolved Zitadel project id, mirrored on the keyfile (as
     * {@see Keyfile::AUDIENCE}) and folded into the `scope` so
     * Zitadel injects it into the `aud` claim of the issued token.
     */
    protected ?string $zitadelProjectId = null ;

    /**
     * Attaches policies to a service via edges.
     *
     * @param string $serviceKey The service ArangoDB _key.
     * @param array  $policyKeys Array of policy ArangoDB _keys.
     */
    protected function attachPoliciesToService( string $serviceKey , array $policyKeys ) :void
    {
        if( !$this->serviceHasPolicies )
        {
            return ;
        }

        foreach( $policyKeys as $policyKey )
        {
            try
            {
                $this->serviceHasPolicies->insertEdge( $serviceKey , $policyKey ) ;
            }
            catch( Error409 )
            {
                // Edge already exists, ignore
            }
            catch( Throwable $e )
            {
                $this->logger?->warning( "Failed to attach policy $policyKey to service $serviceKey: " . $e->getMessage() ) ;
            }
        }
    }

    /**
     * Finishes a service creation once its ArangoDB row is written :
     * creates the Zitadel Service Account, attaches the policies and
     * injects the keyfile in the response.
     *
     * Shared by `ServicesController::post` and `MeServicesController::post`,
     * which call it after a successful `parent::post()` — the Zitadel
     * username is built on the row `_key`, so the row comes first.
     *
     * A service is never left half-created. When Zitadel refuses one of
     * its three calls, the row is deleted again — its `api_has_services`
     * edge and its Casbin rows follow through the model's delete signals,
     * and no policy is attached yet — and the caller answers a 502. When
     * the `_key` cannot be read back from the response (a body that is
     * not JSON), the row cannot be found to be deleted : the error is
     * logged and the caller answers a 500.
     *
     * The failure messages never carry a Zitadel detail : what Zitadel
     * answered is logged, the client only learns which side failed.
     *
     * @param Request|null $request     The PSR-7 request.
     * @param Response     $result      The response of `parent::post()`, its body already written.
     * @param string       $serviceName The service display name.
     * @param array<mixed> $policyKeys  The policy `_key`s to attach.
     *
     * @return Response|null The response with the keyfile injected, or a failure response.
     */
    protected function completeServiceCreation( ?Request $request , Response $result , string $serviceName , array $policyKeys ) :?Response
    {
        $responseBody = json_decode( (string) $result->getBody() , false ) ;
        $serviceKey   = $responseBody->result->_key ?? null ;

        if( !is_string( $serviceKey ) || $serviceKey === '' )
        {
            $this->logger?->error( "The service \"$serviceName\" was written but its key cannot be read back from the response — it has no Zitadel account" ) ;

            return $this->fail
            (
                request  : $request ,
                response : $this->withFreshBody( $result ) ,
                code     : HttpStatusCode::INTERNAL_SERVER_ERROR ,
                details  : 'The created service could not be read back'
            ) ;
        }

        $zitadelService = $this->createServiceInZitadel( $serviceKey , $serviceName ) ;

        if( !$zitadelService )
        {
            $this->rollbackServiceCreation( $serviceKey , $serviceName ) ;

            return $this->fail
            (
                request  : $request ,
                response : $this->withFreshBody( $result ) ,
                code     : HttpStatusCode::BAD_GATEWAY ,
                details  : 'Zitadel refused the service creation' ,
                options  : [ Output::REASON => ApiReason::ZITADEL_REFUSED ]
            ) ;
        }

        if( !empty( $policyKeys ) )
        {
            $this->attachPoliciesToService( $serviceKey , $policyKeys ) ;
        }

        // One-time exposure of the RSA private key + metadata — Zitadel
        // never exposes the key again afterwards.
        if( !empty( $zitadelService->{ Oihana::KEYFILE } ) && is_array( $zitadelService->{ Oihana::KEYFILE } ) )
        {
            $result = $this->injectKeyfileInResponse( $result , $zitadelService->{ Oihana::KEYFILE } ) ;
        }

        return $result ;
    }

    /**
     * Creates a Service Account (Machine User + User Key + project
     * grant) in Zitadel and updates the ArangoDB document with the
     * resulting `identifier`, `clientId` and `keyId`.
     *
     * The flow is intentionally split in three distinct calls to keep
     * each step's failure mode observable :
     *  1. {@see ZitadelClientServiceTrait::createMachineUser()} —
     *     creates the org-level Machine User. Username convention :
     *     `service-{$serviceKey}` so the IdP-side identity is
     *     traceable back to the Arango row.
     *  2. {@see ZitadelClientServiceTrait::grantUserOnProject()} —
     *     audience-only grant (`roleKeys=[]`) so the issued JWT
     *     carries the project id in `aud` and our middleware
     *     accepts it. Without this grant the token is structurally
     *     valid but `CheckJwtAuthentication` rejects it.
     *  3. {@see ZitadelClientServiceTrait::createUserKey()} — mints
     *     the first key. The decoded keyfile (RSA private key + IdP
     *     metadata) is carried back to the caller so that the
     *     controller can surface it ONCE in the HTTP response —
     *     Zitadel exposes the private key only at this single moment.
     *
     * On step 2 / 3 failure the partially-created Machine User is
     * rolled back via {@see ZitadelClientServiceTrait::deleteServiceAccount()}
     * so a retry can start from a clean slate. Each failure is logged
     * with the status and the error body Zitadel answered.
     *
     * @param string $serviceKey  The ArangoDB _key of the service document.
     * @param string $serviceName The service display name.
     *
     * @return object|null An object with `userId`, `keyId` and `keyfile`,
     *                     or `null` if Zitadel is unavailable or any of
     *                     the three calls failed.
     */
    protected function createServiceInZitadel( string $serviceKey , string $serviceName ) :?object
    {
        if( !$this->zitadelClient )
        {
            return null ;
        }

        try
        {
            $userName = self::ZITADEL_SERVICE_PREFIX . $serviceKey ;
            $machine  = $this->zitadelClient->createMachineUser( $userName , $serviceName ) ;

            if( !$machine || empty( $machine->{ Zitadel::USER_ID } ) )
            {
                $this->logger?->warning( "Zitadel Service Account creation failed for \"$serviceName\": " . $this->describeZitadelFailure() ) ;
                return null ;
            }

            $userId = (string) $machine->{ Zitadel::USER_ID } ;

            // Audience-only project grant — without it the issued JWT
            // does not carry our projectId in `aud` and the middleware
            // rejects every M2M request.
            $grant = $this->zitadelClient->grantUserOnProject( $userId ) ;

            if( !$grant )
            {
                $this->logger?->warning( "Zitadel project grant failed for \"$serviceName\" — rolling back machine user $userId: " . $this->describeZitadelFailure() ) ;
                $this->zitadelClient->deleteServiceAccount( $userId ) ;
                return null ;
            }

            $key = $this->zitadelClient->createUserKey( $userId ) ;

            if( !$key || empty( $key->{ Zitadel::KEY_ID } ) || empty( $key->{ Zitadel::KEYFILE } ) )
            {
                $this->logger?->warning( "Zitadel user key creation failed for \"$serviceName\" — rolling back machine user $userId: " . $this->describeZitadelFailure() ) ;
                $this->zitadelClient->deleteServiceAccount( $userId ) ;
                return null ;
            }

            $keyId = (string) $key->{ Zitadel::KEY_ID } ;

            // Persist the IdP linkage. `identifier = userId` (the
            // stable Machine User id), `keyId` is the active User
            // Key id, and `clientId` mirrors `keyId` for symmetry
            // with the Application schema (cf. Service.php PHPDoc).
            $this->model->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $serviceKey ,
                Arango::DOC   =>
                [
                    Schema::IDENTIFIER => $userId ,
                    Oihana::CLIENT_ID  => $keyId  ,
                    Oihana::KEY_ID     => $keyId  ,
                ] ,
            ]) ;

            $this->logger?->info( "Zitadel Service Account created: \"$serviceName\" (userId: $userId, keyId: $keyId)" ) ;

            return (object)
            [
                Oihana::USER_ID => $userId ,
                Oihana::KEY_ID  => $keyId ,
                Oihana::KEYFILE => $this->enrichKeyfile( $key->{ Zitadel::KEYFILE } ) ,
            ] ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Zitadel Service Account creation failed: " . $e->getMessage() ) ;
            return null ;
        }
    }

    /**
     * Deletes a Service Account from Zitadel if it has an identifier.
     * The Zitadel-side delete cascades to the User Keys and project
     * grants — no manual cleanup needed.
     *
     * Best-effort : the caller deletes the ArangoDB row whatever the
     * outcome, which already cuts the account off the API (the
     * middleware no longer resolves its `sub`). A `404` means the
     * account is already gone. Any other refusal leaves the Machine
     * User alive on Zitadel and is logged as such. The caller checks
     * beforehand that the client exists — see {@see self::isLinkedToZitadel()}.
     *
     * @param object $service The service document.
     */
    protected function deleteServiceFromZitadel( object $service ) :void
    {
        $userId = $this->zitadelUserId( $service ) ;

        if( !$this->zitadelClient || $userId === null )
        {
            return ;
        }

        $name = $this->serviceName( $service ) ;

        try
        {
            if( $this->zitadelClient->deleteServiceAccount( $userId ) )
            {
                $this->logger?->info( "Zitadel Service Account deleted: \"$name\" (userId: $userId)" ) ;
                return ;
            }

            if( $this->zitadelClient->getLastServiceErrorStatus() === HttpStatusCode::NOT_FOUND )
            {
                $this->logger?->info( "Zitadel Service Account already gone: \"$name\" (userId: $userId)" ) ;
                return ;
            }

            $this->logger?->warning( "Zitadel Service Account deletion failed for \"$name\" — the machine user $userId stays on Zitadel: " . $this->describeZitadelFailure() ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Zitadel Service Account deletion failed for \"$name\" — the machine user $userId stays on Zitadel: " . $e->getMessage() ) ;
        }
    }

    /**
     * Enriches a raw Zitadel keyfile (RSA private key + native fields
     * `type`, `keyId`, `key`, `userId`) with the connection metadata
     * the consumer side needs to build an {@see M2MApiClient} :
     * `issuer`, `apiBaseUrl`, `audience` and `scope`.
     *
     * The `scope` is built as
     * `openid profile urn:zitadel:iam:org:project:id:<projectId>:aud`
     * so Zitadel includes the project id in the `aud` claim of the
     * resulting access token. Without it, the issued token's `aud`
     * defaults to the Machine User username (`service-{_key}`) and
     * {@see CheckJwtAuthentication} rejects every M2M request before
     * reaching the service-resolution branch.
     *
     * The {@see ZitadelClientServiceTrait::createUserKey} PHPDoc
     * documents that this enrichment is the response-shaping
     * layer's responsibility — this method finally fulfils that
     * contract.
     *
     * When any of the three required init values is missing, the
     * keyfile is returned untouched and a warning is logged. The
     * consumer's {@see M2MApiClient} will then refuse to instantiate
     * with a structurally clear error rather than silently producing
     * a token rejected by the middleware.
     *
     * @param array<string, mixed>|null $keyfile The raw keyfile (or
     *                                            `null` to no-op).
     *
     * @return array<string, mixed>|null The enriched keyfile, or
     *                                    `null` when `$keyfile` was
     *                                    `null` to start with.
     */
    protected function enrichKeyfile( ?array $keyfile ) :?array
    {
        if( !is_array( $keyfile ) )
        {
            return null ;
        }

        if
        (
               $this->zitadelIssuer    === null || $this->zitadelIssuer    === ''
            || $this->apiBaseUrl       === null || $this->apiBaseUrl       === ''
            || $this->zitadelProjectId === null || $this->zitadelProjectId === ''
        )
        {
            $this->logger?->warning
            (
                'ZitadelServiceTrait::enrichKeyfile — issuer / apiBaseUrl / projectId missing from DI init. '
                . 'The outgoing keyfile is not auto-sufficient ; the consumer M2MApiClient will fail to build.'
            ) ;
            return $keyfile ;
        }

        $scope = implode
        (
            ' ' ,
            [
                ZitadelScope::OPENID  ,
                ZitadelScope::PROFILE ,
                ZitadelScope::projectAudience( $this->zitadelProjectId ) ,
            ]
        ) ;

        return array_merge
        (
            $keyfile ,
            [
                Keyfile::ISSUER       => $this->zitadelIssuer    ,
                Keyfile::API_BASE_URL => $this->apiBaseUrl       ,
                Keyfile::AUDIENCE     => $this->zitadelProjectId ,
                Keyfile::SCOPE        => $scope                  ,
            ]
        ) ;
    }

    /**
     * The failure answered when the Zitadel management client is
     * missing : a 503, before anything is written.
     *
     * The reason — an empty setting, a key file that cannot be read —
     * is logged by the client definition ; the message never says more,
     * the key file location being sensitive.
     *
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     *
     * @return Response|null The 503 response.
     */
    protected function failZitadelNotConfigured( ?Request $request , ?Response $response ) :?Response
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

    /**
     * Initializes the Zitadel service trait dependencies from the $init array.
     *
     * @param array $init The initialization array.
     * @param Container|null $container The DI container.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     *
     * @return static
     */
    protected function initializeZitadelService( array $init , ?Container $container ) :static
    {
        $this->initializePoliciesModel     ( $init , $container ) ;
        $this->initializeServiceHasPolicies( $init , $container ) ;

        $this->initializeZitadelClient( $init , $container ) ;

        $apiBaseUrl       = $init[ self::API_BASE_URL       ] ?? null ;
        $zitadelIssuer    = $init[ self::ZITADEL_ISSUER     ] ?? null ;
        $zitadelProjectId = $init[ self::ZITADEL_PROJECT_ID ] ?? null ;

        $this->apiBaseUrl       = is_string( $apiBaseUrl       ) && $apiBaseUrl       !== '' ? rtrim( $apiBaseUrl    , '/' ) : null ;
        $this->zitadelIssuer    = is_string( $zitadelIssuer    ) && $zitadelIssuer    !== '' ? rtrim( $zitadelIssuer , '/' ) : null ;
        $this->zitadelProjectId = is_string( $zitadelProjectId ) && $zitadelProjectId !== '' ? $zitadelProjectId                       : null ;

        return $this ;
    }

    /**
     * Injects the keyfile (RSA private key + metadata) into a JSON
     * response body.
     *
     * Decodes the response body, adds `keyfile` to the `result`, and
     * re-encodes the response. The keyfile is exposed ONCE — on
     * `POST /services`, `POST /me/services`,
     * `POST /services/{id}/rotate-key` and the equivalent /me route —
     * and never persisted server-side.
     *
     * Also injects `keyId` at the top of `result` so the UI can
     * display / track the active key without parsing the keyfile.
     *
     * @param Response   $response The PSR-7 response.
     * @param array|null $keyfile  The decoded keyfile JSON or `null` to no-op.
     *
     * @return Response The modified response with the keyfile injected.
     */
    protected function injectKeyfileInResponse( Response $response , ?array $keyfile ) :Response
    {
        if( !$keyfile )
        {
            return $response ;
        }

        try
        {
            $body = json_decode( (string) $response->getBody() , true ) ;

            if( isset( $body[ Output::RESULT ] ) && is_array( $body[ Output::RESULT ] ) )
            {
                if( !empty( $keyfile[ Oihana::KEY_ID ] ) )
                {
                    $body[ Output::RESULT ][ Oihana::KEY_ID ] = $keyfile[ Oihana::KEY_ID ] ;
                }

                $body[ Output::RESULT ][ Oihana::KEYFILE ] = $keyfile ;
            }

            // Build a fresh stream rather than rewind+write the existing body:
            // rewind() does NOT truncate, so a shorter new payload would leave
            // residual bytes from the previous body at the end of the stream.
            return $response->withBody
            (
                new StreamFactory()->createStream
                (
                    json_encode( $body , JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
                )
            ) ;
        }
        catch( Throwable )
        {
            return $response ;
        }
    }

    /**
     * Indicates if a service document carries its Zitadel Machine User
     * id — the `identifier` the Zitadel sync writes at creation. A
     * service without one was never created on Zitadel : it has no key
     * to rotate and no account to delete there.
     *
     * @param object $service The service document.
     *
     * @return bool `true` when the service has a Zitadel account.
     */
    protected function isLinkedToZitadel( object $service ) :bool
    {
        return $this->zitadelUserId( $service ) !== null ;
    }

    /**
     * End-to-end keyfile rotation for a route handler.
     *
     * Loads the service by `Arango::ID`, delegates to
     * {@see self::rotateServiceKey()}, and produces the standard
     * success / failure response. Shared by `ServicesController::rotateKey`
     * and `MeServicesController::rotateKey` — only the ownership check
     * differs between the two and is performed by the caller.
     *
     * Each failure has its own status, so the code already says which
     * side to look at : `404` no such service, `503` the Zitadel client
     * is not configured, `409` the service has no Zitadel account (delete
     * it and create it again), `502` Zitadel refused or the new key
     * could not be recorded. In both `502` cases the previous key stays
     * the valid one ; the cause is logged, never sent.
     *
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     * @param array         $args     Route arguments (expects `Arango::ID`).
     *
     * @return mixed The PSR-7 response with the new keyfile payload, or
     *               a fail() response.
     */
    protected function performKeyRotation( ?Request $request , ?Response $response , array $args ) :mixed
    {
        $id      = $args[ Arango::ID ] ?? null ;
        $service = $id ? $this->model->get([ Arango::VALUE => $id ]) : null ;

        if( !is_object( $service ) )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::NOT_FOUND ,
                details  : 'Service not found'
            ) ;
        }

        if( !$this->zitadelClient )
        {
            return $this->failZitadelNotConfigured( $request , $response ) ;
        }

        if( !$this->isLinkedToZitadel( $service ) )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::CONFLICT ,
                details  : 'The service is not linked to a Zitadel account' ,
                options  : [ Output::REASON => ApiReason::SERVICE_NOT_LINKED ]
            ) ;
        }

        $rotated = $this->rotateServiceKey( $service ) ;

        if( !$rotated )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::BAD_GATEWAY ,
                details  : 'The key rotation failed, the previous key stays valid' ,
                options  : [ Output::REASON => ApiReason::ZITADEL_REFUSED ]
            ) ;
        }

        return $this->success
        (
            $request ,
            $response ,
            [
                Schema::_KEY       => $this->serviceKey( $service ) ,
                Schema::NAME       => $service->name     ?? null ,
                Session::CLIENT_ID => $service->clientId ?? null ,
                Oihana::KEY_ID     => $rotated[ Oihana::KEY_ID  ] ,
                Oihana::KEYFILE    => $rotated[ Oihana::KEYFILE ] ,
            ]
        ) ;
    }

    /**
     * Rotates the keyfile of a Service Account : mints a fresh key on
     * the Machine User, records its `keyId` on the ArangoDB service
     * document, then revokes the previous key.
     *
     * The order keeps one valid key at every step. When the new key
     * cannot be recorded — the write throws, or the row is gone — the
     * new key is deleted again and the previous one stays the valid
     * one : revoking first would leave the service with no usable key
     * at all, the previous one revoked and the new one never shown.
     *
     * The previous key revoke is best-effort — a 404 (key already
     * gone from a prior partial rotation) does not abort the flow,
     * a warning is logged and the new keyfile is still returned. A
     * successful create + failed delete leaves both keys temporarily
     * valid on Zitadel until the old one expires ; this is preferred
     * over rolling back a successful create which would leave the
     * consumer service without a working credential.
     *
     * The caller checks beforehand that the client exists and that the
     * service is linked to Zitadel — see {@see self::performKeyRotation()}.
     * Every failure is logged with its cause.
     *
     * @param object $service The service document.
     *
     * @return array{keyId: string, keyfile: array<string, mixed>}|null
     *         The freshly rotated key material, or `null` on failure.
     */
    protected function rotateServiceKey( object $service ) :?array
    {
        $userId = $this->zitadelUserId( $service ) ;

        if( !$this->zitadelClient || $userId === null )
        {
            return null ;
        }

        $name     = $this->serviceName( $service ) ;
        $oldKeyId = isset( $service->keyId ) && is_string( $service->keyId ) ? $service->keyId : null ;

        try
        {
            $key = $this->zitadelClient->createUserKey( $userId ) ;

            if( !$key || empty( $key->{ Zitadel::KEY_ID } ) || empty( $key->{ Zitadel::KEYFILE } ) )
            {
                $this->logger?->warning( "Zitadel key creation failed for service \"$name\": " . $this->describeZitadelFailure() ) ;
                return null ;
            }

            $newKeyId = (string) $key->{ Zitadel::KEY_ID } ;

            // Record the new keyId + clientId before revoking anything, so
            // the next rotate can drop the now-old one. clientId mirrors
            // keyId per the Service schema convention.
            try
            {
                $recorded = $this->model->update
                ([
                    Arango::KEY   => Schema::_KEY ,
                    Arango::VALUE => $this->serviceKey( $service ) ,
                    Arango::DOC   =>
                    [
                        Oihana::CLIENT_ID => $newKeyId ,
                        Oihana::KEY_ID    => $newKeyId ,
                    ] ,
                ]) ;
            }
            catch( Throwable $e )
            {
                $this->dropUnrecordedKey( $userId , $name , $newKeyId , $e->getMessage() ) ;
                return null ;
            }

            if( !$recorded )
            {
                $this->dropUnrecordedKey( $userId , $name , $newKeyId , 'the service row is gone' ) ;
                return null ;
            }

            // Best-effort revoke of the previous key. A 404 means the
            // key was already gone (e.g. a prior partial rotation) —
            // no point aborting the flow, the new key is now active.
            if( $oldKeyId !== null && $oldKeyId !== '' && $oldKeyId !== $newKeyId )
            {
                $revoked = $this->zitadelClient->deleteUserKey( $userId , $oldKeyId ) ;

                if( !$revoked )
                {
                    $this->logger?->warning( "Zitadel previous key revoke failed for \"$name\" (oldKeyId: $oldKeyId) — both keys are temporarily active until expiry: " . $this->describeZitadelFailure() ) ;
                }
            }

            $this->logger?->info( "Zitadel keyfile rotated for service \"$name\" (new keyId: $newKeyId)" ) ;

            return
            [
                Oihana::KEY_ID  => $newKeyId ,
                Oihana::KEYFILE => $this->enrichKeyfile( $key->{ Zitadel::KEYFILE } ) ,
            ] ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Zitadel keyfile rotation failed for \"$name\": " . $e->getMessage() ) ;
            return null ;
        }
    }

    /**
     * Describes the last call Zitadel refused, for a log line : its HTTP
     * status and the start of its error body. Never sent to a client.
     *
     * @return string The description.
     */
    private function describeZitadelFailure() :string
    {
        $status = $this->zitadelClient?->getLastServiceErrorStatus() ?? 0 ;
        $body   = $this->zitadelClient?->getLastServiceErrorBody() ;

        return 'HTTP ' . ( $status > 0 ? (string) $status : 'unknown (transport failure)' )
             . ( is_string( $body ) && $body !== '' ? ' ' . substr( $body , 0 , self::ZITADEL_ERROR_EXCERPT ) : '' ) ;
    }

    /**
     * Deletes a key minted by a rotation that could not record it, so
     * that no valid key exists that the service row does not know. The
     * previous key was not revoked yet : it stays the valid one.
     *
     * @param string $userId   The Machine User id of the service.
     * @param string $name     The service display name, for the log.
     * @param string $newKeyId The key minted and not recorded.
     * @param string $reason   Why the key could not be recorded, for the log.
     */
    private function dropUnrecordedKey( string $userId , string $name , string $newKeyId , string $reason ) :void
    {
        $dropped = false ;

        try
        {
            $dropped = $this->zitadelClient?->deleteUserKey( $userId , $newKeyId ) ?? false ;
        }
        catch( Throwable $e )
        {
            $reason .= ' ; ' . $e->getMessage() ;
        }

        $this->logger?->warning
        (
            "The new key of service \"$name\" could not be recorded ($reason) — "
            . ( $dropped ? "it was deleted on Zitadel" : "it could NOT be deleted on Zitadel (keyId: $newKeyId)" )
            . ", the previous key stays valid"
        ) ;
    }

    /**
     * Deletes the ArangoDB row of a service Zitadel refused to create.
     * The model's delete signals purge its `api_has_services` edge and
     * its Casbin rows ; no policy is attached yet.
     *
     * @param string $serviceKey  The ArangoDB _key of the service document.
     * @param string $serviceName The service display name, for the log.
     */
    private function rollbackServiceCreation( string $serviceKey , string $serviceName ) :void
    {
        try
        {
            $this->model->delete([ Arango::VALUE => $serviceKey ]) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( "The service \"$serviceName\" ($serviceKey) Zitadel refused to create could not be deleted — it is left without a Zitadel account: " . $e->getMessage() ) ;
        }
    }

    /**
     * The ArangoDB `_key` of a service document.
     *
     * @param object $service The service document.
     *
     * @return string The key, empty when the document carries none.
     */
    private function serviceKey( object $service ) :string
    {
        $key = $service->_key ?? null ;

        return is_string( $key ) ? $key : '' ;
    }

    /**
     * The display name of a service document, for a log line.
     *
     * @param object $service The service document.
     *
     * @return string The name, empty when the document carries none.
     */
    private function serviceName( object $service ) :string
    {
        $name = $service->name ?? null ;

        return is_string( $name ) ? $name : '' ;
    }

    /**
     * The Zitadel Machine User id of a service document — its
     * `identifier`, written by the Zitadel sync at creation.
     *
     * @param object $service The service document.
     *
     * @return string|null The id, or `null` when the service has no Zitadel account.
     */
    private function zitadelUserId( object $service ) :?string
    {
        $identifier = $service->identifier ?? null ;

        return is_string( $identifier ) && $identifier !== '' ? $identifier : null ;
    }
}
