<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;

use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;
use oihana\api\controllers\auth\UsersController;
use oihana\api\controllers\auth\UserStatusController;


use oihana\api\enums\ApiReason;
use oihana\commands\enums\ExitCode;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\jwt\JwtClaim;
use oihana\enums\Output;
use oihana\api\commands\tests\traits\ApiTestStepsTrait;
use oihana\commands\Kernel;
use oihana\m2m\M2MApiClient;
use oihana\m2m\exceptions\IdentityProviderUnavailableException;
use oihana\m2m\exceptions\KeyfileInvalidException;
use oihana\m2m\exceptions\M2MException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Random\RandomException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use xyz\oihana\schema\auth\Keyfile;
use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\constants\UserStatus;
use org\schema\constants\Schema;

use function oihana\auth\jwt\helpers\decodeJwtClaims;

/**
 * Full end-to-end smoke for the M2M Services flow against a real
 * Zitadel instance.
 *
 * The Phase 0 PoC of the services chantier validated the Service
 * Account pattern : Machine User at the org level + RSA User Key +
 * project grant (audience-only, `roleKeys=[]`) + JWT bearer assertion
 * (RFC 7521 / 7523) at the Zitadel token endpoint. This command takes
 * that single happy-path and turns it into an 11-step exhaustive smoke
 * that exercises every service-side invariant landed in Phases 1
 * through 4.
 *
 * The 13 steps cover :
 *
 *   1. service provisioning + one-time keyfile capture ;
 *   2. JWT bearer assertion → access token at the IdP ;
 *   3. covered endpoint → 200 ;
 *   4. uncovered endpoint → 403 ;
 *   5. live propagation `policy_has_permissions` (Phase 4b refacto) :
 *      attaching a permission to the policy lights up access for the
 *      service in the same request ; detaching turns it off ;
 *   6. detaching the policy from the service → covered endpoint
 *      becomes 403 (Phase 4a edge sync) ; re-attach silently so
 *      subsequent steps still have a covered endpoint ;
 *   7. flipping `active=false` on the service → middleware refuses ;
 *   8. flipping the owner to `status=disabled` through
 *      `PATCH /users/{id}/status` → middleware refuses
 *      via the owner-account gate (Phase 3) ; flipping back to
 *      `active` → covered endpoint accessible again ;
 *   9. flipping `active=true` on the service → covered endpoint
 *      accessible again ;
 *  10. rotating the User Key → previous keyfile rejected at the IdP,
 *      new keyfile accepted, the underlying `service:{_key}` Casbin
 *      subject survives the rotation (no policy reset) ;
 *  11. activities timeline check (Phase 5.7) : the operations of
 *      steps 1-10 must surface in `audit_logs` filtered on
 *      `agent = service._key`. Hits both the admin direct route
 *      (`GET /services/{id}/activities`) and the admin-on-user-fiche
 *      shortcut (`GET /users/{userId}/services/{serviceId}/activities`) ;
 *  12. the expiration of the service through `PATCH /services/{id}` :
 *      a duration sets it, an unreadable value is refused with a 400
 *      (`reason = expiration_invalid`) and changes nothing, a body
 *      that does not name it leaves it alone, an explicit `null`
 *      removes it — and the service, now without expiration, is
 *      still accepted ;
 *  13. deleting the service → cascade Phase 4c : the Arango vertex is
 *      gone (`GET /services/{_key}` → 404), the Casbin tuples are
 *      purged, and the previously-issued access token is rejected
 *      (`401`) on the next request.
 *
 * Three independent Guzzle clients :
 *
 * - `adminClient`   — Bearer admin PKCE → project API ;
 * - `zitadelClient` — used internally by `M2MApiClient` for the JWT
 *                     bearer exchange ;
 * - `m2mClient`     — Bearer M2M JWT → project API.
 *
 * Setup phase (always runs, outside `--step`) provisions :
 *
 *   1. the active API `_key` for `isPartOf`,
 *   2. an existing primary permission the caller already holds
 *      (Approche A — drives the covered endpoint at step 3),
 *   3. an existing secondary permission the caller already holds and
 *      distinct from the primary (drives the propagation at step 5),
 *   4. a fresh test policy carrying only the primary permission,
 *   5. an ephemeral test user that owns the service.
 *
 * Cleanup phase always runs in `finally` ; on top of that, a
 * deterministic preflight sweep at startup deletes any leftover
 * `__test_services_full_*` artefact that survived a previous crash. So
 * re-running the command after a hard interrupt always starts from a
 * clean state — no manual intervention required.
 *
 * Usage :
 *
 * ```shell
 * # Full run with autonomous setup + cleanup
 * bun auth:test:services:full --token <admin_pkce>
 *
 * # Override Zitadel issuer (staging vs prod)
 * bun auth:test:services:full --token <admin_pkce> --issuer https://staging.zitadel.cloud
 *
 * # Subset of steps (state cascades — earlier steps may need to run)
 * bun auth:test:services:full --token <admin_pkce> --step=1-5
 *
 * # Sweep leftovers from a previous crash and exit
 * bun auth:test:services:full --token <admin_pkce> --cleanup-only
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 *
 * @phpstan-type State array<string, mixed>
 * @phpstan-type StepResult array{0: int, 1: int, 2: State}
 */
class AuthTestServicesFullCommand extends Kernel
{
    /**
     * @param array<string, mixed> $init
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;
        $this->initializeApiClient( $init ) ;

        $issuer = $init[ self::ZITADEL_ISSUER ] ?? null ;

        if( is_string( $issuer ) && $issuer !== '' )
        {
            $this->zitadelIssuer = rtrim( $issuer , '/' ) ;
        }
    }

    use ApiAssertionsTrait ,
        ApiClientTrait     ,
        ApiTestStepsTrait  ;

    /**
     * Total number of business steps exposed by `--step`.
     */
    public const int MAX_STEP = 13 ;

    /**
     * `--cleanup-only` short-circuit. Sweeps leftover artefacts and
     * exits without running any business step.
     */
    public const string OPTION_CLEANUP_ONLY = 'cleanup-only' ;

    /**
     * The body field carrying the expiration of a service.
     */
    private const string EXPIRES_AT = 'expiresAt' ;

    /**
     * `--issuer` override for the Zitadel issuer URL. Falls back on
     * the DI-injected default (resolved from `config.toml [zitadel.issuer]`).
     */
    public const string OPTION_ISSUER = 'issuer' ;

    /**
     * Common name prefix for every artefact created by this command —
     * services, policies, users. Stable across runs so the preflight
     * sweep can match leftovers from previous crashes.
     */
    public const string TEST_PREFIX = '__test_services_full_' ;

    /**
     * Init key for the Zitadel issuer URL injected by the DI container.
     */
    public const string ZITADEL_ISSUER = 'zitadelIssuer' ;

    /**
     * The keys of the state the steps share : the API, the permissions and the policy the setup reuses or creates, the
     * owner, the service step 1 creates with its identifiers and its keyfile, the M2M client built from it and the
     * issuer.
     */
    private const string STATE_API_KEY          = 'apiKey'         ;
    private const string STATE_CLIENT_ID        = 'clientId'       ;
    private const string STATE_IDENTIFIER       = 'identifier'     ;
    private const string STATE_ISSUER           = 'issuer'         ;
    private const string STATE_KEYFILE          = 'keyfile'        ;
    private const string STATE_KEY_ID           = 'keyId'          ;
    private const string STATE_M2M_CLIENT       = 'm2mClient'      ;
    private const string STATE_PERM_KEY         = 'permKey'        ;
    private const string STATE_PERM_PATH        = 'permPath'       ;
    private const string STATE_POLICY_KEY       = 'policyKey'      ;
    private const string STATE_SECOND_PERM_KEY  = 'secondPermKey'  ;
    private const string STATE_SECOND_PERM_PATH = 'secondPermPath' ;
    private const string STATE_SERVICE_KEY      = 'serviceKey'     ;
    private const string STATE_USER_KEY         = 'userKey'        ;

    /**
     * The Zitadel issuer URL resolved at construction time. Overridden
     * by `--issuer` when provided.
     */
    protected ?string $zitadelIssuer = null ;

    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
        $this->addOption( self::OPTION_ISSUER       , 'i'  , InputOption::VALUE_OPTIONAL , 'Override the Zitadel issuer URL (default: from config.toml [zitadel.issuer])' ) ;
        $this->configureStepOption( self::MAX_STEP ) ;
        $this->addOption( self::OPTION_CLEANUP_ONLY , null , InputOption::VALUE_NONE     , 'Sweep leftover ' . self::TEST_PREFIX . '* artefacts and exit' ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'M2M Services — Full E2E Smoke (Zitadel JWT bearer assertion)' ) ;

        $client = $this->buildApiClient( $input , $io ) ;

        if( !$client )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // --cleanup-only short-circuits everything : sweep leftovers
        // and exit. Useful to recover after a hard crash.
        if( $input->getOption( self::OPTION_CLEANUP_ONLY ) )
        {
            $io->section( 'Sweep — leftover artefacts (--cleanup-only)' ) ;
            $count = $this->sweepLeftovers( $io , $client ) ;
            $io->success( "Swept $count leftover artefact(s) matching " . self::TEST_PREFIX . '*' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $steps = $this->resolveRequestedSteps( $input , $io , self::MAX_STEP ) ;

        if( $steps === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // Resolve the Zitadel issuer : --issuer overrides the
        // DI-injected default. Without one, every step that needs to
        // talk to Zitadel skips with a comment.
        $issuerOverride = $input->getOption( self::OPTION_ISSUER ) ;
        $issuer         = is_string( $issuerOverride ) && $issuerOverride !== ''
            ? rtrim( $issuerOverride , '/' )
            : $this->zitadelIssuer ;

        $io->writeln( '  API: <comment>'    . ( $this->baseUrl ?? '?' ) . '</comment>' ) ;
        $io->writeln( '  Zitadel: <comment>' . ( $issuer ?? '(not configured — Zitadel-dependent steps will skip)' ) . '</comment>' ) ;
        $io->writeln( '' ) ;

        // Preflight sweep : best-effort, silent on per-row outcome,
        // only reports a single summary line.
        $sweptUp = $this->sweepLeftovers( $io , $client , true ) ;

        if( $sweptUp > 0 )
        {
            $io->writeln( "  <info>·</info> preflight swept $sweptUp leftover artefact(s)" ) ;
            $io->writeln( '' ) ;
        }

        $errors = 0 ;
        $passed = 0 ;
        $state  =
        [
            self::STATE_API_KEY          => null ,
            self::STATE_PERM_KEY         => null ,
            self::STATE_PERM_PATH        => null ,
            self::STATE_SECOND_PERM_KEY  => null ,
            self::STATE_SECOND_PERM_PATH => null ,
            self::STATE_POLICY_KEY       => null ,
            self::STATE_USER_KEY         => null ,
            self::STATE_SERVICE_KEY      => null ,
            self::STATE_CLIENT_ID        => null ,
            self::STATE_IDENTIFIER       => null ,
            self::STATE_KEY_ID           => null ,
            self::STATE_KEYFILE          => null , // array<string, mixed> — RSA private key + metadata, one-time
            self::STATE_M2M_CLIENT       => null , // M2MApiClient instance built from the keyfile
            self::STATE_ISSUER           => $issuer ,
        ] ;

        try
        {
            [ $passed , $errors , $state ] = $this->runSetup( $io , $client , $state , $passed , $errors ) ;

            if( !$state[ self::STATE_API_KEY ] || !$state[ self::STATE_PERM_KEY ] || !$state[ self::STATE_POLICY_KEY ] || !$state[ self::STATE_USER_KEY ] )
            {
                $io->error( 'Setup failed — cannot proceed.' ) ;
                $errors++ ;
            }
            else
            {
                [ $passed , $errors ] = $this->runRequestedSteps
                (
                    $io ,
                    $steps ,
                    function( int $step , int $passed , int $errors ) use ( $io , $client , &$state ) :array
                    {
                        [ $passed , $errors , $state ] = match( $step )
                        {
                             1 => $this->runStep1( $io , $client , $state , $passed , $errors ) ,
                             2 => $this->runStep2( $io , $client , $state , $passed , $errors ) ,
                             3 => $this->runStep3( $io , $client , $state , $passed , $errors ) ,
                             4 => $this->runStep4( $io , $client , $state , $passed , $errors ) ,
                             5 => $this->runStep5( $io , $client , $state , $passed , $errors ) ,
                             6 => $this->runStep6( $io , $client , $state , $passed , $errors ) ,
                             7 => $this->runStep7( $io , $client , $state , $passed , $errors ) ,
                             8 => $this->runStep8( $io , $client , $state , $passed , $errors ) ,
                             9 => $this->runStep9( $io , $client , $state , $passed , $errors ) ,
                            10 => $this->runStep10( $io , $client , $state , $passed , $errors ) ,
                            11 => $this->runStep11( $io , $client , $state , $passed , $errors ) ,
                            12 => $this->runStep12( $io , $client , $state , $passed , $errors ) ,
                            13 => $this->runStep13( $io , $client , $state , $passed , $errors ) ,
                            default => $this->refuseStepWithoutABranch( $step ) ,
                        } ;

                        return [ $passed , $errors ] ;
                    } ,
                    $passed ,
                    $errors
                ) ;
            }
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error: ' . $e->getMessage() ) ;
            $errors++ ;
        }

        $this->runCleanup( $io , $client , $state ) ;

        $io->writeln( '' ) ;

        $report = $this->reportStepsRun( $io , count( $steps ) ) ;

        if( $report === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $report .= " — $passed check(s) passed" ;

        if( $errors === 0 )
        {
            $io->success( $report ) ;
        }
        else
        {
            $io->warning( "$report · $errors FAILED" ) ;
        }

        return $this->endCommand( $input , $output , $errors === 0 ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
    }

    // =========================================================================
    // Setup / Cleanup / Sweep
    // =========================================================================

    /**
     * Removes whatever artefacts survived a partial run. Always called
     * in `finally` so a crashed step never leaves polluted data
     * behind. The preflight sweep at startup catches anything missed
     * by a previous hard interrupt.
     *
     * Order matters : the service is deleted first (cascades its
     * Zitadel Machine User + keys + grants + edges), then the user
     * (owner of the service), then the policy.
     *
     * @param State $state
     */
    protected function runCleanup( SymfonyStyle $io , Client $client , array $state ) :void
    {
        $io->section( 'Cleanup' ) ;

        $deletes = [] ;

        if( !empty( $state[ self::STATE_SERVICE_KEY ] ) )
        {
            $deletes[] = [ 'service' , "/services/{$state[ self::STATE_SERVICE_KEY ]}" ] ;
        }

        if( !empty( $state[ self::STATE_USER_KEY ] ) )
        {
            $deletes[] = [ 'user' , "/users/{$state[ self::STATE_USER_KEY ]}" ] ;
        }

        if( !empty( $state[ self::STATE_POLICY_KEY ] ) )
        {
            $deletes[] = [ 'policy' , "/policies/{$state[ self::STATE_POLICY_KEY ]}" ] ;
        }

        foreach( $deletes as [ $kind , $path ] )
        {
            $status = $this->apiDeleteStatus( $client , $path ) ;

            if( $status >= 200 && $status < 300 )
            {
                $io->writeln( "  <info>✓</info> deleted $kind ($path)" ) ;
            }
            elseif( $status === HttpStatusCode::NOT_FOUND )
            {
                $io->writeln( "  <comment>·</comment> $kind already gone ($path → 404)" ) ;
            }
            else
            {
                $io->writeln( "  <comment>·</comment> $kind cleanup returned $status ($path)" ) ;
            }
        }
    }

    /**
     * Always-run setup phase. Resolves the API _key, picks an existing
     * primary permission the caller holds (Approche A), picks an
     * existing secondary permission distinct from the primary (drives
     * step 5 propagation), creates a fresh test policy carrying only
     * the primary permission, and creates an ephemeral test user
     * (owner of the service).
     *
     * The primary permission's `path` (when present) drives the
     * "covered endpoint" hit at step 3. The secondary permission's
     * `path` drives the "propagation target" at step 5 ; if no usable
     * second permission can be resolved, step 5 skips with a comment.
     *
     * @param SymfonyStyle $io
     * @param Client $client
     * @param State $state
     * @param int $passed
     * @param int $errors
     * @return StepResult
     * @throws RandomException
     */
    protected function runSetup( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Setup — fixtures' ) ;

        // 1. Resolve the API _key
        $apisList = $this->apiGet( $client , '/apis?limit=1' ) ;
        $apiKey   = is_array( $apisList ) && !empty( $apisList ) ? ( $apisList[ 0 ][ Schema::_KEY ] ?? null ) : null ;
        [ $passed , $errors ] = $this->check( $io , is_string( $apiKey ) , 'GET /apis?limit=1 → apiKey resolved' , $passed , $errors ) ;

        if( !is_string( $apiKey ) )
        {
            return [ $passed , $errors , $state ] ;
        }

        $state[ self::STATE_API_KEY ] = $apiKey ;

        // 2. Reuse an existing primary permission the caller already
        // holds. The DEFAULT skin of `/permissions` already projects
        // `_key` + `subject` + `object` + `action` so we can pick a
        // GET-listable permission directly from the listing without
        // any follow-up GET. The route's path is modelled under
        // `object` (not `path`) — cf. docs/fr/auth/permissions.md.
        // Bumping the limit to 50 to maximise the chance of finding
        // two distinct GET permissions for primary + secondary.
        $permsAny = $this->apiGet( $client , '/permissions?limit=50' ) ;
        $perms    = is_array( $permsAny ) ? $permsAny : [] ;

        [ $primaryKey , $primaryPath ] = $this->pickPermission( $perms , null , null ) ;

        [ $passed , $errors ] = $this->check( $io , is_string( $primaryKey ) , 'GET /permissions → primary perm reused (_key=' . ( is_string( $primaryKey ) ? $primaryKey : 'null' ) . ')' , $passed , $errors ) ;

        if( !is_string( $primaryKey ) )
        {
            return [ $passed , $errors , $state ] ;
        }

        $state[ self::STATE_PERM_KEY ]  = $primaryKey ;
        $state[ self::STATE_PERM_PATH ] = is_string( $primaryPath ) && $primaryPath !== '' ? $primaryPath : null ;

        if( is_string( $primaryPath ) )
        {
            $io->writeln( "  <info>·</info> primary perm path resolved: <comment>$primaryPath</comment>" ) ;
        }

        // 3. Pick a secondary permission distinct from the primary,
        // also with a usable HTTP `path`. Used by step 5 to assert
        // live propagation of `policy_has_permissions` onto services
        // (Phase 4b refacto). When no usable second perm can be
        // resolved, step 5 skips with a comment — the rest of the
        // smoke remains valid.
        [ $secondaryKey , $secondaryPath ] = $this->pickPermission( $perms , $primaryKey , $primaryPath ) ;

        $state[ self::STATE_SECOND_PERM_KEY ]  = is_string( $secondaryKey  ) ? $secondaryKey  : null ;
        $state[ self::STATE_SECOND_PERM_PATH ] = is_string( $secondaryPath ) ? $secondaryPath : null ;

        if( is_string( $secondaryPath ) )
        {
            $io->writeln( "  <info>·</info> secondary perm path resolved: <comment>$secondaryPath</comment> (_key=$secondaryKey)" ) ;
        }
        else
        {
            $io->writeln( '  <comment>·</comment> no usable secondary perm found — step 5 will skip' ) ;
        }

        // 4. Create the test policy + attach the primary permission
        $suffix = bin2hex( random_bytes( 4 ) ) ;
        $policy = $this->apiPost( $client , '/policies' ,
        [
            Schema::NAME  => self::TEST_PREFIX . "policy_$suffix" ,
            Oihana::COLOR => '#888888'                            ,
        ]) ;

        $policyKey = is_array( $policy ) ? ( $policy[ Schema::_KEY ] ?? null ) : null ;
        [ $passed , $errors ] = $this->check( $io , is_string( $policyKey ) , 'POST /policies → test policy created' , $passed , $errors ) ;

        if( !is_string( $policyKey ) )
        {
            return [ $passed , $errors , $state ] ;
        }

        $state[ self::STATE_POLICY_KEY ] = $policyKey ;

        $attachStatus = $this->apiPostStatus( $client , "/policies/$policyKey/permissions/$primaryKey" , [] ) ;
        [ $passed , $errors ] = $this->check( $io , $attachStatus >= 200 && $attachStatus < 300 , "POST /policies/$policyKey/permissions/$primaryKey → $attachStatus" , $passed , $errors ) ;

        // 5. Create the ephemeral test user (owner of the service)
        $userSuffix = bin2hex( random_bytes( 4 ) ) ;
        $userBody   =
        [
            Schema::GIVEN_NAME                   => 'Test'                                                 ,
            Schema::FAMILY_NAME                  => "ServicesFull$userSuffix"                              ,
            Schema::EMAIL                        => self::TEST_PREFIX . "user_$userSuffix@example.com"     ,
            UsersController::SEND_INVITATION_KEY => false                                                  ,
        ] ;

        $createdUser = $this->apiPost( $client , '/users' , $userBody ) ;
        $userKey     = is_array( $createdUser ) ? ( $createdUser[ Schema::_KEY ] ?? null ) : null ;
        [ $passed , $errors ] = $this->check( $io , is_string( $userKey ) , "POST /users → ephemeral test user created (_key=" . ( is_string( $userKey ) ? $userKey : 'null' ) . ')' , $passed , $errors ) ;

        if( is_string( $userKey ) )
        {
            $state[ self::STATE_USER_KEY ] = $userKey ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 1 — POST `/services` with policies inline.
     *
     * The body inlines the test policy via `policies: [policyKey]` so
     * the `MODE_POLICY` guard validates the attach in the same
     * request that creates the service. The response carries a
     * one-time `keyfile` (RSA private key + metadata) which we stash
     * on the state for step 2 and beyond. An `M2MApiClient` is also
     * built right away so the rest of the smoke can issue real HTTP
     * calls authenticated through the JWT bearer assertion flow.
     *
     * @param SymfonyStyle $io
     * @param Client $client
     * @param State $state
     * @param int $passed
     * @param int $errors
     * @return StepResult
     * @throws RandomException
     */
    protected function runStep1( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 1 — POST /services inline policies + keyfile' ) ;

        $apiKey    = $state[ self::STATE_API_KEY ]    ?? null ;
        $policyKey = $state[ self::STATE_POLICY_KEY ] ?? null ;
        $userKey   = $state[ self::STATE_USER_KEY ]   ?? null ;
        $issuer    = $state[ self::STATE_ISSUER ]     ?? null ;

        if( !is_string( $apiKey ) || !is_string( $policyKey ) || !is_string( $userKey ) )
        {
            $io->writeln( '  <error>✗</error> missing setup state' ) ;
            return [ $passed , $errors + 1 , $state ] ;
        }

        $suffix = bin2hex( random_bytes( 4 ) ) ;
        $body   =
        [
            Schema::NAME       => self::TEST_PREFIX . "service_$suffix" ,
            Schema::IS_PART_OF => $apiKey                               ,
            Oihana::OWNER      => $userKey                              ,
            Oihana::POLICIES   => [ $policyKey ]                        ,
        ] ;

        [ $service , $status , $raw ] = $this->apiPostVerbose( $client , '/services' , $body ) ;

        // The POST response carries the one-time `keyfile` (PRIVATE_KEY_JWT
        // RSA key + metadata) AND the `keyId` AND the `clientId`. Server
        // never re-exposes the keyfile afterwards — it is the only chance
        // to grab the private key.
        $serviceKey = is_array( $service ) ? ( $service[ Schema::_KEY ]    ?? null ) : null ;
        $keyfile    = is_array( $service ) ? ( $service[ Oihana::KEYFILE ] ?? null ) : null ;
        $keyId      = is_array( $service ) ? ( $service[ Oihana::KEY_ID ]  ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , is_string( $serviceKey ) , "POST /services inline policies → $status" , $passed , $errors ) ;

        if( !is_string( $serviceKey ) )
        {
            if( is_string( $raw ) && $raw !== '' )
            {
                $io->writeln( '  <comment>·</comment> response body: ' . substr( $raw , 0 , 400 ) ) ;
            }

            return [ $passed , $errors , $state ] ;
        }

        $state[ self::STATE_SERVICE_KEY ] = $serviceKey ;

        // Capture the one-time keyfile on the state — every subsequent
        // step depends on it (cannot be re-fetched).
        if( is_array( $keyfile ) )
        {
            $state[ self::STATE_KEYFILE ] = $keyfile ;
        }

        if( is_string( $keyId ) )
        {
            $state[ self::STATE_KEY_ID ] = $keyId ;
        }

        [ $passed , $errors ] = $this->check( $io , is_array( $keyfile ) && !empty( $keyfile[ Keyfile::KEY ] ?? null ) , '  keyfile returned (one-time, PRIVATE_KEY_JWT private key)' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_string( $keyId ) && $keyId !== '' , '  keyId returned' , $passed , $errors ) ;

        // Surface the keyfile metadata so the operator can compare
        // them against the values expected by the IdP token endpoint
        // (iss / sub of the JWT bearer assertion = keyfile.clientId).
        if( is_array( $keyfile ) )
        {
            $io->writeln( '  <info>·</info> keyfile.type     : <comment>' . ( is_string( $keyfile[ Keyfile::TYPE     ] ?? null ) ? $keyfile[ Keyfile::TYPE     ] : 'null' ) . '</comment>' ) ;
            $io->writeln( '  <info>·</info> keyfile.userId   : <comment>' . ( is_string( $keyfile[ Keyfile::USER_ID   ] ?? null ) ? $keyfile[ Keyfile::USER_ID   ] : 'null' ) . '</comment>' ) ;
            $io->writeln( '  <info>·</info> keyfile.clientId : <comment>' . ( is_string( $keyfile[ Keyfile::CLIENT_ID ] ?? null ) ? $keyfile[ Keyfile::CLIENT_ID ] : 'null' ) . '</comment>' ) ;
            $io->writeln( '  <info>·</info> keyfile.keyId    : <comment>' . ( is_string( $keyfile[ Keyfile::KEY_ID    ] ?? null ) ? $keyfile[ Keyfile::KEY_ID    ] : 'null' ) . '</comment>' ) ;
        }

        // Follow-up GET to read clientId + identifier (server-written
        // by the Zitadel sync, mirrored on the service row).
        $serviceFull = $this->apiGet( $client , "/services/$serviceKey" ) ;
        $clientId    = is_array( $serviceFull ) ? ( $serviceFull[ Oihana::CLIENT_ID ]  ?? null ) : null ;
        $identifier  = is_array( $serviceFull ) ? ( $serviceFull[ Schema::IDENTIFIER ] ?? null ) : null ;

        $state[ self::STATE_CLIENT_ID ]  = is_string( $clientId   ) ? $clientId   : null ;
        $state[ self::STATE_IDENTIFIER ] = is_string( $identifier ) ? $identifier : null ;

        [ $passed , $errors ] = $this->check( $io , is_string( $clientId )   && $clientId   !== '' , '  Zitadel clientId persisted'   , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_string( $identifier ) && $identifier !== '' , '  Zitadel identifier persisted' , $passed , $errors ) ;

        // Surface the persisted Arango identity so the operator can
        // compare it against the JWT `sub` claim logged in step 2.
        // The middleware resolves the service via
        // `Schema::IDENTIFIER === sub` — any mismatch here is the
        // root cause of a 401 in the M2M steps.
        $io->writeln( '  <info>·</info> arango.identifier: <comment>' . ( is_string( $identifier ) ? $identifier : 'null' ) . '</comment>' ) ;
        $io->writeln( '  <info>·</info> arango.clientId  : <comment>' . ( is_string( $clientId   ) ? $clientId   : 'null' ) . '</comment>' ) ;

        // Build the M2MApiClient that the rest of the smoke will use
        // for every authenticated call. No exchange happens yet — the
        // client lazily acquires the token on the first call (or on
        // step 2's explicit `getToken()`).
        if( is_array( $keyfile ) && is_string( $issuer ) && $issuer !== '' && is_string( $this->baseUrl ) && $this->baseUrl !== '' )
        {
            try
            {
                /** @var array<string, mixed> $keyfile */
                $state[ self::STATE_M2M_CLIENT ] = new M2MApiClient
                (
                    keyfile    : $keyfile ,
                    issuer     : $issuer ,
                    apiBaseUrl : $this->baseUrl
                ) ;
                [ $passed , $errors ] = $this->check( $io , true , '  M2MApiClient instantiated from keyfile' , $passed , $errors ) ;
            }
            catch( Throwable $e )
            {
                [ $passed , $errors ] = $this->check( $io , false , '  M2MApiClient instantiation failed: ' . $e->getMessage() , $passed , $errors ) ;
            }
        }
        else
        {
            $io->writeln( '  <comment>·</comment> M2MApiClient not built (missing keyfile / issuer / baseUrl) — Zitadel-dependent steps will skip' ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 2 — Acquire an M2M access token from the Zitadel token
     * endpoint via the JWT bearer assertion flow (RFC 7521 / 7523).
     *
     * Delegates to {@see M2MApiClient::getToken()} : the client signs
     * a short-lived JWT with the keyfile's RSA private key, sends it
     * as `assertion` (with `grant_type=urn:ietf:params:oauth:grant-type:jwt-bearer`)
     * to `/oauth/v2/token`, and the IdP returns a fresh access token.
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep2( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 2 — JWT bearer assertion → M2M access token' ) ;

        $m2mClient = $state[ self::STATE_M2M_CLIENT ] ?? null ;

        if( !$m2mClient instanceof M2MApiClient )
        {
            $io->writeln( '  <comment>·</comment> skipped — no M2MApiClient from step 1 (missing keyfile / issuer ?)' ) ;
            return [ $passed , $errors , $state ] ;
        }

        try
        {
            $token = $m2mClient->getToken() ;
            [ $passed , $errors ] = $this->check( $io , $token !== '' , 'M2MApiClient::getToken() → access_token returned' , $passed , $errors ) ;
            $io->writeln( '  <info>·</info> token length: ' . strlen( $token ) . ' chars' ) ;

            // Decode the access token claims (no signature check —
            // diagnostic only) so the operator can compare `sub`
            // against the persisted `arango.identifier` (step 1).
            // The middleware resolves the service by
            // `Schema::IDENTIFIER === sub` ; any mismatch here
            // explains a 401 cascade through steps 3+.
            $claims = decodeJwtClaims( $token ) ;

            if( is_array( $claims ) )
            {
                $iss = is_string( $claims[ JwtClaim::ISS ] ?? null ) ? $claims[ JwtClaim::ISS ] : '?' ;
                $sub = is_string( $claims[ JwtClaim::SUB ] ?? null ) ? $claims[ JwtClaim::SUB ] : '?' ;
                $aud = $claims[ JwtClaim::AUD ] ?? null ;

                $audStr = is_array( $aud )
                    ? implode( ',' , array_map( 'strval' , $aud ) )
                    : ( is_string( $aud ) ? $aud : '?' ) ;

                $io->writeln( "  <info>·</info> claims.iss : <comment>$iss</comment>" ) ;
                $io->writeln( "  <info>·</info> claims.aud : <comment>$audStr</comment>" ) ;
                $io->writeln( "  <info>·</info> claims.sub : <comment>$sub</comment>" ) ;

                $persistedIdentifier = $state[ self::STATE_IDENTIFIER ] ?? null ;

                if( is_string( $persistedIdentifier ) )
                {
                    [ $passed , $errors ] = $this->check
                    (
                        $io ,
                        $sub === $persistedIdentifier ,
                        "  claims.sub === arango.identifier ($sub vs $persistedIdentifier)" ,
                        $passed ,
                        $errors
                    ) ;
                }
            }
            else
            {
                $io->writeln( '  <comment>·</comment> claims: failed to decode token payload' ) ;
            }
        }
        catch( M2MException $e )
        {
            [ $passed , $errors ] = $this->check( $io , false , 'M2MApiClient::getToken() → ' . $e::class , $passed , $errors ) ;
            $io->writeln( '  <comment>·</comment> ' . substr( $e->getMessage() , 0 , 600 ) ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 3 — Hit a covered endpoint with the M2M token.
     *
     * The service's policy carries the primary permission resolved at
     * setup. When that permission's `path` is known we GET it
     * directly ; otherwise we fall back on `/permissions` (the most
     * likely covered path under Approche A).
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep3( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 3 — M2M GET <covered endpoint> → 200' ) ;

        $m2mClient = $state[ self::STATE_M2M_CLIENT ] ?? null ;

        if( !$m2mClient instanceof M2MApiClient )
        {
            $io->writeln( '  <comment>·</comment> skipped — no M2MApiClient from step 1' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $coveredPath = $this->resolveCoveredPath( $state ) ;
        $bearerHttp  = $this->buildBearerHttp( $m2mClient ) ;

        if( $bearerHttp === null )
        {
            $io->writeln( '  <comment>·</comment> skipped — token acquisition failed' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $status = $this->apiGetStatus( $bearerHttp , $coveredPath ) ;
        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::OK , "M2M GET $coveredPath → $status (200 expected)" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 4 — Hit an uncovered endpoint with the M2M token.
     *
     * `/roles` is a safe default for the negative case : the
     * primary permission used at setup never grants access to it
     * (unless Approche A's fallback happened to pick `roles:list`, in
     * which case we probe `/permissions` instead).
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep4( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 4 — M2M GET <uncovered endpoint> → 403' ) ;

        $m2mClient = $state[ self::STATE_M2M_CLIENT ] ?? null ;

        if( !$m2mClient instanceof M2MApiClient )
        {
            $io->writeln( '  <comment>·</comment> skipped — no M2MApiClient from step 1' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $uncovered  = $this->resolveUncoveredPath( $state ) ;
        $bearerHttp = $this->buildBearerHttp( $m2mClient ) ;

        if( $bearerHttp === null )
        {
            $io->writeln( '  <comment>·</comment> skipped — token acquisition failed' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $status = $this->apiGetStatus( $bearerHttp , $uncovered ) ;
        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::FORBIDDEN , "M2M GET $uncovered → $status (403 expected)" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 5 — Live propagation of `policy_has_permissions` onto the
     * service's Casbin tuples (Phase 4b refacto invariant).
     *
     * Sequence :
     *
     *   1. M2M GET on the secondary perm's path → 403 (the policy
     *      currently carries only the primary permission) ;
     *   2. `POST /policies/{policyKey}/permissions/{secondPermKey}` —
     *      attach the secondary perm to the policy ;
     *   3. M2M GET on the secondary perm's path → 200 (live
     *      propagation : the new tuple lands on `service:{_key}` in
     *      the same request, no cache lag) ;
     *   4. `DELETE /policies/{policyKey}/permissions/{secondPermKey}` —
     *      detach ;
     *   5. M2M GET on the secondary perm's path → 403 again.
     *
     * Skips with a comment if no usable secondary permission was
     * resolved at setup.
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep5( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 5 — policy_has_permissions live propagation (Phase 4b)' ) ;

        $m2mClient     = $state[ self::STATE_M2M_CLIENT ]       ?? null ;
        $policyKey     = $state[ self::STATE_POLICY_KEY ]       ?? null ;
        $secondPermKey = $state[ self::STATE_SECOND_PERM_KEY ]  ?? null ;
        $secondPath    = $state[ self::STATE_SECOND_PERM_PATH ] ?? null ;

        if( !$m2mClient instanceof M2MApiClient || !is_string( $policyKey ) || !is_string( $secondPermKey ) || !is_string( $secondPath ) )
        {
            $io->writeln( '  <comment>·</comment> skipped — missing m2mClient / policy / secondary perm' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $bearerHttp = $this->buildBearerHttp( $m2mClient ) ;

        if( $bearerHttp === null )
        {
            $io->writeln( '  <comment>·</comment> skipped — token acquisition failed' ) ;
            return [ $passed , $errors , $state ] ;
        }

        // 1. Pre-attach : the secondary path must be 403 (the service
        // does not have the perm yet).
        $preStatus = $this->apiGetStatus( $bearerHttp , $secondPath ) ;
        [ $passed , $errors ] = $this->check( $io , $preStatus === HttpStatusCode::FORBIDDEN , "M2M GET $secondPath → $preStatus (403 expected, pre-attach)" , $passed , $errors ) ;

        // 2. Attach the secondary perm to the policy.
        $attachStatus = $this->apiPostStatus( $client , "/policies/$policyKey/permissions/$secondPermKey" , [] ) ;
        [ $passed , $errors ] = $this->check( $io , $attachStatus >= 200 && $attachStatus < 300 , "POST /policies/$policyKey/permissions/$secondPermKey → $attachStatus" , $passed , $errors ) ;

        // 3. Post-attach : live propagation must light up the path.
        $postAttachStatus = $this->apiGetStatus( $bearerHttp , $secondPath ) ;
        [ $passed , $errors ] = $this->check( $io , $postAttachStatus === HttpStatusCode::OK , "M2M GET $secondPath → $postAttachStatus (200 expected, post-attach live propagation)" , $passed , $errors ) ;

        // 4. Detach the secondary perm.
        $detachStatus = $this->apiDeleteStatus( $client , "/policies/$policyKey/permissions/$secondPermKey" ) ;
        [ $passed , $errors ] = $this->check( $io , $detachStatus >= 200 && $detachStatus < 300 , "DELETE /policies/$policyKey/permissions/$secondPermKey → $detachStatus" , $passed , $errors ) ;

        // 5. Post-detach : the path must be 403 again.
        $postDetachStatus = $this->apiGetStatus( $bearerHttp , $secondPath ) ;
        [ $passed , $errors ] = $this->check( $io , $postDetachStatus === HttpStatusCode::FORBIDDEN , "M2M GET $secondPath → $postDetachStatus (403 expected, post-detach)" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 6 — Detach the policy from the service. The covered
     * endpoint becomes 403 within the same request (Phase 4a edge
     * sync invariant). Re-attach silently at the end so the
     * subsequent steps still have a covered endpoint to hit.
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep6( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 6 — DELETE policy attach → covered endpoint becomes 403 (live sync)' ) ;

        $m2mClient  = $state[ self::STATE_M2M_CLIENT ]  ?? null ;
        $serviceKey = $state[ self::STATE_SERVICE_KEY ] ?? null ;
        $policyKey  = $state[ self::STATE_POLICY_KEY ]  ?? null ;

        if( !$m2mClient instanceof M2MApiClient || !is_string( $serviceKey ) || !is_string( $policyKey ) )
        {
            $io->writeln( '  <comment>·</comment> skipped — missing m2mClient / service / policy' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $bearerHttp = $this->buildBearerHttp( $m2mClient ) ;

        if( $bearerHttp === null )
        {
            $io->writeln( '  <comment>·</comment> skipped — token acquisition failed' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $coveredPath = $this->resolveCoveredPath( $state ) ;

        $detachStatus = $this->apiDeleteStatus( $client , "/services/$serviceKey/policies/$policyKey" ) ;
        [ $passed , $errors ] = $this->check( $io , $detachStatus >= 200 && $detachStatus < 300 , "DELETE /services/$serviceKey/policies/$policyKey → $detachStatus" , $passed , $errors ) ;

        $reHitStatus = $this->apiGetStatus( $bearerHttp , $coveredPath ) ;
        [ $passed , $errors ] = $this->check( $io , $reHitStatus === HttpStatusCode::FORBIDDEN , "M2M GET $coveredPath → $reHitStatus (403 after detach)" , $passed , $errors ) ;

        // Re-attach silently so the remaining steps have a covered
        // endpoint to hit.
        $reattachStatus = $this->apiPostStatus( $client , "/services/$serviceKey/policies/$policyKey" , [] ) ;

        if( !( $reattachStatus >= 200 && $reattachStatus < 300 ) )
        {
            $io->writeln( "  <comment>·</comment> re-attach returned $reattachStatus — subsequent steps may misbehave" ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 7 — Flip the service to `active=false`. The middleware
     * must refuse the M2M token immediately on the next request.
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep7( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 7 — PATCH active=false → M2M GET refused' ) ;

        $m2mClient  = $state[ self::STATE_M2M_CLIENT ]  ?? null ;
        $serviceKey = $state[ self::STATE_SERVICE_KEY ] ?? null ;

        if( !$m2mClient instanceof M2MApiClient || !is_string( $serviceKey ) )
        {
            $io->writeln( '  <comment>·</comment> skipped — missing m2mClient / service' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $bearerHttp = $this->buildBearerHttp( $m2mClient ) ;

        if( $bearerHttp === null )
        {
            $io->writeln( '  <comment>·</comment> skipped — token acquisition failed' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $patchStatus = $this->apiPatchStatus( $client , "/services/$serviceKey" , [ Schema::ACTIVE => false ] ) ;
        [ $passed , $errors ] = $this->check( $io , $patchStatus >= 200 && $patchStatus < 300 , "PATCH /services/$serviceKey active=false → $patchStatus" , $passed , $errors ) ;

        $coveredPath = $this->resolveCoveredPath( $state ) ;

        $reHitStatus = $this->apiGetStatus( $bearerHttp , $coveredPath ) ;
        [ $passed , $errors ] = $this->check( $io , $reHitStatus === HttpStatusCode::UNAUTHORIZED , "M2M GET $coveredPath → $reHitStatus (401 expected, service inactive)" , $passed , $errors ) ;

        // Re-activate silently so step 8 starts from a clean baseline
        // (active=true) before testing the owner-account gate. The
        // explicit `active=true` assertion still happens at step 9.
        $reactivateStatus = $this->apiPatchStatus( $client , "/services/$serviceKey" , [ Schema::ACTIVE => true ] ) ;

        if( !( $reactivateStatus >= 200 && $reactivateStatus < 300 ) )
        {
            $io->writeln( "  <comment>·</comment> re-activate returned $reactivateStatus — step 8 baseline may misbehave" ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 8 — Owner-account-disabled gate (Phase 3 invariant).
     *
     * Flipping the owner user to `status=disabled` must immediately
     * cause the middleware to refuse any M2M call from a service
     * owned by that user — regardless of the service's own `active`
     * flag. We restore `status=active` at the end so the remaining
     * steps run against a clean baseline.
     *
     * 🚨 The status goes through `PATCH /users/{key}/status` : the generic
     * `PATCH /users/{key}` never changes it, and a step calling it leaves the
     * owner active — the gate is then never exercised.
     *
     * Note : disabling revokes any active sessions and refresh tokens of
     * that user as a side-effect (cf. `disable user revoke` invariant).
     * Our test user has no PKCE session, so the side-effect is a no-op here.
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep8( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 8 — Owner status=disabled → M2M GET refused (Phase 3 gate)' ) ;

        $m2mClient = $state[ self::STATE_M2M_CLIENT ] ?? null ;
        $userKey   = $state[ self::STATE_USER_KEY ]   ?? null ;

        if( !$m2mClient instanceof M2MApiClient || !is_string( $userKey ) )
        {
            $io->writeln( '  <comment>·</comment> skipped — missing m2mClient / user' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $bearerHttp = $this->buildBearerHttp( $m2mClient ) ;

        if( $bearerHttp === null )
        {
            $io->writeln( '  <comment>·</comment> skipped — token acquisition failed' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $coveredPath = $this->resolveCoveredPath( $state ) ;

        $disableStatus = $this->apiPatchStatus( $client , "/users/$userKey/status" , [ UserStatusController::STATUS_KEY => UserStatus::DISABLED ] ) ;
        [ $passed , $errors ] = $this->check( $io , $disableStatus >= 200 && $disableStatus < 300 , "PATCH /users/$userKey/status status=disabled → $disableStatus" , $passed , $errors ) ;

        // Pull the verbose tuple to check both the HTTP code AND the
        // discriminating `reason` field on the body — the middleware
        // surfaces `ApiReason::ACCOUNT_DISABLED` specifically when
        // `isOwnerAccountDisabled($ownerKey)` returns true (cf.
        // CheckJwtAuthentication::process).
        [ , $refusedStatus , $refusedRaw ] = $this->apiGetVerbose( $bearerHttp , $coveredPath ) ;
        [ $passed , $errors ] = $this->check( $io , $refusedStatus === HttpStatusCode::UNAUTHORIZED , "M2M GET $coveredPath → $refusedStatus (401 expected, owner disabled)" , $passed , $errors ) ;

        $refusedReason = $this->extractReason( $refusedRaw ) ;
        [ $passed , $errors ] = $this->check( $io , $refusedReason === ApiReason::ACCOUNT_DISABLED , "  body reason: <comment>" . ( $refusedReason ?? 'null' ) . "</comment> (expected '" . ApiReason::ACCOUNT_DISABLED . "')" , $passed , $errors ) ;

        // Restore the owner so the rest of the smoke runs cleanly.
        $restoreStatus = $this->apiPatchStatus( $client , "/users/$userKey/status" , [ UserStatusController::STATUS_KEY => UserStatus::ACTIVE ] ) ;
        [ $passed , $errors ] = $this->check( $io , $restoreStatus >= 200 && $restoreStatus < 300 , "PATCH /users/$userKey/status status=active → $restoreStatus" , $passed , $errors ) ;

        $restoredHitStatus = $this->apiGetStatus( $bearerHttp , $coveredPath ) ;
        [ $passed , $errors ] = $this->check( $io , $restoredHitStatus === HttpStatusCode::OK , "M2M GET $coveredPath → $restoredHitStatus (200 expected, owner restored)" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 9 — Flip back to `active=true`. The covered endpoint
     * accepts the M2M token again. Step 7 already silently restored
     * `active=true` so this step is mostly a confirmation assertion ;
     * we re-PATCH it explicitly anyway to keep the step idempotent
     * regardless of partial re-runs.
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep9( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 9 — PATCH active=true → M2M GET accepted again' ) ;

        $m2mClient  = $state[ self::STATE_M2M_CLIENT ]  ?? null ;
        $serviceKey = $state[ self::STATE_SERVICE_KEY ] ?? null ;

        if( !$m2mClient instanceof M2MApiClient || !is_string( $serviceKey ) )
        {
            $io->writeln( '  <comment>·</comment> skipped — missing m2mClient / service' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $patchStatus = $this->apiPatchStatus( $client , "/services/$serviceKey" , [ Schema::ACTIVE => true ] ) ;
        [ $passed , $errors ] = $this->check( $io , $patchStatus >= 200 && $patchStatus < 300 , "PATCH /services/$serviceKey active=true → $patchStatus" , $passed , $errors ) ;

        // Force a fresh exchange after re-activation so the cached
        // token (acquired before the inactivation) doesn't mask a
        // potential server-side denylist.
        $bearerHttp = $this->buildBearerHttp( $m2mClient ) ;

        if( $bearerHttp === null )
        {
            $io->writeln( '  <comment>·</comment> skipped — token acquisition failed' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $coveredPath = $this->resolveCoveredPath( $state ) ;

        $reHitStatus = $this->apiGetStatus( $bearerHttp , $coveredPath ) ;
        [ $passed , $errors ] = $this->check( $io , $reHitStatus === HttpStatusCode::OK , "M2M GET $coveredPath → $reHitStatus (200 expected, service reactivated)" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 10 — Rotate the service's User Key.
     *
     * This validates :
     *
     *   - the rotate endpoint returns a fresh keyfile JSON (RSA
     *     private key + new keyId) ;
     *   - a brand-new {@see M2MApiClient} built from the OLD keyfile
     *     is rejected at the IdP (the previous key is gone
     *     server-side) ;
     *   - a brand-new {@see M2MApiClient} built from the NEW keyfile
     *     successfully obtains an access token AND can hit the
     *     covered endpoint ;
     *   - the underlying `service:{_key}` Casbin subject is stable
     *     across the rotation (the policy attach is preserved, no
     *     reset needed).
     *
     * Note : already-issued JWTs (cached on the original M2MApiClient
     * instance from step 1) remain valid until their `exp` — we
     * therefore never reuse the original instance to test rotation.
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep10( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 10 — Rotate keyfile → old refused, new accepted at IdP exchange' ) ;

        $serviceKey = $state[ self::STATE_SERVICE_KEY ] ?? null ;
        $issuer     = $state[ self::STATE_ISSUER ]      ?? null ;
        $oldKeyfile = $state[ self::STATE_KEYFILE ]     ?? null ;

        if( !is_string( $serviceKey ) || !is_array( $oldKeyfile ) )
        {
            $io->writeln( '  <comment>·</comment> skipped — missing service / oldKeyfile' ) ;
            return [ $passed , $errors , $state ] ;
        }

        if( !is_string( $issuer ) || !is_string( $this->baseUrl ) )
        {
            $io->writeln( '  <comment>·</comment> skipped — no Zitadel issuer / API baseUrl configured' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $rotate     = $this->apiPost( $client , "/services/$serviceKey/rotate-key" , [] ) ;
        $newKeyfile = is_array( $rotate ) ? ( $rotate[ Oihana::KEYFILE ] ?? null ) : null ;
        $newKeyId   = is_array( $rotate ) ? ( $rotate[ Oihana::KEY_ID ]  ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , is_array( $newKeyfile ) && !empty( $newKeyfile[ Keyfile::KEY ] ?? null ) , "POST /services/$serviceKey/rotate-key → new keyfile returned" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_string( $newKeyId ) && $newKeyId !== '' , '  new keyId returned' , $passed , $errors ) ;

        if( !is_array( $newKeyfile ) )
        {
            return [ $passed , $errors , $state ] ;
        }

        // OLD keyfile : a brand-new client with the old key must be
        // rejected by the IdP — the underlying RSA key has been
        // deleted server-side by the rotate flow.
        try
        {
            /** @var array<string, mixed> $oldKeyfile */
            $oldClient = new M2MApiClient
            (
                keyfile    : $oldKeyfile ,
                issuer     : $issuer ,
                apiBaseUrl : $this->baseUrl
            ) ;
            $oldClient->getToken() ;
            [ $passed , $errors ] = $this->check( $io , false , '  OLD keyfile exchange should have failed but a token was returned' , $passed , $errors ) ;
        }
        catch( KeyfileInvalidException )
        {
            [ $passed , $errors ] = $this->check( $io , true , '  OLD keyfile exchange refused (KeyfileInvalidException)' , $passed , $errors ) ;
        }
        catch( IdentityProviderUnavailableException $e )
        {
            // 🚨 An outage says nothing of the old key : the step fails instead of passing by mistake.
            [ $passed , $errors ] = $this->check( $io , false , '  OLD keyfile exchange not checked, the IdP could not answer: ' . $e->getMessage() , $passed , $errors ) ;
        }

        // NEW keyfile : exchange must succeed AND the resulting token
        // must hit the covered endpoint with 200 (Casbin subject
        // `service:{_key}` survives the rotation — same policy attach).
        try
        {
            /** @var array<string, mixed> $newKeyfile */
            $newClient = new M2MApiClient
            (
                keyfile    : $newKeyfile ,
                issuer     : $issuer ,
                apiBaseUrl : $this->baseUrl
            ) ;
            $newToken = $newClient->getToken() ;
            [ $passed , $errors ] = $this->check( $io , $newToken !== '' , '  NEW keyfile exchange accepted (token returned)' , $passed , $errors ) ;

            $bearerHttp  = $this->buildBearerHttp( $newClient ) ;
            $coveredPath = $this->resolveCoveredPath( $state ) ;
            $reHitStatus = $bearerHttp !== null ? $this->apiGetStatus( $bearerHttp , $coveredPath ) : 0 ;
            [ $passed , $errors ] = $this->check( $io , $reHitStatus === HttpStatusCode::OK , "  M2M GET $coveredPath with NEW keyfile → $reHitStatus (200 expected, Casbin subject stable)" , $passed , $errors ) ;

            // Replace the m2mClient on state so step 11 invalidates
            // the currently-active client.
            $state[ self::STATE_M2M_CLIENT ] = $newClient ;
            $state[ self::STATE_KEYFILE ]    = $newKeyfile ;
            $state[ self::STATE_KEY_ID ]     = is_string( $newKeyId ) ? $newKeyId : $state[ self::STATE_KEY_ID ] ;
        }
        catch( M2MException $e )
        {
            [ $passed , $errors ] = $this->check( $io , false , '  NEW keyfile exchange failed: ' . substr( $e->getMessage() , 0 , 400 ) , $passed , $errors ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 11 — Activities timeline check (Phase 5.7).
     *
     * Hits the two admin-side activities surfaces shipped in
     * Phase 5.7 to confirm that the operations of steps 1-10 have
     * been correctly traced in `audit_logs` with `agent =
     * service._key` (Phase 5.7.1 patch on the AuditLog middleware
     * that strips the `service:` namespace prefix from the
     * Casbin subject before persisting the row).
     *
     * Two surfaces tested :
     *
     *   - `GET /services/{id}/activities` (admin direct).
     *   - `GET /users/{userId}/services/{serviceId}/activities`
     *     (admin shortcut on the user's profile page).
     *
     * The self-service surface `/me/services/{id}/activities` is
     * not exercised here — it would require a PKCE token of the
     * service's owner (the ephemeral test user), which the smoke
     * does not have.
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep11( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 11 — User-scoped service listing + activities timeline check' ) ;

        $serviceKey = $state[ self::STATE_SERVICE_KEY ] ?? null ;
        $userKey    = $state[ self::STATE_USER_KEY ]    ?? null ;

        if( !is_string( $serviceKey ) || !is_string( $userKey ) )
        {
            $io->writeln( '  <comment>·</comment> skipped — missing service / user state (run earlier steps first)' ) ;
            return [ $passed , $errors , $state ] ;
        }

        // 0. Admin user-scoped service listing (regression check).
        //    GET /users/{id}/services was registered in routes.php as
        //    of the Phase 2.4 services chantier but its DI factory was
        //    never created — the route silently returned 404 "Route
        //    not found" until the Phase 5.7.E wiring fix landed
        //    (2026-05-07). This block prevents the regression : the
        //    list must be returned and must contain the test service.
        $userServices = $this->apiGet( $client , "/users/$userKey/services" ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $userServices ) , "GET /users/$userKey/services → list returned" , $passed , $errors ) ;

        if( is_array( $userServices ) )
        {
            $found = false ;

            foreach( $userServices as $row )
            {
                if( is_array( $row ) && ( $row[ Schema::_KEY ] ?? null ) === $serviceKey )
                {
                    $found = true ;
                    break ;
                }
            }

            [ $passed , $errors ] = $this->check( $io , $found , "  test service $serviceKey present in the user's services list" , $passed , $errors ) ;
        }

        // 1. Admin direct.
        $adminList = $this->apiGet( $client , "/services/$serviceKey/activities" ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $adminList ) , "GET /services/$serviceKey/activities → list returned" , $passed , $errors ) ;

        if( is_array( $adminList ) )
        {
            $count = count( $adminList ) ;
            $io->writeln( "  <info>·</info> admin direct activities count: <comment>$count</comment>" ) ;
            [ $passed , $errors ] = $this->check( $io , $count >= 1 , '  at least 1 audit_log traced for the service (POST /services + others)' , $passed , $errors ) ;
        }

        // 2. Admin shortcut on user's profile.
        $userScopedList = $this->apiGet( $client , "/users/$userKey/services/$serviceKey/activities" ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $userScopedList ) , "GET /users/$userKey/services/$serviceKey/activities → list returned" , $passed , $errors ) ;

        if( is_array( $userScopedList ) && is_array( $adminList ) )
        {
            [ $passed , $errors ] = $this->check( $io , count( $userScopedList ) === count( $adminList ) , "  user-scoped list count matches admin direct (" . count( $userScopedList ) . ' === ' . count( $adminList ) . ')' , $passed , $errors ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 12 — The expiration of the service, set, refused, kept and removed
     * through the admin route.
     *
     *   - `PATCH { expiresAt: "P30D" }` stores a date to come ;
     *   - `PATCH { expiresAt: "P30" }` (a truncated duration) answers `400`
     *     with `reason = expiration_invalid`, and the stored date stays ;
     *   - `POST /services` with the same unreadable value answers the same
     *     `400` — refused before anything is created ;
     *   - a `PATCH` that does not name `expiresAt` leaves the date alone ;
     *   - `PATCH { expiresAt: null }` removes it, and the M2M token is still
     *     accepted on the covered endpoint : a service without expiration
     *     never expires.
     *
     * The step ends with the service without expiration, as step 1 created it.
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep12( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 12 — PATCH expiresAt : set, refused when unreadable, kept, removed by null' ) ;

        $m2mClient  = $state[ self::STATE_M2M_CLIENT ]  ?? null ;
        $serviceKey = $state[ self::STATE_SERVICE_KEY ] ?? null ;

        if( !$m2mClient instanceof M2MApiClient || !is_string( $serviceKey ) )
        {
            $io->writeln( '  <comment>·</comment> skipped — missing m2mClient / service' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $path = "/services/$serviceKey" ;

        // ── A duration sets a date to come.

        [ $result , $status ] = $this->apiPatchVerbose( $client , $path , [ self::EXPIRES_AT => 'P30D' ] ) ;

        $expiresAt = $this->readExpiresAt( $result ) ;
        $expiry    = is_string( $expiresAt ) ? strtotime( $expiresAt ) : false ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::OK , "PATCH $path expiresAt=P30D → $status" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $expiry !== false && $expiry > time() , 'the response carries a date to come : ' . json_encode( $expiresAt ) , $passed , $errors ) ;

        // ── An unreadable value is refused, and changes nothing.

        [ , $status , $raw ] = $this->apiPatchVerbose( $client , $path , [ self::EXPIRES_AT => 'P30' ] ) ;

        $reason = $this->extractReason( $raw ) ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::BAD_REQUEST , "PATCH $path expiresAt=P30 → $status (400 expected)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $reason === ApiReason::EXPIRATION_INVALID , 'reason = ' . json_encode( $reason ) . ' (' . ApiReason::EXPIRATION_INVALID . ' expected)' , $passed , $errors ) ;

        $stored = $this->readExpiresAt( $this->apiGet( $client , $path ) ) ;

        [ $passed , $errors ] = $this->check( $io , $stored === $expiresAt , 'the stored date did not move : ' . json_encode( $stored ) , $passed , $errors ) ;

        // ── The same value is refused at creation, before anything is created.

        [ , $status , $raw ] = $this->apiPostVerbose( $client , '/services' , [ Schema::NAME => self::TEST_PREFIX . 'unreadable_expiration' , self::EXPIRES_AT => 'P30' ] ) ;

        $reason = $this->extractReason( $raw ) ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::BAD_REQUEST , "POST /services expiresAt=P30 → $status (400 expected)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $reason === ApiReason::EXPIRATION_INVALID , 'reason = ' . json_encode( $reason ) . ' (' . ApiReason::EXPIRATION_INVALID . ' expected)' , $passed , $errors ) ;

        // ── A body that does not name the expiration leaves it alone.

        $status = $this->apiPatchStatus( $client , $path , [ Schema::ACTIVE => true ] ) ;
        $stored = $this->readExpiresAt( $this->apiGet( $client , $path ) ) ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::OK , "PATCH $path active=true, no expiresAt → $status" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $stored === $expiresAt , 'the stored date did not move : ' . json_encode( $stored ) , $passed , $errors ) ;

        // ── An explicit null removes it.

        $status = $this->apiPatchStatus( $client , $path , [ self::EXPIRES_AT => null ] ) ;
        $stored = $this->readExpiresAt( $this->apiGet( $client , $path ) ) ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::OK , "PATCH $path expiresAt=null → $status" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $stored === null , 'the service has no expiration any more : ' . json_encode( $stored ) , $passed , $errors ) ;

        // ── A service without expiration is still accepted.

        $bearerHttp = $this->buildBearerHttp( $m2mClient ) ;

        if( $bearerHttp === null )
        {
            $io->writeln( '  <comment>·</comment> skipped — token acquisition failed' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $coveredPath = $this->resolveCoveredPath( $state ) ;
        $hitStatus   = $this->apiGetStatus( $bearerHttp , $coveredPath ) ;

        [ $passed , $errors ] = $this->check( $io , $hitStatus === HttpStatusCode::OK , "M2M GET $coveredPath → $hitStatus (200 expected, no expiration)" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 13 — DELETE the service. The cascade Phase 4c must :
     *
     *   - remove the Arango vertex (`GET /services/{_key}` → 404) ;
     *   - purge the Casbin tuples for `service:{_key}` ;
     *   - cause the next M2M request with a previously-issued token
     *     to be rejected with `401`.
     *
     * The previously-issued token comes from the NEW keyfile of step
     * 10 — we pre-acquire a fresh token BEFORE the DELETE so the
     * rejection is unambiguous (token was valid at issue time, refers
     * to a service that no longer exists).
     *
     * @param State $state
     *
     * @return StepResult
     */
    protected function runStep13( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 13 — DELETE service → vertex 404 + M2M token 401 (cascade Phase 4c)' ) ;

        $m2mClient  = $state[ self::STATE_M2M_CLIENT ]  ?? null ;
        $serviceKey = $state[ self::STATE_SERVICE_KEY ] ?? null ;

        if( !$m2mClient instanceof M2MApiClient || !is_string( $serviceKey ) )
        {
            $io->writeln( '  <comment>·</comment> skipped — missing m2mClient / service' ) ;
            return [ $passed , $errors , $state ] ;
        }

        // Pre-acquire a fresh token BEFORE the DELETE so we can hit
        // the API with a token that was valid at issue time but
        // refers to a service that no longer exists.
        $bearerHttp = $this->buildBearerHttp( $m2mClient ) ;

        $deleteStatus = $this->apiDeleteStatus( $client , "/services/$serviceKey" ) ;
        [ $passed , $errors ] = $this->check( $io , $deleteStatus >= 200 && $deleteStatus < 300 , "DELETE /services/$serviceKey → $deleteStatus" , $passed , $errors ) ;

        if( $deleteStatus >= 200 && $deleteStatus < 300 )
        {
            // Clear the serviceKey from state so the cleanup phase
            // doesn't log a redundant 404.
            $state[ self::STATE_SERVICE_KEY ] = null ;
        }

        // Vertex-level confirmation. The API convention here :
        // a GET on a row that has just been deleted does not return
        // 404 — it returns 200 with a `result: null` envelope (cf.
        // AuthTestApplicationsCascadeCommand step 5 commentary).
        // Both shapes count as "vertex gone" ; anything else means
        // the cascade vertex deletion did not actually wipe the row.
        [ $vertexResult , $vertexStatus , $vertexRaw ] = $this->apiGetVerbose( $client , "/services/$serviceKey" ) ;

        $vertexGone = $vertexStatus === HttpStatusCode::NOT_FOUND
            || ( $vertexStatus === HttpStatusCode::OK && $vertexResult === null ) ;

        [ $passed , $errors ] = $this->check
        (
            $io ,
            $vertexGone ,
            "GET /services/$serviceKey → status=$vertexStatus, vertex " . ( $vertexGone ? 'gone' : 'still present' ) ,
            $passed ,
            $errors
        ) ;

        if( is_string( $vertexRaw ) && $vertexRaw !== '' )
        {
            $io->writeln( '  <comment>·</comment> vertex GET body (first 400): ' . substr( $vertexRaw , 0 , 400 ) ) ;
        }

        if( $bearerHttp === null )
        {
            $io->writeln( '  <comment>·</comment> skipped — pre-DELETE token acquisition failed' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $coveredPath = $this->resolveCoveredPath( $state ) ;

        // Token-level confirmation. When the vertex is truly gone, the
        // middleware's `resolveService($sub)` returns null and the
        // request falls through to the PKCE branch → `401 session
        // expired`. If the vertex is still there (cascade bug), the
        // middleware authenticates the M2M request, finds no Casbin
        // tuples (they were purged by the afterDelete signal of
        // Phase 4a), and the Authorized middleware denies → `403`.
        // We assert 401 strictly ; a 403 surfaces the cascade bug
        // explicitly rather than masking it as "any 4xx".
        [ , $reHitStatus , $reHitRaw ] = $this->apiGetVerbose( $bearerHttp , $coveredPath ) ;
        [ $passed , $errors ] = $this->check( $io , $reHitStatus === HttpStatusCode::UNAUTHORIZED , "M2M GET $coveredPath → $reHitStatus (401 expected, service deleted)" , $passed , $errors ) ;

        // Surface the response body when the M2M assertion fails so the
        // operator can read the discriminating `reason` (the middleware
        // surfaces ApiReason::SESSION_EXPIRED on a missing service vs
        // a different reason on a Casbin-level rejection).
        if( $reHitStatus !== 401 && is_string( $reHitRaw ) && $reHitRaw !== '' )
        {
            $reHitReason = $this->extractReason( $reHitRaw ) ;
            $io->writeln( '  <comment>·</comment> M2M GET reason: <comment>' . ( $reHitReason ?? 'null' ) . '</comment>' ) ;
            $io->writeln( '  <comment>·</comment> M2M GET body (first 400): ' . substr( $reHitRaw , 0 , 400 ) ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Best-effort sweep of every artefact whose `name` (or `email`
     * for users) starts with {@see self::TEST_PREFIX}. Walks
     * `/services`, `/policies` and `/users` (filtered server-side
     * when supported, client-side otherwise) and DELETEs each match.
     * Silent on individual rows unless `$silent` is `false` — only
     * the count is returned so the caller can summarise.
     *
     * @return int Number of rows successfully deleted.
     */
    protected function sweepLeftovers( SymfonyStyle $io , Client $client , bool $silent = false ) :int
    {
        $count    = 0 ;
        $resources =
        [
            [ '/services' , 'service' ] ,
            [ '/policies' , 'policy'  ] ,
            [ '/users'    , 'user'    ] ,
        ] ;

        foreach( $resources as [ $listPath , $kind ] )
        {
            $rows = $this->apiGet( $client , $listPath . '?limit=200' ) ;

            if( !is_array( $rows ) )
            {
                continue ;
            }

            foreach( $rows as $row )
            {
                if( !is_array( $row ) )
                {
                    continue ;
                }

                $name = $row[ Schema::NAME ] ?? ( $row[ Schema::EMAIL ] ?? null ) ;
                $key  = $row[ Schema::_KEY ] ?? null ;

                if( !is_string( $name ) || !is_string( $key ) )
                {
                    continue ;
                }

                if( !str_starts_with( $name , self::TEST_PREFIX ) )
                {
                    continue ;
                }

                $status = $this->apiDeleteStatus( $client , "$listPath/$key" ) ;

                if( $status >= 200 && $status < 300 )
                {
                    $count++ ;

                    if( !$silent )
                    {
                        $io->writeln( "  <info>✓</info> swept $kind '$name' (_key=$key)" ) ;
                    }
                }
                elseif( !$silent )
                {
                    $io->writeln( "  <comment>·</comment> $kind '$name' DELETE returned $status" ) ;
                }
            }
        }

        return $count ;
    }

    // =========================================================================
    // Private helpers
    // =========================================================================

    /**
     * Builds a Guzzle client pre-loaded with a fresh Bearer token
     * acquired through the {@see M2MApiClient} JWT bearer assertion
     * flow.
     *
     * Used by every step that needs to assert on a specific HTTP
     * status code (200 / 401 / 403) — the {@see M2MApiClient} itself
     * deals only with happy-path data and exceptions, so we drop
     * down to a raw Guzzle pre-authenticated client when status-aware
     * checks are required.
     *
     * The lib's in-memory cache (`$cachedToken` + `$cachedExpiresAt`,
     * applicative — distinct from Memcached) keeps the same access
     * token for ~59 minutes. There is currently no public flush, so
     * steps that toggle server-side state (`active=true` after a
     * deactivation, owner re-enabled, …) trust that the server-side
     * gate honours the unchanged token AS-IS — which it does, because
     * each request is re-validated against the live Arango row by
     * {@see CheckJwtAuthentication::validateM2MService} +
     * {@see CheckJwtAuthentication::isOwnerAccountDisabled}.
     *
     * Returns `null` on token acquisition failure (the caller logs
     * a `skipped` line and bumps no counter) or when the base URL
     * has not been resolved yet (caller must invoke
     * {@see buildApiClient()} first to populate `$resolvedBaseUrl`).
     */
    private function buildBearerHttp( M2MApiClient $m2mClient ) :?Client
    {
        if( !is_string( $this->resolvedBaseUrl ) || $this->resolvedBaseUrl === '' )
        {
            return null ;
        }

        try
        {
            $token = $m2mClient->getToken() ;
        }
        catch( M2MException )
        {
            return null ;
        }

        return $this->buildBearerClient( $this->resolvedBaseUrl , $token ) ;
    }

    /**
     * Extracts the discriminating `reason` field from a JSON error
     * envelope ({@see CheckJwtAuthentication::fail} surfaces it via
     * {@see Output::REASON} when the failure is rich enough — e.g.
     * `account_disabled` for the owner gate, `session_expired` for
     * a missing session row).
     *
     * Returns `null` when the body is not a JSON object or carries
     * no `reason` string.
     */
    private function extractReason( string $raw ) :?string
    {
        if( $raw === '' )
        {
            return null ;
        }

        $decoded = json_decode( $raw , true ) ;

        if( !is_array( $decoded ) )
        {
            return null ;
        }

        $reason = $decoded[ Output::REASON ] ?? null ;

        return is_string( $reason ) && $reason !== '' ? $reason : null ;
    }

    /**
     * Reads the `expiresAt` of a service, as a `GET` or a `PATCH` returned it.
     *
     * @param mixed $service The unwrapped `result` of the response.
     *
     * @return mixed The expiration, null when the service carries none.
     */
    private function readExpiresAt( mixed $service ) :mixed
    {
        if( is_object( $service ) )
        {
            $service = get_object_vars( $service ) ;
        }

        return is_array( $service ) ? ( $service[ self::EXPIRES_AT ] ?? null ) : null ;
    }

    /**
     * Picks a placeholder-free GET permission row from `$rows` that
     * satisfies all of :
     *
     *   - has a `_key` ;
     *   - `action === 'GET'` (so we can hit the route with M2M GET) ;
     *   - `object` starts with `/` and contains NO route placeholder
     *     (`:` Slim-style or `{` regex-style). This rules out
     *     `audit:get` (`/audit/:id`) in favour of `audit:list`
     *     (`/audit`), so the path returned is always hittable as-is
     *     without inventing an id ;
     *   - the row's `_key` differs from `$excludeKey` (when provided) ;
     *   - the `object` differs from `$excludePath` (when provided).
     *
     * The DEFAULT skin of `/permissions` already projects `_key`,
     * `subject`, `object`, `action`, `effect`, `description` (cf.
     * `definitions/@api/auth/permissions/permissions.php` AQL::FIELDS)
     * so we can pick from `$rows` without any follow-up GET. The
     * `object` field models the route path itself (the `auth-seed.toml`
     * convention is documented in docs/fr/auth/permissions.md).
     *
     * Returns `[ key, object ]` on success, `[ null, null ]` when
     * nothing matched.
     *
     * @param array<int, mixed> $rows
     * @return array{0: ?string, 1: ?string}
     */
    private function pickPermission( array $rows , ?string $excludeKey , ?string $excludePath ) :array
    {
        foreach( $rows as $row )
        {
            if( !is_array( $row ) )
            {
                continue ;
            }

            $key    = $row[ Schema::_KEY ]   ?? null ;
            $action = $row[ Oihana::ACTION ] ?? null ;
            $object = $row[ Oihana::OBJECT ] ?? null ;

            if( !is_string( $key ) || !is_string( $action ) || !is_string( $object ) )
            {
                continue ;
            }

            if( $action !== HttpMethod::GET )
            {
                continue ;
            }

            if( !str_starts_with( $object , '/' ) )
            {
                continue ;
            }

            // Skip any path with a route placeholder (`/audit/:id`,
            // `/users/{id:[0-9]+}`, …) — we want a path hittable
            // as-is without inventing an id, and the perm we pick
            // must cover that exact path. Listable routes such as
            // `/audit`, `/apis`, `/permissions` are placeholder-free
            // by design and plenty in the seed.
            if( str_contains( $object , ':' ) || str_contains( $object , '{' ) )
            {
                continue ;
            }

            if( is_string( $excludeKey ) && $key === $excludeKey )
            {
                continue ;
            }

            if( is_string( $excludePath ) && $object === $excludePath )
            {
                continue ;
            }

            return [ $key , $object ] ;
        }

        return [ null , null ] ;
    }

    /**
     * Resolves the path the M2M token should be allowed to hit.
     * Prefers `state.permPath` when it carries a usable HTTP path ;
     * falls back on `/permissions` (the default Approche A target).
     *
     * @param State $state
     */
    private function resolveCoveredPath( array $state ) :string
    {
        $path = $state[ self::STATE_PERM_PATH ] ?? null ;

        return is_string( $path ) && $path !== '' ? $path : '/permissions' ;
    }

    /**
     * Resolves the path the M2M token should NOT be allowed to hit.
     * Picks `/roles` by convention — its `roles:list` perm is a
     * separate seed entry, distinct from `permissions:list`. Falls
     * back on `/permissions` if `/roles` happens to be the covered
     * path (extremely unlikely under Approche A).
     *
     * @param State $state
     */
    private function resolveUncoveredPath( array $state ) :string
    {
        $covered = $this->resolveCoveredPath( $state ) ;

        return $covered === '/roles' ? '/permissions' : '/roles' ;
    }
}
