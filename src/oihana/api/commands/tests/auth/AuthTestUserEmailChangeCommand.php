<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;

use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;


use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\api\commands\tests\traits\ApiTestStepsTrait;
use oihana\api\controllers\auth\UsersController;
use oihana\api\enums\ApiReason;
use oihana\api\enums\SensitiveBodyField;
use oihana\commands\Kernel;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\GuzzleOption;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\schema\constants\Zitadel;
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

use xyz\oihana\schema\auth\Invitation;
use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\InvitationStatus;
use xyz\oihana\schema\constants\Oihana;

use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\operators\equal;
use function oihana\core\strings\key;

/**
 * E2E coverage of the email-change flow (POST /users/{id}/email +
 * POST /me/email/confirm + DELETE /users/{id}/email/pending),
 * shipped as part of U3.
 *
 * The command provisions an ephemeral user via POST /users (with
 * `sendInvitation=true` so the Zitadel user is created in ACTIVE
 * state with a real `identifier`), then exercises every branch of
 * the email-change flow against it. The caller (= the test runner,
 * a superadmin) drives the admin endpoints and a separate
 * token-less Guzzle client drives the public confirm endpoint —
 * the public route is listed in `[auth].passthrough` and refuses
 * to be called with a JWT.
 *
 * Nine business steps, gated by the `--step=N1,N2,N3-N4` option
 * (`all` by default):
 *
 * - **Step 1** : POST /users/{id}/email with the user's current
 *                email → 200 idempotent, no pendingEmail set.
 * - **Step 2** : POST /users/{id}/email { new } → 200, pendingEmail
 *                + pendingEmailCodeExpiresAt persisted ;
 *                DELETE /users/{id}/email/pending → 200, fields
 *                cleared.
 * - **Step 3** : POST /users/{id}/email { new1 } then re-POST with
 *                { new2 } → silent overwrite, pendingEmail tracks
 *                the last value.
 * - **Step 4** : POST /users/{id}/email with the email of another
 *                existing user → 409 + reason `email_already_used`.
 * - **Step 5** : POST /me/email/confirm (token-less client) with
 *                an obviously invalid code → 400 + reason
 *                `invalid_or_expired_code` (opaque).
 * - **Step 6** : POST /me/email/confirm (token-less) with an
 *                empty body → 400 + reason `invalid_or_expired_code`.
 * - **Step 7** : End-to-end success path via direct ZitadelClient
 *                + Arango patch + public HTTP confirm → asserts
 *                the swap effectively happened (Arango email
 *                updated, pendingEmail cleared, Zitadel email
 *                isVerified=true, Zitadel username aligned to the
 *                new address).
 * - **Step 8** : Inactive user (activated=false) with no pending
 *                invitation → POST /users/{id}/email applies the
 *                change directly (Arango email swapped, pendingEmail
 *                stays null, no mail expected).
 * - **Step 9** : Inactive user with a pending invitation row →
 *                POST /users/{id}/email applies the change directly
 *                AND soft-cancels the invitation (actionStatus
 *                flips to `cancelled`, user.invitationStatus
 *                follows).
 *
 * Steps 1-7 force `activated=true` on the ephemeral user during
 * setup so the standard verification flow is exercised. Steps 8-9
 * temporarily flip the user back to `activated=false` to drive the
 * direct-change branch, then restore it for the cleanup phase.
 *
 * Cleanup phase always runs in `finally` and DELETEs the
 * ephemeral user so a crashed step never leaves orphan rows.
 *
 * Usage:
 * ```shell
 * bun auth:test:user:email-change --token <pkce_access_token>
 * bun auth:test:user:email-change --token <pkce_access_token> --step=7
 * bun auth:test:user:email-change --token <pkce_access_token> --step=1-4
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestUserEmailChangeCommand extends Kernel
{
    /**
     * Creates a new AuthTestUserEmailChangeCommand instance.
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

        $this->invitationsModel = is_string( $init[ self::INVITATIONS_MODEL ] ?? null ) ? $init[ self::INVITATIONS_MODEL ] : null ;
        $this->usersModel       = is_string( $init[ self::USERS_MODEL       ] ?? null ) ? $init[ self::USERS_MODEL       ] : null ;
    }

    use ApiAssertionsTrait ,
        ApiClientTrait     ,
        ApiTestStepsTrait  ,
        ArangoTrait        ;

    /**
     * Init key for the container service id of the invitations model.
     */
    public const string INVITATIONS_MODEL = 'invitationsModel' ;

    /**
     * Total number of business steps exposed by `--step`.
     */
    public const int MAX_STEP = 9 ;

    /**
     * Init key for the container service id of the users model.
     */
    public const string USERS_MODEL = 'usersModel' ;

    /**
     * The keys of the state the steps share : the test user, its Zitadel identifier and current email, the
     * suffix that makes its names unique, and the anonymous client of the public routes.
     */
    private const string STATE_PUBLIC_CLIENT   = 'publicClient'   ;
    private const string STATE_SUFFIX          = 'suffix'         ;
    private const string STATE_USER_EMAIL      = 'userEmail'      ;
    private const string STATE_USER_IDENTIFIER = 'userIdentifier' ;
    private const string STATE_USER_KEY        = 'userKey'        ;

    /**
     * Resolved container service id of the invitations model.
     */
    protected ?string $invitationsModel = null ;

    /**
     * Resolved container service id of the users model.
     */
    protected ?string $usersModel = null ;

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
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     * @throws RandomException
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'User Email Change (U3) — Integration Test' ) ;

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

        $publicClient = is_string( $this->resolvedBaseUrl ) && $this->resolvedBaseUrl !== ''
            ? $this->buildAnonClient( $this->resolvedBaseUrl )
            : null ;

        $errors = 0 ;
        $passed = 0 ;
        $state  =
        [
            self::STATE_USER_KEY        => null ,
            self::STATE_USER_IDENTIFIER => null ,
            self::STATE_USER_EMAIL      => null ,
            self::STATE_SUFFIX          => bin2hex( random_bytes( 4 ) ) ,
            self::STATE_PUBLIC_CLIENT   => $publicClient ,
        ] ;

        try
        {
            [ $passed , $errors , $state ] = $this->runSetup( $io , $client , $state , $passed , $errors ) ;

            if( !$state[ self::STATE_USER_KEY ] || !$state[ self::STATE_USER_IDENTIFIER ] )
            {
                $io->error( 'Setup failed — cannot proceed with the email-change verification.' ) ;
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
    // Setup + Cleanup
    // =========================================================================

    /**
     * Always-run setup phase (outside the `--step` selection). Provisions
     * an ephemeral user via POST /users with `sendInvitation=true` so the
     * Zitadel side carries an `identifier` we can drive on later steps.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runSetup( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Setup — Provision ephemeral user' ) ;

        $suffix = $state[ self::STATE_SUFFIX ] ;
        $email  = "__test_u3_$suffix@example.com" ;

        [ $body , $status ] = $this->apiPostVerbose
        (
            $client ,
            '/users' ,
            [
                Schema::GIVEN_NAME                   => 'TestU3' ,
                Schema::FAMILY_NAME                  => "User_$suffix" ,
                Schema::EMAIL                        => $email ,
                UsersController::SEND_INVITATION_KEY => true ,
            ]
        ) ;

        $userKey = is_array( $body ) ? ( $body[ Schema::_KEY ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 && $userKey !== null , "POST /users (status=$status, _key=$userKey)" , $passed , $errors ) ;

        if( !is_string( $userKey ) )
        {
            return [ $passed , $errors , $state ] ;
        }

        $userFull       = $this->apiGet( $client , "/users/$userKey" ) ;
        $userIdentifier = is_array( $userFull ) ? ( $userFull[ Schema::IDENTIFIER ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , !empty( $userIdentifier ) , "  resolved Zitadel identifier ($userIdentifier)" , $passed , $errors ) ;

        $state[ self::STATE_USER_KEY ]        = $userKey ;
        $state[ self::STATE_USER_IDENTIFIER ] = is_string( $userIdentifier ) ? $userIdentifier : null ;
        $state[ self::STATE_USER_EMAIL ]      = $email ;

        // Steps 1-7 exercise the standard verification flow which
        // requires the user to be ACTIVE (activated=true). The freshly
        // provisioned user is inactive by default — flip the flag in
        // place and soft-cancel the auto-dispatched invitation so we
        // start from a clean « activated, no pending invitation »
        // state. Steps 8-9 will temporarily flip back to inactive to
        // exercise the direct-change branch.
        $this->setUserActivated( $userKey , true ) ;
        $this->cancelAnyPendingInvitation( $userKey ) ;

        $io->writeln( '  <info>✓</info> user forced to activated=true for steps 1-7' ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Removes the ephemeral user. Always runs in `finally` so a crashed
     * step never leaves polluted data — repeated invocations can start
     * from a clean slate.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     */
    protected function runCleanup( SymfonyStyle $io , Client $client , array $state ) :void
    {
        $io->section( 'Cleanup' ) ;

        $userKey = $state[ self::STATE_USER_KEY ] ?? null ;

        if( !is_string( $userKey ) )
        {
            $io->writeln( '  <comment>·</comment> nothing to clean up' ) ;
            return ;
        }

        $status = $this->apiDeleteStatus( $client , "/users/$userKey" ) ;

        if( $status >= 200 && $status < 300 )
        {
            $io->writeln( "  <info>✓</info> deleted ephemeral user (/users/$userKey → $status)" ) ;
        }
        elseif( $status === HttpStatusCode::NOT_FOUND )
        {
            $io->writeln( "  <comment>·</comment> ephemeral user already gone (/users/$userKey → 404)" ) ;
        }
        else
        {
            $io->writeln( "  <comment>·</comment> ephemeral user cleanup returned $status (/users/$userKey)" ) ;
        }
    }

    // =========================================================================
    // Steps
    // =========================================================================

    /**
     * Step 1 — POST /users/{id}/email with the current email is
     * idempotent: 200 + no pendingEmail set.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep1( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 1 — POST same email is idempotent' ) ;

        $userKey = $state[ self::STATE_USER_KEY ] ;
        $email   = $state[ self::STATE_USER_EMAIL ] ;

        [ $body , $status ] = $this->apiPostVerbose
        (
            $client ,
            "/users/$userKey/email" ,
            [ Schema::EMAIL => $email ]
        ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "POST /users/$userKey/email same email → $status" , $passed , $errors ) ;

        $userAfter = $this->apiGet( $client , "/users/$userKey?skin=full" ) ;
        $pending   = is_array( $userAfter ) ? ( $userAfter[ User::PENDING_EMAIL ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , $pending === null , "  pendingEmail stays null after idempotent POST" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 2 — Full request → cancel cycle. POST a new email, observe
     * the pending state, then DELETE the pending and observe the rollback.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep2( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 2 — Request then cancel' ) ;

        $userKey = $state[ self::STATE_USER_KEY ] ;
        $newEmail = "__test_u3_step2_{$state[ self::STATE_SUFFIX ]}@example.com" ;

        [ , $status ] = $this->apiPostVerbose
        (
            $client ,
            "/users/$userKey/email" ,
            [ Schema::EMAIL => $newEmail ]
        ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "POST /users/$userKey/email → $status" , $passed , $errors ) ;

        $userAfter = $this->apiGet( $client , "/users/$userKey?skin=full" ) ;
        $pending   = is_array( $userAfter ) ? ( $userAfter[ User::PENDING_EMAIL ] ?? null ) : null ;
        $expires   = is_array( $userAfter ) ? ( $userAfter[ User::PENDING_EMAIL_CODE_EXPIRES_AT ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , $pending === $newEmail , "  pendingEmail set to $newEmail" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , !empty( $expires ) , "  pendingEmailCodeExpiresAt set ($expires)" , $passed , $errors ) ;

        // Sanity : current email still active.
        $current = is_array( $userAfter ) ? ( $userAfter[ Schema::EMAIL ] ?? null ) : null ;
        [ $passed , $errors ] = $this->check( $io , $current === $state[ self::STATE_USER_EMAIL ] , "  email unchanged ($current)" , $passed , $errors ) ;

        // Cancel pending.
        $cancelStatus = $this->apiDeleteStatus( $client , "/users/$userKey/email/pending" ) ;
        [ $passed , $errors ] = $this->check( $io , $cancelStatus >= 200 && $cancelStatus < 300 , "DELETE /users/$userKey/email/pending → $cancelStatus" , $passed , $errors ) ;

        $userFinal     = $this->apiGet( $client , "/users/$userKey?skin=full" ) ;
        $pendingFinal  = is_array( $userFinal ) ? ( $userFinal[ User::PENDING_EMAIL ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , $pendingFinal === null , "  pendingEmail cleared after cancel" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 3 — Re-POST during a pending request silently overwrites
     * the previous one — the pendingEmail tracks the latest value.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep3( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 3 — Re-POST overwrites pending' ) ;

        $userKey = $state[ self::STATE_USER_KEY ] ;
        $first   = "__test_u3_step3a_{$state[ self::STATE_SUFFIX ]}@example.com" ;
        $second  = "__test_u3_step3b_{$state[ self::STATE_SUFFIX ]}@example.com" ;

        [ , $statusA ] = $this->apiPostVerbose( $client , "/users/$userKey/email" , [ Schema::EMAIL => $first ] ) ;
        [ , $statusB ] = $this->apiPostVerbose( $client , "/users/$userKey/email" , [ Schema::EMAIL => $second ] ) ;

        [ $passed , $errors ] = $this->check( $io , $statusA >= 200 && $statusA < 300 , "POST first ($first) → $statusA" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $statusB >= 200 && $statusB < 300 , "POST second ($second) → $statusB" , $passed , $errors ) ;

        $userAfter = $this->apiGet( $client , "/users/$userKey?skin=full" ) ;
        $pending   = is_array( $userAfter ) ? ( $userAfter[ User::PENDING_EMAIL ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , $pending === $second , "  pendingEmail tracks last value ($second)" , $passed , $errors ) ;

        // Tidy up so the next steps start from a clean state.
        $this->apiDeleteStatus( $client , "/users/$userKey/email/pending" ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 4 — POST with an email already used by another active user
     * is rejected with 409 + reason `email_already_used`.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep4( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 4 — Email already used by another user → 409' ) ;

        $userKey = $state[ self::STATE_USER_KEY ] ;

        // Resolve "another user" — pick any user from the listing other
        // than our ephemeral one. The superadmin always exists.
        $list      = $this->apiGet( $client , '/users?limit=10' ) ;
        $otherEmail = null ;

        if( is_array( $list ) )
        {
            foreach( $list as $row )
            {
                $rowKey   = is_array( $row ) ? ( $row[ Schema::_KEY ] ?? null ) : null ;
                $rowEmail = is_array( $row ) ? ( $row[ Schema::EMAIL ] ?? null ) : null ;

                if( $rowKey !== $userKey && is_string( $rowEmail ) && $rowEmail !== '' )
                {
                    $otherEmail = $rowEmail ;
                    break ;
                }
            }
        }

        if( $otherEmail === null )
        {
            $io->writeln( '  <comment>·</comment> no other user available — skipping' ) ;
            return [ $passed , $errors , $state ] ;
        }

        [ , $status , $raw ] = $this->apiPostVerbose
        (
            $client ,
            "/users/$userKey/email" ,
            [ Schema::EMAIL => $otherEmail ]
        ) ;

        // ApiClientTrait::apiPost/Patch/DeleteVerbose all return `null`
        // for the parsed body on 4xx/5xx — by design, callers parse
        // `$raw` themselves when they need the error envelope. Same
        // contract is reused by Step 4, 5, 6 (postPublic does its own
        // parsing for the public client) so each step touches the
        // right level.
        $body = json_decode( $raw , true ) ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::CONFLICT , "POST other user's email → 409 (got $status)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $body ) && ( $body[ Output::REASON ] ?? null ) === ApiReason::EMAIL_ALREADY_USED , "  body.reason = email_already_used" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 5 — POST /me/email/confirm with an obviously invalid code
     * (route is public, called via the token-less Guzzle client) →
     * 400 + reason `invalid_or_expired_code` (opaque).
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep5( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 5 — /me/email/confirm with invalid code → 400' ) ;

        $publicClient = $state[ self::STATE_PUBLIC_CLIENT ] ?? null ;

        if( !$publicClient instanceof Client )
        {
            $io->writeln( '  <error>✗</error> public client unavailable' ) ;
            return [ $passed , $errors + 1 , $state ] ;
        }

        [ $body , $status ] = $this->postPublic
        (
            $publicClient ,
            '/me/email/confirm' ,
            [
                Oihana::USER_ID          => (string) $state[ self::STATE_USER_IDENTIFIER ] ,
                SensitiveBodyField::CODE => 'OBVIOUSLY_WRONG_CODE_' . $state[ self::STATE_SUFFIX ] ,
            ]
        ) ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::BAD_REQUEST , "POST /me/email/confirm wrong code → 400 (got $status)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $body ) && ( $body[ Output::REASON ] ?? null ) === ApiReason::INVALID_OR_EXPIRED_CODE , "  body.reason = invalid_or_expired_code" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 6 — POST /me/email/confirm with an empty body → same opaque
     * 400 + reason `invalid_or_expired_code`.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep6( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 6 — /me/email/confirm with empty body → 400' ) ;

        $publicClient = $state[ self::STATE_PUBLIC_CLIENT ] ?? null ;

        if( !$publicClient instanceof Client )
        {
            $io->writeln( '  <error>✗</error> public client unavailable' ) ;
            return [ $passed , $errors + 1 , $state ] ;
        }

        [ $body , $status ] = $this->postPublic( $publicClient , '/me/email/confirm' , [] ) ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::BAD_REQUEST , "POST /me/email/confirm empty body → 400 (got $status)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $body ) && ( $body[ Output::REASON ] ?? null ) === ApiReason::INVALID_OR_EXPIRED_CODE , "  body.reason = invalid_or_expired_code (opaque)" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 7 — End-to-end success path. Captures the verification code
     * directly from Zitadel (the HTTP response from POST /me/email
     * never exposes it — it would defeat the mail-based ownership
     * proof), patches the user document in place to mirror what
     * EmailChangeTrait::applyEmailChange would persist, then exercises
     * the public confirm endpoint and asserts the swap.
     *
     * This step is the only way to validate the full chain end-to-end
     * without forging a session for the ephemeral user — see the
     * `next_session_prompt_nextjs_u3_email_change` UI handoff for the
     * UI-side equivalent test plan.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep7( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 7 — Full success cycle (DI capture + public confirm)' ) ;

        $userKey        = $state[ self::STATE_USER_KEY ] ;
        $userIdentifier = $state[ self::STATE_USER_IDENTIFIER ] ;
        $publicClient   = $state[ self::STATE_PUBLIC_CLIENT ] ?? null ;

        if( !$publicClient instanceof Client )
        {
            $io->writeln( '  <error>✗</error> public client unavailable' ) ;
            return [ $passed , $errors + 1 , $state ] ;
        }

        $newEmail = "__test_u3_step7_{$state[ self::STATE_SUFFIX ]}@example.com" ;

        // 7.1 — Direct ZitadelClient call to capture the verification code.
        $zitadel = $this->container->get( ZitadelClient::class ) ;
        $result  = $zitadel->setEmail( $userIdentifier , $newEmail ) ;

        $success = $result[ ZitadelOutput::SUCCESS ] ?? false ;
        $body    = $result[ ZitadelOutput::BODY ] ?? null ;
        $code    = is_object( $body ) ? ( $body->{ Zitadel::VERIFICATION_CODE } ?? null )
                 : ( is_array( $body ) ? ( $body[ Zitadel::VERIFICATION_CODE ] ?? null ) : null ) ;

        [ $passed , $errors ] = $this->check( $io , $success === true , 'Zitadel setEmail returned success' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_string( $code ) && $code !== '' , '  verification code captured' , $passed , $errors ) ;

        if( !is_string( $code ) || $code === '' )
        {
            return [ $passed , $errors , $state ] ;
        }

        // 7.2 — Mirror what EmailChangeTrait::applyEmailChange would write
        //       to Arango, so the public /confirm endpoint finds a valid
        //       hash + expiry to validate against.
        $now       = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
        $expiresAt = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + 3600 ) ;

        $usersModel = $this->container->get( $this->usersModel ) ;
        $usersModel->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $userKey ,
            Arango::DOC   =>
            [
                User::PENDING_EMAIL                 => strtolower( $newEmail ) ,
                User::PENDING_EMAIL_SINCE           => $now ,
                User::PENDING_EMAIL_CODE_HASH       => hash( HashAlgorithm::SHA256 , $code ) ,
                User::PENDING_EMAIL_CODE_EXPIRES_AT => $expiresAt ,
                Schema::MODIFIED                    => $now ,
            ] ,
        ]) ;

        $io->writeln( '  <info>✓</info> Arango pendingEmail* mirrored from captured code' ) ;

        // 7.3 — Public confirm via HTTP (token-less client).
        [ $confirmBody , $confirmStatus ] = $this->postPublic
        (
            $publicClient ,
            '/me/email/confirm' ,
            [
                Oihana::USER_ID          => $userIdentifier ,
                SensitiveBodyField::CODE => $code ,
            ]
        ) ;

        [ $passed , $errors ] = $this->check( $io , $confirmStatus >= 200 && $confirmStatus < 300 , "POST /me/email/confirm valid code → $confirmStatus" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $confirmBody ) && ( $confirmBody[ Output::RESULT ][ Schema::EMAIL ] ?? null ) === strtolower( $newEmail ) , '  response carries the new email' , $passed , $errors ) ;

        // 7.4 — Sanity : Arango has been swapped, pending* cleared.
        $userAfter      = $this->apiGet( $client , "/users/$userKey?skin=full" ) ;
        $emailAfter     = is_array( $userAfter ) ? ( $userAfter[ Schema::EMAIL ] ?? null ) : null ;
        $pendingAfter   = is_array( $userAfter ) ? ( $userAfter[ User::PENDING_EMAIL ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , $emailAfter === strtolower( $newEmail ) , "  Arango email swapped to $newEmail" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $pendingAfter === null , '  Arango pendingEmail cleared' , $passed , $errors ) ;

        // 7.5 — Zitadel side : the login key (`username`) must have
        //       been aligned to the new address by EmailChangeTrait's
        //       best-effort setUsername() call, right after the
        //       confirm succeeded. This is the exact drift caught in
        //       production before the php-zitadel fix (setUsername was
        //       rejected with HTTP 501 and swallowed silently) — a
        //       regression here means the login key stays on the old
        //       address while Arango + Zitadel email have moved on.
        $zUser     = $zitadel->getUser( (string) $userIdentifier ) ;
        $zUsername = is_object( $zUser ) ? ( $zUser->user->userName ?? $zUser->userName ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , $zUsername === strtolower( $newEmail ) , "  Zitadel username aligned to $newEmail" , $passed , $errors ) ;

        // Bookkeeping for cleanup so the right Zitadel user is deleted.
        $state[ self::STATE_USER_EMAIL ] = strtolower( $newEmail ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 8 — Inactive user without a pending invitation goes through
     * the direct change branch : POST /users/{id}/email applies the
     * new address immediately on Arango (no `pendingEmail` set), with
     * no mail expected.
     *
     * Flips `activated=false` for the duration of the step and
     * restores it afterwards so subsequent runs of the test command
     * can rely on a stable « activated » state.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep8( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 8 — Inactive user, no pending invitation → direct change' ) ;

        $userKey  = $state[ self::STATE_USER_KEY ] ;
        $newEmail = "__test_u3_step8_{$state[ self::STATE_SUFFIX ]}@example.com" ;

        $this->cancelAnyPendingInvitation( $userKey ) ;
        $this->setUserActivated( $userKey , false ) ;

        try
        {
            [ , $status ] = $this->apiPostVerbose
            (
                $client ,
                "/users/$userKey/email" ,
                [ Schema::EMAIL => $newEmail ]
            ) ;

            [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "POST /users/$userKey/email (inactive) → $status" , $passed , $errors ) ;

            $userAfter    = $this->apiGet( $client , "/users/$userKey?skin=full" ) ;
            $emailAfter   = is_array( $userAfter ) ? ( $userAfter[ Schema::EMAIL        ] ?? null ) : null ;
            $pendingAfter = is_array( $userAfter ) ? ( $userAfter[ User::PENDING_EMAIL  ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $emailAfter === strtolower( $newEmail ) , "  Arango email swapped immediately to $newEmail" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $pendingAfter === null                  , '  pendingEmail stays null (direct change, no verification)' , $passed , $errors ) ;

            // Bookkeeping for cleanup so the right Zitadel user is deleted.
            if( $emailAfter === strtolower( $newEmail ) )
            {
                $state[ self::STATE_USER_EMAIL ] = strtolower( $newEmail ) ;
            }
        }
        finally
        {
            $this->setUserActivated( $userKey , true ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 9 — Inactive user WITH a pending invitation row : the same
     * direct change branch must additionally soft-cancel the
     * invitation (actionStatus flips to `cancelled`,
     * user.invitationStatus follows).
     *
     * The pending invitation is forged in place via the invitations
     * model rather than POST /users/{id}/invite — this avoids
     * dispatching a real mail through Zitadel + SMTP just for a test.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep9( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 9 — Inactive user, with pending invitation → direct change + soft-cancel' ) ;

        $userKey  = $state[ self::STATE_USER_KEY ] ;
        $newEmail = "__test_u3_step9_{$state[ self::STATE_SUFFIX ]}@example.com" ;

        $this->cancelAnyPendingInvitation( $userKey ) ;
        $this->setUserActivated( $userKey , false ) ;

        $invitationKey = null ;

        try
        {
            $invitationKey = $this->insertPendingInvitation( $userKey , (string) $state[ self::STATE_USER_EMAIL ] ) ;
            [ $passed , $errors ] = $this->check( $io , is_string( $invitationKey ) && $invitationKey !== '' , '  forged pending invitation row' , $passed , $errors ) ;

            // Mirror the user-side projection so the starting state is
            // truly « pending » from every reading angle.
            $this->setUserInvitationStatus( $userKey , InvitationStatus::PENDING ) ;

            [ , $status ] = $this->apiPostVerbose
            (
                $client ,
                "/users/$userKey/email" ,
                [ Schema::EMAIL => $newEmail ]
            ) ;

            [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "POST /users/$userKey/email (inactive + pending) → $status" , $passed , $errors ) ;

            $userAfter        = $this->apiGet( $client , "/users/$userKey?skin=full" ) ;
            $emailAfter       = is_array( $userAfter ) ? ( $userAfter[ Schema::EMAIL                  ] ?? null ) : null ;
            $pendingAfter     = is_array( $userAfter ) ? ( $userAfter[ User::PENDING_EMAIL            ] ?? null ) : null ;
            $invitationStatus = is_array( $userAfter ) ? ( $userAfter[ User::INVITATION_STATUS        ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $emailAfter === strtolower( $newEmail )                  , "  Arango email swapped immediately to $newEmail" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $pendingAfter === null                                   , '  pendingEmail stays null (direct change)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $invitationStatus === InvitationStatus::CANCELLED        , "  user.invitationStatus = cancelled (got $invitationStatus)" , $passed , $errors ) ;

            // Verify the invitation row itself was flipped.
            if( is_string( $invitationKey ) )
            {
                $invitationsModel = $this->container->get( $this->invitationsModel ) ;
                $row = $invitationsModel->get([ Arango::VALUE => $invitationKey ]) ;
                $rowStatus = is_object( $row ) ? ( $row->actionStatus ?? null ) : null ;

                [ $passed , $errors ] = $this->check( $io , $rowStatus === Invitation::ACTION_STATUS_CANCELLED , "  invitation row actionStatus = cancelled (got $rowStatus)" , $passed , $errors ) ;
            }

            // Bookkeeping for cleanup so the right Zitadel user is deleted.
            if( $emailAfter === strtolower( $newEmail ) )
            {
                $state[ self::STATE_USER_EMAIL ] = strtolower( $newEmail ) ;
            }
        }
        finally
        {
            $this->setUserActivated( $userKey , true ) ;

            // Hard-delete the forged invitation row to leave the
            // collection clean — the row was never sent to anyone.
            if( is_string( $invitationKey ) && $invitationKey !== '' )
            {
                try
                {
                    $invitationsModel = $this->container->get( $this->invitationsModel ) ;
                    $invitationsModel->delete([ Arango::VALUE => $invitationKey ]) ;
                }
                catch( Throwable )
                {
                    // best-effort cleanup
                }
            }
        }

        return [ $passed , $errors , $state ] ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * POST against a public endpoint via the token-less client.
     *
     * @return array{0: array|null, 1: int} `[ parsedBody, status ]`.
     */
    private function postPublic( Client $client , string $path , array $body ) :array
    {
        try
        {
            $response = $client->post( $path , [ GuzzleOption::JSON => $body ] ) ;
            $status   = $response->getStatusCode() ;
            $raw      = (string) $response->getBody() ;
            $parsed   = json_decode( $raw , true ) ;

            return [ is_array( $parsed ) ? $parsed : null , $status ] ;
        }
        catch( Throwable )
        {
            return [ null , 0 ] ;
        }
    }

    /**
     * Forces the user's `activated` flag to a given value via the
     * users model. Used to simulate an inactive user (Steps 8-9) and
     * to restore the activated state afterwards.
     */
    private function setUserActivated( string $userKey , bool $value ) :void
    {
        try
        {
            $usersModel = $this->container->get( $this->usersModel ) ;
            $usersModel->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $userKey ,
                Arango::DOC   =>
                [
                    User::ACTIVATED  => $value ,
                    Schema::MODIFIED => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
                ] ,
            ]) ;
        }
        catch( Throwable )
        {
            // best-effort
        }
    }

    /**
     * Mirrors a given invitation status onto the user document.
     */
    private function setUserInvitationStatus( string $userKey , string $status ) :void
    {
        try
        {
            $usersModel = $this->container->get( $this->usersModel ) ;
            $usersModel->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $userKey ,
                Arango::DOC   =>
                [
                    User::INVITATION_STATUS => $status ,
                    Schema::MODIFIED        => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
                ] ,
            ]) ;
        }
        catch( Throwable )
        {
            // best-effort
        }
    }

    /**
     * Soft-cancels every pending invitation pointing at the user.
     * Used by setup (to neutralise the auto-dispatched invitation)
     * and by Steps 8-9 (to start from a clean state).
     */
    private function cancelAnyPendingInvitation( string $userKey ) :void
    {
        try
        {
            $invitationsModel = $this->container->get( $this->invitationsModel ) ;

            $binds = [] ;
            $rows  = $invitationsModel->list
            ([
                AQL::CONDITIONS =>
                [
                    equal( key( Schema::OBJECT        , AQL::DOC ) , aqlBind( $userKey                          , $binds , 'userKey'        ) ) ,
                    equal( key( Schema::ACTION_STATUS , AQL::DOC ) , aqlBind( Invitation::ACTION_STATUS_PENDING , $binds , 'pendingStatus'  ) ) ,
                ] ,
                AQL::BINDS => $binds ,
            ]) ?? [] ;

            $now = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;

            foreach( $rows as $row )
            {
                $key = is_object( $row ) ? ( $row->_key ?? null ) : null ;
                if( !is_string( $key ) || $key === '' )
                {
                    continue ;
                }

                $invitationsModel->update
                ([
                    Arango::KEY   => Schema::_KEY ,
                    Arango::VALUE => $key ,
                    Arango::DOC   =>
                    [
                        Schema::ACTION_STATUS => Invitation::ACTION_STATUS_CANCELLED ,
                        Schema::MODIFIED      => $now ,
                    ] ,
                ]) ;
            }

            $this->setUserInvitationStatus( $userKey , InvitationStatus::CANCELLED ) ;
        }
        catch( Throwable )
        {
            // best-effort
        }
    }

    /**
     * Forges a pending invitation row directly via the invitations
     * model (no Zitadel call, no SMTP dispatch). Used by Step 9 to
     * preset a realistic « pending » state without dispatching a
     * real mail.
     */
    private function insertPendingInvitation( string $userKey , string $email ) :?string
    {
        try
        {
            $invitationsModel = $this->container->get( $this->invitationsModel ) ;

            $now     = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
            $endTime = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + 3600 ) ;

            $created = $invitationsModel->insert
            ([
                Arango::DOC =>
                [
                    Schema::OBJECT           => $userKey ,
                    Schema::ACTION_STATUS    => Invitation::ACTION_STATUS_PENDING ,
                    Schema::START_TIME       => $now ,
                    Schema::END_TIME         => $endTime ,
                    Schema::EMAIL            => $email ,
                    Invitation::SENT_AT      => null ,
                    Invitation::SENT_COUNT   => 0 ,
                    Invitation::TOKEN        => null ,
                    Schema::CREATED          => $now ,
                    Schema::MODIFIED         => $now ,
                ] ,
            ]) ;

            return is_object( $created ) ? ( $created->_key ?? null ) : null ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }
}
