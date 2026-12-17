<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;

use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;
use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\enums\Definition;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\jwt\JwtClaim;
use oihana\files\exceptions\FileException;
use oihana\m2m\exceptions\IdentityProviderUnavailableException;
use oihana\m2m\exceptions\M2MException;
use oihana\m2m\M2MApiClient;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Slim\App;

use Symfony\Component\Console\Helper\ProgressIndicator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

use function oihana\api\helpers\routing\expandOptionalSegments;
use function oihana\api\init\initRoutes;
use function oihana\files\assertFile;
use function oihana\auth\jwt\helpers\decodeJwtClaims;

/**
 * Probes a Service Account against the API surface, comparing the M2M
 * token's actual HTTP responses with the Casbin policies attached to
 * the service.
 *
 * Reads an external keyfile (JSON, RSA private key + Zitadel
 * coordinates), exchanges it against the IdP for an M2M access token,
 * then walks the Slim route registry and hits each route under the
 * M2M identity. Every hit is compared with the **oracle** built from
 * `GET /services/{_key}/permissions/effective` (called under an admin
 * PKCE token) — the Casbin-deduplicated union of the service's direct
 * permissions and those inherited via its policies.
 *
 * Three classes of result :
 *
 *   - **EXPECTED_OK**        : permission in oracle, route returned 200.
 *   - **EXPECTED_FORBIDDEN** : permission absent from oracle, route returned 403.
 *   - **MISMATCH**           : everything else — escalation (200 without
 *                              the perm), unexpected denial (403 with the
 *                              perm), or stale seed (route without any
 *                              seeded permission). Surfaced in the
 *                              report and forces a non-zero exit code.
 *
 * V1 limitations :
 *
 *   - Only routes WITHOUT path placeholders (`:id`, `:targetId`…) are
 *     probed. Parameterized routes are skipped with a note — exercising
 *     them reliably needs a per-resource id resolver that V2 will
 *     introduce as a `--id-resolver` config.
 *   - Default to GET only (`--methods`). Mutating verbs are opt-in to
 *     keep the probe non-destructive against a real environment.
 *   - Routes M2M-incompatible by design (`/me/*`, `/login*`,
 *     `/callback`, `/webhooks/*`, `/logout`) are skipped automatically.
 *
 * Usage :
 *
 * ```shell
 * # Probe a service against staging
 * bun auth:test:service:probe \
 *     --keyfile /secrets/svc-staging.json \
 *     --token <admin_pkce>
 *
 * # Restrict the probe to a path subset
 * bun auth:test:service:probe \
 *     --keyfile /secrets/svc.json \
 *     --token <admin_pkce> \
 *     --filter='^/services'
 *
 * # Show every assertion (default: MISMATCH only)
 * bun auth:test:service:probe \
 *     --keyfile /secrets/svc.json \
 *     --token <admin_pkce> \
 *     --show-all
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestServiceProbeCommand extends Kernel
{
    use ApiAssertionsTrait ,
        ApiClientTrait     ;

    /**
     * @param array<string, mixed> $init
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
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

        $this->passthroughPrefixes = (array) ( $init[ self::PASSTHROUGH_PREFIXES ] ?? [] ) ;
    }

    /**
     * `--delay-ms` — optional millisecond pause inserted between
     * successive hits. Default: 0 (no pause).
     *
     * With the dedicated `[rateLimit.m2m]` bucket (5000 req/min by
     * default), a normal probe run no longer saturates the quota.
     * This option remains available for two edge cases:
     *
     *  - Very large probes (several thousand routes) hammering the
     *    same Service in a tight loop.
     *  - Custom configurations with a deliberately tight `m2m`
     *    bucket (CI policy, exhaustion test).
     *
     * If you start seeing `SKIPPED_RATE_LIMITED` rows on a regular
     * probe, investigate the M2M bucket configuration first — adding
     * `--delay-ms` is a workaround, not a fix.
     */
    public const string OPTION_DELAY_MS = 'delay-ms' ;

    /**
     * `--filter` — PCRE pattern matched against the normalized path.
     */
    public const string OPTION_FILTER = 'filter' ;

    /**
     * `--issuer` override for the Zitadel issuer URL. Falls back on
     * the keyfile-embedded issuer, then on the DI-injected default.
     */
    public const string OPTION_ISSUER = 'issuer' ;

    /**
     * `--keyfile` — path to the JSON keyfile carrying the RSA private
     * key + Zitadel coordinates of the service to probe. Accepts both
     * an absolute path and a path relative to the current working
     * directory (typically the project root when invoked through
     * `bun console`).
     */
    public const string OPTION_KEYFILE = 'keyfile' ;

    /**
     * `--methods` — comma-separated list of HTTP methods to probe.
     * Default: GET only (probe stays non-destructive).
     */
    public const string OPTION_METHODS = 'methods' ;

    /**
     * `--show-all` — emit every assertion, not just MISMATCH rows.
     * Default: MISMATCH only (so a green run produces a single-line
     * summary).
     */
    public const string OPTION_SHOW_ALL = 'show-all' ;

    /**
     * Routes incompatible with an M2M identity by design — sessions,
     * OIDC flow, webhooks. Skipped automatically.
     */
    public const array M2M_INCOMPATIBLE_PREFIXES =
    [
        '/me'        ,
        '/login'     ,
        '/logout'    ,
        '/callback'  ,
        '/webhooks'  ,
    ] ;

    /**
     * `$init` key carrying the list of route prefixes excluded from
     * the probe (passthrough routes — login callback, OIDC webhooks…).
     */
    public const string PASSTHROUGH_PREFIXES = 'passthroughPrefixes' ;

    /**
     * `$init` key for the Zitadel issuer URL injected by the DI container.
     */
    public const string ZITADEL_ISSUER = 'zitadelIssuer' ;

    /**
     * The counters of the probe matrix, one per outcome of a route : the report prints them.
     */
    private const string STAT_EXPECTED_FORBIDDEN   = 'expected_forbidden'   ;
    private const string STAT_EXPECTED_OK          = 'expected_ok'          ;
    private const string STAT_MISMATCH             = 'mismatch'             ;
    private const string STAT_SKIPPED_INCOMPATIBLE = 'skipped_incompatible' ;
    private const string STAT_SKIPPED_PARAM        = 'skipped_param'        ;
    private const string STAT_SKIPPED_RATE_LIMITED = 'skipped_rate_limited' ;

    /**
     * The keys of a row of the probe matrix (method, path, permission) and of a mismatch, which adds the expected and
     * the actual status and the reason of the gap.
     */
    private const string ROW_ACTUAL     = 'actual'     ;
    private const string ROW_EXPECTED   = 'expected'   ;
    private const string ROW_METHOD     = 'method'     ;
    private const string ROW_PATH       = 'path'       ;
    private const string ROW_PERMISSION = 'permission' ;
    private const string ROW_REASON     = 'reason'     ;

    /**
     * Route prefixes that bypass the probe (config-driven passthrough +
     * the hard-coded M2M-incompatible list above).
     *
     * @var array<int, string>
     */
    public array $passthroughPrefixes = [] ;

    /**
     * The Zitadel issuer URL resolved at construction time. Overridden
     * by `--issuer` then by the keyfile when applicable.
     */
    protected ?string $zitadelIssuer = null ;

    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
        $this->addOption( self::OPTION_KEYFILE  , 'k'  , InputOption::VALUE_REQUIRED , 'Path to the JSON keyfile of the service to probe (absolute or relative to CWD)' ) ;
        $this->addOption( self::OPTION_ISSUER   , 'i'  , InputOption::VALUE_OPTIONAL , 'Zitadel issuer override (falls back on keyfile + config)' ) ;
        $this->addOption( self::OPTION_METHODS  , 'm'  , InputOption::VALUE_OPTIONAL , 'Comma-separated HTTP methods to probe (default: GET)' , HttpMethod::GET ) ;
        $this->addOption( self::OPTION_FILTER   , 'f'  , InputOption::VALUE_OPTIONAL , 'PCRE pattern matched against normalized paths' ) ;
        $this->addOption( self::OPTION_DELAY_MS , 'd'  , InputOption::VALUE_OPTIONAL , 'Pause in milliseconds between successive hits (optional — only needed for very dense probes or tight m2m configs)' , '0' ) ;
        $this->addOption( self::OPTION_SHOW_ALL , null , InputOption::VALUE_NONE     , 'Show every assertion, not just MISMATCH rows' ) ;
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'M2M Service Probe — actual HTTP responses vs Casbin oracle' ) ;

        $keyfilePath = $input->getOption( self::OPTION_KEYFILE ) ;

        if( !is_string( $keyfilePath ) || $keyfilePath === '' )
        {
            $io->error( 'Please provide a keyfile with --keyfile <path>' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // Accept both absolute and CWD-relative paths — `realpath()`
        // resolves the latter against the current working directory
        // (typically the project root when invoked via `bun console`).
        $resolvedKeyfilePath = realpath( $keyfilePath ) ;

        try
        {
            assertFile( $resolvedKeyfilePath !== false ? $resolvedKeyfilePath : $keyfilePath ) ;
        }
        catch( FileException $e )
        {
            $io->error( $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $keyfilePath = (string) $resolvedKeyfilePath ;

        $adminClient = $this->buildApiClient( $input , $io ) ;

        if( !$adminClient )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $issuerOverride = $input->getOption( self::OPTION_ISSUER ) ;
        $issuer         = is_string( $issuerOverride ) && $issuerOverride !== ''
            ? rtrim( $issuerOverride , '/' )
            : $this->zitadelIssuer ;

        $methodsFilter = $this->parseMethodsOption( $input ) ;
        $pathFilter    = $input->getOption( self::OPTION_FILTER ) ;
        $pathFilter    = is_string( $pathFilter ) && $pathFilter !== '' ? '#' . str_replace( '#' , '\\#' , $pathFilter ) . '#' : null ;
        $showAll       = (bool) $input->getOption( self::OPTION_SHOW_ALL ) ;
        $delayMs       = max( 0 , (int) $input->getOption( self::OPTION_DELAY_MS ) ) ;
        $delayMicros   = $delayMs * 1000 ;

        // ---- Step 1 : boot M2M client + acquire token

        $io->section( 'Step 1 — Boot M2MApiClient + acquire access token' ) ;

        try
        {
            $m2m = M2MApiClient::fromKeyfile( $keyfilePath , $issuer , $this->resolvedBaseUrl ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Failed to instantiate M2MApiClient from keyfile: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        try
        {
            $m2mToken = $m2m->getToken() ;
        }
        catch( M2MException $e )
        {
            $io->error
            (
                ( $e instanceof IdentityProviderUnavailableException ? 'The IdP could not be reached: ' : 'IdP refused the JWT bearer assertion: ' )
                . $e->getMessage()
            ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( '  <info>✓</info> M2M token acquired (' . strlen( $m2mToken ) . ' chars)' ) ;

        // ---- Step 2 : decode JWT, resolve service _key

        $io->section( 'Step 2 — Resolve service _key from JWT sub' ) ;

        $claims = decodeJwtClaims( $m2mToken ) ;
        $sub    = is_array( $claims ) && is_string( $claims[ JwtClaim::SUB ] ?? null ) ? $claims[ JwtClaim::SUB ] : null ;

        if( !is_string( $sub ) )
        {
            $io->error( 'JWT decode failed or missing `sub` claim — cannot resolve service.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( "  <info>·</info> JWT sub: <comment>$sub</comment>" ) ;

        $serviceKey = $this->resolveServiceKey( $adminClient , $sub , $io ) ;

        if( !is_string( $serviceKey ) )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( "  <info>✓</info> Service resolved: _key=<comment>$serviceKey</comment>" ) ;

        // ---- Step 3 : oracle Casbin

        $io->section( 'Step 3 — Build Casbin oracle from /services/{id}/permissions/effective' ) ;

        $oracle = $this->fetchOracle( $adminClient , $serviceKey , $io ) ;

        if( $oracle === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( '  <info>✓</info> Oracle: <comment>' . count( $oracle ) . '</comment> permission(s) granted to the service' ) ;

        // ---- Step 4 : scan routes + join with permissions

        $io->section( 'Step 4 — Scan routes + join with permissions' ) ;

        $routes = $this->scanRoutes( $methodsFilter , $pathFilter , $io ) ;
        $io->writeln( '  <info>·</info> ' . count( $routes ) . ' route(s) match the method + filter criteria' ) ;

        // ---- Step 5 : probe matrix

        $io->section( 'Step 5 — Probe matrix' ) ;

        $m2mClient = $this->buildBearerClient( (string) $this->resolvedBaseUrl , $m2mToken ) ;

        $stats =
        [
            self::STAT_EXPECTED_OK          => 0 ,
            self::STAT_EXPECTED_FORBIDDEN   => 0 ,
            self::STAT_MISMATCH             => 0 ,
            self::STAT_SKIPPED_PARAM        => 0 ,
            self::STAT_SKIPPED_INCOMPATIBLE => 0 ,
            self::STAT_SKIPPED_RATE_LIMITED => 0 ,
        ] ;

        $mismatches = [] ;

        // The progress indicator shows the route currently under
        // probe so the operator sees the command is alive — useful
        // since a full probe can run 30+ seconds. Disabled in
        // --show-all mode where each assertion is already printed
        // and would clash with the spinner rendering.
        $total       = count( $routes ) ;
        $useSpinner  = !$showAll && $total > 0 ;
        $indicator   = null ;
        $current     = 0 ;

        if( $useSpinner )
        {
            $indicator = new ProgressIndicator( $output ) ;
            $indicator->start( "Probing $total route(s)..." ) ;
        }

        foreach( $routes as $row )
        {
            $current++ ;

            $method     = $row[ self::ROW_METHOD ]     ;
            $path       = $row[ self::ROW_PATH ]       ;
            $permission = $row[ self::ROW_PERMISSION ] ;

            if( $indicator !== null )
            {
                $indicator->setMessage( "[$current/$total] $method $path" ) ;
                $indicator->advance() ;
            }

            if( $this->isM2MIncompatible( $path ) )
            {
                $stats[ self::STAT_SKIPPED_INCOMPATIBLE ]++ ;
                continue ;
            }

            if( $this->hasPathPlaceholder( $path ) )
            {
                $stats[ self::STAT_SKIPPED_PARAM ]++ ;
                continue ;
            }

            // Match on the HTTP signature directly rather than on the
            // permission `subject` — the oracle is keyed on the same
            // shape so a route is "allowed" iff `(method, path)`
            // appears in the effective tuples Casbin returns.
            $expectedAllowed = isset( $oracle[ $method . ' ' . $path ] ) ;
            $expectedStatus  = $expectedAllowed ? HttpStatusCode::OK : HttpStatusCode::FORBIDDEN ;
            $actualStatus    = $this->apiGetStatus( $m2mClient , $path ) ;

            if( $delayMicros > 0 )
            {
                usleep( $delayMicros ) ;
            }

            // 429 is a transient signal from the rate-limit middleware,
            // not a Casbin verdict — never count it as a MISMATCH. With
            // the dedicated m2m bucket (default 5000 req/min) this row
            // should be rare; a non-zero count points at a tight m2m
            // config or a previous run that left the bucket warm.
            if( $actualStatus === HttpStatusCode::TOO_MANY_REQUESTS )
            {
                $stats[ self::STAT_SKIPPED_RATE_LIMITED ]++ ;

                if( $showAll )
                {
                    $io->writeln( "  <comment>·</comment> SKIPPED_RATE_LIMITED  $method $path → 429 (check [rateLimit.m2m] config — or set --delay-ms as a workaround)" ) ;
                }
                continue ;
            }

            $passed = $expectedAllowed
                ? $actualStatus === HttpStatusCode::OK
                : $actualStatus === HttpStatusCode::FORBIDDEN ;

            if( $passed )
            {
                $expectedAllowed ? $stats[ self::STAT_EXPECTED_OK ]++ : $stats[ self::STAT_EXPECTED_FORBIDDEN ]++ ;

                if( $showAll )
                {
                    $kind = $expectedAllowed ? 'EXPECTED_OK' : 'EXPECTED_FORBIDDEN' ;
                    $io->writeln( "  <info>✓</info> $kind  $method $path → $actualStatus" ) ;
                }
                continue ;
            }

            $stats[ self::STAT_MISMATCH ]++ ;
            $mismatches[] =
            [
                self::ROW_METHOD     => $method ,
                self::ROW_PATH       => $path ,
                self::ROW_PERMISSION => $permission ?? '∅' ,
                self::ROW_EXPECTED   => $expectedStatus ,
                self::ROW_ACTUAL     => $actualStatus ,
                self::ROW_REASON     => $this->classifyMismatch( $expectedAllowed , $actualStatus , $permission ) ,
            ] ;

            // In spinner mode, the MISMATCH row is deferred to the
            // report table at the end of the run — printing inline
            // would clobber the spinner's current line.
            if( $indicator === null )
            {
                $io->writeln( "  <error>✗</error> MISMATCH         $method $path → $actualStatus (expected $expectedStatus, perm: " . ( $permission ?? '∅' ) . ')' ) ;
            }
        }

        $indicator?->finish( "Probed $total route(s)" );

        // ---- Report

        $io->newLine() ;
        $io->section( 'Report' ) ;

        $io->writeln( '  <info>EXPECTED_OK          </info>: ' . $stats[ self::STAT_EXPECTED_OK ] ) ;
        $io->writeln( '  <info>EXPECTED_FORBIDDEN   </info>: ' . $stats[ self::STAT_EXPECTED_FORBIDDEN ] ) ;
        $io->writeln( '  <comment>SKIPPED_PARAM        </comment>: ' . $stats[ self::STAT_SKIPPED_PARAM ] . ' (V1 limitation — parameterized routes need an id-resolver)' ) ;
        $io->writeln( '  <comment>SKIPPED_INCOMPATIBLE </comment>: ' . $stats[ self::STAT_SKIPPED_INCOMPATIBLE ] . ' (M2M-incompatible by design — /me/*, /login, /webhooks/...)' ) ;
        $io->writeln( '  <comment>SKIPPED_RATE_LIMITED </comment>: ' . $stats[ self::STAT_SKIPPED_RATE_LIMITED ] . ' (429 — should be rare with the dedicated m2m bucket; check config if non-zero)' ) ;
        $io->writeln( '  <error>MISMATCH             </error>: ' . $stats[ self::STAT_MISMATCH ] ) ;
        $io->newLine() ;

        if( $stats[ self::STAT_MISMATCH ] === 0 )
        {
            $io->success( 'Probe PASSED — service behaves consistently with its Casbin policies.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $io->table
        (
            [ 'Method' , 'Path' , 'Permission' , 'Expected' , 'Actual' , 'Reason' ] ,
            array_map( fn( $m ) => [ $m[ self::ROW_METHOD ] , $m[ self::ROW_PATH ] , $m[ self::ROW_PERMISSION ] , $m[ self::ROW_EXPECTED ] , $m[ self::ROW_ACTUAL ] , $m[ self::ROW_REASON ] ] , $mismatches )
        ) ;

        $io->warning( $stats[ self::STAT_MISMATCH ] . ' MISMATCH(es) — investigate the rows above.' ) ;
        return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Classifies a mismatch row to surface the security signal in
     * plain English on the report.
     */
    protected function classifyMismatch( bool $expectedAllowed , int $actualStatus , ?string $permission ) :string
    {
        if( $expectedAllowed && $actualStatus === HttpStatusCode::FORBIDDEN )
        {
            return 'Unexpected denial — permission is in the oracle but route returned 403.' ;
        }

        if( $expectedAllowed )
        {
            return "Permission in oracle but route returned $actualStatus (not 200, not 403)." ;
        }

        if( $actualStatus === HttpStatusCode::OK )
        {
            return $permission === null
                ? 'Escalation — route accessible without any seeded permission.'
                : 'Escalation — route accessible without ' . $permission . ' in the oracle.' ;
        }

        return "Route returned $actualStatus (expected 403)." ;
    }

    /**
     * Fetches `GET /services/{key}/permissions/effective` and folds
     * the response into a lookup keyed on the HTTP signature
     * `"METHOD object"` — the same key the probe loop builds from
     * each scanned route. Returns `null` on HTTP failure.
     *
     * The `subject` field of each tuple is intentionally NOT used as
     * the oracle key : Casbin returns the SAME `subject` value
     * (`service:{_key}`) on every row (= the M2M caller identity),
     * which would collapse all rows to a single bucket. The probe
     * needs the `(object, action)` pair to compare against the route
     * registry — that is what the effective endpoint also surfaces
     * on every tuple.
     *
     * @return array<string, true>|null Map keyed on `"METHOD object"`,
     *                                  e.g. `"GET /customers" => true`.
     */
    protected function fetchOracle( Client $client , string $serviceKey , SymfonyStyle $io ) :?array
    {
        $result = $this->apiGet( $client , "/services/$serviceKey/permissions/effective" ) ;

        if( !is_array( $result ) )
        {
            $io->error( "GET /services/$serviceKey/permissions/effective did not return an array — check that the admin token holds services.permissions.effective:get." ) ;
            return null ;
        }

        $oracle = [] ;

        foreach( $result as $tuple )
        {
            $object = is_array( $tuple ) ? ( $tuple[ Oihana::OBJECT ] ?? null ) : null ;
            $action = is_array( $tuple ) ? ( $tuple[ Oihana::ACTION ] ?? null ) : null ;

            if( is_string( $object ) && $object !== '' && is_string( $action ) && $action !== '' )
            {
                $oracle[ strtoupper( $action ) . ' ' . $object ] = true ;
            }
        }

        return $oracle ;
    }

    /**
     * Returns true when the path carries any Slim-normalized
     * placeholder (`:id`, `:targetId`, …). V1 limitation.
     */
    protected function hasPathPlaceholder( string $path ) :bool
    {
        return str_contains( $path , '/:' ) ;
    }

    /**
     * Returns true when the path matches a configured passthrough
     * prefix or the hard-coded M2M-incompatible list.
     */
    protected function isM2MIncompatible( string $path ) :bool
    {
        if ( array_any( self::M2M_INCOMPATIBLE_PREFIXES , fn( $prefix ) => str_starts_with( $path , $prefix ) ) )
        {
            return true ;
        }

        foreach( $this->passthroughPrefixes as $prefix )
        {
            if( $prefix === '/' )
            {
                if( $path === '/' )
                {
                    return true ;
                }
                continue ;
            }

            if( str_starts_with( $path , $prefix ) )
            {
                return true ;
            }
        }

        return false ;
    }

    /**
     * Resolves the methods filter from `--methods` (CSV) or falls
     * back on GET only (default).
     *
     * @return array<int, string>
     */
    protected function parseMethodsOption( InputInterface $input ) :array
    {
        $raw = $input->getOption( self::OPTION_METHODS ) ;

        if( !is_string( $raw ) || $raw === '' )
        {
            return [ HttpMethod::GET ] ;
        }

        $methods = array_filter( array_map( fn( $m ) => strtoupper( trim( $m ) ) , explode( ',' , $raw ) ) ) ;
        return $methods === [] ? [ HttpMethod::GET ] : array_values( $methods ) ;
    }

    /**
     * Looks up the service _key matching the given Casbin identifier
     * (= JWT `sub` claim) by issuing an admin
     * `GET /services?filter={"key":"identifier","op":"eq","val":"<sub>"}`.
     * Returns `null` on resolution failure.
     */
    protected function resolveServiceKey( Client $client , string $sub , SymfonyStyle $io ) :?string
    {
        $filter   = json_encode( [ FilterParam::KEY => Schema::IDENTIFIER , FilterParam::OP => FilterComparator::EQ , FilterParam::VAL => $sub ] , JSON_UNESCAPED_SLASHES ) ;
        $path     = '/services?filter=' . rawurlencode( (string) $filter ) ;
        $services = $this->apiGet( $client , $path ) ;

        if( !is_array( $services ) || $services === [] )
        {
            $io->error( "GET $path returned no service matching the JWT sub. Either the service was deleted or the admin token cannot list services." ) ;
            return null ;
        }

        $first = $services[ 0 ] ;
        $key   = is_array( $first ) ? ( $first[ Schema::_KEY ] ?? null ) : null ;

        return is_string( $key ) ? $key : null ;
    }

    /**
     * Boots Slim routes (clears cache + re-runs `initRoutes`) and
     * walks the route collector. Returns one row per `(method, path)`
     * pair after method + path filtering, with the matching seeded
     * Casbin permission joined.
     *
     * Mirrors the implementation of {@see \oihana\api\commands\auth\AuthRoutesDumpCommand::scanRoutes()}
     * — kept inline here to avoid a runtime shell-out. Will be
     * factored into a shared trait at the third occurrence.
     *
     * @param array<int, string> $methodsFilter
     * @param string|null        $pathFilter PCRE pattern (delimited).
     *
     * @return array<int, array{method: string, path: string, permission: string|null}>
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    protected function scanRoutes( array $methodsFilter , ?string $pathFilter , SymfonyStyle $io ) :array
    {
        $appPath   = (string) $this->container->get( Definition::APP_PATH ) ;
        $cacheFile = $appPath . 'cache/routes.php' ;

        if( file_exists( $cacheFile ) )
        {
            unlink( $cacheFile ) ;
        }

        try
        {
            initRoutes( $this->container ) ;
        }
        catch( Throwable )
        {
            // Best-effort — a partial registration is still useful.
        }

        /** @var App $app */
        $app    = $this->container->get( App::class ) ;
        $routes = $app->getRouteCollector()->getRoutes() ;

        $permissionIndex = $this->buildPermissionIndex( $io ) ;

        $rows = [] ;

        foreach( $routes as $route )
        {
            $pattern = $route->getPattern() ;

            // Same optional-segment expansion as the dump command —
            // ensures `/users[/{id:[0-9]+}]` becomes both `/users`
            // and `/users/:id` so each row maps 1:1 to a seeded
            // permission.
            $patterns = expandOptionalSegments( $pattern ) ;

            foreach( $patterns as $expandedPattern )
            {
                $object = preg_replace( '/\{(\w+):[^}]+}/' , ':$1' , $expandedPattern ) ;
                $object = preg_replace( '/\{(\w+)}/'      , ':$1' , $object ) ;

                if( $pathFilter !== null && !preg_match( $pathFilter , (string) $object ) )
                {
                    continue ;
                }

                foreach( $route->getMethods() as $method )
                {
                    $method = strtoupper( $method ) ;

                    if( !in_array( $method , $methodsFilter , true ) )
                    {
                        continue ;
                    }

                    $rows[] =
                    [
                        self::ROW_METHOD     => $method ,
                        self::ROW_PATH       => (string) $object ,
                        self::ROW_PERMISSION => $permissionIndex[ $method . ' ' . $object ] ?? null ,
                    ] ;
                }
            }
        }

        usort( $rows , fn( $a , $b ) => [ $a[ self::ROW_PATH ] , $a[ self::ROW_METHOD ] ] <=> [ $b[ self::ROW_PATH ] , $b[ self::ROW_METHOD ] ] ) ;

        return $rows ;
    }

    /**
     * Builds a `"METHOD path" => subject` lookup from the
     * `permissions` collection through the public REST surface.
     * Walks `/permissions` in pages — the admin client must hold
     * `permissions:list`.
     *
     * @return array<string, string>
     */
    protected function buildPermissionIndex( SymfonyStyle $io ) :array
    {
        $client = $this->buildBearerClient( (string) $this->resolvedBaseUrl , (string) $this->resolvedToken ) ;

        $index = [] ;
        $skip  = 0 ;
        $limit = 500 ;

        while( true )
        {
            $page = $this->apiGet( $client , "/permissions?offset=$skip&limit=$limit" ) ;

            if( !is_array( $page ) || $page === [] )
            {
                break ;
            }

            foreach( $page as $perm )
            {
                $object  = is_array( $perm ) ? ( $perm[ Oihana::OBJECT ]  ?? null ) : null ;
                $action  = is_array( $perm ) ? ( $perm[ Oihana::ACTION ]  ?? null ) : null ;
                $subject = is_array( $perm ) ? ( $perm[ Oihana::SUBJECT ] ?? null ) : null ;

                if( is_string( $object ) && is_string( $action ) && is_string( $subject ) )
                {
                    $index[ strtoupper( $action ) . ' ' . $object ] = $subject ;
                }
            }

            if( count( $page ) < $limit )
            {
                break ;
            }

            $skip += $limit ;
        }

        return $index ;
    }
}
