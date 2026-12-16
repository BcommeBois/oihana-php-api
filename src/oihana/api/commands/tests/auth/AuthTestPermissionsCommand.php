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
 * Full integration test for permission CRUD + role/scope attachment + MODE_PERMISSION guard.
 *
 * Performs real HTTP calls to the API using a PKCE access token to test:
 *
 * - POST   /permissions                                   (create with object, action, subject, isPartOf, description)
 * - GET    /permissions?limit=N                           (list)
 * - GET    /permissions/{id}                              (detail, skin=FULL)
 * - DELETE /permissions/{id}                              (delete)
 * - POST   /policies/{id}/permissions/{permId}              (attach + MODE_PERMISSION guard)
 * - DELETE /policies/{id}/permissions/{permId}              (detach)
 * - POST   /roles/{id}/permissions/{permId}               (attach + MODE_PERMISSION guard)
 * - DELETE /roles/{id}/permissions/{permId}               (detach)
 * - 403 check: attempt to assign an unowned permission → MODE_PERMISSION refuses.
 *
 * Permissions are immutable by design (no PATCH route). To change a permission
 * one must delete and recreate it — this command does not test PATCH for
 * permissions.
 *
 * All test data is cleaned up at the end.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:test:permissions --token <access_token>
 * bin/console.php command:auth:test:permissions --token <access_token> --url https://my-api.localhost
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestPermissionsCommand extends Kernel
{
    /**
     * Creates a new AuthTestPermissionsCommand instance.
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

        $io->title( 'Permissions Integration Test' ) ;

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
            // Step 0 : Verify authentication + find API key
            // ========================================================

            $io->section( 'Step 0 — Verify authentication' ) ;

            $me = $this->apiGet( $client , '/me' ) ;

            if( !$me )
            {
                $io->error( 'Authentication failed — check your access token' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->writeln( "  <info>✓</info> Authenticated as <comment>" . ( $me[ 'name' ] ?? 'unknown' ) . "</comment>" ) ;

            $apisList = $this->apiGet( $client , '/apis?limit=1' ) ;
            $apiKey   = !empty( $apisList ) ? ( $apisList[0][ '_key' ] ?? null ) : null ;

            if( !$apiKey )
            {
                $io->error( 'No API found — cannot create test permissions' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->writeln( "  <info>✓</info> API: <comment>" . ( $apisList[0][ 'name' ] ?? $apiKey ) . "</comment>" ) ;

            // ========================================================
            // Step 1 : POST /permissions — create with every property
            // ========================================================
            //
            // isPartOf is deliberately OMITTED from the payload: the
            // PermissionsController must fall back on the active API identifier
            // declared in `[auth.api]` config and resolve it to the ArangoDB
            // `_key` of the corresponding apis document. This is the standard
            // path for the mono-API UI (NextJS admin).
            // ========================================================

            $io->section( 'Step 1 — POST /permissions (no isPartOf — fallback on [auth.api] identifier)' ) ;

            $suffix     = bin2hex( random_bytes( 4 ) ) ;
            $testObject = "/__test_permissions_$suffix" ;
            $testAction = 'GET' ;

            $permBody =
            [
                'object'      => $testObject ,
                'action'      => $testAction ,
                'subject'     => "__test_permissions_$suffix:read" ,
                // isPartOf omitted on purpose
                'description' =>
                [
                    'fr' => 'Permission de test créée par command:auth:test:permissions' ,
                    'en' => 'Integration test permission created by command:auth:test:permissions' ,
                ] ,
            ] ;

            [ $perm , $status , $raw ] = $this->apiPostVerbose( $client , '/permissions' , $permBody ) ;
            $permKey = $perm[ '_key' ] ?? null ;

            [ $passed , $errors ] = $this->check( $io , $perm , "POST /permissions (status=$status)" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $permKey !== null , '_key returned in response' , $passed , $errors ) ;

            if( !$permKey )
            {
                $io->writeln( "  <comment>  request body:</comment> " . json_encode( $permBody , JSON_UNESCAPED_SLASHES ) ) ;
                $io->writeln( "  <comment>  response body:</comment> $raw" ) ;
                $io->error( 'Cannot continue — permission creation failed' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $cleanup[] = [ 'DELETE' , "/permissions/$permKey" ] ;

            [ $passed , $errors ] = $this->check( $io , ( $perm[ 'object'  ] ?? null ) === $permBody[ 'object'  ] , 'object persisted'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $perm[ 'action'  ] ?? null ) === $permBody[ 'action'  ] , 'action persisted'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $perm[ 'subject' ] ?? null ) === $permBody[ 'subject' ] , 'subject persisted' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $perm[ 'description' ] ?? null , $permBody[ 'description' ] ) , 'description persisted (i18n fr/en)' , $passed , $errors ) ;

            // Prove the fallback actually hooked the permission to the active API
            // via the api_has_permissions edge (surfaced in skin=FULL under `domain`).
            $domain = $perm[ 'domain' ] ?? null ;
            [ $passed , $errors ] = $this->check( $io , !empty( $domain ) , "isPartOf fallback resolved — domain hydrated from api_has_permissions edge ($domain)" , $passed , $errors ) ;

            // ========================================================
            // Step 2 : GET /permissions/{id} — full skin
            // ========================================================

            $io->section( 'Step 2 — GET /permissions/{id}' ) ;

            $permFull = $this->apiGet( $client , "/permissions/$permKey" ) ;

            [ $passed , $errors ] = $this->check( $io , $permFull , "GET /permissions/$permKey" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $permFull[ 'object'  ] ?? null ) === $permBody[ 'object'  ] , 'object matches create'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $permFull[ 'action'  ] ?? null ) === $permBody[ 'action'  ] , 'action matches create'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $permFull[ 'subject' ] ?? null ) === $permBody[ 'subject' ] , 'subject matches create' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $permFull[ 'description' ] ?? null , $permBody[ 'description' ] ) , 'description matches create (i18n fr/en)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , !empty( $permFull[ 'created' ] ) , 'created timestamp set' , $passed , $errors ) ;

            // ========================================================
            // Step 3 : GET /permissions (list)
            // ========================================================

            $io->section( 'Step 3 — GET /permissions (list)' ) ;

            $permsList = $this->apiGet( $client , '/permissions?limit=100' ) ;

            $listIsArray = is_array( $permsList ) ;
            [ $passed , $errors ] = $this->check( $io , $listIsArray , 'GET /permissions returns array' , $passed , $errors ) ;

            if( $listIsArray )
            {
                $foundInList = false ;

                foreach( $permsList as $row )
                {
                    if( ( $row[ '_key' ] ?? null ) === $permKey )
                    {
                        $foundInList = true ;
                        break ;
                    }
                }

                [ $passed , $errors ] = $this->check( $io , $foundInList , 'created permission appears in list' , $passed , $errors ) ;
            }

            // ========================================================
            // Step 4 : MODE_PERMISSION guard — 403 on unowned permission
            // ========================================================
            //
            // The permission we just created has object=$testObject + action=GET.
            // The caller does not own this {object, action} pair in their Casbin
            // implicit permissions (it was created seconds ago and never granted
            // to any of their roles). Any attempt to attach it to a policy or a
            // role should be refused with 403 by validatePermissionAssignment.
            // ========================================================

            $io->section( 'Step 4 — MODE_PERMISSION guard (expect 403 on unowned permission)' ) ;

            $guardPolicy = $this->apiPost( $client , '/policies' , [ 'name' => "__test_policy_guard_$suffix" , 'color' => '#FF0000' ] ) ;
            $guardPolicyKey = $guardPolicy[ '_key' ] ?? null ;

            [ $passed , $errors ] = $this->check( $io , $guardPolicyKey !== null , 'create helper policy for guard test' , $passed , $errors ) ;

            if( $guardPolicyKey )
            {
                $cleanup[] = [ 'DELETE' , "/policies/$guardPolicyKey" ] ;

                $guardStatus = $this->apiPostStatus( $client , "/policies/$guardPolicyKey/permissions/$permKey" , [] ) ;
                [ $passed , $errors ] = $this->check( $io , $guardStatus === 403 , "POST /policies/$guardPolicyKey/permissions/$permKey → 403 (got $guardStatus)" , $passed , $errors ) ;
            }

            $rolesList = $this->apiGet( $client , '/roles?limit=10' ) ;
            $guardRoleKey = null ;

            if( is_array( $rolesList ) )
            {
                foreach( $rolesList as $role )
                {
                    if( !( $role[ 'system' ] ?? false ) && !( $role[ 'protected' ] ?? false ) )
                    {
                        $guardRoleKey = $role[ '_key' ] ?? null ;
                        break ;
                    }
                }
            }

            if( $guardRoleKey )
            {
                $guardStatus = $this->apiPostStatus( $client , "/roles/$guardRoleKey/permissions/$permKey" , [] ) ;
                [ $passed , $errors ] = $this->check( $io , $guardStatus === 403 , "POST /roles/$guardRoleKey/permissions/$permKey → 403 (got $guardStatus)" , $passed , $errors ) ;
            }
            else
            {
                $io->writeln( '  <comment>·</comment> No non-system role available — skipping role guard test' ) ;
            }

            // ========================================================
            // Step 5 : Attach an owned permission to a policy (happy path)
            // ========================================================
            //
            // Pick a permission already granted to the caller via /me/permissions/effective
            // so MODE_PERMISSION lets the assignment through.
            // ========================================================

            $io->section( 'Step 5 — Attach owned permission to a policy (happy path)' ) ;

            $myPerms = $this->apiGet( $client , '/me/permissions/effective' ) ;
            $ownedPermKey = $this->pickOwnedPermissionKey( $client , $myPerms ) ;

            [ $passed , $errors ] = $this->check( $io , $ownedPermKey !== null , 'resolve an owned permission via /me/permissions/effective' , $passed , $errors ) ;

            if( $guardPolicyKey && $ownedPermKey )
            {
                $edge = $this->apiPost( $client , "/policies/$guardPolicyKey/permissions/$ownedPermKey" , [] ) ;
                [ $passed , $errors ] = $this->check( $io , $edge !== null , "POST /policies/$guardPolicyKey/permissions/$ownedPermKey" , $passed , $errors ) ;

                if( $edge !== null )
                {
                    $cleanup[] = [ 'DELETE' , "/policies/$guardPolicyKey/permissions/$ownedPermKey" ] ;

                    $policyFull = $this->apiGet( $client , "/policies/$guardPolicyKey" ) ;
                    $policyPerms = $policyFull[ 'permissions' ] ?? [] ;
                    [ $passed , $errors ] = $this->check( $io , count( $policyPerms ) >= 1 , 'policy now exposes the attached permission' , $passed , $errors ) ;

                    // Detach immediately to test the delete path
                    $detached = $this->apiDelete( $client , "/policies/$guardPolicyKey/permissions/$ownedPermKey" ) ;
                    [ $passed , $errors ] = $this->check( $io , $detached , "DELETE /policies/$guardPolicyKey/permissions/$ownedPermKey" , $passed , $errors ) ;

                    // Cleanup entry no longer needed
                    $cleanup = $this->dropCleanup( $cleanup , 'DELETE' , "/policies/$guardPolicyKey/permissions/$ownedPermKey" ) ;
                }
            }

            // ========================================================
            // Step 6 : Attach an owned permission to a role (happy path)
            // ========================================================

            $io->section( 'Step 6 — Attach owned permission to a role (happy path)' ) ;

            if( $guardRoleKey && $ownedPermKey )
            {
                $edge = $this->apiPost( $client , "/roles/$guardRoleKey/permissions/$ownedPermKey" , [] ) ;

                if( $edge !== null )
                {
                    $cleanup[] = [ 'DELETE' , "/roles/$guardRoleKey/permissions/$ownedPermKey" ] ;
                    [ $passed , $errors ] = $this->check( $io , true , "POST /roles/$guardRoleKey/permissions/$ownedPermKey" , $passed , $errors ) ;

                    $detached = $this->apiDelete( $client , "/roles/$guardRoleKey/permissions/$ownedPermKey" ) ;
                    [ $passed , $errors ] = $this->check( $io , $detached , "DELETE /roles/$guardRoleKey/permissions/$ownedPermKey" , $passed , $errors ) ;

                    $cleanup = $this->dropCleanup( $cleanup , 'DELETE' , "/roles/$guardRoleKey/permissions/$ownedPermKey" ) ;
                }
                else
                {
                    // Attachment may 409 if the role already has this permission — still informative
                    $io->writeln( "  <comment>·</comment> POST /roles/$guardRoleKey/permissions/$ownedPermKey returned null (role may already hold it)" ) ;
                }
            }

            // ========================================================
            // Step 7 : DELETE /permissions/{id} — final cycle
            // ========================================================

            $io->section( 'Step 7 — DELETE /permissions/{id}' ) ;

            [ $deleteResult , $deleteStatus , $deleteRaw ] = $this->apiDeleteVerbose( $client , "/permissions/$permKey" ) ;
            $deleted = $deleteStatus >= 200 && $deleteStatus < 300 ;

            [ $passed , $errors ] = $this->check( $io , $deleted , "DELETE /permissions/$permKey (status=$deleteStatus)" , $passed , $errors ) ;

            // The Arango DELETE query returns OLD — the removed document. If OLD is empty,
            // the delete was a silent no-op (filter matched nothing), which is the real bug
            // rather than any cache staleness.
            $hasOld = $this->deleteReturnedOld( $deleteResult ) ;
            [ $passed , $errors ] = $this->check( $io , $hasOld , 'DELETE response contains the OLD document (proof of actual removal)' , $passed , $errors ) ;

            if( !$hasOld )
            {
                $io->writeln( "  <comment>  DELETE body:</comment> " . substr( $deleteRaw , 0 , 400 ) ) ;
            }

            if( $deleted )
            {
                $cleanup = $this->dropCleanup( $cleanup , 'DELETE' , "/permissions/$permKey" ) ;

                // A deleted resource is considered gone if either:
                //   - GET returns 404 (strict REST convention), OR
                //   - GET returns 200 with result=null (current DocumentsController convention).
                [ $afterDoc , $afterStatus ] = $this->apiGetVerbose( $client , "/permissions/$permKey" ) ;
                $gone = $afterStatus === 404 || ( $afterStatus === 200 && $afterDoc === null ) ;

                [ $passed , $errors ] = $this->check( $io , $gone , "GET /permissions/$permKey after delete → resource is gone (status=$afterStatus)" , $passed , $errors ) ;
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
    // surface (see Phase 1d follow-up).
    // =========================================================================

}
