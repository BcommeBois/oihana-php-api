<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;

use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

/**
 * Full integration test for policies CRUD + mutability + protection + permission attachment.
 *
 * Unlike permissions (which are immutable), policies are fully mutable: name,
 * description (i18n), color are editable via PATCH. This command exercises the
 * entire lifecycle against the live API using a PKCE access token:
 *
 * - POST   /policies                                   (create with name, color, description i18n)
 * - GET    /policies/{id}                              (read back, skin=FULL)
 * - GET    /policies?limit=N                           (list)
 * - PATCH  /policies/{id}                              (update name + color + description, verify modified timestamp)
 * - POST   /policies/{id}/permissions/{permId}         (attach a permission owned by the caller)
 * - DELETE /policies/{id}/permissions/{permId}         (detach)
 * - GET    /policies/{id}/services                     (inverse view : the services the policy is attached to,
 *                                                        also read as `services[]` under skin=FULL)
 * - Protection enforcement on `protected: true` policies (create, DELETE → 403, PATCH unprotect, DELETE → 200)
 * - DELETE /policies/{id}                              (final cycle + verify gone)
 *
 * All resources are cleaned up at the end through a reverse-ordered list.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:test:policies --token <access_token>
 * bin/console.php command:auth:test:policies --token <access_token> --url https://my-api.localhost
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestPoliciesCommand extends Kernel
{
    /**
     * Creates a new AuthTestPoliciesCommand instance.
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

    use ApiClientTrait     ,
        ApiAssertionsTrait ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Policies Integration Test' ) ;

        $client = $this->buildApiClient( $input , $io ) ;

        if( $client === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $cleanup = [] ;
        $errors  = 0 ;
        $passed  = 0 ;

        try
        {
            // ========================================================
            // Step 0 : Verify authentication
            // ========================================================

            $io->section( 'Step 0 — Verify authentication' ) ;

            $me = $this->apiGet( $client , '/me' ) ;

            if( !$me )
            {
                $io->error( 'Authentication failed — check your access token' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->writeln( "  <info>✓</info> Authenticated as <comment>" . ( $me[ 'name' ] ?? 'unknown' ) . "</comment>" ) ;

            // ========================================================
            // Step 1 : POST /policies — create with full payload
            // ========================================================

            $io->section( 'Step 1 — POST /policies (full payload)' ) ;

            $suffix = bin2hex( random_bytes( 4 ) ) ;

            $policyBody =
            [
                'name'        => "__test_policies_$suffix" ,
                'color'       => '#3B82F6' , // blue-500
                'description' =>
                [
                    'fr' => 'Policy de test créé par command:auth:test:policies' ,
                    'en' => 'Integration test policy created by command:auth:test:policies' ,
                ] ,
            ] ;

            [ $policy , $status , $raw ] = $this->apiPostVerbose( $client , '/policies' , $policyBody ) ;
            $policyKey = $policy[ '_key' ] ?? null ;

            [ $passed , $errors ] = $this->check( $io , $policy , "POST /policies (status=$status)" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $policyKey !== null , '_key returned in response' , $passed , $errors ) ;

            if( !$policyKey )
            {
                $io->writeln( "  <comment>  request body:</comment> " . json_encode( $policyBody , JSON_UNESCAPED_SLASHES ) ) ;
                $io->writeln( "  <comment>  response body:</comment> $raw" ) ;
                $io->error( 'Cannot continue — policy creation failed' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $cleanup[] = [ 'DELETE' , "/policies/$policyKey" ] ;

            [ $passed , $errors ] = $this->check( $io , ( $policy[ 'name'  ] ?? null ) === $policyBody[ 'name'  ] , 'name persisted'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $policy[ 'color' ] ?? null ) === $policyBody[ 'color' ] , 'color persisted' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $policy[ 'description' ] ?? null , $policyBody[ 'description' ] ) , 'description persisted (i18n fr/en)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $policy[ 'system'    ] ?? null ) === false , 'system defaults to false'    , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $policy[ 'protected' ] ?? null ) === false , 'protected defaults to false' , $passed , $errors ) ;

            // ========================================================
            // Step 2 : GET /policies/{id} — full skin read-back
            // ========================================================

            $io->section( 'Step 2 — GET /policies/{id}' ) ;

            $policyFull = $this->apiGet( $client , "/policies/$policyKey" ) ;

            [ $passed , $errors ] = $this->check( $io , $policyFull , "GET /policies/$policyKey" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $policyFull[ 'name'  ] ?? null ) === $policyBody[ 'name'  ] , 'name matches create'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $policyFull[ 'color' ] ?? null ) === $policyBody[ 'color' ] , 'color matches create' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $policyFull[ 'description' ] ?? null , $policyBody[ 'description' ] ) , 'description matches create (i18n fr/en)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , !empty( $policyFull[ 'created' ] ) , 'created timestamp set' , $passed , $errors ) ;

            $originalModified = $policyFull[ 'modified' ] ?? null ;

            // ========================================================
            // Step 3 : GET /policies (list)
            // ========================================================

            $io->section( 'Step 3 — GET /policies (list)' ) ;

            $policiesList = $this->apiGet( $client , '/policies?limit=100' ) ;

            $listIsArray = is_array( $policiesList ) ;
            [ $passed , $errors ] = $this->check( $io , $listIsArray , 'GET /policies returns array' , $passed , $errors ) ;

            if( $listIsArray )
            {
                $foundInList = false ;

                foreach( $policiesList as $row )
                {
                    if( ( $row[ '_key' ] ?? null ) === $policyKey )
                    {
                        $foundInList = true ;
                        break ;
                    }
                }

                [ $passed , $errors ] = $this->check( $io , $foundInList , 'created policy appears in list' , $passed , $errors ) ;
            }

            // ========================================================
            // Step 4 : PATCH /policies/{id} — update every mutable field
            // ========================================================

            $io->section( 'Step 4 — PATCH /policies/{id} (update name + color + description)' ) ;

            // Ensure some time passes so the `modified` timestamp moves forward observably.
            // ArangoDB timestamps are millisecond-precise; a short sleep is safer than assuming
            // the test host produces distinct values within the same millisecond.
            usleep( 1_100_000 ) ; // 1.1s

            $patchBody =
            [
                'name'        => "__test_policies_{$suffix}_patched" ,
                'color'       => '#F59E0B' , // amber-500
                'description' =>
                [
                    'fr' => 'Policy patché' ,
                    'en' => 'Patched scope' ,
                ] ,
            ] ;

            [ $patched , $patchStatus , $patchRaw ] = $this->apiPatchVerbose( $client , "/policies/$policyKey" , $patchBody ) ;
            [ $passed , $errors ] = $this->check( $io , $patched !== null , "PATCH /policies/$policyKey (status=$patchStatus)" , $passed , $errors ) ;

            if( $patched === null )
            {
                $io->writeln( "  <comment>  response body:</comment> " . substr( $patchRaw , 0 , 400 ) ) ;
            }

            $policyAfter = $this->apiGet( $client , "/policies/$policyKey" ) ;

            [ $passed , $errors ] = $this->check( $io , ( $policyAfter[ 'name'  ] ?? null ) === $patchBody[ 'name'  ] , 'name updated in GET'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $policyAfter[ 'color' ] ?? null ) === $patchBody[ 'color' ] , 'color updated in GET' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $policyAfter[ 'description' ] ?? null , $patchBody[ 'description' ] ) , 'description updated in GET (i18n fr/en)' , $passed , $errors ) ;

            $newModified = $policyAfter[ 'modified' ] ?? null ;
            [ $passed , $errors ] = $this->check( $io , $newModified !== null && $newModified !== $originalModified , 'modified timestamp advanced on PATCH' , $passed , $errors ) ;

            // ========================================================
            // Step 5 : Attach an owned permission (happy path)
            // ========================================================

            $io->section( 'Step 5 — Attach owned permission to policy (happy path)' ) ;

            $myPerms      = $this->apiGet( $client , '/me/permissions/effective' ) ;
            $ownedPermKey = $this->pickOwnedPermissionKey( $client , $myPerms ) ;

            [ $passed , $errors ] = $this->check( $io , $ownedPermKey !== null , 'resolve an owned permission via /me/permissions/effective' , $passed , $errors ) ;

            if( $ownedPermKey )
            {
                $edge = $this->apiPost( $client , "/policies/$policyKey/permissions/$ownedPermKey" , [] ) ;

                if( $edge !== null )
                {
                    $cleanup[] = [ 'DELETE' , "/policies/$policyKey/permissions/$ownedPermKey" ] ;

                    [ $passed , $errors ] = $this->check( $io , true , "POST /policies/$policyKey/permissions/$ownedPermKey" , $passed , $errors ) ;

                    $policyWithPerm  = $this->apiGet( $client , "/policies/$policyKey" ) ;
                    $permsHydrated  = $policyWithPerm[ 'permissions' ] ?? [] ;
                    [ $passed , $errors ] = $this->check( $io , is_array( $permsHydrated ) && count( $permsHydrated ) >= 1 , 'policy now exposes attached permission in skin=FULL' , $passed , $errors ) ;

                    $detached = $this->apiDelete( $client , "/policies/$policyKey/permissions/$ownedPermKey" ) ;
                    [ $passed , $errors ] = $this->check( $io , $detached , "DELETE /policies/$policyKey/permissions/$ownedPermKey" , $passed , $errors ) ;

                    $cleanup = $this->dropCleanup( $cleanup , 'DELETE' , "/policies/$policyKey/permissions/$ownedPermKey" ) ;
                }
                else
                {
                    $io->writeln( "  <comment>·</comment> POST /policies/$policyKey/permissions/$ownedPermKey returned null (edge may already exist)" ) ;
                }
            }

            // ========================================================
            // Step 6 : Server-side enforcement of system / protected on POST
            // ========================================================
            //
            // Policies that carry `system: true` or `protected: true` cannot be
            // created from the HTTP surface by design — policies.php declares
            // `Prop::SYSTEM` and `Prop::PROTECTED` as server-written values
            // forced to `false` on POST, and neither field is exposed in the
            // PATCH payload. This is an intentional invariant: system policies
            // can only be introduced through the seed or an admin CLI command,
            // so the HTTP guard in PoliciesController::checkProtection() is never
            // reachable via this route.
            //
            // The check below proves the enforcement works: even if a caller
            // sneaks `system: true` + `protected: true` into the POST body,
            // the returned document is neutralised to `false/false`.
            // ========================================================

            $io->section( 'Step 6 — Server-side enforcement of system/protected on POST' ) ;

            $sneakBody =
            [
                'name'      => "__test_policies_{$suffix}_sneak" ,
                'color'     => '#EF4444' ,
                'system'    => true ,
                'protected' => true ,
            ] ;

            [ $sneakPolicy ] = $this->apiPostVerbose( $client , '/policies' , $sneakBody ) ;
            $sneakKey      = $sneakPolicy[ '_key' ] ?? null ;

            [ $passed , $errors ] = $this->check( $io , $sneakKey !== null , 'POST /policies with sneaky system+protected body' , $passed , $errors ) ;

            if( $sneakKey )
            {
                $cleanup[] = [ 'DELETE' , "/policies/$sneakKey" ] ;

                [ $passed , $errors ] = $this->check( $io , ( $sneakPolicy[ 'system'    ] ?? null ) === false , 'server forced system=false despite body'    , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $sneakPolicy[ 'protected' ] ?? null ) === false , 'server forced protected=false despite body' , $passed , $errors ) ;

                // Since the policy is not actually protected, DELETE must succeed.
                $cleanupDelete = $this->apiDelete( $client , "/policies/$sneakKey" ) ;
                [ $passed , $errors ] = $this->check( $io , $cleanupDelete , 'DELETE succeeds (scope was neutralised, not protected)' , $passed , $errors ) ;

                $cleanup = $this->dropCleanup( $cleanup , 'DELETE' , "/policies/$sneakKey" ) ;
            }

            // ========================================================
            // Step 6b : Cascade purge prep — attach the test policy to a service
            // ========================================================
            //
            // Creates a test M2M service and attaches the test policy to it
            // via `service_has_policies`. The attachment materialises Casbin
            // tuples (`p, <serviceId>, <domain>, <obj>, <act>, <effect>`) per
            // permission currently held by the policy. After the DELETE in
            // Step 7 the cascade must purge both the edge AND the derived
            // Casbin tuples — validated right after the DELETE by re-reading
            // the service with skin=FULL and asserting the policy is gone.
            // ========================================================

            $io->section( 'Step 6b — Cascade purge prep (create test service + attach policy)' ) ;

            // Resolve the first API _key — the APIS_HAS_API validator expects
            // an Arango _key on the `isPartOf` field (unlike permissions which
            // accept an identifier string thanks to the ApiResolverTrait
            // pre-normalisation).
            $apisList = $this->apiGet( $client , '/apis?limit=1' ) ;
            $apiKey   = is_array( $apisList ) && count( $apisList ) > 0 ? ( $apisList[ 0 ][ '_key' ] ?? null ) : null ;

            // `owner` is required on POST /services (USERS_HAS_USER rule)
            // and the level-hierarchy guard refuses self-ownership when the
            // caller is a superadmin (`actor.level >= owner.level` rejects
            // the equality case). Create an ephemeral test user — same
            // pattern as command:auth:test:services:full — so the owner
            // sits below the caller in the hierarchy. `sendInvitation: false`
            // keeps the IdP out of the loop : no email, no invitation row.
            $userSuffix = bin2hex( random_bytes( 4 ) ) ;
            $userBody   =
            [
                'givenName'      => 'Test'                                                ,
                'familyName'     => "Policies$userSuffix"                                 ,
                'email'          => "__test_policies_{$userSuffix}_owner@example.com"     ,
                'sendInvitation' => false                                                 ,
            ] ;

            $createdUser = $this->apiPost( $client , '/users' , $userBody ) ;
            $ownerKey    = is_array( $createdUser ) ? ( $createdUser[ '_key' ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , is_string( $ownerKey ) , 'POST /users → ephemeral test user created (service owner)' , $passed , $errors ) ;

            if( is_string( $ownerKey ) )
            {
                $cleanup[] = [ 'DELETE' , "/users/$ownerKey" ] ;
            }

            $testServiceBody =
            [
                'name'  => "__test_policies_{$suffix}_service" ,
                'owner' => $ownerKey                           ,
            ] ;

            if( $apiKey )
            {
                $testServiceBody[ 'isPartOf' ] = $apiKey ;
            }

            [ $testService , $serviceStatus , $serviceRaw ] = $this->apiPostVerbose( $client , '/services' , $testServiceBody ) ;
            $serviceKey = $testService[ '_key' ] ?? null ;

            [ $passed , $errors ] = $this->check( $io , $serviceKey !== null , "POST /services (status=$serviceStatus)" , $passed , $errors ) ;

            $cascadePrepOk = false ;

            if( $serviceKey )
            {
                $cleanup[] = [ 'DELETE' , "/services/$serviceKey" ] ;

                $attachStatus = $this->apiPostStatus( $client , "/services/$serviceKey/policies/$policyKey" , [] ) ;
                $attached     = $attachStatus >= 200 && $attachStatus < 300 ;

                [ $passed , $errors ] = $this->check( $io , $attached , "POST /services/$serviceKey/policies/$policyKey (attach test policy, status=$attachStatus)" , $passed , $errors ) ;

                if( $attached )
                {
                    $cleanup[] = [ 'DELETE' , "/services/$serviceKey/policies/$policyKey" ] ;

                    // Small pause to let ArangoDB settle the edge + avoid the
                    // per-IP rate limiter that bites when the test fires many
                    // writes back-to-back.
                    usleep( 500_000 ) ;

                    $serviceFull     = $this->apiGet( $client , "/services/$serviceKey?skin=full" ) ;
                    $servicePolicies = $serviceFull[ 'policies' ] ?? null ;
                    $found           = is_array( $servicePolicies ) && $this->containsKey( $servicePolicies , $policyKey ) ;

                    [ $passed , $errors ] = $this->check( $io , $found , '/services/{id}?skin=full contains the attached test policy (sanity check pre-DELETE)' , $passed , $errors ) ;

                    if( !$found )
                    {
                        $io->writeln( "  <comment>  service.policies shape:</comment> " . json_encode( $servicePolicies , JSON_UNESCAPED_SLASHES ) ) ;
                    }

                    // The same attachment read from the other end : the services
                    // that depend on the policy, through the dedicated route and
                    // through the `services[]` projection of the policy itself.

                    $policyId       = is_string( $policyKey  ) ? $policyKey  : '' ;
                    $serviceId      = is_string( $serviceKey ) ? $serviceKey : '' ;
                    $policyServices = $this->apiGet( $client , "/policies/$policyId/services" ) ;
                    $listed         = is_array( $policyServices ) && $this->containsKey( $policyServices , $serviceId ) ;

                    [ $passed , $errors ] = $this->check( $io , $listed , 'GET /policies/{id}/services lists the attached test service' , $passed , $errors ) ;

                    if( !$listed )
                    {
                        $io->writeln( "  <comment>  policy services shape:</comment> " . json_encode( $policyServices , JSON_UNESCAPED_SLASHES ) ) ;
                    }

                    // The list and its count live in two skins : `services[]` under
                    // `?skin=full`, `servicesCount` under `?skin=default` only — like
                    // `roles[]` / `rolesCount`. Each is read where it is projected, and
                    // the skin is always named : a single GET /policies/{id} falls back
                    // on `full` (SKIN_METHODS), which carries no count at all.

                    $policyWithServices = $this->apiGet( $client , "/policies/$policyId?skin=full" ) ;
                    $projectedServices  = is_array( $policyWithServices ) ? ( $policyWithServices[ 'services' ] ?? null ) : null ;
                    $projected          = is_array( $projectedServices ) && $this->containsKey( $projectedServices , $serviceId ) ;

                    [ $passed , $errors ] = $this->check( $io , $projected , '/policies/{id}?skin=full carries the test service in services[]' , $passed , $errors ) ;

                    if( !$projected )
                    {
                        $io->writeln( "  <comment>  policy services[] shape:</comment> " . json_encode( $projectedServices , JSON_UNESCAPED_SLASHES ) ) ;
                    }

                    $policyCounted = $this->apiGet( $client , "/policies/$policyId?skin=default" ) ;
                    $servicesCount = is_array( $policyCounted ) ? ( $policyCounted[ 'servicesCount' ] ?? null ) : null ;

                    [ $passed , $errors ] = $this->check
                    (
                        $io ,
                        is_int( $servicesCount ) && $servicesCount >= 1 ,
                        '/policies/{id}?skin=default counts the test service (servicesCount=' . json_encode( $servicesCount ) . ')' ,
                        $passed ,
                        $errors
                    ) ;

                    $cascadePrepOk = $found ;
                }
            }
            else
            {
                $io->writeln( "  <comment>  response body:</comment> " . substr( $serviceRaw , 0 , 400 ) ) ;
            }

            // ========================================================
            // Step 7 : DELETE /policies/{id} — final cycle + cascade purge check
            // ========================================================

            $io->section( 'Step 7 — DELETE /policies/{id}' ) ;

            [ $deleteResult , $deleteStatus , $deleteRaw ] = $this->apiDeleteVerbose( $client , "/policies/$policyKey" ) ;
            $deleted = $deleteStatus >= 200 && $deleteStatus < 300 ;

            [ $passed , $errors ] = $this->check( $io , $deleted , "DELETE /policies/$policyKey (status=$deleteStatus)" , $passed , $errors ) ;

            $hasOld = $this->deleteReturnedOld( $deleteResult ) ;
            [ $passed , $errors ] = $this->check( $io , $hasOld , 'DELETE response contains the OLD document (proof of actual removal)' , $passed , $errors ) ;

            if( !$hasOld )
            {
                $io->writeln( "  <comment>  DELETE body:</comment> " . substr( $deleteRaw , 0 , 400 ) ) ;
            }

            if( $deleted )
            {
                $cleanup = $this->dropCleanup( $cleanup , 'DELETE' , "/policies/$policyKey" ) ;

                [ $afterDoc , $afterStatus ] = $this->apiGetVerbose( $client , "/policies/$policyKey" ) ;
                $gone = $afterStatus === 404 || ( $afterStatus === 200 && $afterDoc === null ) ;

                [ $passed , $errors ] = $this->check( $io , $gone , "GET /policies/$policyKey after delete → resource is gone (status=$afterStatus)" , $passed , $errors ) ;

                // Cascade purge — deep integrity check. After the DELETE the
                // service_has_policies edge pointing to this policy must have
                // been purged automatically by the Policies.afterDelete listener
                // wired via CASCADE_EDGES. If the edge survived, the
                // service would still surface the deleted policy in its
                // skin=FULL hydration.
                if( $cascadePrepOk && $serviceKey )
                {
                    usleep( 500_000 ) ; // same settle / rate-limit pad as Step 6b

                    $serviceAfter    = $this->apiGet( $client , "/services/$serviceKey?skin=full" ) ;
                    $servicePolicies = $serviceAfter[ 'policies' ] ?? [] ;
                    $stillThere      = is_array( $servicePolicies ) && $this->containsKey( $servicePolicies , $policyKey ) ;

                    [ $passed , $errors ] = $this->check( $io , !$stillThere , '/services/{id}?skin=full no longer contains the deleted policy (service_has_policies edge purged)' , $passed , $errors ) ;

                    // Edge purged by cascade — drop the cleanup entry to keep
                    // the cleanup log readable.
                    $cleanup = $this->dropCleanup( $cleanup , 'DELETE' , "/services/$serviceKey/policies/$policyKey" ) ;
                }
            }
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error: ' . $e->getMessage() ) ;
            $errors++ ;
        }

        // ========================================================
        // Cleanup
        // ========================================================

        $io->section( 'Cleanup' ) ;

        foreach( array_reverse( $cleanup ) as [ $method , $path ] )
        {
            try
            {
                $response = $client->request( $method , $path ) ;
                $status   = $response->getStatusCode() ;
                $icon     = $status < 300 ? '<info>✓</info>' : '<comment>·</comment>' ;
                $io->writeln( "  $icon $method $path → $status" ) ;
            }
            catch( Throwable $e )
            {
                $io->writeln( "  <comment>·</comment> $method $path → " . $e->getMessage() ) ;
            }
        }

        // ========================================================
        // Summary
        // ========================================================

        $io->writeln( '' ) ;

        if( $errors === 0 )
        {
            $io->success( "All $passed tests passed!" ) ;
        }
        else
        {
            $io->warning( "$passed passed, $errors failed" ) ;
        }

        return $this->endCommand( $input , $output , $errors === 0 ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
    }

    // =========================================================================
    // Private — assertion + scenario helpers
    // =========================================================================
    //
    // Candidates for extraction into a shared `ApiAssertionsTrait` once
    // the same patterns are observed across the rest of the `auth:test:*`
    // surface (see Phase 1d follow-up). `containsKey` is currently unique
    // to this command — to be re-evaluated after the Lot B / Lot C scan.
    // =========================================================================

    /**
     * Check whether a list of hydrated documents contains the given `_key`.
     */
    private function containsKey( array $documents , string $targetKey ) :bool
    {
        foreach( $documents as $doc )
        {
            $key = is_array( $doc ) ? ( $doc[ '_key' ] ?? null ) : ( $doc->_key ?? null ) ;

            if( $key === $targetKey )
            {
                return true ;
            }
        }

        return false ;
    }

}
