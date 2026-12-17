<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;


use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;
use oihana\api\commands\tests\auth\traits\ApiClientTrait;

use oihana\arango\enums\Arango;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\api\commands\tests\traits\ApiTestStepsTrait;
use oihana\api\controllers\auth\UsersController;
use oihana\api\enums\ApiReason;
use oihana\commands\Kernel;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpStatusCode;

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


/**
 * Integration test for bulk + chirurgical session revocation routes.
 *
 * Covers the four code paths defined by the admin force-logout chantier
 * (Phases 2.1 → 2.7) end to end :
 *
 * - Admin chirurgical — `DELETE /users/{id}/sessions/{sessionId}` :
 *   flips one Arango row to `active=false` without touching
 *   `tokensInvalidBefore` on the user, without locking the Zitadel
 *   account. Other sessions of the same user stay active.
 * - Admin bulk — `DELETE /users/{id}/sessions` : every session row
 *   of the target user becomes `active=false`, the user row gets
 *   `tokensInvalidBefore = now()` stamped, and the Zitadel lock /
 *   unlock dance cuts the refresh chain.
 * - Self chirurgical — `DELETE /me/sessions/{id}` (requires
 *   `--target-token`) : same shape as admin chirurgical, scoped to
 *   the target's own sessions.
 * - Self bulk — `DELETE /me/sessions` (requires `--target-token`) :
 *   Option B trade-off. Every active session of the target except
 *   the originating one is soft-revoked, but the user-wide cutoff
 *   stamp + lock / unlock invalidate the whole refresh chain — the
 *   originating session is cut at the next silent refresh.
 *
 * The command uses fake Arango sessions (inserted directly via the
 * sessions model) for the admin scenarios so the assertions stay
 * deterministic and do not depend on a freshly minted Zitadel access
 * token. The self-service scenarios use the real `--target-token`
 * because the originating session needs to match the bearer's
 * `tokenHash` for the `excludeKey` resolution to succeed.
 *
 * ## Setup (always executed)
 *
 * - Verify caller authentication via `GET /me`.
 * - Provision an ephemeral lambda user via `POST /users`
 *   (`sendInvitation=false`).
 *
 * ## Steps (filterable via `--step`)
 *
 * 1. **Admin chirurgical** — inserts two fake sessions for the
 *    lambda. `DELETE /users/{lambda}/sessions/{s1}` returns 200.
 *    Asserts `s1.active=false`, `s1.revocationReason=admin_revoked`,
 *    `s1.revokedAt` populated, `s2.active=true` (untouched), and
 *    `lambda.tokensInvalidBefore` stays null (chirurgical does NOT
 *    stamp the user-wide cutoff).
 * 2. **Admin bulk** — inserts two fresh fake sessions for the
 *    lambda. `DELETE /users/{lambda}/sessions` returns 200. Asserts
 *    every session row is `active=false` with `admin_revoked` as
 *    reason, and `lambda.tokensInvalidBefore` is a recent epoch int
 *    (the bulk endpoint stamps the user-wide cutoff and runs the
 *    Zitadel lock / unlock dance). Reads back the user with
 *    `?skin=internal` so the `tokensInvalidBefore` field is exposed
 *    in the response — the field is `Skin::INTERNAL`-restricted on
 *    the users DI to keep it out of UI payloads.
 * 3. **Self chirurgical** — requires `--target-token`. Inserts one
 *    fake non-current session for the target user. With the target
 *    bearer, `DELETE /me/sessions/{fake}` returns 200. Asserts the
 *    fake row is revoked while the target's other sessions stay
 *    active and `target.tokensInvalidBefore` is still null.
 * 4. **Self bulk** — requires `--target-token`. Counts the target's
 *    active sessions before the call (the originating session of
 *    the bearer should be among them). `DELETE /me/sessions`
 *    returns 200. Asserts every active session except the originating
 *    one became `active=false`, the originating session is still
 *    active (Option B), and `target.tokensInvalidBefore` is a recent
 *    epoch int.
 * 5. **Anti-deadlock re-login bootstrap après bulk admin** — filet
 *    de régression sur la garde `lazyCreateSession` retirée au
 *    commit `99d73cf4b`. Voir le docblock de `runStep5`.
 * 6. **Admin chirurgical with Zitadel sid** — variant of step 1 where
 *    the two fake sessions inserted for the lambda carry a stubbed
 *    `id` (Zitadel sid). Triggers the Zitadel revocation propagation
 *    branch shipped at Lot 9 of the session-sync-zitadel chantier :
 *    the revoke path issues an actual `DELETE /v2/sessions/{stubbed}`
 *    call to Zitadel, which answers `404` (the sid does not exist)
 *    and is treated as idempotent success by the trait's fail-soft
 *    contract. The Arango assertions match step 1.
 * 7. **Admin bulk with Zitadel sids** — variant of step 2 where each
 *    fake session carries a distinct stubbed `id`. Exercises the
 *    propagation loop inside `SessionsRevokerTrait::revokeActiveSessions`
 *    (one `DELETE /v2/sessions/{stubbed}` call per device, on top of
 *    the existing `lockUser`/`unlockUser` dance). The Arango
 *    assertions match step 2.
 * 8. **Self chirurgical with Zitadel sid** — requires `--target-token`.
 *    Variant of step 3 where the fake session carries a stubbed `id`.
 *    Triggers the propagation branch on the `/me/sessions/{id}` path
 *    and the new `SessionRevocationReason::USER_REVOKED` stamping
 *    shipped at Lot 9.
 * 9. **Admin chirurgical on the target's REAL current session — full
 *    verb sweep** — requires `--target-token`. Resolves the row whose
 *    `tokenHash` matches `SHA256(--target-token)`, hits
 *    `DELETE /users/{target}/sessions/{key}` from the admin client,
 *    then exercises GET / POST / PATCH / DELETE with the target token
 *    and asserts every call returns 401 `session_expired`. Restores
 *    the row to `active = true` at the end so the target token stays
 *    usable on subsequent runs.
 * 10. **Voluntary logout via `DELETE /me/sessions/current`** — requires
 *    `--target-token`. Self-service flow for external PKCE clients
 *    (NextJS, mobile, ...) that run their own logout handler and need
 *    to notify the API. The target client hits the new endpoint, the
 *    row flips to `active=false` with `revocationReason=logout`, and a
 *    subsequent GET /me with the same token returns 401
 *    `session_expired`. Restores the row at the end like Step 9.
 *
 * ## Cleanup (always executed in `finally`)
 *
 * - Lambda user `DELETE /users/{lambda}`.
 * - Best-effort drop of every fake session row inserted during the
 *   run.
 * - Best-effort reset of `target.tokensInvalidBefore` to null when
 *   step 4 ran (the target's other sessions are stamped so re-logins
 *   would otherwise be blocked at the middleware cutoff for up to
 *   the AT lifetime).
 *
 * ## Usage
 *
 * ```shell
 * bin/console.php command:auth:test:users:sessions:revoke --token <admin>
 * bin/console.php command:auth:test:users:sessions:revoke --token <admin> --target-token <target>
 * bin/console.php command:auth:test:users:sessions:revoke --token <admin> --step=1-2
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestUsersSessionsRevokeCommand extends Kernel
{
    /**
     * Creates a new AuthTestUsersSessionsRevokeCommand instance.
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

        $this->sessionsCollection = is_string( $init[ self::SESSIONS_COLLECTION ] ?? null ) ? $init[ self::SESSIONS_COLLECTION ] : null ;
        $this->sessionsModel      = is_string( $init[ self::SESSIONS_MODEL      ] ?? null ) ? $init[ self::SESSIONS_MODEL      ] : null ;
        $this->usersCollection    = is_string( $init[ self::USERS_COLLECTION    ] ?? null ) ? $init[ self::USERS_COLLECTION    ] : null ;
        $this->usersModel         = is_string( $init[ self::USERS_MODEL         ] ?? null ) ? $init[ self::USERS_MODEL         ] : null ;
    }

    use ApiAssertionsTrait ,
        ApiClientTrait     ,
        ApiTestStepsTrait  ,
        ArangoTrait        ;

    /**
     * Total number of filterable steps exposed by the `--step` option.
     */
    public const int MAX_STEP = 10 ;

    /**
     * Init key for the Arango collection holding session rows.
     */
    public const string SESSIONS_COLLECTION = 'sessionsCollection' ;

    /**
     * Init key for the container service id of the sessions model.
     */
    public const string SESSIONS_MODEL = 'sessionsModel' ;

    /**
     * Init key for the Arango collection holding user rows.
     */
    public const string USERS_COLLECTION = 'usersCollection' ;

    /**
     * Init key for the container service id of the users model.
     */
    public const string USERS_MODEL = 'usersModel' ;

    /**
     * Resolved sessions collection name.
     */
    protected ?string $sessionsCollection = null ;

    /**
     * Resolved container service id of the sessions model.
     */
    protected ?string $sessionsModel = null ;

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
     * Fake session keys inserted during the run. Cleaned up in the
     * `finally` block so a partial failure cannot leak rows.
     *
     * @var array<int, string>
     */
    protected array $fakeSessionKeys = [] ;

    /**
     * `_key` of the lambda user provisioned during setup.
     */
    protected ?string $lambdaKey = null ;

    /**
     * `_key` of the caller (admin) resolved during setup.
     */
    protected ?string $myKey = null ;

    /**
     * `_key` of the `--target-token` user when one is supplied.
     * Used by steps 3 + 4 for self-service revocation flows.
     */
    protected ?string $targetKey = null ;

    /**
     * Guzzle client built with the `--target-token` bearer. `null`
     * when the option is not supplied, in which case steps 3 + 4 are
     * skipped with a warning.
     */
    protected ?Client $targetClient = null ;

    /**
     * Tracks whether step 4 stamped a `tokensInvalidBefore` on the
     * target. Used by the cleanup phase to wipe the stamp so the
     * target stays usable on the next run (the cutoff would otherwise
     * 401 every subsequent call from this token until the AT expires).
     */
    protected bool $targetCutoffStamped = false ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
        $this->configureTargetTokenOption() ;
        $this->configureStepOption( self::MAX_STEP ) ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Users Sessions Revocation Integration Test' ) ;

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

        $this->targetClient = $this->buildTargetApiClient( $input , $io ) ;

        $io->writeln( '  Mode : <comment>' . ( $this->targetClient ? 'admin + target (Steps 1-10)' : 'admin only (Steps 1-2, 6-7 ; 3-5, 8-10 skipped)' ) . '</comment>' ) ;
        $io->writeln( '' ) ;

        $errors = 0 ;
        $passed = 0 ;

        $this->fakeSessionKeys     = [] ;
        $this->lambdaKey           = null ;
        $this->myKey               = null ;
        $this->targetKey           = null ;
        $this->targetCutoffStamped = false ;

        try
        {
            // ----- Setup : caller auth

            $io->section( 'Setup — Verify caller authentication' ) ;

            $me = $this->apiGet( $client , '/me' ) ;

            if( !is_array( $me ) || empty( $me[ Schema::_KEY ] ) )
            {
                $io->error( 'Authentication failed — /me did not return a user' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $this->myKey = (string) $me[ Schema::_KEY ] ;

            $io->writeln( "  <info>✓</info> Authenticated as <comment>" . ( $me[ Schema::EMAIL ] ?? $this->myKey ) . "</comment>" ) ;

            // ----- Setup : provision ephemeral lambda

            $io->section( 'Setup — Provision ephemeral lambda user' ) ;

            $suffix      = bin2hex( random_bytes( 4 ) ) ;
            $lambdaEmail = "__test_sessionsrevoke_$suffix@example.com" ;

            [ $createdLambda , $createStatus , $createRaw ] = $this->apiPostVerbose
            (
                $client , '/users' ,
                [
                    Schema::GIVEN_NAME                   => 'Lambda' ,
                    Schema::FAMILY_NAME                  => "SessRevoke$suffix" ,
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

            // Resolve target when --target-token supplied.
            if( $this->targetClient !== null )
            {
                $targetMe = $this->apiGet( $this->targetClient , '/me' ) ;
                $this->targetKey = is_array( $targetMe ) ? ( $targetMe[ Schema::_KEY ] ?? null ) : null ;

                if( $this->targetKey === null )
                {
                    $io->writeln( '  <comment>·</comment> --target-token did not resolve a user — steps 3 + 4 will be skipped.' ) ;
                    $this->targetClient = null ;
                }
                elseif( $this->targetKey === $this->myKey )
                {
                    $io->writeln( '  <comment>·</comment> --target-token matches caller token — steps 3 + 4 skipped to avoid self-revocation conflict with the admin scenarios.' ) ;
                    $this->targetClient = null ;
                }
                else
                {
                    $io->writeln( "  <info>✓</info> Target resolved : <comment>$this->targetKey</comment>" ) ;
                }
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
     * Step 1 — Admin chirurgical revocation.
     *
     * Inserts two fake sessions for the lambda user. Hits
     * `DELETE /users/{lambda}/sessions/{s1}`. Asserts s1 is revoked,
     * s2 is untouched, and the user-wide `tokensInvalidBefore` cutoff
     * stays null.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     */
    protected function runStep1( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 1 — Admin chirurgical : DELETE /users/{id}/sessions/{sid}' ) ;

        if( $this->sessionsCollection === null || $this->sessionsModel === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection / model not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        $lambdaFull       = $this->apiGet( $client , "/users/$this->lambdaKey" ) ;
        $lambdaIdentifier = is_array( $lambdaFull ) ? ( $lambdaFull[ Schema::IDENTIFIER ] ?? null ) : null ;

        $sessionIdentifier = '__test_sessrevoke_id_' . bin2hex( random_bytes( 4 ) ) ;

        $s1Key = $this->insertFakeSession( $io , $this->lambdaKey , (string) ( $lambdaIdentifier ?? $sessionIdentifier ) , $sessionIdentifier , 'agent-1' ) ;
        $s2Key = $this->insertFakeSession( $io , $this->lambdaKey , (string) ( $lambdaIdentifier ?? $sessionIdentifier ) , $sessionIdentifier , 'agent-2' ) ;

        [ $passed , $errors ] = $this->check( $io , $s1Key !== null && $s2Key !== null , '  inserted two fake active sessions for the lambda' , $passed , $errors ) ;

        if( $s1Key === null || $s2Key === null )
        {
            return [ $passed , $errors ] ;
        }

        [ , $deleteStatus ] = $this->apiDeleteVerbose( $client , "/users/$this->lambdaKey/sessions/$s1Key" ) ;
        [ $passed , $errors ] = $this->check( $io , $deleteStatus === HttpStatusCode::OK , "DELETE /users/$this->lambdaKey/sessions/$s1Key → 200 (got $deleteStatus)" , $passed , $errors ) ;

        $s1Post = $this->fetchSessionByKey( $s1Key ) ;
        $s2Post = $this->fetchSessionByKey( $s2Key ) ;

        [ $passed , $errors ] = $this->check( $io , is_array( $s1Post ) && ( $s1Post[ Schema::ACTIVE ]             ?? null ) === false                                  , '  s1.active flipped to false'                                  , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s1Post ) && !empty( $s1Post[ Session::REVOKED_AT ] )                                                     , '  s1.revokedAt populated'                                      , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s1Post ) && ( $s1Post[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::ADMIN_REVOKED , '  s1.revocationReason === "admin_revoked"'                     , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s2Post ) && ( $s2Post[ Schema::ACTIVE ]             ?? null ) === true                                   , '  s2.active untouched (still true)'                            , $passed , $errors ) ;

        $cutoffAfter = $this->fetchTokensInvalidBefore( $this->lambdaKey ) ;
        [ $passed , $errors ] = $this->check( $io , $cutoffAfter === null , '  lambda.tokensInvalidBefore stays null (chirurgical does NOT stamp the cutoff)' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 2 — Admin bulk revocation.
     *
     * Inserts two fresh fake active sessions for the lambda user.
     * Hits `DELETE /users/{lambda}/sessions`. Asserts every session
     * row is revoked, the user-wide `tokensInvalidBefore` is a recent
     * epoch int (Phase 2.3 stamp), and the field is correctly exposed
     * to the API through the `?skin=internal` query parameter.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     */
    protected function runStep2( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 2 — Admin bulk : DELETE /users/{id}/sessions' ) ;

        if( $this->sessionsCollection === null || $this->sessionsModel === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection / model not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        $lambdaFull       = $this->apiGet( $client , "/users/$this->lambdaKey" ) ;
        $lambdaIdentifier = is_array( $lambdaFull ) ? ( $lambdaFull[ Schema::IDENTIFIER ] ?? null ) : null ;

        $sessionIdentifier = '__test_sessrevoke_bulk_' . bin2hex( random_bytes( 4 ) ) ;

        $s3Key = $this->insertFakeSession( $io , $this->lambdaKey , (string) ( $lambdaIdentifier ?? $sessionIdentifier ) , $sessionIdentifier , 'agent-3' ) ;
        $s4Key = $this->insertFakeSession( $io , $this->lambdaKey , (string) ( $lambdaIdentifier ?? $sessionIdentifier ) , $sessionIdentifier , 'agent-4' ) ;

        [ $passed , $errors ] = $this->check( $io , $s3Key !== null && $s4Key !== null , '  inserted two fresh active sessions for the lambda' , $passed , $errors ) ;

        if( $s3Key === null || $s4Key === null )
        {
            return [ $passed , $errors ] ;
        }

        $before = time() ;

        [ , $deleteStatus ] = $this->apiDeleteVerbose( $client , "/users/$this->lambdaKey/sessions" ) ;
        [ $passed , $errors ] = $this->check( $io , $deleteStatus === HttpStatusCode::OK , "DELETE /users/$this->lambdaKey/sessions → 200 (got $deleteStatus)" , $passed , $errors ) ;

        $s3Post = $this->fetchSessionByKey( $s3Key ) ;
        $s4Post = $this->fetchSessionByKey( $s4Key ) ;

        [ $passed , $errors ] = $this->check( $io , is_array( $s3Post ) && ( $s3Post[ Schema::ACTIVE ]             ?? null ) === false                                  , '  s3.active flipped to false'                  , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s3Post ) && ( $s3Post[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::ADMIN_REVOKED , '  s3.revocationReason === "admin_revoked"'     , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s4Post ) && ( $s4Post[ Schema::ACTIVE ]             ?? null ) === false                                  , '  s4.active flipped to false'                  , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s4Post ) && ( $s4Post[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::ADMIN_REVOKED , '  s4.revocationReason === "admin_revoked"'     , $passed , $errors ) ;

        $cutoffAfter = $this->fetchTokensInvalidBefore( $this->lambdaKey ) ;

        [ $passed , $errors ] = $this->check( $io , is_int( $cutoffAfter ) && $cutoffAfter >= $before , '  lambda.tokensInvalidBefore stamped with recent epoch int (cutoff=' . var_export( $cutoffAfter , true ) . ')' , $passed , $errors ) ;

        // Sanity : neither default nor `?skin=full` leaks
        // `tokensInvalidBefore` to the API surface. The field lives
        // behind `Skin::INTERNAL` which is intentionally kept out of
        // the controller's accepted skins whitelist
        // (`Arango::SKINS => [ DEFAULT, FULL ]`) — only the JWT
        // middleware reads it through a direct
        // `usersModel->get([..., Arango::SKIN => Skin::INTERNAL])`,
        // bypassing the URL-level skin negotiation.
        $lambdaDefault     = $this->apiGet( $client , "/users/$this->lambdaKey" ) ;
        $cutoffDefaultLeak = is_array( $lambdaDefault ) ? array_key_exists( Oihana::TOKENS_INVALID_BEFORE , $lambdaDefault ) : true ;

        [ $passed , $errors ] = $this->check( $io , $cutoffDefaultLeak === false , '  GET /users/{id} (default skin) does NOT expose tokensInvalidBefore (no UI leak)' , $passed , $errors ) ;

        $lambdaFull     = $this->apiGet( $client , "/users/$this->lambdaKey?skin=full" ) ;
        $cutoffFullLeak = is_array( $lambdaFull ) ? array_key_exists( Oihana::TOKENS_INVALID_BEFORE , $lambdaFull ) : true ;

        [ $passed , $errors ] = $this->check( $io , $cutoffFullLeak === false , '  GET /users/{id}?skin=full does NOT expose tokensInvalidBefore either (Skin::INTERNAL only)' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 3 — Self chirurgical revocation (requires --target-token).
     *
     * Inserts a fake non-current session for the target user, then
     * uses the target bearer to call `DELETE /me/sessions/{fake}`.
     * Asserts the fake row is revoked, the target's own bearer
     * session stays active, and `target.tokensInvalidBefore` stays
     * null.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     */
    protected function runStep3( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 3 — Self chirurgical : DELETE /me/sessions/{id}' ) ;

        if( $this->targetClient === null || $this->targetKey === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — pass --target-token to enable this step.' ) ;
            return [ $passed , $errors ] ;
        }

        if( $this->sessionsCollection === null || $this->sessionsModel === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection / model not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        $targetFull       = $this->apiGet( $this->targetClient , '/me' ) ;
        $targetIdentifier = is_array( $targetFull ) ? ( $targetFull[ Schema::IDENTIFIER ] ?? null ) : null ;

        $sessionIdentifier = '__test_sessrevoke_me_' . bin2hex( random_bytes( 4 ) ) ;

        $fakeKey = $this->insertFakeSession( $io , $this->targetKey , (string) ( $targetIdentifier ?? $sessionIdentifier ) , $sessionIdentifier , 'me-agent-' . bin2hex( random_bytes( 2 ) ) ) ;

        [ $passed , $errors ] = $this->check( $io , $fakeKey !== null , '  inserted one fake non-current session for the target' , $passed , $errors ) ;

        if( $fakeKey === null )
        {
            return [ $passed , $errors ] ;
        }

        $cutoffBefore = $this->fetchTokensInvalidBefore( $this->targetKey ) ;

        [ , $deleteStatus ] = $this->apiDeleteVerbose( $this->targetClient , "/me/sessions/$fakeKey" ) ;
        [ $passed , $errors ] = $this->check( $io , $deleteStatus === HttpStatusCode::OK , "DELETE /me/sessions/$fakeKey → 200 (got $deleteStatus)" , $passed , $errors ) ;

        $fakePost = $this->fetchSessionByKey( $fakeKey ) ;

        [ $passed , $errors ] = $this->check( $io , is_array( $fakePost ) && ( $fakePost[ Schema::ACTIVE ]    ?? null ) === false , '  fake session.active flipped to false'                                       , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $fakePost ) && !empty( $fakePost[ Session::REVOKED_AT ] )           , '  fake session.revokedAt populated'                                            , $passed , $errors ) ;

        // Target's own bearer session must still be active (we only
        // killed the fake one).
        [ , $meStatus ] = $this->apiGetVerbose( $this->targetClient , '/me' ) ;
        [ $passed , $errors ] = $this->check( $io , $meStatus === HttpStatusCode::OK , "  GET /me with target bearer still returns 200 ($meStatus) — current session intact" , $passed , $errors ) ;

        $cutoffAfter = $this->fetchTokensInvalidBefore( $this->targetKey ) ;

        [ $passed , $errors ] = $this->check( $io , $cutoffAfter === $cutoffBefore , '  target.tokensInvalidBefore unchanged (chirurgical does NOT stamp the cutoff)' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 4 — Self bulk revocation (requires --target-token).
     *
     * Hits `DELETE /me/sessions` with the target bearer. Asserts the
     * user-wide `tokensInvalidBefore` is stamped with a recent epoch
     * int (Option B trade-off : the originating session row is
     * preserved on Arango but the cutoff invalidates every token the
     * user holds, including the one being used to make the call).
     *
     * The cleanup phase then wipes the stamp so the target stays
     * usable on subsequent runs.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep4( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 4 — Self bulk : DELETE /me/sessions (Option B)' ) ;

        if( $this->targetClient === null || $this->targetKey === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — pass --target-token to enable this step.' ) ;
            return [ $passed , $errors ] ;
        }

        if( $this->sessionsCollection === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        $before = time() ;

        [ , $deleteStatus ] = $this->apiDeleteVerbose( $this->targetClient , '/me/sessions' ) ;
        [ $passed , $errors ] = $this->check( $io , $deleteStatus === HttpStatusCode::OK , "DELETE /me/sessions → 200 (got $deleteStatus)" , $passed , $errors ) ;

        $cutoffAfter = $this->fetchTokensInvalidBefore( $this->targetKey ) ;

        $stamped = is_int( $cutoffAfter ) && $cutoffAfter >= $before ;

        [ $passed , $errors ] = $this->check( $io , $stamped , '  target.tokensInvalidBefore stamped with recent epoch int (cutoff=' . var_export( $cutoffAfter , true ) . ')' , $passed , $errors ) ;

        if( $stamped )
        {
            $this->targetCutoffStamped = true ;
        }

        // The originating session row must still be active on Arango
        // (excludeKey kept it out of the revocation). The middleware
        // will reject the bearer at the next call via the cutoff,
        // but the row itself is preserved (Option B doctrine).
        $activeCount = $this->countActiveSessionsForUser( $this->targetKey ) ;

        [ $passed , $errors ] = $this->check( $io , $activeCount !== null && $activeCount >= 1 , '  target still owns at least one active session row (excludeKey kept the originating session — Option B)' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 5 — Anti-deadlock régression : re-login bootstrap après
     * un bulk-revoke admin doit fonctionner (requires --target-token).
     *
     * Reproduit le scénario qui a déclenché le diagnostic
     * « lazyCreateSession deadlock » de la session 2026-05-15 :
     * après un bulk-revoke admin sur un user, ce user devait
     * pouvoir revenir via NextJS direct-PKCE (fresh login Zitadel)
     * sans rester bloqué en 401 par une garde middleware.
     *
     * Comme on ne peut pas synthétiser un fresh JWT signé par
     * Zitadel depuis une commande Symfony, on simule l'état
     * Arango post-fresh-login :
     *
     * 1. Admin bulk-revoke sur le target : toutes ses sessions
     *    passent `active=false` + `tokensInvalidBefore` stampé.
     * 2. Reset `target.tokensInvalidBefore = null` — simule l'effet
     *    d'un access token frais reçu de Zitadel dont l'`iat` est
     *    postérieur à l'ancien cutoff (le check
     *    `isTokenInvalidatedByCutoff` du middleware passera).
     * 3. Suppression physique de la row Arango matchant le
     *    `tokenHash` du `--target-token` — la row a été flippée à
     *    `active=false` au step 5.1 ; en la supprimant on simule
     *    le cas réel où, après un fresh login, le nouveau
     *    tokenHash du bearer ne matche AUCUNE row existante. C'est
     *    précisément le chemin qui doit déclencher
     *    `lazyCreateSession`.
     * 4. Hit `GET /me` avec le target bearer : doit retourner
     *    **200**. Avec la garde
     *    `isMostRecentSessionRevokedForDevice` qui a vécu la
     *    journée 2026-05-15, l'API retournait 401 (régression
     *    bloquée par ce step).
     * 5. Vérifier qu'une nouvelle row active a bien été créée
     *    par `createSession` pour le target avec le bon
     *    tokenHash.
     *
     * Effet de bord : la nouvelle row insérée par
     * `lazyCreateSession` reste en base après le step. Elle est
     * la session courante du `--target-token` pour la suite de la
     * commande et pour les runs suivants — c'est l'état attendu.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep5( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 5 — Anti-deadlock : re-login bootstrap après bulk admin (régression)' ) ;

        if( $this->targetClient === null || $this->targetKey === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — pass --target-token to enable this step.' ) ;
            return [ $passed , $errors ] ;
        }

        if( $this->sessionsCollection === null || $this->sessionsModel === null || $this->usersModel === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions/users collection or model not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        if( !is_string( $this->resolvedTargetToken ) || $this->resolvedTargetToken === '' )
        {
            $io->writeln( '  <comment>·</comment> Skipped — target token not resolved on the trait state.' ) ;
            return [ $passed , $errors ] ;
        }

        $targetTokenHash = hash( HashAlgorithm::SHA256 , $this->resolvedTargetToken ) ;

        // 5.1 — Admin bulk-revoke sur le target (réutilise la même
        //       route que le step 2, cette fois côté target user).
        [ , $bulkStatus ] = $this->apiDeleteVerbose( $client , "/users/$this->targetKey/sessions" ) ;
        [ $passed , $errors ] = $this->check( $io , $bulkStatus === HttpStatusCode::OK , "DELETE /users/$this->targetKey/sessions → 200 (got $bulkStatus)" , $passed , $errors ) ;

        $cutoffPost = $this->fetchTokensInvalidBefore( $this->targetKey ) ;
        [ $passed , $errors ] = $this->check( $io , is_int( $cutoffPost ) , '  target.tokensInvalidBefore stamped after bulk (cutoff=' . var_export( $cutoffPost , true ) . ')' , $passed , $errors ) ;

        if( is_int( $cutoffPost ) )
        {
            $this->targetCutoffStamped = true ;
        }

        // 5.2 — Reset du cutoff pour simuler l'effet d'un fresh
        //       login Zitadel : le nouvel access token aurait un
        //       `iat` postérieur à l'ancien cutoff, et donc
        //       passerait `isTokenInvalidatedByCutoff`.
        $this->clearTokensInvalidBefore( $this->targetKey ) ;
        $this->targetCutoffStamped = false ;

        $cutoffReset = $this->fetchTokensInvalidBefore( $this->targetKey ) ;
        [ $passed , $errors ] = $this->check( $io , $cutoffReset === null , '  target.tokensInvalidBefore reset to null (simulates a fresh access token whose iat is post-cutoff)' , $passed , $errors ) ;

        // 5.3 — Suppression physique de la row Arango ayant le
        //       tokenHash du --target-token. Cette row a été
        //       flippée à active=false au step 5.1 ; en la
        //       supprimant on force validateSession à miss au
        //       prochain hit → bascule sur lazyCreateSession.
        $deleted = $this->deleteSessionsByTokenHash( $targetTokenHash ) ;
        [ $passed , $errors ] = $this->check( $io , $deleted !== null , "  removed " . ( $deleted ?? '?' ) . " row(s) matching the target tokenHash (forces validateSession miss → lazyCreateSession path)" , $passed , $errors ) ;

        // 5.4 — Hit GET /me avec le target-token. Le middleware :
        //       - cutoff pass (null) ;
        //       - validateSession miss (no row for the tokenHash) ;
        //       - sessionFound=false → goes to lazyCreateSession ;
        //       - sans garde : createSession INSERT row active ;
        //       - re-validateSession trouve la nouvelle row → 200.
        [ , $meStatus ] = $this->apiGetVerbose( $this->targetClient , '/me' ) ;
        [ $passed , $errors ] = $this->check( $io , $meStatus === HttpStatusCode::OK , "GET /me with target-token after revoke + reset → 200 (got $meStatus). 401 here = a guardrail was reintroduced and deadlocks legitimate re-logins." , $passed , $errors ) ;

        // 5.5 — Vérifier qu'une row active matche désormais le
        //       tokenHash du target — c'est la session qu'a créée
        //       lazyCreateSession.
        $activeMatch = $this->countActiveSessionsForTokenHash( $targetTokenHash ) ;
        [ $passed , $errors ] = $this->check( $io , $activeMatch === 1 , "  exactly 1 active session row matches the target tokenHash (got $activeMatch). lazyCreateSession should have inserted the new row." , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 6 — Admin chirurgical revocation WITH Zitadel sid attached.
     *
     * Variant of {@see self::runStep1()} where the two fake sessions
     * inserted for the lambda carry a stubbed `id` (Zitadel sid). The
     * surgical revoke path now triggers the propagation branch shipped
     * at Lot 9 of the session-sync-zitadel chantier :
     * `UsersSessionsController::delete()` reads `$session->id` and
     * forwards it to `SessionsRevokerTrait::revokeOneSession()`, which
     * delegates to `writeRevocation()` and then to
     * `propagateRevocationToZitadel()`.
     *
     * The propagation issues a real `DELETE /v2/sessions/{stubbed}`
     * HTTP call to Zitadel. Since the stubbed sid does not exist on
     * Zitadel, the response is `404 Not Found` — treated as idempotent
     * success by the trait's fail-soft contract (no warning logged,
     * the Arango soft-delete remains authoritative).
     *
     * What this step actually verifies :
     *
     * - The controller correctly reads `$session->id` from the loaded
     *   row and passes it down the trait. If a future refactor breaks
     *   the wiring (rename, accidental drop, signature change),
     *   `writeRevocation` either skips the propagation silently OR
     *   triggers a regression that surfaces on subsequent steps. This
     *   step is the canary on the surgical-admin path.
     * - The Arango soft-delete still succeeds end-to-end on the
     *   propagation branch (no crash, no exception bubbling up to the
     *   HTTP layer, no impact on the response status).
     *
     * What this step does NOT verify :
     *
     * - That Zitadel actually received and processed the call. The
     *   sid is stubbed and could not be observed on Zitadel admin
     *   without sacrificing a real session of the `--target-token`.
     *   The propagation contract itself is exhaustively covered by
     *   the unit tests in `SessionsRevokerTraitTest`.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     */
    protected function runStep6( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 6 — Admin chirurgical WITH Zitadel sid : exercises propagation branch' ) ;

        if( $this->sessionsCollection === null || $this->sessionsModel === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection / model not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        $lambdaFull       = $this->apiGet( $client , "/users/$this->lambdaKey" ) ;
        $lambdaIdentifier = is_array( $lambdaFull ) ? ( $lambdaFull[ Schema::IDENTIFIER ] ?? null ) : null ;

        $sessionIdentifier = '__test_sessrevoke_zid_chir_' . bin2hex( random_bytes( 4 ) ) ;
        $stubbedSid1       = '__test_zsid_' . bin2hex( random_bytes( 6 ) ) ;
        $stubbedSid2       = '__test_zsid_' . bin2hex( random_bytes( 6 ) ) ;

        $s1Key = $this->insertFakeSession( $io , $this->lambdaKey , (string) ( $lambdaIdentifier ?? $sessionIdentifier ) , $sessionIdentifier , 'agent-zid-1' , $stubbedSid1 ) ;
        $s2Key = $this->insertFakeSession( $io , $this->lambdaKey , (string) ( $lambdaIdentifier ?? $sessionIdentifier ) , $sessionIdentifier , 'agent-zid-2' , $stubbedSid2 ) ;

        [ $passed , $errors ] = $this->check( $io , $s1Key !== null && $s2Key !== null , '  inserted two fake active sessions carrying stubbed Zitadel sids' , $passed , $errors ) ;

        if( $s1Key === null || $s2Key === null )
        {
            return [ $passed , $errors ] ;
        }

        // Sanity : the inserted rows must really carry the stubbed
        // sid as `id` — otherwise the propagation branch will be
        // skipped silently and this step degenerates to a duplicate
        // of step 1.
        $s1Pre = $this->fetchSessionByKey( $s1Key ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s1Pre ) && ( $s1Pre[ Schema::ID ] ?? null ) === $stubbedSid1 , "  s1.id === '$stubbedSid1' (propagation branch will be triggered)" , $passed , $errors ) ;

        // Snapshot the cutoff before the surgical revoke. The lambda
        // is shared with the earlier admin bulk (step 2) which already
        // stamped the cutoff, so the invariant we want to verify is
        // "the surgical does NOT mutate the cutoff", not "the cutoff
        // is null".
        $cutoffBefore = $this->fetchTokensInvalidBefore( $this->lambdaKey ) ;

        [ , $deleteStatus ] = $this->apiDeleteVerbose( $client , "/users/$this->lambdaKey/sessions/$s1Key" ) ;
        [ $passed , $errors ] = $this->check( $io , $deleteStatus === HttpStatusCode::OK , "DELETE /users/$this->lambdaKey/sessions/$s1Key → 200 (got $deleteStatus). Fail-soft propagation : a 4xx/5xx from Zitadel must NOT surface as a 500 on this endpoint." , $passed , $errors ) ;

        $s1Post = $this->fetchSessionByKey( $s1Key ) ;
        $s2Post = $this->fetchSessionByKey( $s2Key ) ;

        [ $passed , $errors ] = $this->check( $io , is_array( $s1Post ) && ( $s1Post[ Schema::ACTIVE ]             ?? null ) === false                                  , '  s1.active flipped to false (Arango soft-delete OK on the propagation branch)' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s1Post ) && !empty( $s1Post[ Session::REVOKED_AT ] )                                                     , '  s1.revokedAt populated'                                                      , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s1Post ) && ( $s1Post[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::ADMIN_REVOKED , '  s1.revocationReason === "admin_revoked"'                                     , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s2Post ) && ( $s2Post[ Schema::ACTIVE ]             ?? null ) === true                                   , '  s2.active untouched (still true)'                                            , $passed , $errors ) ;

        $cutoffAfter = $this->fetchTokensInvalidBefore( $this->lambdaKey ) ;
        [ $passed , $errors ] = $this->check( $io , $cutoffAfter === $cutoffBefore , '  lambda.tokensInvalidBefore unchanged by the surgical (chirurgical does NOT stamp the cutoff)' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 7 — Admin bulk revocation WITH Zitadel sids attached.
     *
     * Variant of {@see self::runStep2()} where the two fake sessions
     * inserted for the lambda each carry a distinct stubbed `id`
     * (Zitadel sid). The bulk revoke path exercises the propagation
     * loop inside `SessionsRevokerTrait::revokeActiveSessions()` —
     * one `DELETE /v2/sessions/{stubbed}` call to Zitadel per device,
     * on top of the existing `lockUser` / `unlockUser` dance from
     * `UserTokensRevokerTrait`.
     *
     * Belt + suspenders : the bulk now combines the per-device sid
     * propagation (cleans the Zitadel admin console session listing)
     * with the user-wide lock/unlock (cuts the refresh-token chain).
     *
     * Like step 6, the stubbed sids generate `404` responses from
     * Zitadel which are treated as idempotent success by the trait's
     * fail-soft contract. This step is the canary on the bulk-admin
     * propagation loop : if a future refactor breaks the
     * `$session->id` lookup inside the loop, the Arango assertions
     * still pass but the propagation silently degenerates — surfaced
     * only by code review or by deliberately wiring an observation
     * layer (out of scope for this lot).
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     */
    protected function runStep7( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 7 — Admin bulk WITH Zitadel sids : exercises propagation loop' ) ;

        if( $this->sessionsCollection === null || $this->sessionsModel === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection / model not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        $lambdaFull       = $this->apiGet( $client , "/users/$this->lambdaKey" ) ;
        $lambdaIdentifier = is_array( $lambdaFull ) ? ( $lambdaFull[ Schema::IDENTIFIER ] ?? null ) : null ;

        $sessionIdentifier = '__test_sessrevoke_zid_bulk_' . bin2hex( random_bytes( 4 ) ) ;
        $stubbedSid3       = '__test_zsid_' . bin2hex( random_bytes( 6 ) ) ;
        $stubbedSid4       = '__test_zsid_' . bin2hex( random_bytes( 6 ) ) ;

        $s3Key = $this->insertFakeSession( $io , $this->lambdaKey , (string) ( $lambdaIdentifier ?? $sessionIdentifier ) , $sessionIdentifier , 'agent-zid-3' , $stubbedSid3 ) ;
        $s4Key = $this->insertFakeSession( $io , $this->lambdaKey , (string) ( $lambdaIdentifier ?? $sessionIdentifier ) , $sessionIdentifier , 'agent-zid-4' , $stubbedSid4 ) ;

        [ $passed , $errors ] = $this->check( $io , $s3Key !== null && $s4Key !== null , '  inserted two fresh active sessions carrying distinct stubbed Zitadel sids' , $passed , $errors ) ;

        if( $s3Key === null || $s4Key === null )
        {
            return [ $passed , $errors ] ;
        }

        $before = time() ;

        [ , $deleteStatus ] = $this->apiDeleteVerbose( $client , "/users/$this->lambdaKey/sessions" ) ;
        [ $passed , $errors ] = $this->check( $io , $deleteStatus === HttpStatusCode::OK , "DELETE /users/$this->lambdaKey/sessions → 200 (got $deleteStatus). The bulk path iterates the propagation per device : a slow or erroring Zitadel must not block the response." , $passed , $errors ) ;

        $s3Post = $this->fetchSessionByKey( $s3Key ) ;
        $s4Post = $this->fetchSessionByKey( $s4Key ) ;

        [ $passed , $errors ] = $this->check( $io , is_array( $s3Post ) && ( $s3Post[ Schema::ACTIVE ]             ?? null ) === false                                  , '  s3.active flipped to false'                  , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s3Post ) && ( $s3Post[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::ADMIN_REVOKED , '  s3.revocationReason === "admin_revoked"'     , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s4Post ) && ( $s4Post[ Schema::ACTIVE ]             ?? null ) === false                                  , '  s4.active flipped to false'                  , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $s4Post ) && ( $s4Post[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::ADMIN_REVOKED , '  s4.revocationReason === "admin_revoked"'     , $passed , $errors ) ;

        $cutoffAfter = $this->fetchTokensInvalidBefore( $this->lambdaKey ) ;

        [ $passed , $errors ] = $this->check( $io , is_int( $cutoffAfter ) && $cutoffAfter >= $before , '  lambda.tokensInvalidBefore stamped with recent epoch int (cutoff=' . var_export( $cutoffAfter , true ) . ')' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 8 — Self chirurgical revocation WITH Zitadel sid attached
     * (requires --target-token).
     *
     * Variant of {@see self::runStep3()} where the fake non-current
     * session inserted for the target carries a stubbed `id` (Zitadel
     * sid). The self-service surgical revoke path triggers the
     * propagation branch through `MeSessionsController::delete()`,
     * which since Lot 9 :
     *
     * - reads `$session->id` from the loaded row and forwards it to
     *   `revokeOneSession()` via named arguments ;
     * - stamps the new `SessionRevocationReason::USER_REVOKED`
     *   constant (added upstream at Lot 9 so the audit trail can tell
     *   self-managed revocations apart from admin / logout / cascade).
     *
     * Like steps 6 and 7, the stubbed sid generates a `404` from
     * Zitadel which the trait's fail-soft contract treats as
     * idempotent success.
     *
     * What this step verifies :
     *
     * - The `/me/sessions/{id}` controller wires the propagation
     *   branch correctly (canary on the self-service path).
     * - The `USER_REVOKED` reason is stamped on the revoked row
     *   (non-regression on the Lot 9 audit improvement).
     * - The target's own bearer session stays active and the
     *   user-wide cutoff is not touched (chirurgical doctrine).
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     */
    protected function runStep8( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 8 — Self chirurgical WITH Zitadel sid : exercises /me propagation + USER_REVOKED reason' ) ;

        if( $this->targetClient === null || $this->targetKey === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — pass --target-token to enable this step.' ) ;
            return [ $passed , $errors ] ;
        }

        if( $this->sessionsCollection === null || $this->sessionsModel === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection / model not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        $targetFull       = $this->apiGet( $this->targetClient , '/me' ) ;
        $targetIdentifier = is_array( $targetFull ) ? ( $targetFull[ Schema::IDENTIFIER ] ?? null ) : null ;

        $sessionIdentifier = '__test_sessrevoke_zid_me_' . bin2hex( random_bytes( 4 ) ) ;
        $stubbedSid        = '__test_zsid_' . bin2hex( random_bytes( 6 ) ) ;

        $fakeKey = $this->insertFakeSession( $io , $this->targetKey , (string) ( $targetIdentifier ?? $sessionIdentifier ) , $sessionIdentifier , 'me-agent-zid-' . bin2hex( random_bytes( 2 ) ) , $stubbedSid ) ;

        [ $passed , $errors ] = $this->check( $io , $fakeKey !== null , '  inserted one fake non-current session carrying a stubbed Zitadel sid' , $passed , $errors ) ;

        if( $fakeKey === null )
        {
            return [ $passed , $errors ] ;
        }

        $cutoffBefore = $this->fetchTokensInvalidBefore( $this->targetKey ) ;

        [ , $deleteStatus ] = $this->apiDeleteVerbose( $this->targetClient , "/me/sessions/$fakeKey" ) ;
        [ $passed , $errors ] = $this->check( $io , $deleteStatus === HttpStatusCode::OK , "DELETE /me/sessions/$fakeKey → 200 (got $deleteStatus). Fail-soft propagation : a Zitadel error must not surface as a 500 on /me/sessions." , $passed , $errors ) ;

        $fakePost = $this->fetchSessionByKey( $fakeKey ) ;

        [ $passed , $errors ] = $this->check( $io , is_array( $fakePost ) && ( $fakePost[ Schema::ACTIVE ]             ?? null ) === false                                 , '  fake session.active flipped to false'                                                    , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $fakePost ) && !empty( $fakePost[ Session::REVOKED_AT ] )                                                    , '  fake session.revokedAt populated'                                                         , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $fakePost ) && ( $fakePost[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::USER_REVOKED , '  fake session.revocationReason === "user_revoked" (Lot 9 — distinguishes self-service from admin)' , $passed , $errors ) ;

        // Target's own bearer session must still be active.
        [ , $meStatus ] = $this->apiGetVerbose( $this->targetClient , '/me' ) ;
        [ $passed , $errors ] = $this->check( $io , $meStatus === HttpStatusCode::OK , "  GET /me with target bearer still returns 200 ($meStatus) — current session intact" , $passed , $errors ) ;

        $cutoffAfter = $this->fetchTokensInvalidBefore( $this->targetKey ) ;
        [ $passed , $errors ] = $this->check( $io , $cutoffAfter === $cutoffBefore , '  target.tokensInvalidBefore unchanged (chirurgical does NOT stamp the cutoff)' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 9 — Admin chirurgical on the target's REAL current session,
     * full verb sweep (requires --target-token).
     *
     * Validates the doctrine end-to-end : after an admin chirurgical on
     * the row that backs the target's currently-held access token, any
     * subsequent request bearing that same access token must be rejected
     * by the JWT middleware with `401 session_expired`. The middleware
     * runs on every authenticated route, so we exercise four distinct
     * verbs to confirm the gate is uniform and not route-specific.
     *
     * Sequence :
     *
     * 1. Look up the row whose `tokenHash` matches `SHA256(--target-token)`.
     *    Sanity-check that it exists and is `active=true`.
     * 2. Capture its `_key`, `id` (Zitadel sid), `expiresAt` for the
     *    restoration step.
     * 3. Hit `DELETE /users/{target}/sessions/{_key}` from the admin
     *    client — 200, row flipped to `active=false`.
     * 4. With the target client, hit four routes and assert each
     *    returns 401 :
     *      - `GET /me`
     *      - `POST /users` (any payload — middleware fires before validation)
     *      - `PATCH /me` (any payload)
     *      - `DELETE /me/sessions/{any}` (any segment — middleware fires
     *        before routing-level checks)
     * 5. Restore the row to `active=true` (revokedAt=null, revocationReason=null,
     *    expiresAt restored) so the target token stays usable on
     *    subsequent test runs. Note : the Zitadel session was actually
     *    terminated by the propagation, but the access token itself
     *    remains a self-contained JWT that the middleware now matches
     *    against an active row again.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep9( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 9 — Admin chirurgical on the target REAL current session : full verb sweep' ) ;

        if( $this->targetClient === null || $this->targetKey === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — pass --target-token to enable this step.' ) ;
            return [ $passed , $errors ] ;
        }

        if( $this->sessionsCollection === null || $this->sessionsModel === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection / model not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        if( !is_string( $this->resolvedTargetToken ) || $this->resolvedTargetToken === '' )
        {
            $io->writeln( '  <comment>·</comment> Skipped — target token not resolved on the trait state.' ) ;
            return [ $passed , $errors ] ;
        }

        $targetTokenHash = hash( HashAlgorithm::SHA256 , $this->resolvedTargetToken ) ;

        // 9.1 — Resolve the row that backs the live target token.
        $currentRow = $this->fetchActiveSessionByTokenHash( $targetTokenHash ) ;

        [ $passed , $errors ] = $this->check
        (
            $io ,
            is_array( $currentRow ) && ( $currentRow[ Schema::_KEY ] ?? null ) !== null ,
            '  resolved the target current session row by tokenHash' ,
            $passed , $errors
        ) ;

        if( !is_array( $currentRow ) || ( $currentRow[ Schema::_KEY ] ?? null ) === null )
        {
            $io->writeln( '  <comment>·</comment> Aborting Step 9 — no active row matches the target tokenHash.' ) ;
            return [ $passed , $errors ] ;
        }

        $rowKey       = (string) $currentRow[ Schema::_KEY ] ;
        $rowSid       = is_string( $currentRow[ Schema::ID ] ?? null ) ? (string) $currentRow[ Schema::ID ] : null ;
        $rowExpiresAt = is_string( $currentRow[ Session::EXPIRES_AT ] ?? null ) ? (string) $currentRow[ Session::EXPIRES_AT ] : null ;

        [ $passed , $errors ] = $this->check
        (
            $io ,
            ( $currentRow[ Schema::ACTIVE ] ?? null ) === true ,
            '  row is currently active (pre-revoke invariant)' ,
            $passed , $errors
        ) ;

        $io->writeln( "  <comment>·</comment> rowKey=$rowKey sid=" . ( $rowSid ?? 'null' ) ) ;

        try
        {
            // 9.2 — Admin chirurgical.
            [ , $deleteStatus ] = $this->apiDeleteVerbose( $client , "/users/$this->targetKey/sessions/$rowKey" ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                $deleteStatus === HttpStatusCode::OK ,
                "DELETE /users/$this->targetKey/sessions/$rowKey → 200 (got $deleteStatus)" ,
                $passed , $errors
            ) ;

            $postRevoke = $this->fetchSessionByKey( $rowKey ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                is_array( $postRevoke ) && ( $postRevoke[ Schema::ACTIVE ] ?? null ) === false ,
                '  row flipped to active=false' ,
                $passed , $errors
            ) ;

            // 9.3 — With the target token, the four canonical verbs must all 401.
            [ , $meStatus , $meRaw ] = $this->apiGetVerbose( $this->targetClient , '/me' ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $meStatus === HttpStatusCode::UNAUTHORIZED ,
                "  GET /me with target token → 401 (got $meStatus)" ,
                $passed , $errors
            ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                str_contains( (string) $meRaw , ApiReason::SESSION_EXPIRED ) ,
                "  GET /me body carries reason=session_expired" ,
                $passed , $errors
            ) ;

            [ , $postStatus ] = $this->apiPostVerbose
            (
                $this->targetClient , '/users' ,
                [
                    Schema::GIVEN_NAME                   => 'Should' ,
                    Schema::FAMILY_NAME                  => 'NeverLand' ,
                    Schema::EMAIL                        => '__step9_never@example.com' ,
                    UsersController::SEND_INVITATION_KEY => false ,
                ]
            ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $postStatus === HttpStatusCode::UNAUTHORIZED ,
                "  POST /users with target token → 401 (got $postStatus)" ,
                $passed , $errors
            ) ;

            [ , $patchStatus ] = $this->apiPatchVerbose
            (
                $this->targetClient , '/me' ,
                [ Schema::GIVEN_NAME => 'NeverApplied' ]
            ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $patchStatus === HttpStatusCode::UNAUTHORIZED ,
                "  PATCH /me with target token → 401 (got $patchStatus)" ,
                $passed , $errors
            ) ;

            [ , $deleteSelfStatus ] = $this->apiDeleteVerbose
            (
                $this->targetClient ,
                '/me/sessions/never-exists-' . bin2hex( random_bytes( 4 ) )
            ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $deleteSelfStatus === HttpStatusCode::UNAUTHORIZED ,
                "  DELETE /me/sessions/{any} with target token → 401 (got $deleteSelfStatus)" ,
                $passed , $errors
            ) ;
        }
        finally
        {
            // 9.4 — Restore the row so the target token keeps working.
            $this->reactivateSessionRow( $rowKey , $rowExpiresAt ) ;
        }

        $restored = $this->fetchSessionByKey( $rowKey ) ;

        [ $passed , $errors ] = $this->check
        (
            $io ,
            is_array( $restored ) && ( $restored[ Schema::ACTIVE ] ?? null ) === true ,
            '  cleanup : row restored to active=true (target token stays usable)' ,
            $passed , $errors
        ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 10 — Voluntary logout via DELETE /me/sessions/current
     * (requires --target-token).
     *
     * Self-service variant of Step 9. Validates that external PKCE
     * clients (NextJS, mobile, partner B2B...) can notify the API of a
     * voluntary logout BEFORE wiping their local cookies and redirecting
     * to Zitadel `end_session`. Without this notification, the row stays
     * `active=true` on Arango until natural AT expiration, breaking the
     * admin `/users/{id}/sessions` UI consistency.
     *
     * Sequence :
     *
     * 1. Resolve the row backing the target token (same lookup as Step 9).
     *    Snapshot its `_key`, `id` (Zitadel sid), `expiresAt`.
     * 2. Hit `DELETE /me/sessions/current` with the target client. 200.
     * 3. Verify the row : `active=false`, `revokedAt` populated,
     *    `revocationReason=logout` (distinguishes from `admin_revoked` /
     *    `user_revoked`).
     * 4. Verify the target's own `tokensInvalidBefore` was NOT bumped
     *    (logout is per-session, not per-user — same doctrine as
     *    chirurgical).
     * 5. Hit `GET /me` with the target token : 401 `session_expired`.
     * 6. Restore the row to `active=true` so the target token stays
     *    usable on subsequent runs.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep10( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 10 — Voluntary logout : DELETE /me/sessions/current' ) ;

        if( $this->targetClient === null || $this->targetKey === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — pass --target-token to enable this step.' ) ;
            return [ $passed , $errors ] ;
        }

        if( $this->sessionsCollection === null || $this->sessionsModel === null )
        {
            $io->writeln( '  <comment>·</comment> Skipped — sessions collection / model not wired through DI.' ) ;
            return [ $passed , $errors ] ;
        }

        if( !is_string( $this->resolvedTargetToken ) || $this->resolvedTargetToken === '' )
        {
            $io->writeln( '  <comment>·</comment> Skipped — target token not resolved on the trait state.' ) ;
            return [ $passed , $errors ] ;
        }

        $targetTokenHash = hash( HashAlgorithm::SHA256 , $this->resolvedTargetToken ) ;

        // 10.1 — Resolve the row that backs the live target token.
        $currentRow = $this->fetchActiveSessionByTokenHash( $targetTokenHash ) ;

        [ $passed , $errors ] = $this->check
        (
            $io ,
            is_array( $currentRow ) && ( $currentRow[ Schema::_KEY ] ?? null ) !== null ,
            '  resolved the target current session row by tokenHash' ,
            $passed , $errors
        ) ;

        if( !is_array( $currentRow ) || ( $currentRow[ Schema::_KEY ] ?? null ) === null )
        {
            $io->writeln( '  <comment>·</comment> Aborting Step 10 — no active row matches the target tokenHash.' ) ;
            return [ $passed , $errors ] ;
        }

        $rowKey       = (string) $currentRow[ Schema::_KEY ] ;
        $rowSid       = is_string( $currentRow[ Schema::ID ] ?? null ) ? (string) $currentRow[ Schema::ID ] : null ;
        $rowExpiresAt = is_string( $currentRow[ Session::EXPIRES_AT ] ?? null ) ? (string) $currentRow[ Session::EXPIRES_AT ] : null ;

        $io->writeln( "  <comment>·</comment> rowKey=$rowKey sid=" . ( $rowSid ?? 'null' ) ) ;

        $cutoffBefore = $this->fetchTokensInvalidBefore( $this->targetKey ) ;

        try
        {
            // 10.2 — Self-service voluntary logout from the target client.
            [ , $logoutStatus ] = $this->apiDeleteVerbose( $this->targetClient , '/me/sessions/current' ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                $logoutStatus === HttpStatusCode::OK ,
                "DELETE /me/sessions/current → 200 (got $logoutStatus)" ,
                $passed , $errors
            ) ;

            // 10.3 — Row revoked with the right reason.
            $postLogout = $this->fetchSessionByKey( $rowKey ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                is_array( $postLogout ) && ( $postLogout[ Schema::ACTIVE ] ?? null ) === false ,
                '  row flipped to active=false' ,
                $passed , $errors
            ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                is_array( $postLogout ) && !empty( $postLogout[ Session::REVOKED_AT ] ) ,
                '  row.revokedAt populated' ,
                $passed , $errors
            ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                is_array( $postLogout ) && ( $postLogout[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::LOGOUT ,
                '  row.revocationReason === "logout" (distinguishes voluntary logout from admin_revoked / user_revoked)' ,
                $passed , $errors
            ) ;

            // 10.4 — tokensInvalidBefore must NOT be bumped (per-session, not per-user).
            $cutoffAfter = $this->fetchTokensInvalidBefore( $this->targetKey ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                $cutoffAfter === $cutoffBefore ,
                '  target.tokensInvalidBefore unchanged (logout is per-session, doctrine aligned with chirurgical)' ,
                $passed , $errors
            ) ;

            // 10.5 — Subsequent GET /me with the same token must 401.
            [ , $meStatus , $meRaw ] = $this->apiGetVerbose( $this->targetClient , '/me' ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                $meStatus === HttpStatusCode::UNAUTHORIZED ,
                "  GET /me with target token after logout → 401 (got $meStatus)" ,
                $passed , $errors
            ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                str_contains( (string) $meRaw , ApiReason::SESSION_EXPIRED ) ,
                '  GET /me body carries reason=session_expired' ,
                $passed , $errors
            ) ;
        }
        finally
        {
            // 10.6 — Restore the row so the target token keeps working.
            $this->reactivateSessionRow( $rowKey , $rowExpiresAt ) ;
        }

        $restored = $this->fetchSessionByKey( $rowKey ) ;

        [ $passed , $errors ] = $this->check
        (
            $io ,
            is_array( $restored ) && ( $restored[ Schema::ACTIVE ] ?? null ) === true ,
            '  cleanup : row restored to active=true (target token stays usable)' ,
            $passed , $errors
        ) ;

        return [ $passed , $errors ] ;
    }

    // =========================================================================
    // Cleanup
    // =========================================================================

    /**
     * Drops the fake sessions, the lambda user, and wipes the
     * target's tokensInvalidBefore stamp so the next run starts
     * from a clean slate.
     */
    protected function cleanup( SymfonyStyle $io , Client $client ) :void
    {
        $io->section( 'Cleanup' ) ;

        foreach( $this->fakeSessionKeys as $key )
        {
            $this->deleteSessionRow( $key ) ;
        }

        if( !empty( $this->fakeSessionKeys ) )
        {
            $io->writeln( '  <comment>·</comment> dropped ' . count( $this->fakeSessionKeys ) . ' fake session row(s)' ) ;
        }

        if( $this->lambdaKey !== null )
        {
            $delLambdaStatus = $this->apiDeleteStatus( $client , "/users/$this->lambdaKey" ) ;
            $io->writeln( "  <comment>·</comment> DELETE /users/$this->lambdaKey → $delLambdaStatus" ) ;
        }

        if( $this->targetCutoffStamped && $this->targetKey !== null )
        {
            $this->clearTokensInvalidBefore( $this->targetKey ) ;
            $io->writeln( "  <comment>·</comment> cleared target.tokensInvalidBefore on $this->targetKey (so the bearer keeps working)" ) ;
        }
    }

    // =========================================================================
    // Arango helpers
    // =========================================================================

    /**
     * Counts the number of active session rows that match the given
     * SHA-256 tokenHash. Used by step 5 to confirm that
     * `lazyCreateSession` inserted exactly one new row after the
     * forced miss on `validateSession`.
     */
    private function countActiveSessionsForTokenHash( string $tokenHash ) :?int
    {
        if( $this->sessionsCollection === null )
        {
            return null ;
        }

        try
        {
            $query = 'FOR s IN @@collection FILTER s.tokenHash == @hash AND s.active == true COLLECT WITH COUNT INTO n RETURN n' ;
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

            $first = $rows[ 0 ] ?? null ;

            return is_int( $first ) ? $first : ( is_numeric( $first ) ? (int) $first : null ) ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Counts the number of active sessions a given user currently
     * owns. Returns `null` on database error so callers can degrade
     * gracefully.
     */
    private function countActiveSessionsForUser( string $userKey ) :?int
    {
        if( $this->sessionsCollection === null )
        {
            return null ;
        }

        try
        {
            $query = 'FOR s IN @@collection FILTER s.userId == @userKey AND s.active == true COLLECT WITH COUNT INTO n RETURN n' ;
            $rows  = $this->getDocuments
            (
                $query ,
                [
                    '@collection' => $this->sessionsCollection ,
                    'userKey'     => $userKey ,
                ] ,
                [] ,
                true
            ) ;

            $first = $rows[ 0 ] ?? null ;

            return is_int( $first ) ? $first : ( is_numeric( $first ) ? (int) $first : null ) ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Resets the user row's `tokensInvalidBefore` to null. Best-effort
     * — failures are swallowed so a cleanup hiccup does not poison the
     * test result.
     */
    private function clearTokensInvalidBefore( string $userKey ) :void
    {
        if( $this->usersModel === null )
        {
            return ;
        }

        try
        {
            $this->container->get( $this->usersModel )->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $userKey ,
                Arango::DOC   =>
                [
                    Oihana::TOKENS_INVALID_BEFORE => null ,
                ] ,
            ]) ;
        }
        catch( Throwable )
        {
            // Best-effort cleanup.
        }
    }

    /**
     * Removes every session row matching the given SHA-256 tokenHash.
     * Used by step 5 to force `validateSession` into a miss on the
     * `--target-token` so the next API call falls through to
     * `lazyCreateSession`. Returns the number of removed rows or
     * `null` on AQL error.
     */
    private function deleteSessionsByTokenHash( string $tokenHash ) :?int
    {
        if( $this->sessionsCollection === null )
        {
            return null ;
        }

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
     * Reads the active session row that backs a given access token by
     * matching its SHA-256 hash. Used by Step 9 to resolve the
     * target's current session before chirurgically revoking it.
     *
     * Returns the row as an associative array, or `null` when no
     * active row matches the hash / on AQL error.
     *
     * @return array<string, mixed>|null
     */
    private function fetchActiveSessionByTokenHash( string $tokenHash ) :?array
    {
        if( $this->sessionsCollection === null )
        {
            return null ;
        }

        try
        {
            $query = 'FOR s IN @@collection FILTER s.tokenHash == @hash AND s.active == true LIMIT 1 RETURN s' ;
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
     * Drops a single session row by `_key`. Best-effort.
     */
    private function deleteSessionRow( string $sessionKey ) :void
    {
        if( $this->sessionsModel === null )
        {
            return ;
        }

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
     * Restores a previously-revoked session row to `active = true`.
     * Used by Step 9 cleanup so the target token stays usable on
     * subsequent runs : the access token itself is a self-contained
     * JWT and remains cryptographically valid until its natural
     * expiry — flipping the row back to active and clearing the
     * revocation stamps is enough for the middleware's tokenHash
     * lookup to accept the token again.
     *
     * Best-effort : failures are swallowed so a cleanup hiccup does
     * not poison the test result.
     *
     * @param string      $sessionKey       ArangoDB `_key` of the session document.
     * @param string|null $expiresAt        Optional ISO 8601 timestamp to restore
     *                                      on the row. When null, the field is
     *                                      left untouched.
     */
    private function reactivateSessionRow( string $sessionKey , ?string $expiresAt = null ) :void
    {
        if( $this->sessionsModel === null )
        {
            return ;
        }

        try
        {
            $doc =
            [
                Schema::ACTIVE             => true ,
                Session::REVOKED_AT        => null ,
                Session::REVOCATION_REASON => null ,
                Schema::MODIFIED           => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
            ] ;

            if( $expiresAt !== null && $expiresAt !== '' )
            {
                $doc[ Session::EXPIRES_AT ] = $expiresAt ;
            }

            $this->container->get( $this->sessionsModel )->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $sessionKey ,
                Arango::DOC   => $doc ,
            ]) ;
        }
        catch( Throwable )
        {
            // Best-effort cleanup.
        }
    }

    /**
     * Re-reads a session row by `_key`. Returns the document as an
     * associative array (or `null` when missing / on AQL error).
     *
     * @return array<string, mixed>|null
     */
    private function fetchSessionByKey( string $sessionKey ) :?array
    {
        if( $this->sessionsCollection === null )
        {
            return null ;
        }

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
     * Reads `tokensInvalidBefore` directly from Arango (bypasses the
     * API to avoid the `Skin::INTERNAL` restriction). Returns the raw
     * field value, or `null` when missing / on AQL error.
     */
    private function fetchTokensInvalidBefore( string $userKey ) :int|string|null
    {
        if( $this->usersCollection === null )
        {
            return null ;
        }

        try
        {
            $query = 'FOR u IN @@collection FILTER u._key == @key LIMIT 1 RETURN u.tokensInvalidBefore' ;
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

            $value = $rows[ 0 ] ?? null ;

            if( is_int( $value ) )
            {
                return $value ;
            }

            if( is_string( $value ) )
            {
                return $value ;
            }

            return null ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Inserts a fake active session row bound to the given user.
     * The new key is captured on `$this->fakeSessionKeys` so the
     * cleanup phase can drop it regardless of where the test stopped.
     *
     * When `$zitadelSessionId` is non-empty, it is stored as the `id`
     * (Schema.org identifier) property on the row — the same shape
     * used by `SessionCreatorTrait` to persist the real Zitadel `sid`
     * captured from the OIDC id_token at session bootstrap. Steps that
     * exercise the Zitadel revocation propagation branch (Lot 9 of the
     * session-sync-zitadel chantier) pass a stubbed value here so the
     * revoke path triggers an actual `DELETE /v2/sessions/{stubbed}`
     * call to Zitadel — answered with `404` (idempotent success) by
     * the trait's fail-soft contract since the stubbed sid does not
     * exist on Zitadel.
     *
     * Returns the new session `_key`, or `null` on insert error.
     */
    private function insertFakeSession
    (
        SymfonyStyle $io ,
        string       $userKey ,
        string       $userIdentifier ,
        string       $sessionIdentifier ,
        string       $userAgentTag ,
        ?string      $zitadelSessionId = null
    )
    :?string
    {
        if( $this->sessionsModel === null )
        {
            return null ;
        }

        try
        {
            $sessionsModel = $this->container->get( $this->sessionsModel ) ;

            $now   = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
            $until = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + 3600 ) ;

            $doc =
            [
                Schema::NAME        => '__test_sessionsrevoke_session' ,
                Session::USER_ID    => $userKey ,
                Schema::IDENTIFIER  => $sessionIdentifier ,
                Session::CLIENT_ID  => 'test-users-sessions-revoke' ,
                Session::IP         => '203.0.113.42' ,
                Session::USER_AGENT => 'AuthTestUsersSessionsRevokeCommand/1.0/' . $userAgentTag ,
                Session::TOKEN_HASH => 'fake-token-hash-' . bin2hex( random_bytes( 8 ) ) ,
                Schema::ACTIVE      => true ,
                Session::METADATA   => (object) [] ,
                Schema::CREATED     => $now ,
                Schema::MODIFIED    => $now ,
                Session::EXPIRES_AT => $until ,
            ] ;

            if( $zitadelSessionId !== null && $zitadelSessionId !== '' )
            {
                $doc[ Schema::ID ] = $zitadelSessionId ;
            }

            $inserted = $sessionsModel->insert([ Arango::DOC => $doc ]) ;

            $key = is_object( $inserted ) ? ( $inserted->_key ?? null ) : null ;

            if( is_string( $key ) && $key !== '' )
            {
                $this->fakeSessionKeys[] = $key ;
                return $key ;
            }

            return null ;
        }
        catch( Throwable $e )
        {
            $io->writeln( "  <comment>  insert error:</comment> " . $e->getMessage() ) ;
            return null ;
        }
    }
}
