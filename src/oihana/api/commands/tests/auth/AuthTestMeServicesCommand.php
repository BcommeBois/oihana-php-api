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
 * E2E smoke test for the self-service M2M services surface (`/me/services`).
 *
 * Exercises the full lifecycle of a user-owned service while specifically
 * covering the regression closed by commit `e8acbabcf` :
 * **a non-superadmin caller MUST be able to create a service with a policy
 * inherited from a role**. Before the fix, the anti-escalation guard
 * `validatePolicyAttachmentPermissions` rejected the call because the
 * `role → policy → permission` chain was never materialised in `rbac` —
 * `getImplicitPermissionsForUser` could not see the policy permissions
 * through the role and the create endpoint returned `403 Forbidden`.
 *
 * The provided `--token` MUST therefore be a PKCE access token of a user
 * who carries :
 *
 * - the `me.services:create` permission (granted to the `developer` role
 *   in the default seed) ;
 * - **at least one role with at least one policy attached**.
 *
 * The test reads the caller's profile via `GET /me?skin=full` to discover
 * the first role + policy pair, then attempts the full lifecycle :
 *
 * - **Step 1** : `POST /me/services` with `policies=[firstPolicyKey]` →
 *                must succeed and inject the keyfile in the response.
 *                **This is the regression core.**
 * - **Step 2** : `GET /me/services` lists the freshly-created service.
 * - **Step 3** : `GET /me/services/{key}` returns it with full skin.
 * - **Step 4** : `PATCH /me/services/{key}` updates the name → `200`.
 * - **Step 5** : `POST /me/services/{key}/rotate-key` returns a new
 *                keyfile distinct from the initial one.
 * - **Step 6** : `DELETE /me/services/{key}` returns `2xx` and the
 *                follow-up `GET` returns `404`.
 *
 * Cleanup runs in `finally` and sweeps `GET /me/services` for any
 * stray service whose name starts with the
 * {@see self::TEST_NAME_PREFIX} prefix. Re-running the command after
 * a crash therefore self-heals — every test artefact carries the
 * prefix so it is easy to spot in the database.
 *
 * **Caveat — cleanup is caller-scoped.** `/me/services` only lists
 * services the caller owns ; orphans created under a different token
 * (e.g. a previous run tested under superadmin then re-run as
 * developer) remain invisible. Re-run the command with the same
 * token that crashed to clean its own orphans, or use a dedicated
 * admin purge command (planned in backlog).
 *
 * Usage:
 * ```shell
 * bun auth:test:me:services --token <pkce_user_token>
 * bun auth:test:me:services --token <pkce_user_token> --step=1
 * bun auth:test:me:services --token <pkce_user_token> --step=4-6
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestMeServicesCommand extends Kernel
{
    /**
     * Creates a new AuthTestMeServicesCommand instance.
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
    public const int MAX_STEP = 6 ;

    /**
     * Prefix used on every service name created by this command.
     * The cleanup sweep keys on this prefix to delete stray services
     * left behind by partial runs (see {@see runCleanup}).
     */
    public const string TEST_NAME_PREFIX = '__test_me_services_' ;

    /**
     * The keys of the state the steps share : the policy the setup picks among the caller's roles, the service step 1
     * creates, and the identifier of its first and of its rotated key.
     */
    private const string STATE_INITIAL_KEY_ID = 'initialKeyId' ;
    private const string STATE_POLICY_KEY     = 'policyKey'    ;
    private const string STATE_POLICY_NAME    = 'policyName'   ;
    private const string STATE_ROTATED_KEY_ID = 'rotatedKeyId' ;
    private const string STATE_SERVICE_KEY    = 'serviceKey'   ;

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

        $io->title( '/me/services — Self-Service Smoke Test' ) ;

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
            self::STATE_POLICY_KEY     => null ,
            self::STATE_POLICY_NAME    => null ,
            self::STATE_SERVICE_KEY    => null ,
            self::STATE_INITIAL_KEY_ID => null ,
            self::STATE_ROTATED_KEY_ID => null ,
        ] ;

        try
        {
            [ $passed , $errors , $state ] = $this->runSetup( $io , $client , $state , $passed , $errors ) ;

            if( !$state[ self::STATE_POLICY_KEY ] )
            {
                $io->error( 'Setup failed — caller has no role with a policy attached. Cannot exercise the regression.' ) ;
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

    /**
     * Always-run setup phase — discovers the first role of the caller that
     * has at least one policy attached and captures the first policy's
     * `_key` for the create step. The setup walks `GET /me?skin=full`
     * which already inlines `roles[].policies[]` (shipped 2026-05-07,
     * commit `074337bb1`), so no extra API call is needed.
     *
     * Captures the policy `name` purely for the human-readable test
     * report — operations key on `_key` everywhere.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runSetup( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Setup — Resolve caller role + policy' ) ;

        [ $result , $status , $raw ] = $this->apiGetVerbose( $client , '/me?skin=full' ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "GET /me?skin=full → $status" , $passed , $errors ) ;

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

        $me         = $result ;
        $roles      = $me[ Oihana::ROLES ] ?? [] ;
        $policyKey  = null ;
        $policyName = null ;

        foreach( $roles as $role )
        {
            $policies = $role[ Oihana::POLICIES ] ?? [] ;

            if( !empty( $policies ) )
            {
                $policyKey  = $policies[ 0 ][ Schema::_KEY ] ?? null ;
                $policyName = $policies[ 0 ][ Schema::NAME ] ?? null ;
                break ;
            }
        }

        if( is_string( $policyKey ) )
        {
            $state[ self::STATE_POLICY_KEY ]  = $policyKey ;
            $state[ self::STATE_POLICY_NAME ] = is_string( $policyName ) ? $policyName : '?' ;
            $io->writeln( "  <info>✓</info> first role policy resolved: <comment>$policyName</comment> (_key=$policyKey)" ) ;
        }
        else
        {
            [ $passed , $errors ] = $this->check( $io , false , 'caller has at least one role with a policy attached' , $passed , $errors ) ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Removes whatever test artefacts survived a partial run. Always
     * called in `finally` so a crashed step never leaves polluted data
     * in the database.
     *
     * Two passes :
     *
     * 1. **Targeted** — delete the service captured in `$state` (fast
     *    path when the run completed up to step 1).
     * 2. **Sweep** — list `GET /me/services` and delete every row whose
     *    `name` starts with the {@see self::TEST_NAME_PREFIX} prefix.
     *    Catches orphans left behind by a crash that happened **before**
     *    step 1 could capture the service `_key` (e.g. a transport
     *    error on `POST /me/services` after the row landed but before
     *    the response was parsed). Each `DELETE /me/services/{id}`
     *    cascades through `MeServicesController::delete` which in turn
     *    purges the Zitadel service account, the
     *    `service_has_policies` / `service_has_permissions` edges in
     *    Arango, and the `rbac` rows keyed on `service:{_key}` via
     *    {@see CasbinPolicySync::registerServiceDelete}.
     */
    protected function runCleanup( SymfonyStyle $io , Client $client , array $state ) :void
    {
        $io->section( 'Cleanup' ) ;

        $deleted     = [] ;
        $primaryKey  = $state[ self::STATE_SERVICE_KEY ] ?? null ;

        // Pass 1 — targeted delete of the service from $state.
        if( is_string( $primaryKey ) )
        {
            $this->deleteTestService( $io , $client , $primaryKey , $deleted ) ;
        }

        // Pass 2 — sweep `/me/services` for stray test rows. A previous
        // partial run may have created services without ever capturing
        // the `_key` (e.g. transport error mid-POST). The list endpoint
        // is owner-scoped so we only see the caller's own services.
        $list = $this->apiGet( $client , '/me/services' ) ;

        if( is_array( $list ) )
        {
            foreach( $list as $row )
            {
                if( !is_array( $row ) )
                {
                    continue ;
                }

                $key  = $row[ Schema::_KEY ] ?? null ;
                $name = $row[ Schema::NAME ] ?? null ;

                if( !is_string( $key ) || !is_string( $name ) )
                {
                    continue ;
                }

                if( !str_starts_with( $name , self::TEST_NAME_PREFIX ) )
                {
                    continue ;
                }

                if( isset( $deleted[ $key ] ) )
                {
                    continue ;
                }

                $this->deleteTestService( $io , $client , $key , $deleted ) ;
            }
        }

        if( empty( $deleted ) )
        {
            $io->writeln( '  <comment>·</comment> nothing to delete' ) ;
        }
    }

    /**
     * Deletes a single test service by `_key` and reports the outcome.
     * Records the key in `$deleted` so the sweep does not retry a
     * service already handled by the targeted pass.
     */
    private function deleteTestService( SymfonyStyle $io , Client $client , string $key , array &$deleted ) :void
    {
        $path   = "/me/services/$key" ;
        $status = $this->apiDeleteStatus( $client , $path ) ;

        if( $status >= 200 && $status < 300 )
        {
            $io->writeln( "  <info>✓</info> deleted test service ($path)" ) ;
            $deleted[ $key ] = true ;
        }
        elseif( $status === HttpStatusCode::NOT_FOUND )
        {
            $io->writeln( "  <comment>·</comment> test service already gone ($path → 404)" ) ;
            $deleted[ $key ] = true ;
        }
        else
        {
            $io->writeln( "  <error>✗</error> test service cleanup returned $status ($path)" ) ;
        }
    }

    /**
     * Step 1 — `POST /me/services` with the role-inherited policy.
     *
     * **Regression core.** Before commit `e8acbabcf`, this call returned
     * `403 Forbidden` for any non-superadmin caller because the role →
     * policy materialisation in `rbac` was missing.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep1( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 1 — POST /me/services with inherited policy' ) ;

        $suffix = (string) ( time() ) ;
        $body   =
        [
            Schema::NAME     => self::TEST_NAME_PREFIX . $suffix     ,
            Oihana::POLICIES => [ $state[ self::STATE_POLICY_KEY ] ] ,
        ] ;

        // apiPostVerbose returns a positional tuple [ result, status, raw ]
        // where `result` is already unwrapped from the JSON envelope's
        // `result` key. The keyfile + _key live directly on $result.
        [ $result , $status , $raw ] = $this->apiPostVerbose( $client , '/me/services' , $body ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "POST /me/services → $status" , $passed , $errors ) ;

        if( $status === 0 )
        {
            $io->writeln( "    <comment>· transport error: $raw</comment>" ) ;
        }
        elseif( !( $status >= 200 && $status < 300 ) )
        {
            $io->writeln( "    <comment>· raw response: $raw</comment>" ) ;
        }

        $serviceKey = is_array( $result ) ? ( $result[ Schema::_KEY ] ?? null ) : null ;
        [ $passed , $errors ] = $this->check( $io , is_string( $serviceKey ) , 'response carries the service _key' , $passed , $errors ) ;

        $keyfile = is_array( $result ) ? ( $result[ Oihana::KEYFILE ] ?? null ) : null ;
        $keyId   = is_array( $keyfile ) ? ( $keyfile[ Oihana::KEY_ID ] ?? null ) : null ;
        [ $passed , $errors ] = $this->check( $io , is_string( $keyId ) && $keyId !== '' , 'keyfile injected once with a keyId' , $passed , $errors ) ;

        if( is_string( $serviceKey ) )
        {
            $state[ self::STATE_SERVICE_KEY ]    = $serviceKey ;
            $state[ self::STATE_INITIAL_KEY_ID ] = is_string( $keyId ) ? $keyId : null ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 2 — `GET /me/services` lists the freshly-created service.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep2( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 2 — GET /me/services' ) ;

        if( !is_string( $state[ self::STATE_SERVICE_KEY ] ) )
        {
            $io->writeln( '  <error>✗</error> missing serviceKey from step 1' ) ;
            return [ $passed , $errors + 1 , $state ] ;
        }

        $list  = $this->apiGet( $client , '/me/services' ) ;
        $found = false ;

        if( is_array( $list ) )
        {
            foreach( $list as $row )
            {
                if( is_array( $row ) && ( $row[ Schema::_KEY ] ?? null ) === $state[ self::STATE_SERVICE_KEY ] )
                {
                    $found = true ;
                    break ;
                }
            }
        }

        [ $passed , $errors ] = $this->check( $io , $found , "list contains test service _key={$state[ self::STATE_SERVICE_KEY ]}" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 3 — `GET /me/services/{key}` returns the service.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep3( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 3 — GET /me/services/{key}' ) ;

        if( !is_string( $state[ self::STATE_SERVICE_KEY ] ) )
        {
            $io->writeln( '  <error>✗</error> missing serviceKey from step 1' ) ;
            return [ $passed , $errors + 1 , $state ] ;
        }

        $service = $this->apiGet( $client , "/me/services/{$state[ self::STATE_SERVICE_KEY ]}" ) ;
        $key     = is_array( $service ) ? ( $service[ Schema::_KEY ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , $key === $state[ self::STATE_SERVICE_KEY ] , 'GET single service returns the right _key' , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 4 — `PATCH /me/services/{key}` updates the service name.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep4( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 4 — PATCH /me/services/{key} (rename)' ) ;

        if( !is_string( $state[ self::STATE_SERVICE_KEY ] ) )
        {
            $io->writeln( '  <error>✗</error> missing serviceKey from step 1' ) ;
            return [ $passed , $errors + 1 , $state ] ;
        }

        $newName = self::TEST_NAME_PREFIX . 'renamed_' . ( time() ) ;
        $status  = $this->apiPatchStatus( $client , "/me/services/{$state[ self::STATE_SERVICE_KEY ]}" , [ Schema::NAME => $newName ] ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "PATCH /me/services/{$state[ self::STATE_SERVICE_KEY ]} → $status" , $passed , $errors ) ;

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 5 — `POST /me/services/{key}/rotate-key` returns a new keyfile.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep5( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 5 — POST /me/services/{key}/rotate-key' ) ;

        if( !is_string( $state[ self::STATE_SERVICE_KEY ] ) )
        {
            $io->writeln( '  <error>✗</error> missing serviceKey from step 1' ) ;
            return [ $passed , $errors + 1 , $state ] ;
        }

        [ $result , $status , $raw ] = $this->apiPostVerbose( $client , "/me/services/{$state[ self::STATE_SERVICE_KEY ]}/rotate-key" , [] ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "rotate-key → $status" , $passed , $errors ) ;

        if( $status === 0 )
        {
            $io->writeln( "    <comment>· transport error: $raw</comment>" ) ;
        }

        $keyfile = is_array( $result ) ? ( $result[ Oihana::KEYFILE ] ?? null ) : null ;
        $keyId   = is_array( $keyfile ) ? ( $keyfile[ Oihana::KEY_ID ] ?? null ) : null ;

        [ $passed , $errors ] = $this->check( $io , is_string( $keyId ) && $keyId !== '' , 'rotated keyfile carries a keyId' , $passed , $errors ) ;

        if( is_string( $keyId ) && is_string( $state[ self::STATE_INITIAL_KEY_ID ] ?? null ) )
        {
            [ $passed , $errors ] = $this->check( $io , $keyId !== $state[ self::STATE_INITIAL_KEY_ID ] , 'rotated keyId differs from the initial keyId' , $passed , $errors ) ;
            $state[ self::STATE_ROTATED_KEY_ID ] = $keyId ;
        }

        return [ $passed , $errors , $state ] ;
    }

    /**
     * Step 6 — `DELETE /me/services/{key}` removes the service ; the
     * follow-up `GET` returns `404`.
     *
     * @return array{0: int, 1: int, 2: array<string,mixed>}
     */
    protected function runStep6( SymfonyStyle $io , Client $client , array $state , int $passed , int $errors ) :array
    {
        $io->section( 'Step 6 — DELETE /me/services/{key}' ) ;

        if( !is_string( $state[ self::STATE_SERVICE_KEY ] ) )
        {
            $io->writeln( '  <error>✗</error> missing serviceKey from step 1' ) ;
            return [ $passed , $errors + 1 , $state ] ;
        }

        $status = $this->apiDeleteStatus( $client , "/me/services/{$state[ self::STATE_SERVICE_KEY ]}" ) ;

        [ $passed , $errors ] = $this->check( $io , $status >= 200 && $status < 300 , "DELETE /me/services/{$state[ self::STATE_SERVICE_KEY ]} → $status" , $passed , $errors ) ;

        // Follow-up GET returns 404 — the cleanup phase will skip
        // because the service is already gone.
        [ , $code , ] = $this->apiGetVerbose( $client , "/me/services/{$state[ self::STATE_SERVICE_KEY ]}" ) ;

        [ $passed , $errors ] = $this->check( $io , $code === HttpStatusCode::NOT_FOUND , "follow-up GET returns 404 (got $code)" , $passed , $errors ) ;

        // Mark the service as already deleted so cleanup does not retry.
        $state[ self::STATE_SERVICE_KEY ] = null ;

        return [ $passed , $errors , $state ] ;
    }

    // =========================================================================
    // Private — helpers
    // =========================================================================

}
