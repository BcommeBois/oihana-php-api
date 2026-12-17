<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;

use GuzzleHttp\Client;

use oihana\commands\enums\ExitCode;
use oihana\api\commands\tests\traits\ApiTestStepsTrait;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

/**
 * Live smoke for the field-level gating mechanism (`Field::REQUIRES`).
 *
 * Issues real HTTP calls with TWO tokens — an admin token (positive
 * assertions, sees every gated field) and a target token with reduced
 * permissions (negative assertions, must NOT see the gated fields).
 * Without `--target-token` only the positive checks run.
 *
 * The target token's user MUST be configured by the operator before
 * running this command. Required perms on the target role :
 *
 * - `roles:list` + `roles:get`             (to reach a role at all)
 * - `policies:list` + `policies:get`       (to reach a policy)
 * - `me:get`                               (to reach /me)
 *
 * The target role MUST NOT hold any of the sub-resource list perms whose
 * absence we want to verify :
 *
 * - `roles.permissions:list`, `roles.policies:list`
 * - `policies.permissions:list`, `policies.roles:list`
 *
 * Note on `/me?skin=full` : the OR-list (`users.X:list` ∨ `me.X:list`)
 * makes a clean negative case impossible without revoking the default
 * `me.*:list` perms (which goes against the invariant "users always see
 * their own roles / permissions"). The /me step therefore only asserts
 * the POSITIVE behaviour : both admin and target see their own
 * `roles[]` / `permissions[]` hydrated.
 *
 * Steps :
 * - **Step 1** — `GET /roles/{id}?skin=full`
 *   - admin     : `permissions[]` AND `policies[]` present
 *   - target    : `permissions` AND `policies` keys absent (count fields stay)
 * - **Step 2** — `GET /policies/{id}?skin=full`
 *   - admin     : `permissions[]`, `roles[]` present
 *   - target    : both keys absent (count fields stay)
 * - **Step 3** — `GET /me?skin=full`
 *   - admin     : `roles[]` AND `permissions[]` present (OR-list passes)
 *   - target    : same — proves the OR-list opens the projection on /me
 *                 even when the user lacks `users.X:list`
 *
 * Usage :
 * ```shell
 * bun auth:test:field-gating --token <admin>
 * bun auth:test:field-gating --token <admin> --target-token <limited>
 * bun auth:test:field-gating --token <admin> --target-token <limited> --step=2
 * bun auth:test:field-gating --token <admin> --target-token <limited> --url https://staging.example.com
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestFieldGatingCommand extends Kernel
{
    /**
     * Creates a new AuthTestFieldGatingCommand instance.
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
     * Total number of steps exposed by the `--step` option.
     */
    public const int MAX_STEP = 3 ;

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

        $io->title( 'Field-level Gating — Live Smoke' ) ;

        $adminClient = $this->buildApiClient( $input , $io ) ;

        if( $adminClient === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $targetClient = $this->buildTargetApiClient( $input , $io ) ;

        $steps = $this->resolveRequestedSteps( $input , $io , self::MAX_STEP ) ;

        if( $steps === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( '  Mode: <comment>' . ( $targetClient ? 'admin + target (positive + negative)' : 'admin only (positive)' ) . '</comment>' ) ;
        $io->writeln( '' ) ;

        $errors = 0 ;
        $passed = 0 ;

        try
        {
            // --- Verify admin authentication
            $io->section( 'Step 0 — Verify admin authentication' ) ;
            $me = $this->apiGet( $adminClient , '/me' ) ;

            if( !is_array( $me ) || empty( $me[ Schema::_KEY ] ) )
            {
                $io->error( 'Admin authentication failed — /me did not return a user' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->writeln( '  <info>✓</info> Authenticated as <comment>' . ( $me[ Schema::EMAIL ] ?? $me[ Schema::_KEY ] ) . '</comment>' ) ;

            // --- Verify target authentication (when present)
            if( $targetClient !== null )
            {
                $targetMe = $this->apiGet( $targetClient , '/me' ) ;

                if( !is_array( $targetMe ) || empty( $targetMe[ Schema::_KEY ] ) )
                {
                    $io->error( 'Target authentication failed — /me did not return a user' ) ;
                    return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
                }

                $io->writeln( '  <info>✓</info> Target authenticated as <comment>' . ( $targetMe[ Schema::EMAIL ] ?? $targetMe[ Schema::_KEY ] ) . '</comment>' ) ;
            }

            // --- Run each requested step
            [ $passed , $errors ] = $this->runRequestedSteps
            (
                $io ,
                $steps ,
                fn( int $step , int $passed , int $errors ) :array => match( $step )
                {
                    1 => $this->runStep1( $io , $adminClient , $targetClient , $passed , $errors ) ,
                    2 => $this->runStep2( $io , $adminClient , $targetClient , $passed , $errors ) ,
                    3 => $this->runStep3( $io , $adminClient , $targetClient , $passed , $errors ) ,
                    default => $this->refuseStepWithoutABranch( $step ) ,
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

    // =========================================================================
    // Steps
    // =========================================================================

    /**
     * Step 1 — `GET /roles/{id}?skin=full` field-level gating.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep1( SymfonyStyle $io , Client $adminClient , ?Client $targetClient , int $passed , int $errors ) :array
    {
        $io->section( 'Step 1 — /roles/{id}?skin=full' ) ;

        // Pick the first role visible to admin
        $roles = $this->apiGet( $adminClient , '/roles?limit=1' ) ;
        $roleKey = is_array( $roles ) && !empty( $roles[ 0 ][ Schema::_KEY ] ) ? (string) $roles[ 0 ][ Schema::_KEY ] : null ;

        [ $passed , $errors ] = $this->check( $io , $roleKey !== null , 'GET /roles?limit=1 → first role found' , $passed , $errors ) ;

        if( $roleKey === null )
        {
            return [ $passed , $errors ] ;
        }

        // Admin GET /roles/{id}?skin=full — positive assertions
        $adminRole = $this->apiGet( $adminClient , "/roles/$roleKey?skin=full" ) ;

        [ $passed , $errors ] = $this->check( $io , is_array( $adminRole ) , 'admin GET /roles/' . $roleKey . '?skin=full → 200' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $adminRole ) && array_key_exists( Oihana::PERMISSIONS , $adminRole ) , 'admin response carries permissions[] (positive)' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $adminRole ) && array_key_exists( Oihana::POLICIES , $adminRole ) , 'admin response carries policies[] (positive)' , $passed , $errors ) ;

        // Target GET /roles/{id}?skin=full — negative assertions
        if( $targetClient !== null )
        {
            $targetRole = $this->apiGet( $targetClient , "/roles/$roleKey?skin=full" ) ;

            [ $passed , $errors ] = $this->check( $io , is_array( $targetRole ) , 'target GET /roles/' . $roleKey . '?skin=full → 200' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $targetRole ) && !array_key_exists( Oihana::PERMISSIONS , $targetRole ) , 'target response DROPS permissions[] (gated by roles.permissions:list)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $targetRole ) && !array_key_exists( Oihana::POLICIES , $targetRole ) , 'target response DROPS policies[] (gated by roles.policies:list)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $targetRole ) && array_key_exists( Oihana::PERMISSIONS_COUNT , $targetRole ) , 'target response keeps permissionsCount (count opt-in, not gated)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $targetRole ) && array_key_exists( Oihana::POLICIES_COUNT , $targetRole ) , 'target response keeps policiesCount (count opt-in, not gated)' , $passed , $errors ) ;
        }

        return [ $passed , $errors ] ;
    }

    /**
     * Step 2 — `GET /policies/{id}?skin=full` field-level gating.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep2( SymfonyStyle $io , Client $adminClient , ?Client $targetClient , int $passed , int $errors ) :array
    {
        $io->section( 'Step 2 — /policies/{id}?skin=full' ) ;

        // Pick the first policy visible to admin
        $policies = $this->apiGet( $adminClient , '/policies?limit=1' ) ;
        $policyKey = is_array( $policies ) && !empty( $policies[ 0 ][ Schema::_KEY ] ) ? (string) $policies[ 0 ][ Schema::_KEY ] : null ;

        [ $passed , $errors ] = $this->check( $io , $policyKey !== null , 'GET /policies?limit=1 → first policy found' , $passed , $errors ) ;

        if( $policyKey === null )
        {
            return [ $passed , $errors ] ;
        }

        // Admin — positive assertions
        $adminPolicy = $this->apiGet( $adminClient , "/policies/$policyKey?skin=full" ) ;

        [ $passed , $errors ] = $this->check( $io , is_array( $adminPolicy ) , 'admin GET /policies/' . $policyKey . '?skin=full → 200' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $adminPolicy ) && array_key_exists( Oihana::PERMISSIONS , $adminPolicy ) , 'admin response carries permissions[] (positive)' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $adminPolicy ) && array_key_exists( Oihana::ROLES      , $adminPolicy ) , 'admin response carries roles[] (positive)'       , $passed , $errors ) ;

        // Target — negative assertions
        if( $targetClient !== null )
        {
            $targetPolicy = $this->apiGet( $targetClient , "/policies/$policyKey?skin=full" ) ;

            [ $passed , $errors ] = $this->check( $io , is_array( $targetPolicy ) , 'target GET /policies/' . $policyKey . '?skin=full → 200' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $targetPolicy ) && !array_key_exists( Oihana::PERMISSIONS , $targetPolicy ) , 'target response DROPS permissions[] (gated by policies.permissions:list)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $targetPolicy ) && !array_key_exists( Oihana::ROLES      , $targetPolicy ) , 'target response DROPS roles[] (gated by policies.roles:list)'             , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $targetPolicy ) && array_key_exists( Oihana::PERMISSIONS_COUNT , $targetPolicy ) , 'target response keeps permissionsCount' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $targetPolicy ) && array_key_exists( Oihana::ROLES_COUNT      , $targetPolicy ) , 'target response keeps rolesCount'       , $passed , $errors ) ;
        }

        return [ $passed , $errors ] ;
    }

    /**
     * Step 3 — `GET /me?skin=full` OR-list verification.
     *
     * Both admin and target should see their own `roles[]` / `permissions[]`
     * hydrated. The target user lacks `users.roles:list` / `users.permissions:list`
     * but holds `me.roles:list` / `me.permissions:list` (seeded for guest+),
     * so the OR-list opens the projection. This step proves the OR-list works.
     *
     * Note on `permissions[]` : `Filter::EDGES` currently drops empty edge
     * arrays from the projection.
     * When the caller has no direct permissions (only role-inherited ones),
     * the `permissions` key is absent — not a gating failure, just a payload
     * shape. The assertion is therefore skipped when `/me/permissions`
     * returns an empty list, with an info line so the skip is visible.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     */
    protected function runStep3( SymfonyStyle $io , Client $adminClient , ?Client $targetClient , int $passed , int $errors ) :array
    {
        $io->section( 'Step 3 — /me?skin=full (OR-list)' ) ;

        // Admin
        $adminMe          = $this->apiGet( $adminClient , '/me?skin=full' ) ;
        $adminDirectPerms = $this->apiGet( $adminClient , '/me/permissions' ) ;
        $adminHasDirect   = is_array( $adminDirectPerms ) && count( $adminDirectPerms ) > 0 ;

        [ $passed , $errors ] = $this->check( $io , is_array( $adminMe ) , 'admin GET /me?skin=full → 200' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , is_array( $adminMe ) && array_key_exists( Oihana::ROLES , $adminMe ) , 'admin /me carries roles[] (positive)' , $passed , $errors ) ;

        if( $adminHasDirect )
        {
            [ $passed , $errors ] = $this->check( $io , is_array( $adminMe ) && array_key_exists( Oihana::PERMISSIONS , $adminMe ) , 'admin /me carries permissions[] (positive)' , $passed , $errors ) ;
        }
        else
        {
            $io->writeln( '  · admin /me permissions[] assertion skipped — admin has no direct permissions (Filter::EDGES drops empty arrays)' ) ;
        }

        // Target — OR-list passes through me.X:list
        if( $targetClient !== null )
        {
            $targetMe          = $this->apiGet( $targetClient , '/me?skin=full' ) ;
            $targetDirectPerms = $this->apiGet( $targetClient , '/me/permissions' ) ;
            $targetHasDirect   = is_array( $targetDirectPerms ) && count( $targetDirectPerms ) > 0 ;

            [ $passed , $errors ] = $this->check( $io , is_array( $targetMe ) , 'target GET /me?skin=full → 200' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $targetMe ) && array_key_exists( Oihana::ROLES , $targetMe ) , 'target /me carries roles[] (OR-list opens via me.roles:list)' , $passed , $errors ) ;

            if( $targetHasDirect )
            {
                [ $passed , $errors ] = $this->check( $io , is_array( $targetMe ) && array_key_exists( Oihana::PERMISSIONS , $targetMe ) , 'target /me carries permissions[] (OR-list opens via me.permissions:list)' , $passed , $errors ) ;
            }
            else
            {
                $io->writeln( '  · target /me permissions[] assertion skipped — target has no direct permissions (Filter::EDGES drops empty arrays)' ) ;
            }
        }

        return [ $passed , $errors ] ;
    }
}
