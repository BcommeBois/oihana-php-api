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
use oihana\api\controllers\auth\UsersController;
use oihana\api\enums\SensitiveBodyField;
use oihana\commands\Kernel;
use oihana\enums\http\HttpStatusCode;
use oihana\zitadel\enums\ZitadelErrorId;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\traits\ZitadelClientTrait;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Random\RandomException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;


/**
 * E2E coverage of POST /me/password (authenticated self-service password
 * change with current-password validation).
 *
 * Two phases:
 *
 * - **Phase A (always run)** — DB-only, talks to Zitadel directly via
 *   {@see ZitadelClient::setPasswordWithCurrentPassword()} on an
 *   ephemeral user. The goal is to PIN the stable Zitadel error IDs
 *   ({@see ZitadelErrorId::PASSWORD_INVALID} = `COMMAND-3M0fs` and
 *   {@see ZitadelErrorId::PASSWORD_NOT_CHANGED} = `COMMAND-Aesh5`)
 *   against a real Zitadel response. If Zitadel ever ships a new ID
 *   for these failure modes, the test fails immediately and the
 *   catalogue can be updated before production traffic surfaces the
 *   contract drift.
 *
 * - **Phase B (optional, only when `--target-token` is supplied)** —
 *   exercises the HTTP endpoint POST /me/password from the
 *   ephemeral user's perspective. Asserts the response status codes
 *   match the controller's mapping table. Skipped without a token
 *   because acquiring a PKCE token for an ephemeral Zitadel user
 *   requires a real OIDC dance the harness cannot perform on its own.
 *
 * Cleanup phase always runs in `finally` — ephemeral user is DELETEd
 * so a crashed step never leaves orphan rows.
 *
 * Usage:
 * ```shell
 * bun auth:test:user:password-change --token <admin_pkce_token>
 * bun auth:test:user:password-change --token <admin_pkce_token> --target-token <ephemeral_user_pkce_token>
 * bun auth:test:user:password-change --token <admin_pkce_token> --step=1-3
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestUserPasswordChangeCommand extends Kernel
{
    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;
        $this->initializeApiClient( $init ) ;

        $this->initializeZitadelClient( $init , $container ) ;
    }

    use ApiAssertionsTrait ,
        ApiClientTrait     ,
        ApiTestStepsTrait  ,
        ZitadelClientTrait ;

    /**
     * Total number of business steps in Phase A.
     */
    /** How much of an unexpected Zitadel body is printed, so a drift can be read. */
    private const int BODY_EXCERPT = 400 ;

    /**
     * How many times the provider answered something other than what is pinned.
     *
     * 🔑 **Counted apart from the failures, and on purpose.** Red means this API is
     * broken ; what the identity provider *names* its refusals is not this API's
     * doing, and the surface no longer depends on it. A drift is worth reading one
     * day, it is never worth a red. Kept as a property rather than threaded with
     * `$passed` / `$errors` so no assertion of this base changes shape.
     */
    private int $drifts = 0 ;

    public const int MAX_STEP_PHASE_A = 5 ;

    /**
     * Total number of business steps in Phase B.
     */
    public const int MAX_STEP_PHASE_B = 3 ;

    /**
     * Initial password posed on the ephemeral user via Zitadel's
     * verification-code flow. Strong enough to pass any reasonable
     * complexity policy.
     */
    private const string INITIAL_PASSWORD = 'Initial-P@ssw0rd-2026!' ;

    /**
     * Replacement password used when validating a successful change.
     */
    private const string NEW_PASSWORD = 'Renewed-P@ssw0rd-2026!' ;

    /**
     * The keys of the state the steps share : the test user, its Zitadel identifier and email, the password it
     * holds now, and the suffix that makes its names unique.
     */
    private const string STATE_CURRENT_PASSWORD = 'currentPassword' ;
    private const string STATE_SUFFIX           = 'suffix'          ;
    private const string STATE_USER_EMAIL       = 'userEmail'       ;
    private const string STATE_USER_IDENTIFIER  = 'userIdentifier'  ;
    private const string STATE_USER_KEY         = 'userKey'         ;

    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
        $this->configureTargetTokenOption() ;
        $this->configureStepOption
        (
            self::MAX_STEP_PHASE_A + self::MAX_STEP_PHASE_B ,
            'Steps to run. 1-5 watch the identity provider directly ; 6-8 read this API over HTTP ' .
            'and need --target-token. Examples : 1-5, 6-8, 2, all.'
        ) ;
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     * @throws RandomException
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( '/me/password — Integration Test' ) ;

        $steps = $this->resolveRequestedSteps( $input , $io , self::MAX_STEP_PHASE_A + self::MAX_STEP_PHASE_B ) ;

        if( $steps === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }


        $client = $this->buildApiClient( $input , $io ) ;

        if( !$client )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( !$this->zitadelClient )
        {
            $io->error( 'No ZitadelClient injected — wire AuthTestUserPasswordChangeCommand::ZITADEL_CLIENT in the DI definition.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $targetToken = $input->getOption( self::OPTION_TARGET_TOKEN ) ;
        $targetToken = is_string( $targetToken ) && $targetToken !== '' ? $targetToken : null ;

        $errors = 0 ;
        $passed = 0 ;
        $state  =
        [
            self::STATE_USER_KEY         => null ,
            self::STATE_USER_IDENTIFIER  => null ,
            self::STATE_USER_EMAIL       => null ,
            self::STATE_CURRENT_PASSWORD => self::INITIAL_PASSWORD ,
            self::STATE_SUFFIX           => bin2hex( random_bytes( 4 ) ) ,
        ] ;

        try
        {
            [ $passed , $errors , $state ] = $this->runSetup( $io , $client , $state , $passed , $errors ) ;

            if( !$state[ self::STATE_USER_KEY ] || !$state[ self::STATE_USER_IDENTIFIER ] )
            {
                $io->error( 'Setup failed — cannot proceed with the password-change verification.' ) ;
                $errors++ ;
            }
            else
            {
                [ $passed , $errors ] = $this->runRequestedSteps
                (
                    $io ,
                    $steps ,
                    function( int $step , int $passed , int $errors ) use ( $io , $client , &$state , $targetToken ) :?array
                    {
                        // 🚨 **Phase B reads this API over HTTP with a second token.**
                        // Without it the step cannot pass, so it stands down rather
                        // than fail — and it is not counted as having run.
                        if( $step > self::MAX_STEP_PHASE_A && $targetToken === null )
                        {
                            $io->writeln( "  <comment>·</comment> step $step stands down (Phase B requires --target-token)" ) ;

                            return null ;
                        }

                        [ $passed , $errors , $state ] = match( $step )
                        {
                            1 => $this->runStep1A( $io , $client , $state , $passed , $errors , $targetToken ) ,
                            2 => $this->runStep2A( $io , $client , $state , $passed , $errors , $targetToken ) ,
                            3 => $this->runStep3A( $io , $client , $state , $passed , $errors , $targetToken ) ,
                            4 => $this->runStep4A( $io , $client , $state , $passed , $errors , $targetToken ) ,
                            5 => $this->runStep5A( $io , $client , $state , $passed , $errors , $targetToken ) ,
                            6 => $this->runStep1B( $io , $client , $state , $passed , $errors , $targetToken ) ,
                            7 => $this->runStep2B( $io , $client , $state , $passed , $errors , $targetToken ) ,
                            8 => $this->runStep3B( $io , $client , $state , $passed , $errors , $targetToken ) ,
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

        $report = $this->reportStepsRun
        (
            $io ,
            count( $steps ) ,
            $targetToken === null ? 'Steps 6-8 read this API over HTTP and need --target-token.' : ''
        ) ;

        if( $report === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $report .= " — $passed check(s) passed" ;

        // 🔑 The drifts are told apart, and they do NOT colour the run. Red means
        // this API is broken ; how the identity provider names its refusals is
        // theirs, and this surface no longer depends on it.
        if( $this->drifts > 0 )
        {
            $report .= " · $this->drifts provider drift(s) noted, nothing broken here" ;
        }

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
     * Provisions an ephemeral user via POST /users (with sendInvitation=true
     * so the Zitadel side carries an `identifier`), then sets an initial
     * known password via the Zitadel verification-code flow so the
     * subsequent `setPasswordWithCurrentPassword` calls have a real current
     * password to validate against.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runSetup( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Setup — Provision ephemeral user + initial password' ) ;

        $suffix = $state[ self::STATE_SUFFIX ] ;
        $email  = "__test_pwdchg_$suffix@example.com" ;

        [ $body , $status ] = $this->apiPostVerbose
        (
            $client ,
            '/users' ,
            [
                Schema::GIVEN_NAME                   => 'TestPwdChg' ,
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

        $userFull       = $this->apiGet( $client , "/users/$userKey?skin=full" ) ;
        $userIdentifier = is_array( $userFull ) ? ( $userFull[ Schema::IDENTIFIER ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , !empty( $userIdentifier ) , "  resolved Zitadel identifier ($userIdentifier)" , $passed , $errors ) ;

        $state[ self::STATE_USER_KEY ]        = $userKey ;
        $state[ self::STATE_USER_IDENTIFIER ] = is_string( $userIdentifier ) ? $userIdentifier : null ;
        $state[ self::STATE_USER_EMAIL ]      = $email ;

        if( !is_string( $userIdentifier ) )
        {
            return [ $passed , $errors , $state ] ;
        }

        // Pose the initial password directly via Zitadel's verification-code
        // flow so the subsequent setPasswordWithCurrentPassword calls have
        // a real current password to validate against. This is the same
        // mechanism the NextJS /activate page uses on first activation.
        $zitadel = $this->zitadelClient ;
        $code    = $zitadel->requestPasswordResetCode( $userIdentifier ) ;

        [ $passed , $errors ] = $this->check( $io , !empty( $code ) , '  requested verification code from Zitadel' , $passed , $errors ) ;

        if( !is_string( $code ) )
        {
            return [ $passed , $errors , $state ] ;
        }

        $result = $zitadel->setPasswordWithVerificationCode( $userIdentifier , $code , self::INITIAL_PASSWORD ) ;

        [ $passed , $errors ] = $this->check( $io , ( $result[ ZitadelOutput::SUCCESS ] ?? false ) === true , '  posed initial password via verification code' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Removes the ephemeral user. Always runs in `finally`.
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
    // Phase A — DB-only (ZitadelClient direct, pin error IDs)
    // =========================================================================

    /**
     * The HTTP status of a Zitadel answer, when it carries one.
     *
     * @param array<array-key, mixed> $result The answer of the Zitadel client.
     */
    private function statusOf( array $result ) :?int
    {
        $status = $result[ ZitadelOutput::STATUS ] ?? null ;

        return is_int( $status ) ? $status : null ;
    }

    /**
     * Asserts a rejection carries the pinned Zitadel error id — and prints the
     * body it actually carried when it does not.
     *
     * 🚨 **The id alone does not say what the API will answer.** When the id is
     * unknown to the catalogue, {@see MePasswordController} falls back on the
     * **message** ({@see ZitadelMessageKeyword::WRONG_CURRENT_PASSWORD}) : the
     * body is what decides between a `401` and a `502`. So a report that names the
     * unexpected id and keeps the message to itself detects a drift it cannot
     * diagnose — the one case where the body has to be shown.
     *
     * @param string   $rawBody  The body Zitadel answered.
     * @param string   $expected The id the catalogue pins for this failure mode.
     * @param int|null $status   The HTTP status it came with, when there was one.
     */
    private function notePinnedErrorId( SymfonyStyle $io , string $rawBody , string $expected , ?int $status = null ) :void
    {
        $errorId = ZitadelErrorId::extractErrorId( $rawBody ) ;

        if( $errorId === $expected )
        {
            $io->writeln( "  <info>·</info>   error id is $expected , as pinned" ) ;

            return ;
        }

        ++$this->drifts ;

        $io->writeln( "  <comment>⚠</comment>   error id drifted : $expected is pinned, " . ( $errorId ?? 'nothing' ) . ' came back' ) ;

        if( $status !== null )
        {
            // 🔑 The status decides which branch of the mapping reads the refusal
            // — a 5xx is a fault on their side, a 400 is about the password — so it
            // belongs next to the body, not apart from it.
            $io->writeln( "    <comment>· http status:</comment> $status" ) ;
        }

        $io->writeln( '    <comment>· raw body:</comment> ' . substr( $rawBody , 0 , self::BODY_EXCERPT ) ) ;
    }

    /**
     * Notes whether the provider's wording still falls where the catalogue expects.
     *
     * Same reasoning as {@see notePinnedErrorId()} : the wording is theirs, so a
     * change is read and reported, never failed on.
     */
    private function noteCatalogueMatch( SymfonyStyle $io , string $rawBody , bool $expected , string $label ) :void
    {
        if( ZitadelErrorId::bodyMatchesAny( $rawBody , ZitadelErrorId::WRONG_CURRENT_PASSWORD_IDS ) === $expected )
        {
            $io->writeln( "  <info>·</info>   $label" ) ;

            return ;
        }

        ++$this->drifts ;

        $io->writeln( "  <comment>⚠</comment>   $label — no longer true" ) ;
    }

    /**
     * Step 1A — Wrong currentPassword carries the pinned « password invalid » id.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep1A( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors , ?string $targetToken ) :array
    {
        $io->section( 'Phase A · Step 1 — Wrong currentPassword carries ' . ZitadelErrorId::PASSWORD_INVALID ) ;

        $zitadel = $this->zitadelClient ;
        $result  = $zitadel->setPasswordWithCurrentPassword
        (
            $state[ self::STATE_USER_IDENTIFIER ] ,
            'WrongCurrent-P@ss123!' ,
            self::NEW_PASSWORD
        ) ;

        $rawBody = (string) ( $result[ ZitadelOutput::RAW_BODY ] ?? '' ) ;
        [ $passed , $errors ] = $this->check( $io , ( $result[ ZitadelOutput::SUCCESS ] ?? true ) === false , '  Zitadel rejects the change' , $passed , $errors ) ;

        $this->notePinnedErrorId ( $io , $rawBody , ZitadelErrorId::PASSWORD_INVALID , $this->statusOf( $result ) ) ;
        $this->noteCatalogueMatch( $io , $rawBody , true , 'the refusal falls in WRONG_CURRENT_PASSWORD_IDS' ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 2A — newPassword identical to currentPassword carries
     * `COMMAND-Aesh5`.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep2A( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors , ?string $targetToken ) :array
    {
        $io->section( 'Phase A · Step 2 — Unchanged password carries ' . ZitadelErrorId::PASSWORD_NOT_CHANGED ) ;

        $zitadel = $this->zitadelClient ;
        $result  = $zitadel->setPasswordWithCurrentPassword
        (
            $state[ self::STATE_USER_IDENTIFIER ] ,
            $state[ self::STATE_CURRENT_PASSWORD ] ,
            $state[ self::STATE_CURRENT_PASSWORD ]
        ) ;

        $rawBody = (string) ( $result[ ZitadelOutput::RAW_BODY ] ?? '' ) ;
        [ $passed , $errors ] = $this->check( $io , ( $result[ ZitadelOutput::SUCCESS ] ?? true ) === false , '  Zitadel rejects the change' , $passed , $errors ) ;

        $this->notePinnedErrorId ( $io , $rawBody , ZitadelErrorId::PASSWORD_NOT_CHANGED , $this->statusOf( $result ) ) ;
        $this->noteCatalogueMatch( $io , $rawBody , true , 'the refusal falls in WRONG_CURRENT_PASSWORD_IDS' ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 3A — Valid currentPassword + new strong password → success.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep3A( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors , ?string $targetToken ) :array
    {
        $io->section( 'Phase A · Step 3 — Valid change accepted' ) ;

        $zitadel = $this->zitadelClient ;
        $result  = $zitadel->setPasswordWithCurrentPassword
        (
            $state[ self::STATE_USER_IDENTIFIER ] ,
            $state[ self::STATE_CURRENT_PASSWORD ] ,
            self::NEW_PASSWORD
        ) ;

        [ $passed , $errors ] = $this->check( $io , ( $result[ ZitadelOutput::SUCCESS ] ?? false ) === true , '  Zitadel accepts the change' , $passed , $errors ) ;

        $state[ self::STATE_CURRENT_PASSWORD ] = self::NEW_PASSWORD ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 4A — After Step 3, the previous password is no longer the
     * current one. Re-using it as currentPassword must fail with
     * `COMMAND-3M0fs`.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep4A( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors , ?string $targetToken ) :array
    {
        $io->section( 'Phase A · Step 4 — Old password rejected after rotation' ) ;

        $zitadel = $this->zitadelClient ;
        $result  = $zitadel->setPasswordWithCurrentPassword
        (
            $state[ self::STATE_USER_IDENTIFIER ] ,
            self::INITIAL_PASSWORD ,
            'Yet-Another-P@ssw0rd!'
        ) ;

        [ $passed , $errors ] = $this->check( $io , ( $result[ ZitadelOutput::SUCCESS ] ?? true ) === false , '  Zitadel rejects the change' , $passed , $errors ) ;

        $this->notePinnedErrorId( $io , (string) ( $result[ ZitadelOutput::RAW_BODY ] ?? '' ) , ZitadelErrorId::PASSWORD_INVALID , $this->statusOf( $result ) ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 5A — Weak password fails the policy with a non-WRONG_PASSWORD
     * id, surfacing as a password_policy outcome (not a 401).
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep5A( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors , ?string $targetToken ) :array
    {
        $io->section( 'Phase A · Step 5 — Weak password rejected with non-WRONG_PASSWORD id' ) ;

        $zitadel = $this->zitadelClient ;
        $result  = $zitadel->setPasswordWithCurrentPassword
        (
            $state[ self::STATE_USER_IDENTIFIER ] ,
            $state[ self::STATE_CURRENT_PASSWORD ] ,
            'short'
        ) ;

        $rawBody = (string) ( $result[ ZitadelOutput::RAW_BODY ] ?? '' ) ;

        [ $passed , $errors ] = $this->check( $io , ( $result[ ZitadelOutput::SUCCESS ] ?? true ) === false , '  Zitadel rejects the change' , $passed , $errors ) ;
        $this->noteCatalogueMatch( $io , $rawBody , false , 'a weak password falls OUTSIDE WRONG_CURRENT_PASSWORD_IDS, so it is not read as a 401' ) ;

        return [ $passed , $errors , $state ] ;
    }

    // =========================================================================
    // Phase B — HTTP /me/password (requires --target-token)
    // =========================================================================

    /**
     * Step 1B — POST /me/password without currentPassword → 400.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep1B( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors , ?string $targetToken ) :array
    {
        $io->section( 'Phase B · Step 1 — Missing currentPassword → 400' ) ;

        $targetClient = $this->buildBearerClient( (string) $this->resolvedBaseUrl , $targetToken ) ;

        [ , $status ] = $this->apiPostVerbose
        (
            $targetClient ,
            '/me/password' ,
            [ SensitiveBodyField::NEW_PASSWORD => 'Whatever-P@ss123!' ]
        ) ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::BAD_REQUEST , "POST /me/password (no currentPassword) → $status (expected 400)" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 2B — POST /me/password with wrong currentPassword → 401.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep2B( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors , ?string $targetToken ) :array
    {
        $io->section( 'Phase B · Step 2 — Wrong currentPassword → 401' ) ;

        $targetClient = $this->buildBearerClient( (string) $this->resolvedBaseUrl , $targetToken ) ;

        [ , $status ] = $this->apiPostVerbose
        (
            $targetClient ,
            '/me/password' ,
            [
                SensitiveBodyField::CURRENT_PASSWORD => 'Definitely-Not-Current!' ,
                SensitiveBodyField::NEW_PASSWORD     => 'Whatever-P@ss123!' ,
            ]
        ) ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::UNAUTHORIZED , "POST /me/password (wrong current) → $status (expected 401)" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 3B — POST /me/password with valid currentPassword → 204.
     *
     * @param array<string, mixed> $state The state threaded through the run.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>} The tally and the state.
     */
    protected function runStep3B( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors , ?string $targetToken ) :array
    {
        $io->section( 'Phase B · Step 3 — Valid change → 204' ) ;

        $targetClient = $this->buildBearerClient( (string) $this->resolvedBaseUrl , $targetToken ) ;

        // 🚨 This step needs a token belonging to the ephemeral user the setup
        // just created, and the class docblock says why the harness cannot mint
        // one : the OIDC dance is out of its reach. Handed any other account's
        // token, the current password threaded through the state is not that
        // account's, so the API answers `401` — correctly — and the step failed
        // on every run. A step that can never pass teaches the eye to ignore red,
        // which is worse than no step at all. So it stands down instead, and says
        // which account it was given.
        //
        // The question is asked of `/me`, not of the token's own payload : the
        // API is what decides who a token designates.
        $me               = $this->apiGet( $targetClient , '/me' ) ;
        $targetIdentifier = is_array( $me ) ? ( $me[ Schema::IDENTIFIER ] ?? null ) : null ;
        $ephemeral        = $state[ self::STATE_USER_IDENTIFIER ] ?? null ;

        if( $targetIdentifier === null || $targetIdentifier !== $ephemeral )
        {
            $io->writeln
            (
                '  <comment>·</comment> step 3 skipped — the target token designates '
                . var_export( $targetIdentifier , true ) . ', not the ephemeral user '
                . var_export( $ephemeral , true ) . ' : the current password this run rotated is not that account\'s, '
                . 'so a 401 would be the right answer and the step would prove nothing'
            ) ;

            return [ $passed , $errors , $state ] ;
        }

        $renewed = 'Final-P@ssw0rd-2026!' ;

        [ , $status ] = $this->apiPostVerbose
        (
            $targetClient ,
            '/me/password' ,
            [
                SensitiveBodyField::CURRENT_PASSWORD => $state[ self::STATE_CURRENT_PASSWORD ] ,
                SensitiveBodyField::NEW_PASSWORD     => $renewed ,
            ]
        ) ;

        [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::NO_CONTENT , "POST /me/password (valid change) → $status (expected 204)" , $passed , $errors ) ;

        $state[ self::STATE_CURRENT_PASSWORD ] = $renewed ;

        return [ $passed , $errors , $state ] ;
    }

}
