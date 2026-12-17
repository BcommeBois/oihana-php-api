<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;

use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;


use oihana\commands\enums\ExitCode;
use oihana\api\commands\tests\traits\ApiTestStepsTrait;
use oihana\commands\Kernel;
use oihana\enums\http\HttpStatusCode;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;


/**
 * E2E smoke test for the `/me/*` self-service surface — **read-only**.
 *
 * Covers every GET endpoint of the current-user surface. Mutations and
 * validations on `/me/email`, `/me/password`, `/me/password-reset` and
 * `PATCH /me` live in dedicated commands (`auth:test:user:email:change`,
 * `auth:test:user:password:change`, `auth:test:password-reset`,
 * `auth:test:users` steps 18-19) — duplicating them here would only
 * multiply the lockout risk on the test runner without adding signal.
 *
 * The cleanup phase keeps a passive drift check on `identifier` /
 * `email` / `status` (snapshot at setup, compare after the run) as a
 * safety net : if any of those fields were accidentally mutated during
 * the read pass, the cleanup surfaces a CRITICAL alert with manual
 * recovery instructions.
 *
 * Coverage matrix :
 *
 * | Step | Endpoint                            | Type            |
 * |-----:|-------------------------------------|-----------------|
 * | 0    | (setup) GET /me                     | snapshot caller |
 * | 1    | GET /me?skin=full                   | read            |
 * | 2    | GET /me/roles                       | read            |
 * | 3    | GET /me/permissions                 | read            |
 * | 4    | GET /me/permissions/effective       | read            |
 * | 5    | GET /me/services                    | read            |
 * | 6    | GET /me/sessions                    | read            |
 * | 7    | GET /me/activities                  | read            |
 *
 * Usage :
 * ```shell
 * bun auth:test:me --token <pkce_access_token>
 * bun auth:test:me --token <pkce_access_token> --step=1-3
 * bun auth:test:me --token <pkce_access_token> --step=5
 * ```
 *
 * The provided `--token` MUST be a PKCE access token of any
 * authenticated user — every step is calibrated against the caller's
 * own profile, so the command works for any role, including pure
 * `guest`.
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestMeCommand extends Kernel
{
    /**
     * Creates a new AuthTestMeCommand instance.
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
    }

    use ApiAssertionsTrait ,
        ApiClientTrait     ,
        ApiTestStepsTrait  ;

    /**
     * Total number of business steps exposed by the `--step` option.
     */
    public const int MAX_STEP = 7 ;

    /**
     * The keys of the state the steps share : the caller's key, and the identifier, email and status read
     * at the start, which the last step compares with what the API holds then.
     */
    private const string STATE_ME_KEY              = 'meKey'              ;
    private const string STATE_ORIGINAL_EMAIL      = 'originalEmail'      ;
    private const string STATE_ORIGINAL_IDENTIFIER = 'originalIdentifier' ;
    private const string STATE_ORIGINAL_STATUS     = 'originalStatus'     ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
        $this->configureStepOption( self::MAX_STEP ) ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( '/me/* — Self-Service Smoke Test' ) ;

        $steps = $this->resolveRequestedSteps( $input , $io , self::MAX_STEP ) ;

        if( $steps === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }


        $client = $this->buildApiClient( $input , $io ) ;

        if( !$client )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $errors = 0 ;
        $passed = 0 ;
        $state  =
        [
            self::STATE_ME_KEY              => null ,
            self::STATE_ORIGINAL_IDENTIFIER => null ,
            self::STATE_ORIGINAL_EMAIL      => null ,
            self::STATE_ORIGINAL_STATUS     => null ,
        ] ;

        try
        {
            try
            {
                [ $passed , $errors , $state ] = $this->runSetup( $io , $client , $state , $passed , $errors ) ;

                if( $state[ self::STATE_ME_KEY ] === null )
                {
                    $io->error( 'Setup failed — GET /me did not resolve the caller. The /me 404 regression may not be fixed yet.' ) ;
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
        }
        finally
        {
            // Cleanup MUST run even if the catch handler itself throws, so
            // a drift on identifier / email / status is at least surfaced
            // (and auto-restored when possible) before the process exits.
            $this->runCleanup( $io , $client , $state ) ;
        }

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

    /**
     * Setup phase — snapshots the caller's profile so step 8 can
     * round-trip the names without losing the original values across
     * runs.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runSetup( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Setup — GET /me snapshot' ) ;

        [ $result , $status , $raw ] = $this->apiGetVerbose( $client , '/me' ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "GET /me → $status" , $passed , $errors ) ;

        if( $status === HttpStatusCode::NOT_FOUND )
        {
            $io->writeln( '    <error>· GET /me returned 404 — the /me regression bug is still open. Cannot exercise the rest of the suite.</error>' ) ;
            return [ $passed , $errors , $state ] ;
        }

        if( !( $status >= 200 && $status < 300 ) )
        {
            $io->writeln( "    <comment>· raw response: $raw</comment>" ) ;
            return [ $passed , $errors , $state ] ;
        }

        if( !is_array( $result ) )
        {
            [ $passed , $errors ] = $this->check( $io , false , '/me payload is an object' , $passed , $errors ) ;
            return [ $passed , $errors , $state ] ;
        }

        $state[ self::STATE_ME_KEY ]              = $result[ Schema::_KEY ]       ?? null ;
        $state[ self::STATE_ORIGINAL_IDENTIFIER ] = $result[ Schema::IDENTIFIER ] ?? null ;
        $state[ self::STATE_ORIGINAL_EMAIL ]      = $result[ Schema::EMAIL ]      ?? null ;
        $state[ self::STATE_ORIGINAL_STATUS ]     = $result[ Oihana::STATUS ]     ?? null ;

        [ $passed , $errors ] = $this->check( $io , is_string( $state[ self::STATE_ME_KEY ] ) , 'caller _key resolved' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , !empty( $state[ self::STATE_ORIGINAL_EMAIL ] ) , 'caller email present' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , !empty( $state[ self::STATE_ORIGINAL_IDENTIFIER ] ) , 'caller identifier (Zitadel sub) present' , $passed , $errors ) ;

        // The original status is captured for the drift check in
        // {@see runCleanup()} — we do NOT assert a specific value
        // here. A non-`active` status is uncommon but legitimate
        // (e.g. a test runner spun up by the disable flow), and the
        // drift check is what guarantees the value does not change
        // during the run.
        $io->writeln( "  <info>·</info> caller status snapshot as <comment>" . var_export( $state[ self::STATE_ORIGINAL_STATUS ] ?? null , true ) . "</comment>" ) ;

        $io->writeln( "  <info>·</info> Authenticated as <comment>" . ( $state[ self::STATE_ORIGINAL_EMAIL ] ?? $state[ self::STATE_ME_KEY ] ) . "</comment>" ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Cleanup phase — passive safety net.
     *
     * The command intentionally does NOT exercise `PATCH /me` (see the
     * class-level docblock for why), so there is no mutation to undo.
     * The cleanup still GETs /me one last time to compare `identifier`
     * / `email` / `status` against the snapshot captured at setup —
     * if any other endpoint ever accidentally mutated one of those
     * fields, the divergence is surfaced as a CRITICAL alert with
     * manual recovery instructions.
     *
     * Auto-restore is not attempted on these fields : they are all
     * protected by `Rules::PROHIBITED` on `/me`, so the restore PATCH
     * would be rejected the same way the leak should have been.
     *
     * The cleanup runs in `finally` (see {@see execute()}) so a
     * crashed step or a failing catch handler still gets the drift
     * detection. SIGINT / SIGKILL bypass it — use a non-superadmin
     * runner token to limit the blast radius if that ever happens.
     */
    protected function runCleanup( SymfonyStyle $io , Client $client , array $state ) :void
    {
        if( $state[ self::STATE_ME_KEY ] === null )
        {
            // Setup never resolved the caller — nothing to drift-check
            // against (no baseline).
            return ;
        }

        $io->section( 'Cleanup — drift check' ) ;

        // GET /me one more time and compare every snapshotted field.
        // Any divergence is a CRITICAL alert — these are the fields
        // that locked Marc out previously.
        $live = $this->apiGet( $client , '/me' ) ;

        if( !is_array( $live ) )
        {
            $io->writeln( '  <error>✗</error> drift check skipped — final GET /me did not return a payload (caller may be locked out)' ) ;
            return ;
        }

        $liveIdentifier = $live[ Schema::IDENTIFIER ] ?? null ;
        $liveEmail      = $live[ Schema::EMAIL ]      ?? null ;
        $liveStatus     = $live[ Oihana::STATUS ]     ?? null ;

        $identifierDrift = $liveIdentifier !== ( $state[ self::STATE_ORIGINAL_IDENTIFIER ] ?? null ) ;
        $emailDrift      = $liveEmail      !== ( $state[ self::STATE_ORIGINAL_EMAIL ]      ?? null ) ;
        $statusDrift     = $liveStatus     !== ( $state[ self::STATE_ORIGINAL_STATUS ]     ?? null ) ;

        if( !$identifierDrift && !$emailDrift && !$statusDrift )
        {
            $io->writeln( '  <info>✓</info> no drift on identifier / email / status — caller profile intact' ) ;
            return ;
        }

        // ---------- 3. CRITICAL — at least one protected field changed.
        $io->writeln( '' ) ;
        $io->writeln( '  <error>══════════════════════════════════════════════════════════════</error>' ) ;
        $io->writeln( '  <error>  CRITICAL — caller profile drifted on a PROHIBITED field</error>' ) ;
        $io->writeln( '  <error>══════════════════════════════════════════════════════════════</error>' ) ;
        $io->writeln( '' ) ;
        $io->writeln( '  A field protected by Rules::PROHIBITED on /me changed during the' ) ;
        $io->writeln( '  test. The protection guard regressed and the leak landed on the' ) ;
        $io->writeln( '  caller. Auto-restore via /me is also blocked by the same guard —' ) ;
        $io->writeln( "  manual recovery via admin route is required (see instructions)." ) ;
        $io->writeln( '' ) ;

        $userKey = (string) ( $state[ self::STATE_ME_KEY ] ?? '' ) ;

        if( $identifierDrift )
        {
            $io->writeln( '  <error>·</error> identifier drift' ) ;
            $io->writeln( '      before : ' . var_export( $state[ self::STATE_ORIGINAL_IDENTIFIER ] ?? null , true ) ) ;
            $io->writeln( '      after  : ' . var_export( $liveIdentifier , true ) ) ;
            $io->writeln( "      recovery : ZitadelClient::sub is not editable via the API." ) ;
            $io->writeln( "                 Restore the original value directly in Arango :" ) ;
            $io->writeln( "                 db.users.update('$userKey', { identifier: '" . ( $state[ self::STATE_ORIGINAL_IDENTIFIER ] ?? '<original>' ) . "' })" ) ;
            $io->writeln( '' ) ;
        }

        if( $emailDrift )
        {
            $io->writeln( '  <error>·</error> email drift' ) ;
            $io->writeln( '      before : ' . var_export( $state[ self::STATE_ORIGINAL_EMAIL ] ?? null , true ) ) ;
            $io->writeln( '      after  : ' . var_export( $liveEmail , true ) ) ;
            $io->writeln( "      recovery : email change goes through the dedicated /me/email +" ) ;
            $io->writeln( "                 /me/email/confirm flow ; for emergency restore, edit the" ) ;
            $io->writeln( "                 Zitadel human profile of the user, then re-sync via" ) ;
            $io->writeln( "                 a direct Arango update on users[$userKey].email." ) ;
            $io->writeln( '' ) ;
        }

        if( $statusDrift )
        {
            $io->writeln( '  <error>·</error> status drift' ) ;
            $io->writeln( '      before : ' . var_export( $state[ self::STATE_ORIGINAL_STATUS ] ?? null , true ) ) ;
            $io->writeln( '      after  : ' . var_export( $liveStatus , true ) ) ;
            $io->writeln( "      recovery : another admin user must run :" ) ;
            $io->writeln( "                 PATCH /users/$userKey {status: \"active\"}" ) ;
            $io->writeln( "                 The caller's own token is most likely already revoked" ) ;
            $io->writeln( "                 (CheckJwtAuthentication rejects on user.status='disabled')." ) ;
            $io->writeln( '' ) ;
        }

        $io->writeln( '  <error>══════════════════════════════════════════════════════════════</error>' ) ;
    }

    // =========================================================================
    // Read steps
    // =========================================================================

    /**
     * Step 1 — `GET /me?skin=full` returns the rich projection
     * (roles[].permissions[] hydrated).
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep1( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 1 — GET /me?skin=full' ) ;

        [ $result , $status , $raw ] = $this->apiGetVerbose( $client , '/me?skin=full' ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "GET /me?skin=full → $status" , $passed , $errors ) ;

        if( !( $status >= 200 && $status < 300 ) )
        {
            $io->writeln( "    <comment>· raw response: $raw</comment>" ) ;
            return [ $passed , $errors , $state ] ;
        }

        $roles = is_array( $result ) ? ( $result[ Oihana::ROLES ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , is_array( $roles ) , '/me?skin=full roles[] is an array' , $passed , $errors ) ;

        if( is_array( $roles ) && count( $roles ) >= 1 )
        {
            $first = $roles[ 0 ] ;
            [ $passed , $errors ] = $this->check( $io , isset( $first[ Oihana::PERMISSIONS ] ) , '  roles[0].permissions present (FULL skin hydration)' , $passed , $errors ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 2 — `GET /me/roles` returns the rich role projection.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep2( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 2 — GET /me/roles' ) ;

        [ $result , $status ] = $this->apiGetVerbose( $client , '/me/roles' ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "GET /me/roles → $status" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $result ) , '/me/roles returns an array' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 3 — `GET /me/permissions` returns the direct permissions
     * granted on the caller (NOT the effective ones, see step 4).
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep3( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 3 — GET /me/permissions' ) ;

        [ $result , $status ] = $this->apiGetVerbose( $client , '/me/permissions' ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "GET /me/permissions → $status" , $passed , $errors ) ;

        // `MePropertyController` reads `$user->permissions ?? null` — when
        // the caller has no direct `user_has_permissions` edges (typical
        // for users whose permissions are 100% inherited through roles),
        // the property is absent on the document and `result` comes back
        // as `null` rather than an empty array. Both shapes are valid
        // "no direct permissions" responses ; the assertion accepts both.
        [ $passed , $errors ] = $this->check( $io , is_array( $result ) || $result === null , '/me/permissions returns an array OR null (no direct permissions)' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 4 — `GET /me/permissions/effective` returns Casbin tuples
     * `(subject, object, action, effect)`. The format drives the
     * NextJS admin UI display gating.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep4( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 4 — GET /me/permissions/effective' ) ;

        [ $result , $status ] = $this->apiGetVerbose( $client , '/me/permissions/effective' ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "GET /me/permissions/effective → $status" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $result ) , '/me/permissions/effective returns an array' , $passed , $errors ) ;

        if( is_array( $result ) && count( $result ) >= 1 )
        {
            $first    = $result[ 0 ] ;
            $isTuple  = is_array( $first ) && ( isset( $first[ Oihana::SUBJECT ] ) || isset( $first[ 0 ] ) ) ;
            [ $passed , $errors ] = $this->check( $io , $isTuple , '  first row looks like a Casbin tuple (subject/object/action/effect)' , $passed , $errors ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 5 — `GET /me/services` returns the caller-owned services.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep5( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 5 — GET /me/services' ) ;

        [ $result , $status ] = $this->apiGetVerbose( $client , '/me/services' ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "GET /me/services → $status" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $result ) , '/me/services returns an array (possibly empty)' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 6 — `GET /me/sessions` returns the caller's active sessions.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep6( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 6 — GET /me/sessions' ) ;

        [ $result , $status ] = $this->apiGetVerbose( $client , '/me/sessions' ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "GET /me/sessions → $status" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $result ) , '/me/sessions returns an array' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 7 — `GET /me/activities` returns the caller's audit-log feed.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep7( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 7 — GET /me/activities' ) ;

        [ $result , $status ] = $this->apiGetVerbose( $client , '/me/activities' ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "GET /me/activities → $status" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $result ) , '/me/activities returns an array' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    // =========================================================================
    // Private — helpers
    // =========================================================================

}
