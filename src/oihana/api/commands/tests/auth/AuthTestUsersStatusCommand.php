<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;
use oihana\api\commands\tests\auth\traits\ApiClientTrait;

use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\api\commands\tests\traits\ApiTestStepsTrait;
use oihana\api\controllers\auth\UsersController;
use oihana\api\controllers\auth\UserStatusController;
use oihana\api\enums\ApiReason;
use oihana\api\enums\RoleName;
use oihana\commands\Kernel;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\zitadel\ZitadelClient;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Random\RandomException;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;
use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\constants\SessionRevocationReason;
use xyz\oihana\schema\constants\UserStatus;

use function oihana\arango\helpers\parseKey;

/**
 * Integration test for the dedicated user-lifecycle status routes.
 *
 * Covers `GET /users/{id}/status` and `PATCH /users/{id}/status` end
 * to end, including the controller guards (anti-lockout, superadmin
 * immutability, strict level hierarchy) and the standard HTTP error
 * envelope (401, 404, 422).
 *
 * ## Setup (always executed)
 *
 * - Verify caller authentication via `GET /me`. Captures `_key`,
 *   `maxLevel`, and the highest role attached to the caller for the
 *   level-hierarchy step.
 * - Provision an ephemeral lambda user via `POST /users`
 *   (`sendInvitation=false`). No role attached — the target sits
 *   below the caller in the role hierarchy so happy-path mutations
 *   are not blocked.
 *
 * ## Steps (filterable via `--step`)
 *
 * 1. **200 happy GET** — `GET /users/{lambda}/status` returns
 *    `result: "active"` (PropertyController-style projection :
 *    field value only, not the full document).
 * 2. **200 happy PATCH disable** — `PATCH .../status {status:disabled}`
 *    returns `result: "disabled"`. A follow-up GET confirms the new
 *    value is persisted.
 * 3. **200 happy PATCH re-enable** — `PATCH .../status {status:active}`
 *    returns `result: "active"`.
 * 4. **422 invalid value** — `PATCH .../status {status:"yolo"}`
 *    returns 422 with the `status` field flagged in `errors`.
 * 5. **422 missing field** — `PATCH .../status {}` returns 422.
 * 6. **Generic PATCH refuses status** — `PATCH /users/{lambda}`
 *    (the generic route) with `status` in the body returns 400 with
 *    `errors.status` populated, for both `disabled` and `active`
 *    values. A non-regression check confirms the generic PATCH
 *    still accepts `givenName`. A final GET on `/status` confirms
 *    the lambda value is unchanged. Guarantees the dedicated route
 *    is the only path that can mutate the lifecycle status.
 * 7. **403 self-disable** — `PATCH /users/{me}/status {status:disabled}`
 *    returns 403 with `reason=cannot_disable_self`. The anti-lockout
 *    guard rejects all self-edits, regardless of the submitted value.
 * 8. **403 superadmin immutable** — looks up any superadmin user
 *    distinct from the caller through an AQL probe on the
 *    `user_has_roles` edge. When found, `PATCH .../status` returns
 *    403 with `reason=superadmin_immutable_via_api`. Skipped with a
 *    warning when the caller is the only superadmin in the system.
 * 9. **403 level hierarchy** — clones the caller's highest role onto
 *    a fresh peer (so `caller.maxLevel == peer.maxLevel`, and the
 *    strict `>` rule fails). `PATCH .../status` returns 403 with
 *    `reason=level_hierarchy_violation` + `actor_level` +
 *    `target_level` in the body. Skipped when the caller has no role.
 *    When that role is `superadmin`, a temporary role at the same level
 *    is created and cloned instead : a superadmin peer would hit the
 *    superadmin guard, which runs before the level hierarchy.
 * 10. **404 user inexistant** — `PATCH /users/_no_such_user_/status`
 *    returns 404.
 * 11. **401 anonyme** — builds a client without bearer and asserts
 *    that `PATCH .../status` returns 401.
 * 12. **Session revocation cascade (DB-level)** — provisions a fake
 *    active session bound to the lambda user, runs `PATCH .../status
 *    {disabled}` through the dedicated route, then re-reads the
 *    session row directly from Arango and asserts the cascade :
 *    `active=false`, `revokedAt` populated,
 *    `revocationReason="user_disabled"`, plus the audit fields
 *    (`tokenHash`, `userAgent`, `identifier`) preserved
 *    (non-destructive revocation). A subsequent re-enable does NOT
 *    revive the session row (still `active=false`). The fake session
 *    is removed before the step returns so cleanup stays simple.
 * 13. **401 reason discriminator (target user)** — only when
 *    `--target-token` is supplied. Resolves the target via `GET /me`,
 *    skips cleanly if `target == caller` (would self-lockout the
 *    admin). Disables the target via `PATCH .../status {disabled}`,
 *    then asserts `GET /me` with the target token returns 401 +
 *    `reason="account_disabled"`, with the session row matching the
 *    bearer then without it (the middleware reads `user.status` in
 *    both cases, via `isAccountDisabled()`). Re-enables
 *    the target at the end so the fixture stays usable on the next
 *    run, and confirms a fresh `GET /me` succeeds (lazyCreateSession
 *    bootstraps a new session).
 *
 * ## Cleanup (always executed in `finally`)
 *
 * `DELETE /users/{lambda}` plus the peer and the temporary role when
 * they were provisioned during step 9 (both are dropped via their
 * models since the HTTP DELETE would hit the same level-hierarchy
 * guard the step exercised).
 *
 * ## Usage
 *
 * ```shell
 * bin/console.php command:auth:test:users:status --token <admin_or_superadmin_access_token>
 * bin/console.php command:auth:test:users:status --token <admin> --target-token <lambda>
 * bin/console.php command:auth:test:users:status --token <token> --step=6
 * bin/console.php command:auth:test:users:status --token <token> --step=1-5
 * bin/console.php command:auth:test:users:status --token <token> --step=1,7,9
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestUsersStatusCommand extends Kernel
{
    /**
     * Creates a new AuthTestUsersStatusCommand instance.
     *
     * @param string|null          $name      The name of the command.
     * @param Container|null       $container The DI container.
     * @param array<string, mixed> $init      The keys of the API client, of the database, and of the collections and models above.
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
        $this->initializeDatabase ( $init , $container ) ;

        $this->rolesCollection         = is_string( $init[ self::ROLES_COLLECTION         ] ?? null ) ? $init[ self::ROLES_COLLECTION         ] : null ;
        $this->rolesModel              = is_string( $init[ self::ROLES_MODEL              ] ?? null ) ? $init[ self::ROLES_MODEL              ] : null ;
        $this->sessionsCollection      = is_string( $init[ self::SESSIONS_COLLECTION      ] ?? null ) ? $init[ self::SESSIONS_COLLECTION      ] : null ;
        $this->sessionsModel           = is_string( $init[ self::SESSIONS_MODEL           ] ?? null ) ? $init[ self::SESSIONS_MODEL           ] : null ;
        $this->userHasRolesCollection  = is_string( $init[ self::USER_HAS_ROLES_COLLECTION ] ?? null ) ? $init[ self::USER_HAS_ROLES_COLLECTION ] : null ;
        $this->usersCollection         = is_string( $init[ self::USERS_COLLECTION         ] ?? null ) ? $init[ self::USERS_COLLECTION         ] : null ;
        $this->usersModel              = is_string( $init[ self::USERS_MODEL              ] ?? null ) ? $init[ self::USERS_MODEL              ] : null ;
    }

    use ApiAssertionsTrait ,
        ApiClientTrait     ,
        ApiTestStepsTrait  ,
        ArangoTrait        ;

    /**
     * Total number of filterable steps exposed by the `--step` option.
     * Setup (caller auth + lambda creation) and cleanup are structural
     * and always run regardless of the `--step` selection.
     */
    public const int MAX_STEP = 13 ;

    /**
     * Init key for the Arango collection holding role rows.
     */
    public const string ROLES_COLLECTION = 'rolesCollection' ;

    /**
     * Init key for the container service id of the roles model.
     * Used to drop the temporary role of step 9, whose HTTP DELETE is
     * refused : a role at the caller's own level cannot be deleted.
     */
    public const string ROLES_MODEL = 'rolesModel' ;

    /**
     * Init key for the Arango collection holding session rows.
     */
    public const string SESSIONS_COLLECTION = 'sessionsCollection' ;

    /**
     * Init key for the container service id of the sessions model.
     * Used by step 12 to insert / read / drop the fake session row
     * that proves the revocation cascade behaviour, and by step 13
     * to drop the session rows matching the target bearer when the
     * fallback 401 path is exercised.
     */
    public const string SESSIONS_MODEL = 'sessionsModel' ;

    /**
     * Init key for the Arango collection holding the `user_has_roles`
     * edges between users and their roles.
     */
    public const string USER_HAS_ROLES_COLLECTION = 'userHasRolesCollection' ;

    /**
     * Init key for the Arango collection holding user rows.
     */
    public const string USERS_COLLECTION = 'usersCollection' ;

    /**
     * Init key for the container service id of the users model.
     * Used as a fallback to drop the level-hierarchy peer row when
     * the HTTP DELETE path is blocked by the same guard we just
     * exercised.
     */
    public const string USERS_MODEL = 'usersModel' ;

    /**
     * Name of the role the superadmin guards protect ; step 8 looks for its holders, step 9 never clones it.
     */
    private const string SUPERADMIN_ROLE_NAME = RoleName::SUPERADMIN ;

    /**
     * Resolved roles collection name.
     */
    protected ?string $rolesCollection = null ;

    /**
     * Resolved container service id of the roles model.
     */
    protected ?string $rolesModel = null ;

    /**
     * Resolved sessions collection name.
     */
    protected ?string $sessionsCollection = null ;

    /**
     * Resolved container service id of the sessions model.
     */
    protected ?string $sessionsModel = null ;

    /**
     * Resolved user-has-roles edge collection name.
     */
    protected ?string $userHasRolesCollection = null ;

    /**
     * Resolved users collection name.
     */
    protected ?string $usersCollection = null ;

    /**
     * Resolved container service id of the users model.
     */
    protected ?string $usersModel = null ;

    // -------------------------------------------------------------------------
    // Per-run state populated by setup, consumed by step methods + cleanup.
    // -------------------------------------------------------------------------

    /**
     * `_key` of the lambda user provisioned during setup.
     */
    protected ?string $lambdaKey = null ;

    /**
     * `_key` of the caller (admin / superadmin), resolved during setup.
     */
    protected ?string $myKey = null ;

    /**
     * Caller's `maxLevel` resolved during setup. May be `null` if the
     * `/me` payload does not expose it (defensive default).
     */
    protected ?int $myMax = null ;

    /**
     * Caller's roles array resolved during setup (used by the
     * level-hierarchy step to clone the highest role onto a peer).
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $myRoles = [] ;

    /**
     * `_key` of the level-hierarchy peer provisioned during step 9.
     * Stays `null` when the step is skipped (caller has no role) or
     * not selected via `--step`.
     */
    protected ?string $peerKey = null ;

    /**
     * `_key` of the temporary role created during step 9 when the
     * caller's highest role is `superadmin`. Stays `null` otherwise.
     */
    protected ?string $peerRoleKey = null ;

    /**
     * Guzzle client built with the `--target-token` bearer. `null`
     * when the option is not supplied, in which case step 13 is
     * skipped with a warning.
     */
    protected ?Client $targetClient = null ;

    /**
     * Configures the current command.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
        $this->configureTargetTokenOption() ;
        $this->configureStepOption( self::MAX_STEP ) ;
    }

    /**
     * Executes the current command.
     *
     * @param InputInterface  $input  The input of the console.
     * @param OutputInterface $output The output of the console.
     *
     * @return int The exit code, a failure as soon as one check failed.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Users Status Integration Test' ) ;

        $client = $this->buildApiClient( $input , $io ) ;

        if( $client === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $steps = $this->resolveRequestedSteps( $input , $io , self::MAX_STEP ) ;

        if( $steps === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( '' ) ;

        // Resolve an optional target client (Step 13). Skip with a
        // warning when --target-token is missing.
        $this->targetClient = $this->buildTargetApiClient( $input , $io ) ;

        $io->writeln( '  Mode : <comment>' . ( $this->targetClient ? 'admin + target (Steps 1-13)' : 'admin only (Steps 1-12 ; Step 13 skipped)' ) . '</comment>' ) ;
        $io->writeln( '' ) ;

        $errors = 0 ;
        $passed = 0 ;

        // Reset cross-run state.
        $this->lambdaKey   = null ;
        $this->myKey       = null ;
        $this->myMax       = null ;
        $this->myRoles     = [] ;
        $this->peerKey     = null ;
        $this->peerRoleKey = null ;

        try
        {
            // ----- Setup : verify caller authentication

            $io->section( 'Setup — Verify caller authentication' ) ;

            $me = $this->apiGet( $client , '/me' ) ;

            if( !is_array( $me ) || empty( $me[ Schema::_KEY ] ) )
            {
                $io->error( 'Authentication failed — /me did not return a user' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $this->myKey   = (string) $me[ Schema::_KEY ] ;
            $this->myMax   = is_int( $me[ Oihana::MAX_LEVEL ] ?? null ) ? (int) $me[ Oihana::MAX_LEVEL ] : null ;
            $this->myRoles = is_array( $me[ Oihana::ROLES ] ?? null ) ? $me[ Oihana::ROLES ] : [] ;

            $io->writeln( "  <info>✓</info> Authenticated as <comment>" . ( $me[ Schema::EMAIL ] ?? $this->myKey ) . "</comment> (maxLevel=" . ( $this->myMax ?? 'null' ) . ")" ) ;

            // ----- Setup : provision ephemeral lambda user

            $io->section( 'Setup — Provision ephemeral lambda user' ) ;

            $suffix      = bin2hex( random_bytes( 4 ) ) ;
            $lambdaEmail = "__test_userstatus_$suffix@example.com" ;

            [ $createdLambda , $createStatus , $createRaw ] = $this->apiPostVerbose
            (
                $client , '/users' ,
                [
                    Schema::GIVEN_NAME                   => 'Lambda' ,
                    Schema::FAMILY_NAME                  => "Status$suffix" ,
                    Schema::EMAIL                        => $lambdaEmail ,
                    UsersController::SEND_INVITATION_KEY => false ,
                ]
            ) ;

            $this->lambdaKey = is_array( $createdLambda ) ? ( $createdLambda[ Schema::_KEY ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $createStatus >= 200 && $createStatus < 300 && $this->lambdaKey !== null , "POST /users (status=$createStatus, _key=$this->lambdaKey)" , $passed , $errors ) ;

            if( $this->lambdaKey === null )
            {
                $io->writeln( "  <comment>  response body:</comment> " . substr( $createRaw , 0 , 400 ) ) ;
                $io->error( 'Cannot continue — lambda user creation failed' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            // ----- Run requested steps

            [ $passed , $errors ] = $this->runRequestedSteps
            (
                $io ,
                $steps ,
                fn( int $step , int $passed , int $errors ) :array => match( $step )
                {
                     1 => $this->runStep1( $io , $client , $passed , $errors ) ,
                     2 => $this->runStep2( $io , $client , $passed , $errors ) ,
                     3 => $this->runStep3( $io , $client , $passed , $errors ) ,
                     4 => $this->runStep4( $io , $client , $passed , $errors ) ,
                     5 => $this->runStep5( $io , $client , $passed , $errors ) ,
                     6 => $this->runStep6( $io , $client , $passed , $errors ) ,
                     7 => $this->runStep7( $io , $client , $passed , $errors ) ,
                     8 => $this->runStep8( $io , $client , $passed , $errors ) ,
                     9 => $this->runStep9( $io , $client , $passed , $errors ) ,
                    10 => $this->runStep10( $io , $client , $passed , $errors ) ,
                    11 => $this->runStep11( $io , $client , $passed , $errors ) ,
                    12 => $this->runStep12( $io , $client , $passed , $errors ) ,
                    13 => $this->runStep13( $io , $client , $passed , $errors ) ,
                    default => $this->refuseStepWithoutABranch( $step ) ,
                } ,
                $passed ,
                $errors
            ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected exception: ' . $e->getMessage() ) ;
            $errors++ ;
        }
        finally
        {
            $this->cleanup( $io , $client ) ;
        }

        // ----- Summary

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
    // Steps
    // =========================================================================

    /**
     * Step 1 — 200 happy GET on `/users/{id}/status`.
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep1( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 1 — Happy GET /users/{id}/status' ) ;

        [ $getResult , $getStatus ] = $this->apiGetVerbose( $client , "/users/$this->lambdaKey/status" ) ;

        [ $passed , $errors ] = $this->check( $io , $getStatus === HttpStatusCode::OK , "GET /users/$this->lambdaKey/status → 200 (got $getStatus)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $getResult === UserStatus::ACTIVE , "  result === 'active' (got " . var_export( $getResult , true ) . ")" , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 2 — 200 happy PATCH active → disabled + persistence check.
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep2( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 2 — Happy PATCH active → disabled' ) ;

        [ $patchResult , $patchStatus ] = $this->apiPatchVerbose( $client , "/users/$this->lambdaKey/status" , [ Oihana::STATUS => UserStatus::DISABLED ] ) ;

        [ $passed , $errors ] = $this->check( $io , $patchStatus === HttpStatusCode::OK   , "PATCH /users/$this->lambdaKey/status {disabled} → 200 (got $patchStatus)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $patchResult === UserStatus::DISABLED , "  result === 'disabled' (got " . var_export( $patchResult , true ) . ")" , $passed , $errors ) ;

        $reGetResult = $this->apiGet( $client , "/users/$this->lambdaKey/status" ) ;
        [ $passed , $errors ] = $this->check( $io , $reGetResult === UserStatus::DISABLED , '  GET after PATCH confirms persistence (result === disabled)' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 3 — 200 happy PATCH disabled → active (round-trip).
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep3( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 3 — Happy PATCH disabled → active' ) ;

        [ $reactivateResult , $reactivateStatus ] = $this->apiPatchVerbose( $client , "/users/$this->lambdaKey/status" , [ Oihana::STATUS => UserStatus::ACTIVE ] ) ;

        [ $passed , $errors ] = $this->check( $io , $reactivateStatus === HttpStatusCode::OK , "PATCH /users/$this->lambdaKey/status {active} → 200 (got $reactivateStatus)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $reactivateResult === UserStatus::ACTIVE , "  result === 'active' (got " . var_export( $reactivateResult , true ) . ")" , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 4 — 422 invalid status value.
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep4( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 4 — 422 invalid status value' ) ;

        [ $invalidBody , $invalidStatus ] = $this->apiPatchVerbose( $client , "/users/$this->lambdaKey/status" , [ Oihana::STATUS => 'yolo' ] ) ;

        [ $passed , $errors ] = $this->check( $io , $invalidStatus === HttpStatusCode::UNPROCESSABLE_ENTITY                               , "PATCH .../status {yolo} → 422 (got $invalidStatus)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $invalidBody ) && isset( $invalidBody[ Output::ERRORS ][ Oihana::STATUS ] ) , "  body.errors.status set"                            , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 5 — 422 missing status field.
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep5( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 5 — 422 missing status field' ) ;

        [ , $emptyStatus ] = $this->apiPatchVerbose( $client , "/users/$this->lambdaKey/status" , [] ) ;

        [ $passed , $errors ] = $this->check( $io , $emptyStatus === HttpStatusCode::UNPROCESSABLE_ENTITY , "PATCH .../status {} → 422 (got $emptyStatus)" , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 6 — Generic PATCH /users/{id} refuses the `status` field.
     *
     * Guarantees that the dedicated route is the ONLY path that
     * can change the lifecycle status. The generic PATCH whitelist
     * declares `Rules::PROHIBITED` on `status`, so submitting it
     * returns 400 + `errors.status` (same shape as `email`, which
     * is also prohibited on the generic PATCH since the dedicated
     * email-change route exists).
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep6( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 6 — Generic PATCH refuses status' ) ;

        [ $genericDisableBody , $genericDisableStatus ] = $this->apiPatchVerbose( $client , "/users/$this->lambdaKey" , [ Oihana::STATUS => UserStatus::DISABLED ] ) ;

        [ $passed , $errors ] = $this->check( $io , $genericDisableStatus === HttpStatusCode::BAD_REQUEST                                               , "PATCH /users/$this->lambdaKey {status:disabled} → 400 (got $genericDisableStatus)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $genericDisableBody ) && isset( $genericDisableBody[ Output::ERRORS ][ Oihana::STATUS ] ) , '  body.errors.status set on disabled value'                                       , $passed , $errors ) ;

        [ , $genericActiveStatus ] = $this->apiPatchVerbose( $client , "/users/$this->lambdaKey" , [ Oihana::STATUS => UserStatus::ACTIVE ] ) ;

        [ $passed , $errors ] = $this->check( $io , $genericActiveStatus === HttpStatusCode::BAD_REQUEST , "PATCH /users/$this->lambdaKey {status:active} → 400 (got $genericActiveStatus)" , $passed , $errors ) ;

        // Non-regression : the generic PATCH still accepts the other
        // whitelisted fields (givenName here). The whole PATCH route
        // must keep working for everything except the prohibited
        // status / email fields.
        [ , $renameStatus ] = $this->apiPatchVerbose( $client , "/users/$this->lambdaKey" , [ Schema::GIVEN_NAME => 'BlockedRename' ] ) ;

        [ $passed , $errors ] = $this->check( $io , $renameStatus === HttpStatusCode::OK , "PATCH /users/$this->lambdaKey {givenName} → 200 (got $renameStatus, non-regression)" , $passed , $errors ) ;

        // Sanity : the lambda status is still "active" — no PATCH
        // through the generic route managed to slip the change in.
        $statusAfterGeneric = $this->apiGet( $client , "/users/$this->lambdaKey/status" ) ;

        [ $passed , $errors ] = $this->check( $io , $statusAfterGeneric === UserStatus::ACTIVE , '  GET /users/{id}/status still "active" (generic PATCH did not slip status through)' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 7 — 403 self-disable (anti-lockout).
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep7( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 7 — 403 self-disable' ) ;

        [ $selfBody , $selfStatus ] = $this->apiPatchVerbose( $client , "/users/$this->myKey/status" , [ Oihana::STATUS => UserStatus::DISABLED ] ) ;

        [ $passed , $errors ] = $this->check( $io , $selfStatus === HttpStatusCode::FORBIDDEN                                                           , "PATCH /users/$this->myKey/status {disabled} → 403 (got $selfStatus)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $selfBody ) && ( $selfBody[ Output::REASON ] ?? null ) === ApiReason::CANNOT_DISABLE_SELF , "  body.reason === 'cannot_disable_self'"                             , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 8 — 403 superadmin immutable.
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep8( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 8 — 403 superadmin immutable' ) ;

        $superadminKey = $this->findSuperadminUserKeyExcept( $this->myKey ) ;

        if( $superadminKey === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — no superadmin distinct from the caller found in the database.' ) ;
            return [ $passed , $errors ] ;
        }

        [ $saBody , $saStatus ] = $this->apiPatchVerbose( $client , "/users/$superadminKey/status" , [ Oihana::STATUS => UserStatus::DISABLED ] ) ;

        [ $passed , $errors ] = $this->check( $io , $saStatus === HttpStatusCode::FORBIDDEN                                                                  , "PATCH /users/$superadminKey/status {disabled} → 403 (got $saStatus)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $saBody ) && ( $saBody[ Output::REASON ] ?? null ) === ApiReason::SUPERADMIN_IMMUTABLE_VIA_API , "  body.reason === 'superadmin_immutable_via_api'"                    , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 9 — 403 level hierarchy (peer same level as caller).
     *
     * Clones the caller's highest role onto a fresh peer so that
     * `caller.maxLevel == peer.maxLevel` and the strict `>` rule
     * fails. When that role is `superadmin`, a temporary role at the
     * same level is created and cloned instead. The provisioned peer
     * and role are captured on `$this->peerKey` / `$this->peerRoleKey`
     * so the cleanup phase can drop them via their models (the HTTP
     * DELETE would hit the same level-hierarchy guard).
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     */
    protected function runStep9( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 9 — 403 level hierarchy violation' ) ;

        $callerHighestRoleKey   = null ;
        $callerHighestRoleLevel = -1 ;
        $callerHighestRoleName  = null ;

        foreach( $this->myRoles as $r )
        {
            $rk = $r[ Schema::_KEY ] ?? null ;
            $rl = (int) ( $r[ Oihana::LEVEL ] ?? 0 ) ;

            if( $rk !== null && $rl > $callerHighestRoleLevel )
            {
                $callerHighestRoleKey   = $rk ;
                $callerHighestRoleLevel = $rl ;
                $callerHighestRoleName  = $r[ Schema::NAME ] ?? null ;
            }
        }

        if( $callerHighestRoleKey === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — caller has no role to clone onto a peer.' ) ;
            return [ $passed , $errors ] ;
        }

        $peerSuffix = bin2hex( random_bytes( 4 ) ) ;
        $peerEmail  = "__test_userstatus_peer_$peerSuffix@example.com" ;

        // 🚨 Never clone `superadmin` : the superadmin guard runs before the level hierarchy, so a
        // superadmin peer is refused with `superadmin_immutable_via_api` and this step proves nothing.
        if( $callerHighestRoleName === self::SUPERADMIN_ROLE_NAME )
        {
            $io->writeln( "  <comment>·</comment> Highest role is <comment>superadmin</comment> — creating a temporary role at level $callerHighestRoleLevel to clone instead" ) ;

            [ $createdRole , $roleStatus ] = $this->apiPostVerbose
            (
                $client , '/roles' ,
                [
                    Schema::NAME  => "__test_userstatus_peer_$peerSuffix" ,
                    Oihana::LEVEL => $callerHighestRoleLevel ,
                ]
            ) ;

            $createdRoleKey    = is_array( $createdRole ) ? ( $createdRole[ Schema::_KEY ] ?? null ) : null ;
            $this->peerRoleKey = is_string( $createdRoleKey ) ? $createdRoleKey : null ;

            [ $passed , $errors ] = $this->check( $io , $this->peerRoleKey !== null , "POST /roles (temporary, level=$callerHighestRoleLevel, status=$roleStatus, _key=$this->peerRoleKey)" , $passed , $errors ) ;

            if( $this->peerRoleKey === null )
            {
                return [ $passed , $errors ] ;
            }

            $callerHighestRoleKey = $this->peerRoleKey ;
        }

        $io->writeln( "  <comment>·</comment> Cloning role <comment>$callerHighestRoleKey</comment> (level $callerHighestRoleLevel) onto a fresh peer" ) ;

        [ $createdPeer , $peerStatus ] = $this->apiPostVerbose
        (
            $client , '/users' ,
            [
                Schema::GIVEN_NAME                   => 'Peer' ,
                Schema::FAMILY_NAME                  => "Status$peerSuffix" ,
                Schema::EMAIL                        => $peerEmail ,
                UsersController::SEND_INVITATION_KEY => false ,
            ]
        ) ;

        $this->peerKey = is_array( $createdPeer ) ? ( $createdPeer[ Schema::_KEY ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , $this->peerKey !== null , "POST /users (peer, status=$peerStatus, _key=$this->peerKey)" , $passed , $errors ) ;

        if( $this->peerKey === null )
        {
            return [ $passed , $errors ] ;
        }

        $attachStatus = $this->apiPostStatus( $client , "/users/$this->peerKey/roles/$callerHighestRoleKey" , [] ) ;
        [ $passed , $errors ] = $this->check( $io , $attachStatus >= 200 && $attachStatus < 300 , "POST /users/$this->peerKey/roles/$callerHighestRoleKey → $attachStatus (peer level=$callerHighestRoleLevel)" , $passed , $errors ) ;

        [ $peerBody , $peerPatchStatus ] = $this->apiPatchVerbose( $client , "/users/$this->peerKey/status" , [ Oihana::STATUS => UserStatus::DISABLED ] ) ;

        [ $passed , $errors ] = $this->check( $io , $peerPatchStatus === HttpStatusCode::FORBIDDEN                                                                                , "PATCH /users/$this->peerKey/status {disabled} → 403 (got $peerPatchStatus)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $peerBody ) && ( $peerBody[ Output::REASON ]                     ?? null ) === ApiReason::LEVEL_HIERARCHY_VIOLATION , "  body.reason === 'level_hierarchy_violation'"                              , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $peerBody ) && ( $peerBody[ UserStatusController::ACTOR_LEVEL ]  ?? null ) === $this->myMax                         , "  body.actor_level === $this->myMax"                                        , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $peerBody ) && ( $peerBody[ UserStatusController::TARGET_LEVEL ] ?? null ) === $callerHighestRoleLevel              , "  body.target_level === $callerHighestRoleLevel"                            , $passed , $errors ) ;

        // Sanity : the peer was NOT mutated despite the
        // request reaching the controller.
        $peerStatusAfter = $this->apiGet( $client , "/users/$this->peerKey/status" ) ;
        [ $passed , $errors ] = $this->check( $io , $peerStatusAfter === UserStatus::ACTIVE , '  peer status still "active" (PATCH was rejected)' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 10 — 404 user inexistant.
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     */
    protected function runStep10( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 10 — 404 user inexistant' ) ;

        $bogusKey         = '__no_such_user_' . bin2hex( random_bytes( 4 ) ) ;
        $bogusPatchStatus = $this->apiPatchStatus( $client , "/users/$bogusKey/status" , [ Oihana::STATUS => UserStatus::DISABLED ] ) ;

        [ $passed , $errors ] = $this->check( $io , $bogusPatchStatus === HttpStatusCode::NOT_FOUND , "PATCH /users/$bogusKey/status → 404 (got $bogusPatchStatus)" , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 11 — 401 anonyme (no bearer).
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep11( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 11 — 401 anonyme' ) ;

        $anonClient = $this->buildAnonClient( $this->resolvedBaseUrl ?? $this->baseUrl ?? '' ) ;
        $anonStatus = $this->apiPatchStatus( $anonClient , "/users/$this->lambdaKey/status" , [ Oihana::STATUS => UserStatus::DISABLED ] ) ;

        [ $passed , $errors ] = $this->check( $io , $anonStatus === HttpStatusCode::UNAUTHORIZED , "PATCH .../status (no bearer) → 401 (got $anonStatus)" , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 12 — Full revocation doctrine on disable (DB-level).
     *
     * Inserts a fake active session bound to the lambda user, runs
     * PATCH .../status {disabled} through the dedicated route, then
     * re-reads both the session row and the user row directly from
     * Arango and asserts the doctrine :
     *
     * - Session : `active=false`, `revokedAt` populated,
     *   `revocationReason="user_disabled"`,
     *   `tokenHash` / `userAgent` / `identifier` preserved
     *   (non-destructive revocation, audit trail kept).
     * - User : `tokensInvalidBefore` stamped to an epoch-seconds
     *   timestamp close to "now" — the cutoff written by
     *   `UserTokensRevokerTrait::revokeAllUserTokens()` that lets
     *   `CheckJwtAuthentication` reject any pre-disable access
     *   token even if cryptographically valid.
     *
     * The Zitadel-side propagation (`DELETE /v2/sessions/{sid}` +
     * `lockUser`/`unlockUser`) is best-effort and tested only
     * indirectly via the local audit trail of the cascade — no
     * Zitadel introspection here.
     *
     * Then runs PATCH .../status {active} (re-enable) and asserts
     * the session row stays `active=false` — re-enabling a user does
     * NOT revive their previously revoked sessions, they must log
     * back in to bootstrap a new one.
     *
     * Cleans up the fake session row before returning so the test
     * fixture stays clean across runs.
     *
     * Cleanly skipped when the sessions collection / model are not
     * wired through DI.
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     */
    protected function runStep12( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 12 — Session revocation cascade' ) ;

        if( $this->sessionsCollection === null || $this->sessionsModel === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection / model not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        $lambdaFull       = $this->apiGet( $client , "/users/$this->lambdaKey" ) ;
        $lambdaIdentifier = is_array( $lambdaFull ) ? ( $lambdaFull[ Schema::IDENTIFIER ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , !empty( $lambdaIdentifier ) , 'lambda has identifier (Zitadel sub) persisted' , $passed , $errors ) ;

        $sessionIdentifier = '__test_userstatus_session_' . bin2hex( random_bytes( 4 ) ) ;
        $sessionKey        = $this->insertFakeSession( $io , $this->lambdaKey , (string) $lambdaIdentifier , $sessionIdentifier ) ;

        [ $passed , $errors ] = $this->check( $io , $sessionKey !== null , '  fake active session inserted' , $passed , $errors ) ;

        if( $sessionKey === null )
        {
            return [ $passed , $errors ] ;
        }

        try
        {
            $sessionPre = $this->fetchSessionByKey( $sessionKey ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $sessionPre ) && ( $sessionPre[ Schema::ACTIVE ] ?? null ) === true , '  fake session pre-state : active=true' , $passed , $errors ) ;

            // Capture the pre-disable `tokensInvalidBefore` so the
            // post-disable assertion is robust to repeated runs (where
            // the lambda user might already carry a cutoff from a
            // previous step).
            $userPre               = $this->fetchUserByKey( $this->lambdaKey ) ;
            $tokensInvalidBeforePre = is_array( $userPre ) ? ( $userPre[ Oihana::TOKENS_INVALID_BEFORE ] ?? null ) : null ;
            $nowEpoch              = time() ;

            // PATCH disable — drives the cascade.
            [ , $patchDisableStatus ] = $this->apiPatchVerbose( $client , "/users/$this->lambdaKey/status" , [ Oihana::STATUS => UserStatus::DISABLED ] ) ;
            [ $passed , $errors ] = $this->check( $io , $patchDisableStatus === HttpStatusCode::OK , "PATCH /users/$this->lambdaKey/status {disabled} → 200 (got $patchDisableStatus)" , $passed , $errors ) ;

            $sessionPost1 = $this->fetchSessionByKey( $sessionKey ) ;

            [ $passed , $errors ] = $this->check( $io , is_array( $sessionPost1 )                                                                                   , '  session row still present (revocation is non-destructive)'              , $passed , $errors ) ;

            if( is_array( $sessionPost1 ) )
            {
                [ $passed , $errors ] = $this->check( $io , ( $sessionPost1[ Schema::ACTIVE ]             ?? null ) === false                                  , '  session.active flipped to false'                                       , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , !empty( $sessionPost1[ Session::REVOKED_AT ] )                                                     , '  session.revokedAt populated'                                           , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $sessionPost1[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::USER_DISABLED , '  session.revocationReason === "user_disabled"'                          , $passed , $errors ) ;

                // Audit trail preservation — revocation is reversible
                // and the original session metadata must remain
                // readable for incident forensics.
                [ $passed , $errors ] = $this->check( $io , !empty( $sessionPost1[ Session::TOKEN_HASH ] )                         , '  session.tokenHash preserved (audit, not anonymised)'                   , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , !empty( $sessionPost1[ Session::USER_AGENT ] )                         , '  session.userAgent preserved'                                           , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $sessionPost1[ Schema::IDENTIFIER ] ?? null ) === $sessionIdentifier , '  session.identifier preserved (no md5 anonymisation)'                   , $passed , $errors ) ;
            }

            // tokensInvalidBefore : the cutoff must be stamped on the
            // user row at disable time. Accept any epoch-seconds value
            // greater than or equal to the pre-disable value AND no
            // smaller than the captured `$nowEpoch` (a few seconds
            // slack is tolerated for the network round-trip).
            $userPost               = $this->fetchUserByKey( $this->lambdaKey ) ;
            $tokensInvalidBeforePost = is_array( $userPost ) ? ( $userPost[ Oihana::TOKENS_INVALID_BEFORE ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , is_int( $tokensInvalidBeforePost ) && $tokensInvalidBeforePost > 0       , '  user.tokensInvalidBefore stamped (int > 0)'                            , $passed , $errors ) ;

            if( is_int( $tokensInvalidBeforePost ) )
            {
                [ $passed , $errors ] = $this->check( $io , $tokensInvalidBeforePost >= ( $tokensInvalidBeforePre ?? 0 )         , '  user.tokensInvalidBefore did not regress (>= pre value)'              , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , $tokensInvalidBeforePost >= $nowEpoch - 5                            , '  user.tokensInvalidBefore close to now (within 5s)'                    , $passed , $errors ) ;
            }

            // PATCH re-enable — does NOT resurrect old sessions.
            [ , $patchActiveStatus ] = $this->apiPatchVerbose( $client , "/users/$this->lambdaKey/status" , [ Oihana::STATUS => UserStatus::ACTIVE ] ) ;
            [ $passed , $errors ] = $this->check( $io , $patchActiveStatus === HttpStatusCode::OK , "PATCH /users/$this->lambdaKey/status {active} round-trip → 200 (got $patchActiveStatus)" , $passed , $errors ) ;

            $sessionPost2 = $this->fetchSessionByKey( $sessionKey ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $sessionPost2 ) && ( $sessionPost2[ Schema::ACTIVE ] ?? null ) === false , '  re-activation does NOT resurrect the session row (still active=false)' , $passed , $errors ) ;
        }
        finally
        {
            $this->deleteSessionRow( $sessionKey ) ;
        }

        return [ $passed , $errors ] ;
    }

    /**
     * Step 13 — 401 reason discriminator on the target user.
     *
     * Requires `--target-token`. Resolves the target via `GET /me`,
     * disables the target via the dedicated route, then asserts
     * `GET /me` with the target token returns 401 +
     * `reason="account_disabled"` :
     *
     * - **With its session** — the session row matching the bearer's
     *   `tokenHash` was revoked by the cascade in step 12.
     * - **Without its session** — after dropping the matching session
     *   rows (simulating client-side bearer rotation or a stale
     *   session).
     *
     * Both answer from the same place : `isAccountDisabled()`, which
     * reads `user.status`.
     *
     * Re-enables the target at the end so the test fixture stays
     * usable on subsequent runs, and verifies the lazy session
     * bootstrap re-opens the surface for the legitimate user.
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     * @param int          $passed The checks that passed so far.
     * @param int          $errors The checks that failed so far.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep13( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 13 — 401 reason discriminator (target user)' ) ;

        if( $this->targetClient === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — pass --target-token to enable this step.' ) ;
            return [ $passed , $errors ] ;
        }

        if( $this->sessionsCollection === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        // Resolve target via /me with the target token.
        [ $targetMe , $targetMeStatus ] = $this->apiGetVerbose( $this->targetClient , '/me' ) ;
        $targetKey = is_array( $targetMe ) ? ( $targetMe[ Schema::_KEY ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , $targetMeStatus === HttpStatusCode::OK && $targetKey !== null , "GET /me with target-token (status=$targetMeStatus, _key=$targetKey)" , $passed , $errors ) ;

        if( $targetKey === null )
        {
            $io->writeln( '  <comment>·</comment> Cannot continue — target /me did not resolve.' ) ;
            return [ $passed , $errors ] ;
        }

        if( $targetKey === $this->myKey )
        {
            $io->writeln( '  <comment>·</comment> Skipped — target token matches caller token (self-disable lockout).' ) ;
            return [ $passed , $errors ] ;
        }

        $reactivated = false ;

        try
        {
            // Disable target via the dedicated route.
            [ , $patchDisableStatus ] = $this->apiPatchVerbose( $client , "/users/$targetKey/status" , [ Oihana::STATUS => UserStatus::DISABLED ] ) ;
            [ $passed , $errors ] = $this->check( $io , $patchDisableStatus === HttpStatusCode::OK , "PATCH /users/$targetKey/status {disabled} → 200 (got $patchDisableStatus)" , $passed , $errors ) ;

            // With its session — the row matches the bearer, and is revoked.
            $realHash = hash( HashAlgorithm::SHA256 , (string) $this->resolvedTargetToken ) ;

            $body401a = $this->apiGetExpect401Body( $this->targetClient , '/me' ) ;
            [ $passed , $errors ] = $this->check( $io , ( $body401a[ Output::CODE ]   ?? null ) === HttpStatusCode::UNAUTHORIZED              , 'with its session : GET /me → 401'                                                           , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $body401a[ Output::REASON ] ?? null ) === ApiReason::ACCOUNT_DISABLED , '  with its session : body.reason=account_disabled (read from user.status)'    , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , !empty( $body401a[ Output::DETAILS ] )                                  , '  with its session : body.details non-empty'                , $passed , $errors ) ;

            // Without its session — drop the session rows matching the bearer.
            $matched = $this->deleteAllSessionsForTokenHash( $realHash ) ;
            [ $passed , $errors ] = $this->check( $io , $matched !== null , 'drop session rows matching the bearer' , $passed , $errors ) ;

            $body401b = $this->apiGetExpect401Body( $this->targetClient , '/me' ) ;
            [ $passed , $errors ] = $this->check( $io , ( $body401b[ Output::CODE ]   ?? null ) === HttpStatusCode::UNAUTHORIZED              , 'without its session : GET /me → 401'                                                                       , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $body401b[ Output::REASON ] ?? null ) === ApiReason::ACCOUNT_DISABLED , '  without its session : body.reason=account_disabled (read from user.status)'      , $passed , $errors ) ;

            // Re-activate target.
            [ , $patchActiveStatus ] = $this->apiPatchVerbose( $client , "/users/$targetKey/status" , [ Oihana::STATUS => UserStatus::ACTIVE ] ) ;
            [ $passed , $errors ] = $this->check( $io , $patchActiveStatus === HttpStatusCode::OK , "PATCH /users/$targetKey/status {active} round-trip → 200 (got $patchActiveStatus)" , $passed , $errors ) ;
            $reactivated = $patchActiveStatus === HttpStatusCode::OK ;

            // GET /me succeeds again (lazyCreateSession bootstraps
            // a fresh session row).
            [ , $finalMeStatus ] = $this->apiGetVerbose( $this->targetClient , '/me' ) ;
            [ $passed , $errors ] = $this->check( $io , $finalMeStatus === HttpStatusCode::OK , "GET /me with target-token after re-activation → 200 (got $finalMeStatus, lazy session re-created)" , $passed , $errors ) ;
        }
        finally
        {
            // Defensive : ensure the target user is left active so the
            // fixture stays usable on subsequent runs, even on partial
            // assertion failure.
            if( !$reactivated )
            {
                $this->apiPatchVerbose( $client , "/users/$targetKey/status" , [ Oihana::STATUS => UserStatus::ACTIVE ] ) ;
                $io->writeln( "  <comment>·</comment> defensive re-activation issued for $targetKey" ) ;
            }
        }

        return [ $passed , $errors ] ;
    }

    // =========================================================================
    // Cleanup
    // =========================================================================

    /**
     * Drops the lambda user, the level-hierarchy peer and its temporary
     * role (when they were provisioned). Best-effort — failures are logged
     * but the command still reports its previous pass/fail count.
     *
     * @param SymfonyStyle $io     The styled output.
     * @param Client       $client The client of the caller.
     *
     * @return void
     */
    protected function cleanup( SymfonyStyle $io , Client $client ) :void
    {
        $io->section( 'Cleanup' ) ;

        if( $this->peerKey !== null )
        {
            // The peer was provisioned with the same role (and
            // therefore the same level) as the caller, so the
            // HTTP DELETE will hit the very level-hierarchy guard
            // we just exercised and return 403. Drop it directly
            // through the users model — the afterDelete signal
            // still fires and cascades through user_has_roles +
            // the Zitadel side has to be cleaned up explicitly.
            $this->dropPeerRow( $io , $this->peerKey ) ;
        }

        if( $this->peerRoleKey !== null )
        {
            $this->dropPeerRoleRow( $io , $this->peerRoleKey ) ;
        }

        if( $this->lambdaKey !== null )
        {
            $delLambdaStatus = $this->apiDeleteStatus( $client , "/users/$this->lambdaKey" ) ;
            $io->writeln( "  <comment>·</comment> DELETE /users/$this->lambdaKey → $delLambdaStatus" ) ;
        }
    }

    /**
     * Drops the temporary role of step 9 directly through the roles model :
     * `DELETE /roles/{id}` refuses a role whose level is not below the
     * caller's. Called after the peer is dropped, so no user holds it.
     *
     * Failures are logged but swallowed — cleanup is best-effort.
     *
     * @param SymfonyStyle $io      The styled output.
     * @param string       $roleKey The key of the temporary role.
     *
     * @return void
     */
    private function dropPeerRoleRow( SymfonyStyle $io , string $roleKey ) :void
    {
        if( $this->rolesModel === null )
        {
            $io->writeln( "  <comment>·</comment> temporary role $roleKey left orphaned (rolesModel not wired)" ) ;
            return ;
        }

        try
        {
            $rolesModel = $this->container->get( $this->rolesModel ) ;

            if( !$rolesModel instanceof Documents )
            {
                $io->writeln( "  <comment>·</comment> temporary role $roleKey left orphaned ($this->rolesModel is not a Documents model)" ) ;
                return ;
            }

            $rolesModel->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $roleKey ]) ;
            $io->writeln( "  <info>✓</info> dropped temporary role row $roleKey (DB-level, HTTP DELETE refuses a role at the caller's level)" ) ;
        }
        catch( Throwable $e )
        {
            $io->writeln( "  <comment>·</comment> drop temporary role $roleKey → " . $e->getMessage() ) ;
        }
    }

    /**
     * Drops the level-hierarchy peer row directly through the users
     * model (HTTP DELETE is blocked by the same guard the step
     * exercised). When the peer has a Zitadel identifier, the
     * matching Zitadel user is also removed so repeated runs do not
     * accumulate orphans on the IdP side.
     *
     * Failures are logged but swallowed — cleanup is best-effort.
     *
     * @param SymfonyStyle $io      The styled output.
     * @param string       $peerKey The key of the peer.
     *
     * @return void
     */
    private function dropPeerRow( SymfonyStyle $io , string $peerKey ) :void
    {
        if( $this->usersModel === null )
        {
            $io->writeln( "  <comment>·</comment> peer $peerKey left orphaned (usersModel not wired)" ) ;
            return ;
        }

        try
        {
            $usersModel = $this->container->get( $this->usersModel ) ;
            $peerDoc    = $usersModel->get([ Arango::VALUE => $peerKey ]) ;

            $peerIdentifier = is_object( $peerDoc ) ? ( $peerDoc->identifier ?? null ) : null ;

            if( !empty( $peerIdentifier ) && $this->container->has( ZitadelClient::class ) )
            {
                try
                {
                    $this->container->get( ZitadelClient::class )->deleteUser( (string) $peerIdentifier ) ;
                    $io->writeln( "  <info>✓</info> Zitadel user $peerIdentifier deleted (peer cascade)" ) ;
                }
                catch( Throwable $e )
                {
                    $io->writeln( "  <comment>·</comment> Zitadel delete failed for peer $peerIdentifier — " . $e->getMessage() ) ;
                }
            }

            $usersModel->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $peerKey ]) ;
            $io->writeln( "  <info>✓</info> dropped level-guard peer row $peerKey (DB-level, HTTP DELETE was blocked by the guard as expected)" ) ;
        }
        catch( Throwable $e )
        {
            $io->writeln( "  <comment>·</comment> drop peer $peerKey → " . $e->getMessage() ) ;
        }
    }

    // =========================================================================
    // Session helpers (step 12 / 13)
    // =========================================================================

    /**
     * Performs a `GET` request expected to return 401 and decodes the
     * JSON envelope (status / code / message / details / reason).
     * Returns an empty array on transport failure so callers can
     * assert with `?? null` checks.
     *
     * @param Client $client The client of the target user.
     * @param string $path   The path to ask.
     *
     * @return array<string, mixed>
     */
    private function apiGetExpect401Body( Client $client , string $path ) :array
    {
        try
        {
            $response = $client->get( $path ) ;
            $raw      = $response->getBody()->getContents() ;
            $data     = json_decode( $raw , true ) ;

            return is_array( $data ) ? $data : [] ;
        }
        catch( GuzzleException $e )
        {
            $response = method_exists( $e , 'getResponse' ) ? $e->getResponse() : null ;
            $raw      = $response?->getBody()->getContents() ?? '' ;
            $data     = json_decode( $raw , true ) ;

            return is_array( $data ) ? $data : [] ;
        }
    }

    /**
     * Drops every session row whose `tokenHash` matches the given
     * hash. Returns the number of removed rows, or `null` on
     * database error so callers can degrade gracefully.
     *
     * @param string $tokenHash The hash of an access token.
     *
     * @return int|null The number of rows removed, null when the database refused.
     */
    private function deleteAllSessionsForTokenHash( string $tokenHash ) :?int
    {
        try
        {
            $query = 'FOR s IN @@collection FILTER s.tokenHash == @hash REMOVE s IN @@collection RETURN OLD' ;
            $rows  = $this->getDocuments
            (
                $query ,
                [
                    '@collection' => $this->sessionsCollection ,
                    'hash'        => $tokenHash ,
                ] ,
                [] ,
                true
            ) ;

            return count( $rows ) ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Drops a single session row by `_key`. Best-effort — failures
     * are swallowed so cleanup does not poison the test result.
     *
     * @param string $sessionKey The key of the session.
     *
     * @return void
     */
    private function deleteSessionRow( string $sessionKey ) :void
    {
        try
        {
            $this->container->get( $this->sessionsModel )->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $sessionKey ]) ;
        }
        catch( Throwable )
        {
            // Best-effort cleanup.
        }
    }

    /**
     * Re-reads a user row by `_key` directly from the model so the
     * skin-INTERNAL fields (`tokensInvalidBefore`, …) are visible
     * (the HTTP `/users/{id}` route strips them through the public
     * skin whitelist). Returns the document as an associative array
     * or `null` when missing / on read error / when the model is not
     * wired through DI.
     *
     * @param string $userKey The key of the user.
     *
     * @return array<string, mixed>|null
     */
    private function fetchUserByKey( string $userKey ) :?array
    {
        if( $this->usersCollection === null )
        {
            return null ;
        }

        try
        {
            $query = 'FOR u IN @@collection FILTER u._key == @key LIMIT 1 RETURN u' ;
            $rows  = $this->getDocuments
            (
                $query ,
                [
                    '@collection' => $this->usersCollection ,
                    'key'         => $userKey ,
                ] ,
                [] ,
                true
            ) ;

            $row = $rows[ 0 ] ?? null ;

            if( is_object( $row ) )
            {
                return json_decode( json_encode( $row ) , true ) ;
            }

            return is_array( $row ) ? $row : null ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Re-reads a session row by `_key`. Returns the document as an
     * associative array (or `null` when missing / on AQL error).
     *
     * @param string $sessionKey The key of the session.
     *
     * @return array<string, mixed>|null
     */
    private function fetchSessionByKey( string $sessionKey ) :?array
    {
        try
        {
            $query = 'FOR s IN @@collection FILTER s._key == @key LIMIT 1 RETURN s' ;
            $rows  = $this->getDocuments
            (
                $query ,
                [
                    '@collection' => $this->sessionsCollection ,
                    'key'         => $sessionKey ,
                ] ,
                [] ,
                true
            ) ;

            $row = $rows[ 0 ] ?? null ;

            if( is_object( $row ) )
            {
                return json_decode( json_encode( $row ) , true ) ;
            }

            return is_array( $row ) ? $row : null ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Inserts a fake active session row bound to the given user,
     * mimicking what a real OIDC login would persist. Used by step
     * 12 to assert the revocation cascade fires without needing a
     * real bearer token round-trip.
     *
     * Returns the new session `_key`, or `null` on insert error.
     *
     * @param SymfonyStyle $io                The styled output.
     * @param string       $userKey           The key of the user.
     * @param string       $userIdentifier    The identifier of the user at the identity provider.
     * @param string       $sessionIdentifier The identifier to write on the session.
     *
     * @return string|null The key of the session, null when it could not be written.
     */
    private function insertFakeSession( SymfonyStyle $io , string $userKey , string $userIdentifier , string $sessionIdentifier ) :?string
    {
        try
        {
            $sessionsModel = $this->container->get( $this->sessionsModel ) ;

            $now   = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
            $until = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + 3600 ) ;

            $doc =
            [
                Schema::NAME        => '__test_userstatus_session' ,
                Session::USER_ID    => $userKey ,
                Schema::IDENTIFIER  => $sessionIdentifier ,
                Session::CLIENT_ID  => 'test-users-status' ,
                Session::IP         => '203.0.113.42' ,
                Session::USER_AGENT => 'AuthTestUsersStatusCommand/1.0' ,
                Session::TOKEN_HASH => 'fake-token-hash-' . bin2hex( random_bytes( 8 ) ) ,
                Schema::ACTIVE      => true ,
                Session::METADATA   => (object) [] ,
                Schema::CREATED     => $now ,
                Schema::MODIFIED    => $now ,
                Session::EXPIRES_AT => $until ,
            ] ;

            $inserted = $sessionsModel->insert([ Arango::DOC => $doc ]) ;

            if( is_object( $inserted ) )
            {
                return $inserted->_key ?? null ;
            }

            return null ;
        }
        catch( Throwable $e )
        {
            $io->writeln( "  <comment>  insert error:</comment> " . $e->getMessage() ) ;
            return null ;
        }
    }

    // =========================================================================
    // Arango lookups
    // =========================================================================

    /**
     * Resolves the `_key` of any user holding the `superadmin` role
     * other than `$excludedUserKey`, or `null` when no such user
     * exists in the system.
     *
     * The query joins the `user_has_roles` edges to the `roles`
     * collection on the `superadmin` role name and filters out the
     * caller via the bind. The first match is returned (a single
     * candidate is enough to exercise the immutability guard).
     *
     * Returns `null` on any database error so callers can skip the
     * step with a warning rather than fail the suite.
     *
     * @param string $excludedUserKey The key of the user to leave out.
     *
     * @return string|null The key of the user found, null without one.
     */
    private function findSuperadminUserKeyExcept( string $excludedUserKey ) :?string
    {
        if( !$this->rolesCollection || !$this->userHasRolesCollection || !$this->usersCollection )
        {
            return null ;
        }

        $excludedFrom = $this->usersCollection . '/' . $excludedUserKey ;

        try
        {
            $query  = <<<AQL
                FOR e IN @@userHasRoles
                    LET role = DOCUMENT(e._to)
                    FILTER role != null && role.name == @roleName
                    FILTER e._from != @excludedFrom
                    LIMIT 1
                    RETURN e._from
            AQL;

            $rows = $this->getDocuments
            (
                $query ,
                [
                    '@userHasRoles' => $this->userHasRolesCollection ,
                    'excludedFrom'  => $excludedFrom ,
                    'roleName'      => self::SUPERADMIN_ROLE_NAME ,
                ] ,
                [] ,
                true
            ) ;

            $from = is_string( $rows[ 0 ] ?? null ) ? $rows[ 0 ] : null ;

            return $from === null ? null : parseKey( $from ) ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }
}
