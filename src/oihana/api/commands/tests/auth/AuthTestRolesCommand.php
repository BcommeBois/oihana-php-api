<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;

use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;
use oihana\api\controllers\auth\RolesController;
use oihana\api\enums\RoleName;

use oihana\arango\models\traits\ArangoTrait;
use oihana\auth\enums\RoleLevel;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use org\iso\ISO639_1;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

/**
 * Full integration test for roles CRUD + mutability + protection + level hierarchy
 * + default permissions inheritance + permission attachment (MODE_PERMISSION).
 *
 * Like scopes, roles are fully mutable on name / color / alternateName /
 * description / level via PATCH. Unlike scopes, they also carry:
 *
 * - Level hierarchy (cannot create / modify / delete a role above your own level)
 * - A new role is born without permissions of its own : it inherits from the base role (`guest`), nothing is copied
 * - Zitadel synchronization on create and delete (PATCH rename sync pending)
 *
 * The command exercises the entire lifecycle against the live API using a PKCE
 * access token:
 *
 * - POST   /roles                                    (create with name, color, alternateName + description i18n, level)
 * - GET    /roles/{id}                               (skin=FULL — verifies no permission is copied)
 * - GET    /roles?limit=N                            (list)
 * - PATCH  /roles/{id}                               (update every mutable field, verify modified moves)
 * - POST   /roles with sneaky system/protected=true  (server neutralises to false)
 * - POST   /roles with level > caller max            (403)
 * - PATCH  /roles/{id} with level > caller max       (403)
 * - PATCH  /roles/{superadmin}/{name:...}            (403 rename system role)
 * - PATCH  /roles/{superadmin}/{alternateName:...}   (allowed — cosmetic label is not frozen)
 * - DELETE /roles/{superadmin}                       (403 protected/system)
 * - POST   /roles/{id}/permissions/{unownedPermKey}  (403 MODE_PERMISSION guard)
 * - POST   /roles/{id}/permissions/{ownedPermKey}    (200 happy path)
 * - DELETE /roles/{id}/permissions/{ownedPermKey}    (detach)
 * - GET    /roles/{id}/permissions                   (direct list endpoint — mirrors skin=full)
 * - POST   /roles/{id}/templates/{templateKey}       (attach application template)
 * - GET    /roles/{id}                               (skin=FULL — applicationTemplates[] hydrated)
 * - GET    /roles/{id}/templates                     (direct list endpoint)
 * - DELETE /roles/{id}/templates/{templateKey}       (detach)
 * - DELETE /roles/{id}                               (cleanup + proof of removal)
 * - GET    /roles/{id}                               (resource gone)
 *
 * All resources are cleaned up at the end through a reverse-ordered list.
 *
 * Usage:
 * ```shell
 * bin/console.php command:auth:test:roles --token <access_token>
 * bin/console.php command:auth:test:roles --token <access_token> --url https://my-api.localhost
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestRolesCommand extends Kernel
{
    /**
     * Creates a new AuthTestRolesCommand instance.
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
        $this->initializeDatabase( $init , $container ) ;

        $this->roleHasPermissionsCollection = is_string( $init[ self::ROLE_HAS_PERMISSIONS_COLLECTION ] ?? null ) ? $init[ self::ROLE_HAS_PERMISSIONS_COLLECTION ] : null ;
        $this->userHasRolesCollection       = is_string( $init[ self::USER_HAS_ROLES_COLLECTION       ] ?? null ) ? $init[ self::USER_HAS_ROLES_COLLECTION       ] : null ;
        $this->rbacCollection               = is_string( $init[ self::RBAC_COLLECTION                ] ?? null ) ? $init[ self::RBAC_COLLECTION                ] : null ;
    }

    use ApiAssertionsTrait ,
        ApiClientTrait     ,
        ArangoTrait        ;

    /**
     * Init key for the Arango collection holding `rbac` Casbin tuples.
     */
    public const string RBAC_COLLECTION = 'rbacCollection' ;

    /**
     * Init key for the Arango edge collection `role_has_permissions`.
     */
    public const string ROLE_HAS_PERMISSIONS_COLLECTION = 'roleHasPermissionsCollection' ;

    /**
     * Init key for the Arango edge collection `user_has_roles`.
     */
    public const string USER_HAS_ROLES_COLLECTION = 'userHasRolesCollection' ;

    /**
     * Resolved Arango collection holding `rbac` Casbin tuples.
     */
    protected ?string $rbacCollection = null ;

    /**
     * Resolved Arango edge collection `role_has_permissions`.
     */
    protected ?string $roleHasPermissionsCollection = null ;

    /**
     * Resolved Arango edge collection `user_has_roles`.
     */
    protected ?string $userHasRolesCollection = null ;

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

        $io->title( 'Roles Integration Test' ) ;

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

            if( !is_array( $me ) || empty( $me[ Schema::_KEY ] ) )
            {
                $io->error( 'Authentication failed — /me did not return a user' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->writeln( "  <info>✓</info> Authenticated as <comment>" . ( $me[ Schema::EMAIL ] ?? $me[ Schema::_KEY ] ) . "</comment>" ) ;

            // Derive the caller's max level by walking /me/roles — avoids hard-coding 1000.
            $callerMaxLevel = $this->resolveCallerMaxLevel( $client ) ;
            $io->writeln( "  <info>·</info> Caller max level: <comment>$callerMaxLevel</comment>" ) ;

            // ========================================================
            // Step 1 : POST /roles — create with full payload
            // ========================================================

            $io->section( 'Step 1 — POST /roles (full payload)' ) ;

            $suffix = bin2hex( random_bytes( 4 ) ) ;

            $roleBody =
            [
                Schema::NAME           => "__test_roles_$suffix" ,
                Oihana::COLOR          => '#10B981' , // emerald-500
                Oihana::LEVEL          => 50 ,
                // Accents and preserved case on purpose : `alternateName` is the
                // display label, so it must NOT go through the lowercase ASCII
                // canonicalisation that `name` is subject to.
                Schema::ALTERNATE_NAME =>
                [
                    ISO639_1::FR => 'Rôle de test' ,
                    ISO639_1::EN => 'Integration Test Role' ,
                ] ,
                Schema::DESCRIPTION    =>
                [
                    ISO639_1::FR => 'Rôle de test créé par command:auth:test:roles' ,
                    ISO639_1::EN => 'Integration test role created by command:auth:test:roles' ,
                ] ,
            ] ;

            [ $role , $status , $raw ] = $this->apiPostVerbose( $client , '/roles' , $roleBody ) ;
            $roleKey = $role[ Schema::_KEY ] ?? null ;

            [ $passed , $errors ] = $this->check( $io , $role , "POST /roles (status=$status)" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $roleKey !== null , '_key returned in response' , $passed , $errors ) ;

            if( !$roleKey )
            {
                $io->writeln( "  <comment>  request body:</comment> " . json_encode( $roleBody , JSON_UNESCAPED_SLASHES ) ) ;
                $io->writeln( "  <comment>  response body:</comment> $raw" ) ;
                $io->error( 'Cannot continue — role creation failed' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $cleanup[] = [ HttpMethod::DELETE , "/roles/$roleKey" ] ;

            [ $passed , $errors ] = $this->check( $io , ( $role[ Schema::NAME ]  ?? null ) === $roleBody[ Schema::NAME ]  , 'name persisted'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $role[ Oihana::COLOR ] ?? null ) === $roleBody[ Oihana::COLOR ] , 'color persisted' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , (int) ( $role[ Oihana::LEVEL ] ?? 0 ) === $roleBody[ Oihana::LEVEL ] , 'level persisted' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $role[ Schema::ALTERNATE_NAME ] ?? null , $roleBody[ Schema::ALTERNATE_NAME ] ) , 'alternateName persisted (i18n fr/en, accents + case preserved)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $role[ Schema::DESCRIPTION ] ?? null , $roleBody[ Schema::DESCRIPTION ] ) , 'description persisted (i18n fr/en)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $role[ Oihana::SYSTEM ]    ?? null ) === false , 'system defaults to false'    , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $role[ Oihana::PROTECTED ] ?? null ) === false , 'protected defaults to false' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $role[ Oihana::DEFAULT ]   ?? null ) === false , 'default defaults to false (got ' . var_export( $role[ Oihana::DEFAULT ] ?? null , true ) . ')' , $passed , $errors ) ;

            // ========================================================
            // Step 2 : GET /roles/{id} — skin=FULL, no permission copied
            // ========================================================

            $io->section( 'Step 2 — GET /roles/{id} (skin=FULL, no permission copied from guest)' ) ;

            $roleFull = $this->apiGet( $client , "/roles/$roleKey" ) ;

            [ $passed , $errors ] = $this->check( $io , $roleFull , "GET /roles/$roleKey" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $roleFull[ Schema::NAME ] ?? null ) === $roleBody[ Schema::NAME ] , 'name matches create' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , !empty( $roleFull[ Schema::CREATED ] ) , 'created timestamp set' , $passed , $errors ) ;

            // The role inherits from the base role in Casbin : none of its permissions is copied onto it.
            $roleCount = is_array( $roleFull[ Oihana::PERMISSIONS ] ?? null ) ? count( $roleFull[ Oihana::PERMISSIONS ] ) : 0 ;

            [ $passed , $errors ] = $this->check( $io , $roleCount === 0 , "no permission copied from guest (new=$roleCount)" , $passed , $errors ) ;

            // Stable Zitadel key recorded at POST time. The identifier
            // convention is `role_<_key>` — Option B uses the Arango `_key`
            // as the stable component (immune to name collisions), and the
            // `role_` prefix sidesteps PHP's numeric-string-as-array-key
            // coercion which otherwise breaks Casbin's role manager. See
            // RolesController::IDENTIFIER_PREFIX.
            $identifierInitial = $roleFull[ Schema::IDENTIFIER ] ?? null ;
            [ $passed , $errors ] = $this->check( $io , (string) $identifierInitial === RolesController::IDENTIFIER_PREFIX . $roleKey , "identifier stored as role_<_key> (Zitadel role key)" , $passed , $errors ) ;

            $originalModified = $roleFull[ Schema::MODIFIED ] ?? null ;

            // ========================================================
            // Step 3 : GET /roles (list)
            // ========================================================

            $io->section( 'Step 3 — GET /roles (list)' ) ;

            $rolesList = $this->apiGet( $client , '/roles?limit=100' ) ;

            $listIsArray = is_array( $rolesList ) ;
            [ $passed , $errors ] = $this->check( $io , $listIsArray , 'GET /roles returns array' , $passed , $errors ) ;

            if( $listIsArray )
            {
                $foundInList = false ;

                foreach( $rolesList as $row )
                {
                    if( ( $row[ Schema::_KEY ] ?? null ) === $roleKey )
                    {
                        $foundInList = true ;
                        break ;
                    }
                }

                [ $passed , $errors ] = $this->check( $io , $foundInList , 'created role appears in list' , $passed , $errors ) ;
            }

            // ========================================================
            // Step 4 : PATCH /roles/{id} — update every mutable field
            // ========================================================

            $io->section( 'Step 4 — PATCH /roles/{id} (update name + color + alternateName + description + level)' ) ;

            // ArangoDB timestamps are millisecond-precise — give the clock a
            // clear tick before PATCH so `modified` observably advances.
            usleep( 1_100_000 ) ;

            $patchBody =
            [
                Schema::NAME           => "__test_roles_{$suffix}_patched" ,
                Oihana::COLOR          => '#8B5CF6' , // violet-500
                Oihana::LEVEL          => 75 ,
                Schema::ALTERNATE_NAME =>
                [
                    ISO639_1::FR => 'Rôle patché' ,
                    ISO639_1::EN => 'Patched Role' ,
                ] ,
                Schema::DESCRIPTION    =>
                [
                    ISO639_1::FR => 'Rôle patché' ,
                    ISO639_1::EN => 'Patched role' ,
                ] ,
            ] ;

            [ , $patchStatus , $patchRaw ] = $this->apiPatchVerbose( $client , "/roles/$roleKey" , $patchBody ) ;
            [ $passed , $errors ] = $this->check( $io , $patchStatus >= 200 && $patchStatus < 300 , "PATCH /roles/$roleKey (status=$patchStatus)" , $passed , $errors ) ;

            if( $patchStatus < 200 || $patchStatus >= 300 )
            {
                $io->writeln( "  <comment>  response body:</comment> " . substr( $patchRaw , 0 , 400 ) ) ;
            }

            $roleAfter = $this->apiGet( $client , "/roles/$roleKey" ) ;

            [ $passed , $errors ] = $this->check( $io , ( $roleAfter[ Schema::NAME ]  ?? null ) === $patchBody[ Schema::NAME ]  , 'name updated in GET'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $roleAfter[ Oihana::COLOR ] ?? null ) === $patchBody[ Oihana::COLOR ] , 'color updated in GET' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , (int) ( $roleAfter[ Oihana::LEVEL ] ?? 0 ) === $patchBody[ Oihana::LEVEL ] , 'level updated in GET' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $roleAfter[ Schema::ALTERNATE_NAME ] ?? null , $patchBody[ Schema::ALTERNATE_NAME ] ) , 'alternateName updated in GET (i18n fr/en)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $roleAfter[ Schema::DESCRIPTION ] ?? null , $patchBody[ Schema::DESCRIPTION ] ) , 'description updated in GET (i18n fr/en)' , $passed , $errors ) ;

            $newModified = $roleAfter[ Schema::MODIFIED ] ?? null ;
            [ $passed , $errors ] = $this->check( $io , $newModified !== null && $newModified !== $originalModified , 'modified timestamp advanced on PATCH' , $passed , $errors ) ;

            // identifier must stay pinned to the POST-time name even after rename.
            [ $passed , $errors ] = $this->check( $io , ( $roleAfter[ Schema::IDENTIFIER ] ?? null ) === $identifierInitial , 'identifier unchanged by PATCH rename (Zitadel keys are immutable)' , $passed , $errors ) ;

            // ========================================================
            // Step 4b : PATCH partial — send only `name`, verify other fields
            // are preserved (no null-wipe)
            // ========================================================
            //
            // Reproduces a bug reported from the NextJS admin UI : sending
            // `{"name": "new"}` as the PATCH body wiped `color`, `level` and
            // `description` because the payload generator filled absent fields
            // with nulls, and the UPDATE applied those nulls to the document.
            // ========================================================

            $io->section( 'Step 4b — PATCH partial (name only) preserves other fields' ) ;

            usleep( 1_100_000 ) ; // ensure `modified` can advance observably

            $partialPatchBody = [ Schema::NAME => "__test_roles_{$suffix}_partial" ] ;

            [ , $partialStatus , $partialRaw ] = $this->apiPatchVerbose( $client , "/roles/$roleKey" , $partialPatchBody ) ;
            [ $passed , $errors ] = $this->check( $io , $partialStatus >= 200 && $partialStatus < 300 , "PATCH /roles/$roleKey name-only (status=$partialStatus)" , $passed , $errors ) ;

            if( $partialStatus < 200 || $partialStatus >= 300 )
            {
                $io->writeln( "  <comment>  response body:</comment> " . substr( $partialRaw , 0 , 400 ) ) ;
            }

            $rolePartial = $this->apiGet( $client , "/roles/$roleKey" ) ;

            [ $passed , $errors ] = $this->check( $io , ( $rolePartial[ Schema::NAME ]  ?? null ) === $partialPatchBody[ Schema::NAME ] , 'partial PATCH: name updated' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $rolePartial[ Oihana::COLOR ] ?? null ) === $patchBody[ Oihana::COLOR ] , 'partial PATCH: color preserved (not null-wiped)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , (int) ( $rolePartial[ Oihana::LEVEL ] ?? 0 ) === $patchBody[ Oihana::LEVEL ] , 'partial PATCH: level preserved (not null-wiped)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $rolePartial[ Schema::ALTERNATE_NAME ] ?? null , $patchBody[ Schema::ALTERNATE_NAME ] ) , 'partial PATCH: alternateName preserved (not null-wiped)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $rolePartial[ Schema::DESCRIPTION ] ?? null , $patchBody[ Schema::DESCRIPTION ] ) , 'partial PATCH: description preserved (not null-wiped)' , $passed , $errors ) ;

            // ========================================================
            // Step 4c : PATCH with identical `name` must not fail validation
            // ========================================================
            //
            // Reproduces a bug reported from the UI : PATCH with a `name`
            // equal to the current value returned `400 name is required`. A
            // no-op rename must not error — the PATCH should just succeed as
            // a no-op on the name field.
            // ========================================================

            $io->section( 'Step 4c — PATCH with identical name must not error' ) ;

            $currentName = $rolePartial[ Schema::NAME ] ?? null ;

            $sameNamePatch = [ Schema::NAME => $currentName , Oihana::COLOR => $patchBody[ Oihana::COLOR ] ] ;

            [ , $sameStatus , $sameRaw ] = $this->apiPatchVerbose( $client , "/roles/$roleKey" , $sameNamePatch ) ;
            [ $passed , $errors ] = $this->check( $io , $sameStatus >= 200 && $sameStatus < 300 , "PATCH /roles/$roleKey same-name (status=$sameStatus)" , $passed , $errors ) ;

            if( $sameStatus < 200 || $sameStatus >= 300 )
            {
                $io->writeln( "  <comment>  response body:</comment> " . substr( $sameRaw , 0 , 400 ) ) ;
            }

            // ========================================================
            // Step 5 : Server-side enforcement of system / protected on POST
            // ========================================================

            $io->section( 'Step 5 — Server-side enforcement of system/protected on POST' ) ;

            $sneakBody =
            [
                Schema::NAME      => "__test_roles_{$suffix}_sneak" ,
                Oihana::COLOR     => '#EF4444' ,
                Oihana::LEVEL     => 10 ,
                Oihana::SYSTEM    => true ,
                Oihana::PROTECTED => true ,
            ] ;

            [ $sneakRole ] = $this->apiPostVerbose( $client , '/roles' , $sneakBody ) ;
            $sneakKey      = $sneakRole[ Schema::_KEY ] ?? null ;

            [ $passed , $errors ] = $this->check( $io , $sneakKey !== null , 'POST /roles with sneaky system+protected body' , $passed , $errors ) ;

            if( $sneakKey )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/roles/$sneakKey" ] ;

                [ $passed , $errors ] = $this->check( $io , ( $sneakRole[ Oihana::SYSTEM ]    ?? null ) === false , 'server forced system=false despite body'    , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $sneakRole[ Oihana::PROTECTED ] ?? null ) === false , 'server forced protected=false despite body' , $passed , $errors ) ;

                // Cleanup immediately since the role is not actually protected.
                $cleanupDelete = $this->apiDelete( $client , "/roles/$sneakKey" ) ;
                [ $passed , $errors ] = $this->check( $io , $cleanupDelete , 'DELETE succeeds (role was neutralised, not protected)' , $passed , $errors ) ;

                $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/roles/$sneakKey" ) ;
            }

            // ========================================================
            // Step 6 : Level hierarchy — POST above caller max → 403
            // ========================================================

            $io->section( 'Step 6 — Level hierarchy enforcement (POST above caller max → 403)' ) ;

            $aboveMax = $callerMaxLevel + 1 ;

            $tooHighStatus = $this->apiPostStatus( $client , '/roles' ,
            [
                Schema::NAME  => "__test_roles_{$suffix}_too_high" ,
                Oihana::COLOR => '#F43F5E' ,
                Oihana::LEVEL => $aboveMax ,
            ]) ;

            [ $passed , $errors ] = $this->check( $io , $tooHighStatus === HttpStatusCode::FORBIDDEN , "POST /roles with level=$aboveMax (above max $callerMaxLevel) → 403 (got $tooHighStatus)" , $passed , $errors ) ;

            // ========================================================
            // Step 7 : Level hierarchy — PATCH above caller max → 403
            // ========================================================

            $io->section( 'Step 7 — Level hierarchy enforcement (PATCH above caller max → 403)' ) ;

            $patchTooHighStatus = $this->apiPatchStatus( $client , "/roles/$roleKey" , [ Oihana::LEVEL => $aboveMax ] ) ;
            [ $passed , $errors ] = $this->check( $io , $patchTooHighStatus === HttpStatusCode::FORBIDDEN , "PATCH /roles/$roleKey level=$aboveMax → 403 (got $patchTooHighStatus)" , $passed , $errors ) ;

            // ========================================================
            // Step 8 : Protection — DELETE superadmin → 403
            // ========================================================

            $io->section( 'Step 8 — Protection enforcement (DELETE protected/system role → 403)' ) ;

            $superadminKey = $this->resolveRoleKeyByName( $client , RoleName::SUPERADMIN ) ;

            if( $superadminKey )
            {
                $deleteStatus = $this->apiDeleteStatus( $client , "/roles/$superadminKey" ) ;
                [ $passed , $errors ] = $this->check( $io , $deleteStatus === HttpStatusCode::FORBIDDEN , "DELETE /roles/$superadminKey → 403 (got $deleteStatus)" , $passed , $errors ) ;
            }
            else
            {
                $io->writeln( '  <comment>·</comment> No superadmin role found — skipping protection DELETE test' ) ;
            }

            // ========================================================
            // Step 9 : Protection — PATCH rename system role → 403
            // ========================================================

            $io->section( 'Step 9 — Protection enforcement (PATCH rename system role → 403, relabel → allowed)' ) ;

            if( $superadminKey )
            {
                $renameStatus = $this->apiPatchStatus( $client , "/roles/$superadminKey" , [ Schema::NAME => '__hacked' ] ) ;
                [ $passed , $errors ] = $this->check( $io , $renameStatus === HttpStatusCode::FORBIDDEN , "PATCH /roles/$superadminKey {name:...} → 403 (got $renameStatus)" , $passed , $errors ) ;

                // The counterpart of the rename guard : `name` is frozen on a
                // system role, but `alternateName` is cosmetic and must stay
                // editable — that is the whole point of the field (giving
                // `superadmin` a readable label without touching its handle).
                //
                // Rewriting the CURRENT value keeps this assertion idempotent :
                // it proves the field is not frozen without mutating a system
                // role on a live environment. Skipped when the label is still
                // empty (seeded by `auth:import`), since an all-null body is
                // compressed to a no-op and would prove nothing.
                $superadmin    = $this->apiGet( $client , "/roles/$superadminKey" ) ;
                $currentLabel  = $superadmin[ Schema::ALTERNATE_NAME ] ?? null ;

                if( !empty( (array) $currentLabel ) )
                {
                    $relabelStatus = $this->apiPatchStatus( $client , "/roles/$superadminKey" , [ Schema::ALTERNATE_NAME => $currentLabel ] ) ;
                    [ $passed , $errors ] = $this->check( $io , $relabelStatus >= 200 && $relabelStatus < 300 , "PATCH /roles/$superadminKey {alternateName:...} → allowed on a system role (got $relabelStatus)" , $passed , $errors ) ;
                }
                else
                {
                    $io->writeln( '  <comment>~</comment> superadmin has no alternateName yet — materialize the seeds to give it one (relabel check skipped)' ) ;
                }
            }

            // ========================================================
            // Step 10 : MODE_PERMISSION guard — unowned permission → 403
            // ========================================================

            $io->section( 'Step 10 — MODE_PERMISSION guard on role attachment (expect 403 on unowned permission)' ) ;

            $apisList = $this->apiGet( $client , '/apis?limit=1' ) ;
            $apiKey   = !empty( $apisList ) ? ( $apisList[0][ Schema::_KEY ] ?? null ) : null ;

            if( $apiKey )
            {
                $unownedPerm = $this->apiPost( $client , '/permissions' ,
                [
                    Oihana::OBJECT  => "/__test_roles_unowned_$suffix" ,
                    Oihana::ACTION  => HttpMethod::GET ,
                    Oihana::SUBJECT => "__test_roles_unowned_$suffix:read" ,
                ]) ;

                $unownedPermKey = $unownedPerm[ Schema::_KEY ] ?? null ;

                if( $unownedPermKey )
                {
                    $cleanup[] = [ HttpMethod::DELETE , "/permissions/$unownedPermKey" ] ;

                    $guardStatus = $this->apiPostStatus( $client , "/roles/$roleKey/permissions/$unownedPermKey" , [] ) ;
                    [ $passed , $errors ] = $this->check( $io , $guardStatus === HttpStatusCode::FORBIDDEN , "POST /roles/$roleKey/permissions/$unownedPermKey → 403 (got $guardStatus)" , $passed , $errors ) ;
                }
            }

            // ========================================================
            // Step 11 : Attach owned permission (happy path) + list + detach
            // ========================================================

            $io->section( 'Step 11 — Attach owned permission to role (happy path) + list + detach' ) ;

            $myPerms      = $this->apiGet( $client , '/me/permissions/effective' ) ;

            // Exclusion list must come from the FULL skin (which hydrates `permissions[]`
            // via the role_has_permissions edge), not from the POST response which only
            // carries the freshly-inserted vertex.
            $attached     = $this->apiGet( $client , "/roles/$roleKey" )[ Oihana::PERMISSIONS ] ?? [] ;
            $ownedPermKey = $this->pickOwnedPermissionKey( $client , $myPerms , $attached ) ;

            [ $passed , $errors ] = $this->check( $io , $ownedPermKey !== null , 'resolve an owned permission not already attached to the role' , $passed , $errors ) ;

            if( $ownedPermKey )
            {
                $edgeStatus = $this->apiPostStatus( $client , "/roles/$roleKey/permissions/$ownedPermKey" , [] ) ;
                [ $passed , $errors ] = $this->check( $io , $edgeStatus >= 200 && $edgeStatus < 300 , "POST /roles/$roleKey/permissions/$ownedPermKey (status=$edgeStatus)" , $passed , $errors ) ;

                if( $edgeStatus >= 200 && $edgeStatus < 300 )
                {
                    $cleanup[] = [ HttpMethod::DELETE , "/roles/$roleKey/permissions/$ownedPermKey" ] ;

                    [ $heldPerms , $heldPermsStatus ] = $this->apiGetVerbose( $client , "/roles/$roleKey/permissions" ) ;

                    $heldPermKeys = is_array( $heldPerms ) ? array_column( $heldPerms , Schema::_KEY ) : [] ;

                    [ $passed , $errors ] = $this->check( $io , $heldPermsStatus === HttpStatusCode::OK && in_array( $ownedPermKey , $heldPermKeys , true ) , "GET /roles/$roleKey/permissions lists the attached permission (status=$heldPermsStatus)" , $passed , $errors ) ;

                    $detached = $this->apiDelete( $client , "/roles/$roleKey/permissions/$ownedPermKey" ) ;
                    [ $passed , $errors ] = $this->check( $io , $detached , "DELETE /roles/$roleKey/permissions/$ownedPermKey" , $passed , $errors ) ;

                    $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/roles/$roleKey/permissions/$ownedPermKey" ) ;
                }
            }

            // ========================================================
            // Step 11b : GET /roles/{id}/permissions (direct list endpoint)
            // ========================================================
            //
            // The dedicated list endpoint mirrors the `permissions[]` array
            // exposed by skin=FULL. Both are sourced from the same
            // `role_has_permissions` edge, so their counts must match.
            // The role no longer holds any permission here : the API answers
            // `200` with a null result for an empty list.

            $io->section( 'Step 11b — GET /roles/{id}/permissions (direct list)' ) ;

            [ $rolePermsList , $rolePermsListStatus ] = $this->apiGetVerbose( $client , "/roles/$roleKey/permissions" ) ;

            $rolePermsList ??= [] ;

            [ $passed , $errors ] = $this->check( $io , $rolePermsListStatus === HttpStatusCode::OK && is_array( $rolePermsList ) , "GET /roles/$roleKey/permissions → 200 + array, or null when empty (status=$rolePermsListStatus)" , $passed , $errors ) ;

            if( is_array( $rolePermsList ) )
            {
                $embeddedPerms    = $this->apiGet( $client , "/roles/$roleKey" )[ Oihana::PERMISSIONS ] ?? [] ;
                $embeddedCount    = is_array( $embeddedPerms ) ? count( $embeddedPerms ) : 0 ;
                $listCount        = count( $rolePermsList ) ;

                [ $passed , $errors ] = $this->check( $io , $listCount === $embeddedCount , "list endpoint count matches skin=full permissions[] count (list=$listCount, full=$embeddedCount)" , $passed , $errors ) ;
            }

            // ========================================================
            // Step 11c : Policy attachment + cascade purge on policy delete
            // ========================================================
            //
            // Exercises the role_has_policies edge (Phase γ replacement of
            // role_has_application_templates):
            //   1. POST /policies                                  (create a throwaway test policy)
            //   2. POST /roles/{roleKey}/policies/{policyKey}      (attach)
            //   3. GET  /roles/{roleKey}                           (skin=full, policies[] hydrated)
            //   4. DELETE /roles/{roleKey}/policies/{policyKey}    (detach)
            //   5. GET  /roles/{roleKey}                           (skin=full, no longer contains policy)
            //   6. Re-attach + DELETE /policies/{policyKey}        (cascade purge: AQL::RESOLVE on
            //      the Policy model fires onDeleteVertex on role_has_policies, the edge disappears
            //      without an explicit DELETE on the role-policy link)
            // ========================================================

            $io->section( 'Step 11c — Policy attachment + cascade purge on policy delete' ) ;

            $testPolicyName = "__test_roles_{$suffix}_policy" ;

            [ $testPolicy , $createPolicyStatus ] = $this->apiPostVerbose( $client , '/policies' ,
            [
                Schema::NAME  => $testPolicyName ,
                Oihana::COLOR => '#888888' ,
            ] ) ;

            $policyKey = is_array( $testPolicy ) ? ( $testPolicy[ Schema::_KEY ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , is_string( $policyKey ) , "POST /policies (test policy, status=$createPolicyStatus)" , $passed , $errors ) ;

            if( $policyKey )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/policies/$policyKey" ] ;

                // Attach the policy to the test role
                $attachPolicyStatus = $this->apiPostStatus( $client , "/roles/$roleKey/policies/$policyKey" , [] ) ;
                [ $passed , $errors ] = $this->check( $io , $attachPolicyStatus >= 200 && $attachPolicyStatus < 300 , "POST /roles/$roleKey/policies/$policyKey (status=$attachPolicyStatus)" , $passed , $errors ) ;

                if( $attachPolicyStatus >= 200 && $attachPolicyStatus < 300 )
                {
                    $cleanup[] = [ HttpMethod::DELETE , "/roles/$roleKey/policies/$policyKey" ] ;

                    // Verify skin=FULL hydration on the role exposes policies[]
                    $roleFullAfterPolicy = $this->apiGet( $client , "/roles/$roleKey" ) ;
                    $embeddedPolicies    = is_array( $roleFullAfterPolicy ) ? ( $roleFullAfterPolicy[ Oihana::POLICIES ] ?? [] ) : [] ;
                    $foundInSkin         = is_array( $embeddedPolicies ) && $this->containsRole( $embeddedPolicies , $policyKey ) ;

                    [ $passed , $errors ] = $this->check( $io , $foundInSkin , "/roles/$roleKey?skin=full exposes policies[] containing $policyKey" , $passed , $errors ) ;

                    // Detach via DELETE /roles/{roleKey}/policies/{policyKey}
                    [ , $detachPolicyStatus ] = $this->apiDeleteVerbose( $client , "/roles/$roleKey/policies/$policyKey" ) ;
                    [ $passed , $errors ]     = $this->check( $io , $detachPolicyStatus >= 200 && $detachPolicyStatus < 300 , "DELETE /roles/$roleKey/policies/$policyKey (status=$detachPolicyStatus)" , $passed , $errors ) ;

                    if( $detachPolicyStatus >= 200 && $detachPolicyStatus < 300 )
                    {
                        $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/roles/$roleKey/policies/$policyKey" ) ;

                        // Post-detach sanity check : the role no longer exposes the policy
                        $roleFullPostDetach   = $this->apiGet( $client , "/roles/$roleKey" ) ;
                        $embeddedPostDetach   = is_array( $roleFullPostDetach ) ? ( $roleFullPostDetach[ Oihana::POLICIES ] ?? [] ) : [] ;
                        $stillThere           = is_array( $embeddedPostDetach ) && $this->containsRole( $embeddedPostDetach , $policyKey ) ;

                        [ $passed , $errors ] = $this->check( $io , !$stillThere , "/roles/$roleKey no longer exposes policy $policyKey post-detach" , $passed , $errors ) ;
                    }

                    // Cascade purge — re-attach the policy, delete the policy
                    // itself, the role_has_policies edge must vanish without
                    // an explicit DELETE on the link (AQL::RESOLVE on the
                    // Policy model wires the edge cascade on afterDelete).
                    $reattachStatus = $this->apiPostStatus( $client , "/roles/$roleKey/policies/$policyKey" , [] ) ;
                    [ $passed , $errors ] = $this->check( $io , $reattachStatus >= 200 && $reattachStatus < 300 , "Re-attach policy for cascade test (status=$reattachStatus)" , $passed , $errors ) ;

                    if( $reattachStatus >= 200 && $reattachStatus < 300 )
                    {
                        // DELETE the policy directly, no explicit DELETE on the edge
                        [ , $deletePolicyStatus ] = $this->apiDeleteVerbose( $client , "/policies/$policyKey" ) ;
                        [ $passed , $errors ]     = $this->check( $io , $deletePolicyStatus >= 200 && $deletePolicyStatus < 300 , "DELETE /policies/$policyKey (cascade trigger, status=$deletePolicyStatus)" , $passed , $errors ) ;

                        if( $deletePolicyStatus >= 200 && $deletePolicyStatus < 300 )
                        {
                            $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/policies/$policyKey" ) ;

                            // Verify the role no longer references the deleted policy
                            $roleFullCascade   = $this->apiGet( $client , "/roles/$roleKey" ) ;
                            $embeddedCascade   = is_array( $roleFullCascade ) ? ( $roleFullCascade[ Oihana::POLICIES ] ?? [] ) : [] ;
                            $cascadePurged     = !( is_array( $embeddedCascade ) && $this->containsRole( $embeddedCascade , $policyKey ) ) ;

                            [ $passed , $errors ] = $this->check( $io , $cascadePurged , "Cascade DELETE /policies/$policyKey purged role_has_policies edge from /roles/$roleKey" , $passed , $errors ) ;
                        }
                    }
                }
            }

            // ========================================================
            // Step 12 : Cascade purge prep — attach test role to the caller
            // ========================================================
            //
            // We attach the throwaway test role to the current caller via the
            // user_has_roles edge. This edge goes FROM users TO roles, so
            // deleting the role later should fire the Roles `afterDelete`
            // signal and automatically delete the edge. The subsequent step
            // validates the purge by re-reading /me/roles.
            // ========================================================

            $io->section( 'Step 12 — Cascade purge prep (attach test role to caller)' ) ;

            $meKey = $me[ Schema::_KEY ] ?? null ;

            $cascadePrepOk = false ;

            if( $meKey )
            {
                $attachStatus = $this->apiPostStatus( $client , "/users/$meKey/roles/$roleKey" , [] ) ;
                $attached     = $attachStatus >= 200 && $attachStatus < 300 ;

                [ $passed , $errors ] = $this->check( $io , $attached , "POST /users/$meKey/roles/$roleKey (attach test role to caller, status=$attachStatus)" , $passed , $errors ) ;

                if( $attached )
                {
                    $cleanup[] = [ HttpMethod::DELETE , "/users/$meKey/roles/$roleKey" ] ;

                    $meRoles = $this->apiGet( $client , '/me/roles' ) ;
                    $found   = is_array( $meRoles ) && $this->containsRole( $meRoles , $roleKey ) ;

                    [ $passed , $errors ] = $this->check( $io , $found , '/me/roles now contains the test role (sanity check pre-DELETE)' , $passed , $errors ) ;

                    $cascadePrepOk = $found ;
                }
            }
            else
            {
                $io->writeln( '  <comment>·</comment> Caller _key not available — skipping cascade purge validation' ) ;
            }

            // ========================================================
            // Step 12b : Rename invariance — proves Casbin is identifier-keyed
            // ========================================================
            //
            // The role is now attached to the caller (Step 12) — this is
            // the ideal state to prove the whole point of the Casbin
            // refactor: a PATCH rename on the role must NOT touch the
            // underlying rbac collection, because policies and groupings
            // are keyed on the stable role identifier (set once at POST,
            // immune to name drift). Concretely:
            //
            //   1. Attach an owned permission to the test role
            //   2. Snapshot /me/permissions/effective — contains the perm
            //      (the caller transitively inherits it via the role).
            //   3. PATCH /roles/{id} with a brand new name
            //   4. Snapshot /me/permissions/effective again — STILL contains
            //      the perm. If Casbin was still name-keyed, the rename
            //      would have orphaned every rbac row and the perm would
            //      disappear from the effective list.
            //
            // This is the automated proof of points C4/C8 from the manual
            // validation checklist — no UI required.

            $io->section( 'Step 12b — Rename invariance (Casbin identifier-keyed, rbac untouched on rename)' ) ;

            if( $cascadePrepOk )
            {
                $myPermsRI     = $this->apiGet( $client , '/me/permissions/effective' ) ;
                $attachedRI    = $this->apiGet( $client , "/roles/$roleKey" )[ Oihana::PERMISSIONS ] ?? [] ;
                $renamePermKey = $this->pickOwnedPermissionKey( $client , $myPermsRI , $attachedRI ) ;

                [ $passed , $errors ] = $this->check( $io , $renamePermKey !== null , 'resolve an owned permission for rename invariance' , $passed , $errors ) ;

                if( $renamePermKey )
                {
                    // Attach perm so the caller will inherit it via the
                    // role_has_permissions edge + user_has_roles grouping.
                    $attachRIStatus = $this->apiPostStatus( $client , "/roles/$roleKey/permissions/$renamePermKey" , [] ) ;
                    [ $passed , $errors ] = $this->check( $io , $attachRIStatus >= 200 && $attachRIStatus < 300 , "POST /roles/$roleKey/permissions/$renamePermKey (status=$attachRIStatus)" , $passed , $errors ) ;

                    if( $attachRIStatus >= 200 && $attachRIStatus < 300 )
                    {
                        $cleanup[] = [ HttpMethod::DELETE , "/roles/$roleKey/permissions/$renamePermKey" ] ;

                        // Pre-rename snapshot
                        $effectivePre = $this->apiGet( $client , '/me/permissions/effective' ) ;
                        $foundPre     = is_array( $effectivePre ) && $this->effectiveContainsPermission( $client , $effectivePre , $renamePermKey ) ;

                        [ $passed , $errors ] = $this->check( $io , $foundPre , '/me/permissions/effective contains attached perm PRE-rename (sanity)' , $passed , $errors ) ;

                        // Rename the role — new unique name
                        $renamedName = "__test_roles_{$suffix}_renamed_" . bin2hex( random_bytes( 3 ) ) ;
                        [ , $renameStatus ] = $this->apiPatchVerbose( $client , "/roles/$roleKey" , [ Schema::NAME => $renamedName ] ) ;

                        [ $passed , $errors ] = $this->check( $io , $renameStatus >= 200 && $renameStatus < 300 , "PATCH /roles/$roleKey rename invariance (status=$renameStatus)" , $passed , $errors ) ;

                        if( $renameStatus >= 200 && $renameStatus < 300 )
                        {
                            // Post-rename snapshot — the whole point of the refactor
                            $effectivePost = $this->apiGet( $client , '/me/permissions/effective' ) ;
                            $foundPost     = is_array( $effectivePost ) && $this->effectiveContainsPermission( $client , $effectivePost , $renamePermKey ) ;

                            [ $passed , $errors ] = $this->check( $io , $foundPost , '/me/permissions/effective STILL contains the perm POST-rename (rbac untouched, Casbin is identifier-keyed)' , $passed , $errors ) ;

                            // Identifier must remain pinned through the rename
                            $roleAfterRename = $this->apiGet( $client , "/roles/$roleKey" ) ;
                            $identifierStable = ( $roleAfterRename[ Schema::IDENTIFIER ] ?? null ) === RolesController::IDENTIFIER_PREFIX . $roleKey ;

                            [ $passed , $errors ] = $this->check( $io , $identifierStable , 'identifier unchanged by rename (stable Zitadel pin)' , $passed , $errors ) ;
                        }

                        // Detach perm before the final DELETE role
                        $detachedRI = $this->apiDelete( $client , "/roles/$roleKey/permissions/$renamePermKey" ) ;
                        if( $detachedRI )
                        {
                            $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/roles/$roleKey/permissions/$renamePermKey" ) ;
                        }
                    }
                }
            }
            else
            {
                $io->writeln( '  <comment>·</comment> Caller not attached to the test role — skipping rename invariance' ) ;
            }

            // ========================================================
            // Step 12c : Detach cascade — proves Edges::deleteEdge fires Casbin
            // ========================================================
            //
            // Before commit 814a20244, EdgesDeleteTrait::deleteEdge() ran an
            // AQL REMOVE without emitting the afterDelete signal. As a result,
            // CasbinPolicySync::onEdgeDelete was never invoked when an edge
            // was detached via DELETE /users/{userKey}/roles/{roleKey}, and
            // the matching grouping (g, userId, role_<roleKey>, dom) survived
            // silently in the rbac collection — leaving the caller with the
            // role's permissions despite the edge being gone from /me/roles.
            //
            // This step proves the detach now propagates: it asserts the
            // rbac grouping disappears immediately after the HTTP DELETE,
            // then re-attaches so Step 13 keeps testing role-deletion
            // cascades on a populated state.

            $io->section( 'Step 12c — Detach edge cascades to Casbin (afterDelete signal)' ) ;

            if( $cascadePrepOk )
            {
                $detachRoleId         = 'roles/' . $roleKey ;
                $detachRoleIdentifier = RolesController::IDENTIFIER_PREFIX . $roleKey ;

                $uhrEdgeQuery   = 'FOR e IN @@collection FILTER e._to == @roleId COLLECT WITH COUNT INTO total RETURN total' ;
                $rbacGroupQuery = 'FOR r IN @@collection FILTER r.ptype == "g" AND r.v1 == @identifier COLLECT WITH COUNT INTO total RETURN total' ;

                $uhrBefore  = $this->getDocuments( $uhrEdgeQuery   , [ '@collection' => $this->userHasRolesCollection , 'roleId'     => $detachRoleId         ] , [] , true )[ 0 ] ?? -1 ;
                $rbacBefore = $this->getDocuments( $rbacGroupQuery , [ '@collection' => $this->rbacCollection           , 'identifier' => $detachRoleIdentifier ] , [] , true )[ 0 ] ?? -1 ;

                [ $passed , $errors ] = $this->check( $io , $uhrBefore  >= 1 , "user_has_roles populated for $detachRoleId pre-detach (found=$uhrBefore)"          , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , $rbacBefore >= 1 , "rbac grouping populated for $detachRoleIdentifier pre-detach (found=$rbacBefore)" , $passed , $errors ) ;

                $detachStatus = $this->apiDeleteStatus( $client , "/users/$meKey/roles/$roleKey" ) ;
                $detached     = $detachStatus >= 200 && $detachStatus < 300 ;

                [ $passed , $errors ] = $this->check( $io , $detached , "DELETE /users/$meKey/roles/$roleKey (status=$detachStatus)" , $passed , $errors ) ;

                if( $detached )
                {
                    $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/users/$meKey/roles/$roleKey" ) ;

                    $uhrAfter  = $this->getDocuments( $uhrEdgeQuery   , [ '@collection' => $this->userHasRolesCollection , 'roleId'     => $detachRoleId         ] , [] , true )[ 0 ] ?? -1 ;
                    $rbacAfter = $this->getDocuments( $rbacGroupQuery , [ '@collection' => $this->rbacCollection           , 'identifier' => $detachRoleIdentifier ] , [] , true )[ 0 ] ?? -1 ;

                    [ $passed , $errors ] = $this->check( $io , $uhrAfter  === 0 , "user_has_roles purged for $detachRoleId post-detach (found=$uhrAfter)"                                               , $passed , $errors ) ;
                    [ $passed , $errors ] = $this->check( $io , $rbacAfter === 0 , "rbac grouping purged for $detachRoleIdentifier post-detach (found=$rbacAfter, was=$rbacBefore — afterDelete fired)" , $passed , $errors ) ;

                    // Re-attach so Step 13 still validates role-deletion cascades.
                    $reattachStatus = $this->apiPostStatus( $client , "/users/$meKey/roles/$roleKey" , [] ) ;
                    $reattached     = $reattachStatus >= 200 && $reattachStatus < 300 ;

                    [ $passed , $errors ] = $this->check( $io , $reattached , "POST /users/$meKey/roles/$roleKey re-attach for Step 13 (status=$reattachStatus)" , $passed , $errors ) ;

                    if( $reattached )
                    {
                        $cleanup[] = [ HttpMethod::DELETE , "/users/$meKey/roles/$roleKey" ] ;
                    }
                    else
                    {
                        $cascadePrepOk = false ;
                    }
                }
            }
            else
            {
                $io->writeln( '  <comment>·</comment> Caller not attached to the test role — skipping detach-cascade validation' ) ;
            }

            // ========================================================
            // Step 13 : DELETE /roles/{id} — final cycle + cascade purge check
            // ========================================================

            $io->section( 'Step 13 — DELETE /roles/{id}' ) ;

            [ $deleteResult , $deleteStatus , $deleteRaw ] = $this->apiDeleteVerbose( $client , "/roles/$roleKey" ) ;
            $deleted = $deleteStatus >= 200 && $deleteStatus < 300 ;

            [ $passed , $errors ] = $this->check( $io , $deleted , "DELETE /roles/$roleKey (status=$deleteStatus)" , $passed , $errors ) ;

            $hasOld = $this->deleteReturnedOld( $deleteResult ) ;
            [ $passed , $errors ] = $this->check( $io , $hasOld , 'DELETE response contains the OLD document (proof of actual removal)' , $passed , $errors ) ;

            if( !$hasOld )
            {
                $io->writeln( "  <comment>  DELETE body:</comment> " . substr( $deleteRaw , 0 , 400 ) ) ;
            }

            if( $deleted )
            {
                $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/roles/$roleKey" ) ;

                [ $afterDoc , $afterStatus ] = $this->apiGetVerbose( $client , "/roles/$roleKey" ) ;
                $gone = $afterStatus === HttpStatusCode::NOT_FOUND || ( $afterStatus === HttpStatusCode::OK && $afterDoc === null ) ;

                [ $passed , $errors ] = $this->check( $io , $gone , "GET /roles/$roleKey after delete → resource is gone (status=$afterStatus)" , $passed , $errors ) ;

                // Cascade purge — deep integrity check.
                //
                // The user_has_roles edge pointing from the caller to the deleted
                // role must have been purged by the Roles.afterDelete listener
                // its edge model connects (OnDeleteVertex), once declared under
                // AQL::EDGES in the roles model. If the edge
                // survived, /me/roles would still surface the deleted role.
                if( $cascadePrepOk )
                {
                    $meRolesAfter = $this->apiGet( $client , '/me/roles' ) ;
                    $stillThere   = is_array( $meRolesAfter ) && $this->containsRole( $meRolesAfter , $roleKey ) ;

                    [ $passed , $errors ] = $this->check( $io , !$stillThere , '/me/roles no longer contains the deleted role (user_has_roles edge purged)' , $passed , $errors ) ;

                    // The user_has_roles edge is gone — drop its cleanup entry
                    // to keep the cleanup log readable.
                    $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/users/$meKey/roles/$roleKey" ) ;
                }

                // ========================================================
                // Step 13b : Deep cascade verify (Arango + rbac)
                // ========================================================
                //
                // HTTP-level assertions already prove /me/roles no longer
                // surfaces the deleted role. To catch silent dangling edges
                // or orphan Casbin policies we query Arango directly for
                // any row that still references the deleted role _key.
                //
                // A non-zero count on any of these targets would be a
                // cascade cleanup regression:
                //   1. role_has_permissions  (outbound)
                //   2. user_has_roles        (inbound, all users)
                //   3. rbac — p/g rows keyed on role_<_key> identifier

                $io->section( 'Step 13b — Deep cascade verify (Arango edges + rbac)' ) ;

                $roleId         = 'roles/' . $roleKey ;
                $roleIdentifier = RolesController::IDENTIFIER_PREFIX . $roleKey ;

                $edgeQuery = 'FOR e IN @@collection FILTER e._from == @roleId OR e._to == @roleId COLLECT WITH COUNT INTO total RETURN total' ;

                $rhpCount = $this->getDocuments( $edgeQuery , [ '@collection' => $this->roleHasPermissionsCollection , 'roleId' => $roleId ] , [] , true )[ 0 ] ?? -1 ;
                $uhrCount = $this->getDocuments( $edgeQuery , [ '@collection' => $this->userHasRolesCollection       , 'roleId' => $roleId ] , [] , true )[ 0 ] ?? -1 ;

                [ $passed , $errors ] = $this->check( $io , $rhpCount === 0 , "role_has_permissions purged for $roleId (found=$rhpCount)" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , $uhrCount === 0 , "user_has_roles purged for $roleId (found=$uhrCount)"       , $passed , $errors ) ;

                // rbac: no p,role_<_key>,... policy and no g,_,role_<_key>,_ grouping.
                $rbacQuery = 'FOR r IN @@collection FILTER r.v0 == @identifier OR r.v1 == @identifier COLLECT WITH COUNT INTO total RETURN total' ;
                $rbacCount = $this->getDocuments( $rbacQuery , [ '@collection' => $this->rbacCollection , 'identifier' => $roleIdentifier ] , [] , true )[ 0 ] ?? -1 ;

                [ $passed , $errors ] = $this->check( $io , $rbacCount === 0 , "rbac purged for subject=$roleIdentifier (found=$rbacCount)" , $passed , $errors ) ;
            }

            // ========================================================
            // Step 14 : Collision recovery (the direct gain of Option B)
            // ========================================================
            //
            // Before the identifier pin switched to role_<_key>, the Zitadel
            // role key was the initial name. That meant "create foo, delete
            // foo, recreate foo" got a 409 from Zitadel because the key was
            // still reserved (Zitadel keys are immutable once created — even
            // a deleted role could linger in internal state, or the admin
            // could have manually created it).
            //
            // With _key-based identifiers, every POST gets a fresh vertex
            // key and therefore a fresh Zitadel key, so the same API name
            // can be reused without collision. This step proves it end-to-end.

            $io->section( 'Step 14 — Collision recovery (create → delete → recreate same name)' ) ;

            $collisionName = "__test_roles_collision_$suffix" ;
            $collisionBody =
            [
                Schema::NAME        => $collisionName ,
                Oihana::LEVEL       => 5 ,
                Oihana::COLOR       => '#123456' ,
                Schema::DESCRIPTION => [ ISO639_1::FR => 'Collision' , ISO639_1::EN => 'Collision' ] ,
            ] ;

            [ $first , $firstStatus ] = $this->apiPostVerbose( $client , '/roles' , $collisionBody ) ;
            $firstKey = is_array( $first ) ? ( $first[ Schema::_KEY ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $firstStatus >= 200 && $firstStatus < 300 && $firstKey !== null , "first POST /roles name=$collisionName (status=$firstStatus)" , $passed , $errors ) ;

            if( $firstKey )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/roles/$firstKey" ] ;

                [ , $firstDeleteStatus ] = $this->apiDeleteVerbose( $client , "/roles/$firstKey" ) ;
                [ $passed , $errors ] = $this->check( $io , $firstDeleteStatus >= 200 && $firstDeleteStatus < 300 , "DELETE /roles/$firstKey (status=$firstDeleteStatus)" , $passed , $errors ) ;

                if( $firstDeleteStatus >= 200 && $firstDeleteStatus < 300 )
                {
                    $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/roles/$firstKey" ) ;

                    // Recreate with the exact same name — the gain of Option B.
                    [ $second , $secondStatus ] = $this->apiPostVerbose( $client , '/roles' , $collisionBody ) ;
                    $secondKey = is_array( $second ) ? ( $second[ Schema::_KEY ] ?? null ) : null ;

                    [ $passed , $errors ] = $this->check( $io , $secondStatus >= 200 && $secondStatus < 300 && $secondKey !== null , "recreate POST /roles name=$collisionName (status=$secondStatus — must NOT 409)" , $passed , $errors ) ;

                    if( $secondKey )
                    {
                        $cleanup[] = [ HttpMethod::DELETE , "/roles/$secondKey" ] ;

                        // The two vertices must be distinct (proves the
                        // identifier is tied to the vertex, not the name)
                        // and the second identifier must follow the
                        // role_<_key> convention.
                        $secondRole = $this->apiGet( $client , "/roles/$secondKey" ) ;
                        $secondIdentifier = is_array( $secondRole ) ? ( $secondRole[ Schema::IDENTIFIER ] ?? null ) : null ;

                        [ $passed , $errors ] = $this->check( $io , $secondKey !== $firstKey , "second role has a fresh _key (first=$firstKey, second=$secondKey)" , $passed , $errors ) ;
                        [ $passed , $errors ] = $this->check( $io , $secondIdentifier === RolesController::IDENTIFIER_PREFIX . $secondKey , "second role identifier = role_$secondKey (distinct from the deleted role)" , $passed , $errors ) ;

                        [ , $cleanupDeleteStatus ] = $this->apiDeleteVerbose( $client , "/roles/$secondKey" ) ;
                        if( $cleanupDeleteStatus >= 200 && $cleanupDeleteStatus < 300 )
                        {
                            $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/roles/$secondKey" ) ;
                        }
                    }
                }
            }

            // ========================================================
            // Step 15 — Absolute level bounds (between rule)
            // ========================================================
            //
            // The `level` field is gated by a `between:min,max` rule injected
            // from the [auth.roles] TOML section (defaults to 1..1000). Any
            // POST or PATCH outside that range must produce a validation
            // error.
            //
            // Two pragmatic notes about the expected status codes:
            //
            //  - The framework returns **400 Bad Request** for Somnambulist
            //    validation failures (not 422). Both codes are accepted to
            //    keep the test future-proof if the framework ever switches.
            //  - The above-max case is only directly attributable to the
            //    rule when the caller's own max is ABOVE the configured
            //    max. With a top-tier caller (default test setup), the
            //    controller's hierarchical 403 fires before validation can
            //    reject the value, so the test then degrades gracefully.

            $io->section( 'Step 15 — Absolute level bounds (between rule, configurable via [auth.roles])' ) ;

            $minBound = RoleLevel::MIN_DEFAULT ;
            $maxBound = RoleLevel::MAX_DEFAULT ;

            // Below-min is always testable — the rule fires before any
            // hierarchical check because there is no "level too low" guard
            // in the controller.
            $belowMinStatus = $this->apiPostStatus( $client , '/roles' ,
            [
                Schema::NAME  => "__test_roles_{$suffix}_below_min" ,
                Oihana::COLOR => '#000000' ,
                Oihana::LEVEL => $minBound - 1 ,
            ]) ;

            [ $passed , $errors ] = $this->check( $io , $belowMinStatus === HttpStatusCode::BAD_REQUEST || $belowMinStatus === 422 , "POST /roles level=" . ( $minBound - 1 ) . " (below min $minBound) → 400/422 validation error (got $belowMinStatus)" , $passed , $errors ) ;

            // Above-max: only directly attributable to the rule when the
            // caller cannot trigger the hierarchical 403. With a top-tier
            // caller (callerMax == maxBound), the controller refuses
            // level > callerMax with 403 first — we accept either code.
            $aboveAbsoluteMax = $maxBound + 1 ;

            $aboveMaxStatus = $this->apiPostStatus( $client , '/roles' ,
            [
                Schema::NAME  => "__test_roles_{$suffix}_above_max" ,
                Oihana::COLOR => '#000000' ,
                Oihana::LEVEL => $aboveAbsoluteMax ,
            ]) ;

            $aboveMaxOk = $callerMaxLevel >= $maxBound
                ? in_array( $aboveMaxStatus , [ 400 , 403 , 422 ] , true ) // hierarchical 403 fires first
                : in_array( $aboveMaxStatus , [ 400 , 422 ] , true )       // pure between rejection
                ;

            [ $passed , $errors ] = $this->check( $io , $aboveMaxOk , "POST /roles level=$aboveAbsoluteMax (above max $maxBound) → rejected (got $aboveMaxStatus)" , $passed , $errors ) ;

            // PATCH bounds tests on a transient target role.
            $boundsName = "__test_roles_{$suffix}_bounds_target" ;

            $boundsRole = $this->apiPost( $client , '/roles' ,
            [
                Schema::NAME  => $boundsName ,
                Oihana::COLOR => '#888888' ,
                Oihana::LEVEL => 50 ,
            ]) ;
            $boundsKey = is_array( $boundsRole ) ? ( $boundsRole[ Schema::_KEY ] ?? null ) : null ;

            if( $boundsKey )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/roles/$boundsKey" ] ;

                $patchBelowStatus = $this->apiPatchStatus( $client , "/roles/$boundsKey" , [ Oihana::LEVEL => $minBound - 1 ] ) ;
                [ $passed , $errors ] = $this->check( $io , $patchBelowStatus === HttpStatusCode::BAD_REQUEST || $patchBelowStatus === 422 , "PATCH /roles/$boundsKey level=" . ( $minBound - 1 ) . " (below min $minBound) → 400/422 (got $patchBelowStatus)" , $passed , $errors ) ;

                $patchAboveStatus = $this->apiPatchStatus( $client , "/roles/$boundsKey" , [ Oihana::LEVEL => $aboveAbsoluteMax ] ) ;
                $patchAboveOk = $callerMaxLevel >= $maxBound
                    ? in_array( $patchAboveStatus , [ 400 , 403 , 422 ] , true )
                    : in_array( $patchAboveStatus , [ 400 , 422 ] , true )
                    ;
                [ $passed , $errors ] = $this->check( $io , $patchAboveOk , "PATCH /roles/$boundsKey level=$aboveAbsoluteMax (above max $maxBound) → rejected (got $patchAboveStatus)" , $passed , $errors ) ;
            }
            else
            {
                $io->writeln( '  <comment>·</comment> Could not create bounds-target role — skipping PATCH bounds tests' ) ;
            }

            // ========================================================
            // Step 16 — Reserved top tier (level == MAX)
            // ========================================================
            //
            // The configured maxLevel (1000 by default) is reserved: only a
            // caller whose own ceiling reaches it can create or assign a role
            // at this level. This blocks peer-cloning of the top tier even
            // when the strict hierarchical check would otherwise allow it.
            //
            // Skipped when the caller IS at the top tier — we cannot prove a
            // 403 if the caller is allowed to use the top level.

            $io->section( 'Step 16 — Reserved top tier (level == MAX)' ) ;

            if( $callerMaxLevel < $maxBound )
            {
                $reservedStatus = $this->apiPostStatus( $client , '/roles' ,
                [
                    Schema::NAME  => "__test_roles_{$suffix}_reserved" ,
                    Oihana::COLOR => '#000000' ,
                    Oihana::LEVEL => $maxBound ,
                ]) ;

                [ $passed , $errors ] = $this->check( $io , $reservedStatus === HttpStatusCode::FORBIDDEN , "POST /roles level=$maxBound (reserved top, caller max=$callerMaxLevel) → 403 (got $reservedStatus)" , $passed , $errors ) ;

                if( $boundsKey )
                {
                    $patchReservedStatus = $this->apiPatchStatus( $client , "/roles/$boundsKey" , [ Oihana::LEVEL => $maxBound ] ) ;
                    [ $passed , $errors ] = $this->check( $io , $patchReservedStatus === HttpStatusCode::FORBIDDEN , "PATCH /roles/$boundsKey level=$maxBound (reserved top) → 403 (got $patchReservedStatus)" , $passed , $errors ) ;
                }
            }
            else
            {
                $io->writeln( "  <comment>·</comment> Caller reaches the top tier ($callerMaxLevel == $maxBound) — reserved-top check is a no-op for this caller; skipping" ) ;
            }

            // ========================================================
            // Step 17 — DELETE strict (peer-level cannot be removed)
            // ========================================================
            //
            // DELETE rejects roles at a level >= the caller's max — strict
            // alignment with the PATCH hierarchy (which uses '>'). A user
            // cannot remove a peer-level role because the suppression is
            // strictly more destructive than the modification.
            //
            // Skipped when the caller is at the top tier — creating a peer-
            // level role would itself be blocked by Step 16's reservation.

            $io->section( 'Step 17 — DELETE strict (peer-level role refused)' ) ;

            if( $callerMaxLevel < $maxBound && $callerMaxLevel > 0 )
            {
                $peerName = "__test_roles_{$suffix}_peer" ;

                $peerRole = $this->apiPost( $client , '/roles' ,
                [
                    Schema::NAME  => $peerName ,
                    Oihana::COLOR => '#999999' ,
                    Oihana::LEVEL => $callerMaxLevel , // exact peer level
                ]) ;
                $peerKey = is_array( $peerRole ) ? ( $peerRole[ Schema::_KEY ] ?? null ) : null ;

                if( $peerKey )
                {
                    $cleanup[] = [ HttpMethod::DELETE , "/roles/$peerKey" ] ;

                    $peerDeleteStatus = $this->apiDeleteStatus( $client , "/roles/$peerKey" ) ;
                    [ $passed , $errors ] = $this->check( $io , $peerDeleteStatus === HttpStatusCode::FORBIDDEN , "DELETE /roles/$peerKey (peer level $callerMaxLevel) → 403 (got $peerDeleteStatus)" , $passed , $errors ) ;
                }
                else
                {
                    $io->writeln( "  <comment>·</comment> Could not create peer-level role at level $callerMaxLevel — skipping DELETE strict test" ) ;
                }
            }
            else
            {
                $io->writeln( "  <comment>·</comment> Caller at top tier or max=0 — skipping peer-level DELETE check" ) ;
            }

            // ========================================================
            // Step 18 — Protected freeze (level + default on PATCH)
            // ========================================================
            //
            // A protected role refuses HTTP edits to its `level` and
            // `default` flag — the seed TOML and the dedicated CLI commands
            // (`auth:roles:set-default`, `auth:roles:set-protected`) are the
            // sole legitimate ways to flip them. Cosmetic fields (color,
            // description) remain mutable so a typo in a fr/en label can be
            // fixed via the admin UI.
            //
            // Requires a top-tier caller — otherwise the hierarchical check
            // (level > callerMax) fires first on the seeded protected roles
            // (admin level=100, superadmin level=1000) and we never reach the
            // protected freeze logic.

            $io->section( 'Step 18 — Protected freeze (level + default refused, color + description allowed)' ) ;

            if( $callerMaxLevel >= $maxBound )
            {
                $guestKey      = $this->resolveRoleKeyByName( $client , RoleName::GUEST ) ;
                $superadminKey = $this->resolveRoleKeyByName( $client , RoleName::SUPERADMIN ) ;

                if( $superadminKey )
                {
                    $freezeLevelStatus = $this->apiPatchStatus( $client , "/roles/$superadminKey" , [ Oihana::LEVEL => $maxBound - 1 ] ) ;
                    [ $passed , $errors ] = $this->check( $io , $freezeLevelStatus === HttpStatusCode::FORBIDDEN , "PATCH /roles/superadmin {level: " . ( $maxBound - 1 ) . "} → 403 protected freeze (got $freezeLevelStatus)" , $passed , $errors ) ;

                    // Cosmetic fields must remain editable on protected roles
                    $colorBefore = $this->apiGet( $client , "/roles/$superadminKey" )[ Oihana::COLOR ] ?? null ;

                    $cosmeticStatus = $this->apiPatchStatus( $client , "/roles/$superadminKey" , [ Oihana::COLOR => '#FF00FF' ] ) ;
                    [ $passed , $errors ] = $this->check( $io , $cosmeticStatus >= 200 && $cosmeticStatus < 300 , "PATCH /roles/superadmin {color: #FF00FF} → 200 (cosmetic stays editable, got $cosmeticStatus)" , $passed , $errors ) ;

                    // Restore the original color so the test is repeatable
                    if( $colorBefore )
                    {
                        $this->apiPatchStatus( $client , "/roles/$superadminKey" , [ Oihana::COLOR => $colorBefore ] ) ;
                    }
                }
                else
                {
                    $io->writeln( '  <comment>·</comment> No superadmin role found — skipping protected freeze (level)' ) ;
                }

                if( $guestKey )
                {
                    // Sanity check: the freeze only fires when guest is
                    // actually protected in Arango. A stale runtime where
                    // the seed update has not been materialized would
                    // produce a misleading 200 here.
                    $guestDoc           = $this->apiGet( $client , "/roles/$guestKey" ) ;
                    $guestIsProtected   = is_array( $guestDoc ) && ( $guestDoc[ Oihana::PROTECTED ] ?? null ) === true ;

                    if( !$guestIsProtected )
                    {
                        $io->writeln( '  <comment>·</comment> guest.protected is not true in Arango — skipping default freeze test (materialize the seeds to propagate it)' ) ;
                    }
                    else
                    {
                        $freezeDefaultStatus = $this->apiPatchStatus( $client , "/roles/$guestKey" , [ Oihana::DEFAULT => false ] ) ;
                        [ $passed , $errors ] = $this->check( $io , $freezeDefaultStatus === HttpStatusCode::FORBIDDEN , "PATCH /roles/guest {default: false} → 403 protected freeze (got $freezeDefaultStatus)" , $passed , $errors ) ;
                    }
                }
                else
                {
                    $io->writeln( '  <comment>·</comment> No guest role found — skipping protected freeze (default)' ) ;
                }
            }
            else
            {
                $io->writeln( "  <comment>·</comment> Caller below top tier ($callerMaxLevel < $maxBound) — hierarchical check shadows protected freeze; skipping" ) ;
            }

            // ========================================================
            // Step 19 — HTTP flag lock (system / protected / default silently dropped on PATCH)
            // ========================================================
            //
            // The three flags `system`, `protected`, `default` are CLI-only.
            // POST already forces them to false via Arango::VALUE; PATCH
            // silently strips them from the body so a sneaky body never
            // promotes a regular role. The check is silent on purpose — no
            // 403 — to avoid breaking integrations that send the full
            // entity back unchanged.

            $io->section( 'Step 19 — HTTP flag lock on PATCH (system/protected/default silently ignored)' ) ;

            if( $boundsKey )
            {
                $sneakyPatchStatus = $this->apiPatchStatus( $client , "/roles/$boundsKey" ,
                [
                    Oihana::COLOR     => '#777777' ,
                    Oihana::SYSTEM    => true ,
                    Oihana::PROTECTED => true ,
                    Oihana::DEFAULT   => true ,
                ]) ;

                [ $passed , $errors ] = $this->check( $io , $sneakyPatchStatus >= 200 && $sneakyPatchStatus < 300 , "PATCH /roles/$boundsKey with sneaky flags → 200 (silently dropped, got $sneakyPatchStatus)" , $passed , $errors ) ;

                $afterSneaky = $this->apiGet( $client , "/roles/$boundsKey" ) ;

                $sysAfter = $afterSneaky[ Oihana::SYSTEM ]    ?? null ;
                $proAfter = $afterSneaky[ Oihana::PROTECTED ] ?? null ;
                $defAfter = $afterSneaky[ Oihana::DEFAULT ]   ?? null ;
                $colAfter = $afterSneaky[ Oihana::COLOR ]     ?? null ;

                [ $passed , $errors ] = $this->check( $io , $sysAfter === false , 'system stays false after PATCH attempt (got ' . var_export( $sysAfter , true ) . ')'    , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , $proAfter === false , 'protected stays false after PATCH attempt (got ' . var_export( $proAfter , true ) . ')' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , $defAfter === false , 'default stays false after PATCH attempt (got ' . var_export( $defAfter , true ) . ' — if NULL, check that the route cache was flushed after the AQL::FIELDS update)' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , $colAfter === '#777777' , 'cosmetic field still updated alongside the dropped flags (got ' . var_export( $colAfter , true ) . ')' , $passed , $errors ) ;
            }
            else
            {
                $io->writeln( '  <comment>·</comment> No bounds-target role available — skipping HTTP flag lock test' ) ;
            }

            // ========================================================
            // Step 20 — Name canonicalisation + uniqueness
            // ========================================================
            //
            // The role `name` is canonicalised at the controller boundary
            // (mb_strtolower + trim) before the uniqueness check and
            // validation rule run. This single transformation point keeps
            // the lookup value in lockstep with the value finally written
            // to Arango, so case- and whitespace-variant duplicates are
            // refused with a 409. The persistent unique index on
            // `roles.name` is the race-condition guardrail.

            $io->section( 'Step 20 — Name canonicalisation (trim + lowercase) + uniqueness' ) ;

            $canonicalSuffix = bin2hex( random_bytes( 4 ) ) ;
            $canonicalRaw    = "  TEST_CANON_$canonicalSuffix  " ;
            $canonicalLower  = "test_canon_$canonicalSuffix" ;

            // 20.A — Canonicalisation at POST: leading/trailing spaces are
            // stripped and the name is lowercased before being stored.
            [ $canonRole , $canonStatus ] = $this->apiPostVerbose( $client , '/roles' ,
            [
                Schema::NAME  => $canonicalRaw ,
                Oihana::COLOR => '#22C55E' ,
                Oihana::LEVEL => 50 ,
            ]) ;
            $canonKey = is_array( $canonRole ) ? ( $canonRole[ Schema::_KEY ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $canonStatus === HttpStatusCode::OK && $canonKey !== null , "POST /roles name='$canonicalRaw' → 200 + _key (got $canonStatus)" , $passed , $errors ) ;

            if( $canonKey )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/roles/$canonKey" ] ;

                $storedName = is_array( $canonRole ) ? ( $canonRole[ Schema::NAME ] ?? null ) : null ;
                [ $passed , $errors ] = $this->check( $io , $storedName === $canonicalLower , "stored name is canonical '$canonicalLower' (got " . var_export( $storedName , true ) . ')' , $passed , $errors ) ;
            }

            // 20.B — Duplicate at POST: a different casing of the same
            // canonical name must collide.
            $duplicateRaw = strtoupper( $canonicalLower ) ; // e.g. "TEST_CANON_xxxx"

            $duplicateStatus = $this->apiPostStatus( $client , '/roles' ,
            [
                Schema::NAME  => $duplicateRaw ,
                Oihana::COLOR => '#EF4444' ,
                Oihana::LEVEL => 50 ,
            ]) ;

            [ $passed , $errors ] = $this->check( $io , $duplicateStatus === HttpStatusCode::CONFLICT , "POST /roles name='$duplicateRaw' (canonical clash with '$canonicalLower') → 409 (got $duplicateStatus)" , $passed , $errors ) ;

            // 20.C — Regex rejection: '@' is not in [a-z0-9 _-] so the
            // RoleNameRule rejects the value via the validator (400).
            $badRaw    = "Bad@Name_$canonicalSuffix" ;
            $badStatus = $this->apiPostStatus( $client , '/roles' ,
            [
                Schema::NAME  => $badRaw ,
                Oihana::COLOR => '#EF4444' ,
                Oihana::LEVEL => 50 ,
            ]) ;

            [ $passed , $errors ] = $this->check( $io , in_array( $badStatus , [ 400 , 422 ] , true ) , "POST /roles name='$badRaw' (illegal '@') → 400/422 validation error (got $badStatus)" , $passed , $errors ) ;

            // 20.D — No-op rename: PATCHing the role with its current
            // canonical name must NOT trigger a self-conflict.
            if( $canonKey )
            {
                $noopStatus = $this->apiPatchStatus( $client , "/roles/$canonKey" , [ Schema::NAME => $canonicalLower ] ) ;
                [ $passed , $errors ] = $this->check( $io , $noopStatus >= 200 && $noopStatus < 300 , "PATCH /roles/$canonKey name='$canonicalLower' (no-op rename) → 200 (got $noopStatus)" , $passed , $errors ) ;
            }

            // 20.E — Cross-role conflict: create a second role and try to
            // PATCH it to the first role's canonical name.
            $secondRaw    = "test_canon_other_$canonicalSuffix" ;
            $secondRole   = $this->apiPost( $client , '/roles' ,
            [
                Schema::NAME  => $secondRaw ,
                Oihana::COLOR => '#3B82F6' ,
                Oihana::LEVEL => 50 ,
            ]) ;
            $secondKey    = is_array( $secondRole ) ? ( $secondRole[ Schema::_KEY ] ?? null ) : null ;

            if( $secondKey && $canonKey )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/roles/$secondKey" ] ;

                $crossStatus = $this->apiPatchStatus( $client , "/roles/$secondKey" , [ Schema::NAME => $canonicalLower ] ) ;
                [ $passed , $errors ] = $this->check( $io , $crossStatus === HttpStatusCode::CONFLICT , "PATCH /roles/$secondKey name='$canonicalLower' (clash with role $canonKey) → 409 (got $crossStatus)" , $passed , $errors ) ;
            }
            else
            {
                $io->writeln( '  <comment>·</comment> Could not set up cross-role conflict scenario — skipping' ) ;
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
    // Private — Assertion + helpers
    // =========================================================================

    /**
     * Resolve the caller's maximum role level by walking /me/roles.
     *
     * Falls back to 0 if no role is resolvable (defensive — will force the
     * "level above max" assertions to compare against 1 and still be meaningful).
     */
    private function resolveCallerMaxLevel( Client $client ) :int
    {
        $roles = $this->apiGet( $client , '/me/roles' ) ;

        if( !is_array( $roles ) )
        {
            return 0 ;
        }

        $max = 0 ;

        foreach( $roles as $role )
        {
            $level = (int) ( $role[ Oihana::LEVEL ] ?? 0 ) ;

            if( $level > $max )
            {
                $max = $level ;
            }
        }

        return $max ;
    }

    /**
     * Check whether a list of role documents contains the given role `_key`.
     */
    private function containsRole( array $roles , string $roleKey ) :bool
    {
        return array_any
        (
            $roles ,
            fn( mixed $role ) :bool => ( is_array( $role ) ? ( $role[ Schema::_KEY ] ?? null ) : ( $role->_key ?? null ) ) === $roleKey
        ) ;
    }

    /**
     * Resolve a role's `_key` by its `name` via the list endpoint.
     *
     * `GET /roles/{id}` routes resolve by `_key`, so fetching `/roles/guest` or
     * `/roles/superadmin` silently returns nothing (numeric _keys only). The
     * list endpoint must be walked to cross-reference a name back to its key.
     */
    private function resolveRoleKeyByName( Client $client , string $name ) :?string
    {
        $roles = $this->apiGet( $client , '/roles?limit=500' ) ;

        if( !is_array( $roles ) )
        {
            return null ;
        }

        foreach( $roles as $role )
        {
            if( ( $role[ Schema::NAME ] ?? null ) === $name )
            {
                return $role[ Schema::_KEY ] ?? null ;
            }
        }

        return null ;
    }

    /**
     * Check whether an /me/permissions/effective payload contains the permission
     * identified by the given `_key`.
     *
     * The effective payload is a flat list of Casbin policy tuples
     * `[subject, domain, object, action, effect]` (exposed either as a
     * numerically-indexed array or as an associative one — both shapes are
     * accepted). We match by `object + action`, which is the logical
     * identity of a permission in Casbin — subject changes with the role
     * but the permission's resource and verb do not.
     *
     * Used by the rename-invariance assertion to prove that the caller
     * still transitively inherits a given permission after a PATCH rename
     * on a role they hold.
     *
     * @param Client $client    Authenticated HTTP client for the permission lookup.
     * @param mixed  $effective The decoded /me/permissions/effective response.
     * @param string $permKey   The ArangoDB `_key` of the target permission.
     *
     * @return bool True if the permission is present in the effective list.
     */
    private function effectiveContainsPermission( Client $client , mixed $effective , string $permKey ) :bool
    {
        if( !is_array( $effective ) )
        {
            return false ;
        }

        $perm = $this->apiGet( $client , "/permissions/$permKey" ) ;

        $object = is_array( $perm ) ? ( $perm[ Oihana::OBJECT ] ?? null ) : null ;
        $action = is_array( $perm ) ? ( $perm[ Oihana::ACTION ] ?? null ) : null ;

        if( !$object || !$action )
        {
            return false ;
        }

        return array_any
        (
            $effective ,
            fn( mixed $entry ) :bool => ( $entry[2] ?? $entry[ Oihana::OBJECT ] ?? null ) === $object
                                     && ( $entry[3] ?? $entry[ Oihana::ACTION ] ?? null ) === $action
        ) ;
    }

}
