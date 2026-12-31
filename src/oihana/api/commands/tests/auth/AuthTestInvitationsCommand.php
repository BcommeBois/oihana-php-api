<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;


use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;
use oihana\api\controllers\auth\enums\InvitationValidateReason;
use oihana\api\enums\ApiReason;

use oihana\commands\enums\ExitCode;
use oihana\api\commands\tests\traits\ApiTestStepsTrait;
use oihana\commands\Kernel;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Random\RandomException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\InvitationStatus;
use xyz\oihana\schema\constants\Oihana;


/**
 * Full integration test for the invitation workflow.
 *
 * Performs real HTTP calls against a running API to exercise:
 *
 * - GET    /users/{id}/invite            — status lookup
 * - POST   /users/{id}/invite            — initial send
 * - POST   /users/{id}/invite            — resend at once (refused for a minute)
 * - GET    /invitations/{id}             — detail
 * - DELETE /users/{id}/invite            — silent cancel
 * - GET    /users/{id}/invite            — status after cancel
 * - GET    /invitations/validate         — public JSON validator smoke
 *
 * Requires:
 * - an admin-level access token (`--token`);
 * - a target user `_key` (`--user-key`) whose `activated` flag is `false`.
 *
 * Note: the validate smoke step covers the rejection branches only
 * (missing token → 400, unknown token → 410). The happy path requires
 * the clear verification code embedded in the activation email URL —
 * it is never returned through the API, so the full
 * `POST /invitations/accept-password` flow has to be triggered manually
 * by clicking the link in the dispatched email.
 *
 * Usage:
 * ```shell
 * # Run every step
 * bin/console.php command:auth:test:invitations \
 *     --token     <access_token> \
 *     --user-key  42 \
 *     --url       https://my-api.localhost
 *
 * # Run only the validate smoke (no mail sent)
 * bin/console.php command:auth:test:invitations \
 *     --token     <access_token> \
 *     --user-key  42 \
 *     --step      7
 *
 * # Run a range
 * bin/console.php command:auth:test:invitations \
 *     --token     <access_token> \
 *     --user-key  42 \
 *     --step      2-5
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestInvitationsCommand extends Kernel
{
    /**
     * Creates a new AuthTestInvitationsCommand instance.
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
     * Name of the `--user-key` option carrying the ArangoDB `_key` of the
     * target non-activated user.
     */
    public const string OPTION_USER_KEY = 'user-key' ;

    /**
     * Business steps that read or mutate the target user / its invitation
     * row. When the selected `--step` list is disjoint from this set, the
     * setup phase is skipped — the standalone validate smoke (Step 7) does
     * not depend on the user.
     */
    private const array STEPS_REQUIRING_USER = [ 1 , 2 , 3 , 4 , 5 , 6 ] ;

    /**
     * The keys of the state the steps share : the target user, and the invitation row Step 2 reads.
     */
    private const string STATE_INVITATION_KEY = 'invitationKey' ;
    private const string STATE_USER_KEY       = 'userKey'       ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
        $this->addOption( self::OPTION_USER_KEY , 'k' , InputOption::VALUE_REQUIRED , 'ArangoDB _key of the non-activated target user' ) ;
        $this->configureStepOption( self::MAX_STEP ) ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Invitation workflow integration test' ) ;

        $steps = $this->resolveRequestedSteps( $input , $io , self::MAX_STEP ) ;

        if( $steps === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }


        $client = $this->buildApiClient( $input , $io ) ;

        if( $client === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $needsUser = !empty( array_intersect( $steps , self::STEPS_REQUIRING_USER ) ) ;
        $userKey   = $input->getOption( self::OPTION_USER_KEY ) ;
        $userKey   = is_string( $userKey ) ? $userKey : '' ;

        if( $needsUser && $userKey === '' )
        {
            $io->error( 'Missing --user-key (target user _key, must be non-activated).' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( $userKey !== '' )
        {
            $io->writeln( "  User _key: <comment>$userKey</comment>" ) ;
        }
        $io->writeln( '' ) ;

        $errors = 0 ;
        $passed = 0 ;
        $state  =
        [
            self::STATE_USER_KEY       => $userKey === '' ? null : $userKey ,
            self::STATE_INVITATION_KEY => null ,
        ] ;

        try
        {
            if( $needsUser )
            {
                [ $passed , $errors , $state ] = $this->runSetup( $io , $client , $state , $passed , $errors ) ;

                if( ( $state[ self::STATE_USER_KEY ] ?? null ) === null )
                {
                    $io->error( 'Setup failed — cannot exercise the rest of the suite.' ) ;
                    $errors++ ;
                    return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
                }
            }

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
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error: ' . $e->getMessage() ) ;
            $errors++ ;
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
     * Setup phase — verifies the target user exists and is non-activated.
     *
     * Drops `$state['userKey']` to `null` to signal a hard failure (caller
     * bails out of the run instead of triggering steps against a missing
     * or already-activated user).
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runSetup( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Setup — Verify target user' ) ;

        $userKey = (string) ( $state[ self::STATE_USER_KEY ] ?? '' ) ;
        $user    = $this->apiGet( $client , "/users/$userKey" ) ;

        if( !$user )
        {
            $io->error( "User $userKey not found." ) ;
            $state[ self::STATE_USER_KEY ] = null ;
            return [ $passed , $errors , $state ] ;
        }

        if( ( $user[ Oihana::ACTIVATED ] ?? false ) === true )
        {
            $io->error( "User $userKey is already activated — invitation flow is for non-activated users only." ) ;
            $state[ self::STATE_USER_KEY ] = null ;
            return [ $passed , $errors , $state ] ;
        }

        $io->writeln( "  <info>✓</info> Target user has activated=false" ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 1 — Initial status (GET /users/{id}/invite before any send).
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep1( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 1 — Initial status (GET /users/{id}/invite)' ) ;

        $userKey      = $state[ self::STATE_USER_KEY ] ;
        $statusBefore = $this->apiGet( $client , "/users/$userKey/invite" ) ;

        [ $passed , $errors ] = $this->check( $io , $statusBefore !== null , 'GET /users/{id}/invite returned a payload' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 2 — Send invitation (POST /users/{id}/invite, first send).
     *
     * Stores the returned invitation `_key` into `$state['invitationKey']`
     * so subsequent steps can hit `/invitations/{id}` directly.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep2( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 2 — Send invitation (POST /users/{id}/invite)' ) ;

        $userKey = $state[ self::STATE_USER_KEY ] ;
        $first   = $this->apiPost( $client , "/users/$userKey/invite" , [] ) ;

        [ $passed , $errors ] = $this->check( $io , $first !== null , 'POST /users/{id}/invite returned 2xx' , $passed , $errors ) ;

        $invitationKey = $first[ Schema::_KEY ] ?? null ;

        if( $invitationKey )
        {
            $io->writeln( "  <comment>·</comment> invitation _key = $invitationKey" ) ;
            $state[ self::STATE_INVITATION_KEY ] = $invitationKey ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 3 — Resend at once (POST /users/{id}/invite again — refused for a minute).
     *
     * Requires `$state['invitationKey']` populated by Step 2 — silently
     * skips with a warning when run in isolation (`--step 3`).
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep3( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 3 — Resend at once (POST /users/{id}/invite again)' ) ;

        if( !( $state[ self::STATE_INVITATION_KEY ] ?? null ) )
        {
            $io->writeln( '  <comment>· skipped — no invitation _key in state (run step 2 first)</comment>' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $userKey = $state[ self::STATE_USER_KEY ] ;

        [ , $status , $raw ] = $this->apiPostVerbose( $client , "/users/$userKey/invite" , [] ) ;

        $refused = $status === HttpStatusCode::CONFLICT && str_contains( $raw , ApiReason::INVITATION_JUST_SENT ) ;

        [ $passed , $errors ] = $this->check( $io , $refused , 'Second POST within a minute → 409 ' . ApiReason::INVITATION_JUST_SENT , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 4 — Detail (GET /invitations/{id}).
     *
     * Requires `$state['invitationKey']` populated by Step 2 — silently
     * skips with a warning when run in isolation (`--step 4`).
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep4( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $invitationKey = $state[ self::STATE_INVITATION_KEY ] ?? null ;

        if( !$invitationKey )
        {
            $io->section( 'Step 4 — Detail (GET /invitations/{id})' ) ;
            $io->writeln( '  <comment>· skipped — no invitation _key in state (run step 2 first)</comment>' ) ;
            return [ $passed , $errors , $state ] ;
        }

        $io->section( 'Step 4 — Detail (GET /invitations/{id})' ) ;

        $detail = $this->apiGet( $client , "/invitations/$invitationKey" ) ;
        [ $passed , $errors ] = $this->check( $io , $detail !== null , 'GET /invitations/{id} returned the doc' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 5 — Cancel (DELETE /users/{id}/invite, silent soft-cancel).
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep5( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 5 — Cancel (DELETE /users/{id}/invite)' ) ;

        $userKey   = $state[ self::STATE_USER_KEY ] ;
        $cancelled = $this->apiDelete( $client , "/users/$userKey/invite" ) ;

        [ $passed , $errors ] = $this->check( $io , $cancelled , 'DELETE /users/{id}/invite soft-cancelled the invitation' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 6 — Status after cancel (GET /users/{id}/invite — no longer pending).
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep6( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 6 — Status after cancel (GET /users/{id}/invite)' ) ;

        $userKey     = $state[ self::STATE_USER_KEY ] ;
        $statusAfter = $this->apiGet( $client , "/users/$userKey/invite" ) ;
        $noPending   = ( $statusAfter[ Oihana::STATUS ] ?? '' ) !== InvitationStatus::PENDING ;

        [ $passed , $errors ] = $this->check( $io , $noPending , 'No pending invitation after cancel' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 7 — Validate endpoint smoke (GET /invitations/validate).
     *
     * The validate route is the entry point the Next.js `/invitations/confirm`
     * page hits to drive the activation form. The smoke covers the two
     * rejection branches the API can produce without a real clear code:
     * a missing token must produce `400` + `reason: missing_token`, and a
     * bogus token must produce `410` + `reason: not_found`.
     *
     * The happy path requires the verification code embedded in the email
     * URL and is therefore tested manually from the dispatched mail. This
     * step is independent of every previous one — it does not touch the
     * invitation row created by Step 2 and can run in isolation
     * (`--step 7`).
     *
     * @param SymfonyStyle $io
     * @param Client $client
     * @param array $state
     * @param int $passed
     * @param int $errors
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     *
     * @throws RandomException
     */
    protected function runStep7( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 7 — Validate endpoint smoke (GET /invitations/validate)' ) ;

        [ $body , $status ] = $this->apiGetVerbose( $client , '/invitations/validate' ) ;
        $missingTokenOk     = $status === 400
            && ( $body[ Output::REASON ] ?? null ) === InvitationValidateReason::MISSING_TOKEN ;

        [ $passed , $errors ] = $this->check
        (
            $io ,
            $missingTokenOk ,
            'GET /invitations/validate (no token) → 400 + reason "missing_token"' ,
            $passed ,
            $errors
        ) ;

        $ghost              = 'invalid-' . bin2hex( random_bytes( 8 ) ) ;
        [ $body , $status ] = $this->apiGetVerbose( $client , "/invitations/validate?token=$ghost" ) ;
        $notFoundOk         = $status === 410
            && ( $body[ Output::REASON ] ?? null ) === InvitationValidateReason::NOT_FOUND ;

        [ $passed , $errors ] = $this->check
        (
            $io ,
            $notFoundOk ,
            'GET /invitations/validate?token=<ghost> → 410 + reason "not_found"' ,
            $passed ,
            $errors
        ) ;

        return [ $passed , $errors , $state ] ;
    }
}
