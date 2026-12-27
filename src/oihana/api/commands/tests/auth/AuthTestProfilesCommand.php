<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;
use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiTestHousekeepingTrait;
use oihana\api\commands\tests\auth\traits\ApiTestLockTrait;

use oihana\arango\enums\Arango;
use oihana\api\commands\tests\traits\ArangoTestFixturesTrait;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\api\commands\tests\traits\ApiTestRateLimitTrait;
use oihana\api\controllers\auth\UsersController;
use oihana\enums\http\HttpMethod;
use oihana\enums\Output;
use oihana\memcached\traits\MemcachedInitTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;
use org\iso\ISO639_1;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

/**
 * Integration test for the user profiles surface (`/profiles` + profile-based
 * user creation).
 *
 * Block A — `/profiles` CRUD :
 * - POST   /profiles            (create a throwaway profile)
 * - GET    /profiles/{id}       (read it back)
 * - GET    /profiles            (list) + GET /profiles/count
 * - PATCH  /profiles/{id}       (partial update)
 * - DELETE /profiles/{id}
 *
 * Block B — profile-based creation (`POST /users { profile, owner }`) :
 * created in a later increment.
 *
 * Every created document is cleaned up at the end (the profile via
 * DELETE /profiles/{id}); ephemeral users created in block B use
 * `sendInvitation=false` so Zitadel never auto-mails.
 *
 * Usage :
 * ```shell
 * bin/console.php command:auth:test:profiles --token <access_token>
 * bin/console.php command:auth:test:profiles --token <access_token> --url https://my-api.localhost
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestProfilesCommand extends Kernel
{
    /**
     * Creates a new AuthTestProfilesCommand instance.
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
        $this->initializeMemcached( $init , $container ) ;

        $this->peopleModel              = is_string( $init[ self::PEOPLE_MODEL ]              ?? null ) ? $init[ self::PEOPLE_MODEL ]              : null ;
        $this->peopleCollection         = is_string( $init[ self::PEOPLE_COLLECTION ]         ?? null ) ? $init[ self::PEOPLE_COLLECTION ]         : null ;
        $this->userHasIdentityCollection = is_string( $init[ self::USER_HAS_IDENTITY_COLLECTION ] ?? null ) ? $init[ self::USER_HAS_IDENTITY_COLLECTION ] : null ;
    }

    use ApiAssertionsTrait       ,
        ApiClientTrait           ,
        ApiTestHousekeepingTrait ,
        ApiTestLockTrait         ,
        ApiTestRateLimitTrait    ,
        ArangoTestFixturesTrait  ,
        ArangoTrait              ,
        MemcachedInitTrait       ;

    /**
     * Initialization key for the people Documents model — used to insert and
     * remove a throwaway "owner" person for the profile-based creation test
     * (we never write to `people` outside this synthetic test fixture).
     */
    /**
     * The prefix the throwaway owners of this command carry.
     *
     * 🚨 Deliberately NOT named `TEST_PREFIX` : the class composes
     * {@see ApiTestHousekeepingTrait}, which declares that constant with a
     * different value, and PHP refuses a composition where the two differ.
     */
    public const string OWNER_PREFIX = '__test_owner_' ;

    public const string PEOPLE_MODEL = 'peopleModel' ;

    /**
     * Initialization key for the `people` collection name (AQL sweep of leftover
     * fake owners).
     */
    public const string PEOPLE_COLLECTION = 'peopleCollection' ;

    /**
     * Initialization key for the `user_has_identity` collection name (cascade
     * probe + dangling-edge sweep).
     */
    public const string USER_HAS_IDENTITY_COLLECTION = 'userHasIdentityCollection' ;

    /**
     * The people Documents model id (resolved from the container at runtime).
     */
    protected ?string $peopleModel = null ;

    /**
     * The `people` collection name.
     */
    protected ?string $peopleCollection = null ;

    /**
     * The `user_has_identity` collection name.
     */
    protected ?string $userHasIdentityCollection = null ;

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

        $io->title( 'User Profiles Integration Test' ) ;

        // 🚨 This command seeds `people` under `__test_owner_`, and five other
        // commands sweep that very collection on `__test_` — which matches it.
        // Without the shared lock, a run of one of them erases this one's owners
        // mid-flight and the steps that read them answer a red that is nobody's
        // fault.
        if ( !$this->acquireFixturesLock( $input , $output ) )
        {
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $client = $this->buildApiClient( $input , $io ) ;

        if( $client === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // Reset Memcached rate-limit counters so a long run does not 429 itself.
        $this->resetRateLimitCounters( $io ) ;

        // Self-heal : remove any leftover `__test_*` artifact from a previous
        // run that crashed mid-way (deletions cascade Zitadel + Casbin via the
        // API). Keeps repeated runs idempotent without dump/restore.
        $io->section( 'Step 0 — Housekeeping (sweep leftover test artifacts)' ) ;
        $this->sweepTestUsers     ( $client , $io ) ;
        $this->sweepTestResources ( $client , $io , '/profiles' ) ;
        $this->sweepTestResources ( $client , $io , '/roles' ) ;
        $this->sweepArangoTestData( $io ) ; // fake owners + dangling identity edges (no HTTP route)
        $io->writeln( '  <info>✓</info> housekeeping done' ) ;

        $io->writeln( '' ) ;

        $cleanup  = [] ;
        $errors   = 0 ;
        $passed   = 0 ;
        $ownerKey = null ; // hoisted : the fake owner is dropped in the cleanup section

        try
        {
            $suffix      = bin2hex( random_bytes( 4 ) ) ;
            $name        = "__test_profile_$suffix" ;
            $description = [ ISO639_1::FR => 'Profil de test', ISO639_1::EN => 'Test profile' ] ;
            $color       = '#2E7D32' ;
            // `role` must reference a real role : `GET /profiles` expands it
            // through a JOIN (commit ac728524e), so a dangling reference reads
            // back as `null`. A throwaway role is created in Step 1 just below.
            // `expectedType` stays a free `additionalType` string (only matched
            // against a person at `POST /users`).
            $expectedType = 'https://schema.oihana.xyz/Seller' ;

            // ----- Step 1 — POST /profiles (with a real, resolvable role)
            $io->section( 'Step 1 — Create a profile (POST /profiles)' ) ;

            // `role` is JOINED on reads, so the profile must point to an
            // existing role — create a throwaway one and reference it.
            [ $smokeRole , $smokeRoleStatus ] = $this->apiPostVerbose( $client , '/roles' ,
            [
                Schema::NAME  => "__test_profile_smoke_role_$suffix" ,
                Oihana::LEVEL => 10 ,
            ]) ;
            $smokeRoleKey = is_array( $smokeRole ) ? ( $smokeRole[ Schema::_KEY ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $smokeRoleStatus >= 200 && $smokeRoleStatus < 300 && $smokeRoleKey !== null , "POST /roles (smoke role, status=$smokeRoleStatus, _key=$smokeRoleKey)" , $passed , $errors ) ;

            if( $smokeRoleKey )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/roles/$smokeRoleKey" ] ;
            }

            $profileBody =
            [
                Schema::NAME          => $name ,
                Schema::DESCRIPTION   => $description ,
                Oihana::COLOR         => $color ,
                Oihana::ROLE          => $smokeRoleKey ,
                Oihana::EXPECTED_TYPE => $expectedType ,
            ] ;

            [ $created , $createStatus , $createRaw ] = $this->apiPostVerbose( $client , '/profiles' , $profileBody ) ;
            $profileKey = is_array( $created ) ? ( $created[ Schema::_KEY ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $createStatus >= 200 && $createStatus < 300 && $profileKey !== null , "POST /profiles (status=$createStatus, _key=$profileKey)" , $passed , $errors ) ;

            if( !$profileKey )
            {
                $io->writeln( '  <comment>  request body:</comment> ' . json_encode( $profileBody , JSON_UNESCAPED_SLASHES ) ) ;
                $io->writeln( '  <comment>  response body:</comment> ' . substr( $createRaw , 0 , 400 ) ) ;
                $io->error( 'Cannot continue — profile creation failed' ) ;

                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $cleanup[] = [ HttpMethod::DELETE , "/profiles/$profileKey" ] ;

            // ----- Step 2 — GET /profiles/{id}
            $io->section( 'Step 2 — Read it back (GET /profiles/{id})' ) ;

            $profile = $this->apiGet( $client , "/profiles/$profileKey" ) ;
            $profile = is_array( $profile ) ? $profile : [] ;

            [ $passed , $errors ] = $this->check( $io , ( $profile[ Schema::NAME ]          ?? null ) === $name         , "name = $name" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $profile[ Oihana::ROLE ]  ?? null ) && ( $profile[ Oihana::ROLE ][ Schema::_KEY ] ?? null ) === $smokeRoleKey , "role joined on read (role._key = $smokeRoleKey)" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $profile[ Oihana::EXPECTED_TYPE ] ?? null ) === $expectedType , "expectedType = $expectedType" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $profile[ Oihana::COLOR ]         ?? null ) === $color        , "color = $color" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $profile[ Schema::DESCRIPTION ] ?? null , $description ) , 'description persisted (i18n fr/en)' , $passed , $errors ) ;

            $originalModified = $profile[ Schema::MODIFIED ] ?? null ;

            // ----- Step 3 — GET /profiles (list) + GET /profiles/count
            $io->section( 'Step 3 — List & count (GET /profiles, GET /profiles/count)' ) ;

            $list        = $this->apiGet( $client , '/profiles?limit=100' ) ;
            $listIsArray = is_array( $list ) ;
            [ $passed , $errors ] = $this->check( $io , $listIsArray , 'GET /profiles returns array' , $passed , $errors ) ;

            if( $listIsArray )
            {
                $found = false ;

                foreach( $list as $row )
                {
                    if( ( $row[ Schema::_KEY ] ?? null ) === $profileKey )
                    {
                        $found = true ;
                        break ;
                    }
                }

                [ $passed , $errors ] = $this->check( $io , $found , 'created profile appears in list' , $passed , $errors ) ;
            }

            $countRaw = $this->apiGet( $client , '/profiles/count' ) ;
            $countVal = is_numeric( $countRaw )
                ? (int) $countRaw
                : ( is_array( $countRaw ) ? (int) ( $countRaw[ Oihana::TOTAL ] ?? $countRaw[ Output::COUNT ] ?? ( $countRaw[ 0 ] ?? 0 ) ) : 0 ) ;
            [ $passed , $errors ] = $this->check( $io , $countVal >= 1 , "GET /profiles/count >= 1 (got $countVal)" , $passed , $errors ) ;

            // ----- Step 4 — PATCH /profiles/{id}
            $io->section( 'Step 4 — Update (PATCH /profiles/{id})' ) ;

            // A short sleep so the `modified` timestamp moves forward observably.
            usleep( 1_100_000 ) ; // 1.1s

            $patchBody =
            [
                Schema::NAME        => "{$name}_patched" ,
                Oihana::COLOR       => '#F59E0B' ,
                Schema::DESCRIPTION => [ ISO639_1::FR => 'Profil patché' , ISO639_1::EN => 'Patched profile' ] ,
            ] ;

            [ $patched , $patchStatus , $patchRaw ] = $this->apiPatchVerbose( $client , "/profiles/$profileKey" , $patchBody ) ;
            [ $passed , $errors ] = $this->check( $io , $patched !== null , "PATCH /profiles/$profileKey (status=$patchStatus)" , $passed , $errors ) ;

            if( $patched === null )
            {
                $io->writeln( '  <comment>  response body:</comment> ' . substr( $patchRaw , 0 , 400 ) ) ;
            }

            $after = $this->apiGet( $client , "/profiles/$profileKey" ) ;
            $after = is_array( $after ) ? $after : [] ;

            [ $passed , $errors ] = $this->check( $io , ( $after[ Schema::NAME ]  ?? null ) === $patchBody[ Schema::NAME ]  , 'name updated in GET'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $after[ Oihana::COLOR ] ?? null ) === $patchBody[ Oihana::COLOR ] , 'color updated in GET' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->descriptionMatches( $after[ Schema::DESCRIPTION ] ?? null , $patchBody[ Schema::DESCRIPTION ] ) , 'description updated in GET (i18n fr/en)' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $after[ Schema::MODIFIED ] ?? null ) !== null && ( $after[ Schema::MODIFIED ] ?? null ) !== $originalModified , 'modified timestamp advanced on PATCH' , $passed , $errors ) ;

            // ----- Step 5 — DELETE /profiles/{id}
            $io->section( 'Step 5 — Delete (DELETE /profiles/{id})' ) ;

            [ $deleteResult , $deleteStatus , $deleteRaw ] = $this->apiDeleteVerbose( $client , "/profiles/$profileKey" ) ;
            $deleted = $deleteStatus >= 200 && $deleteStatus < 300 ;
            [ $passed , $errors ] = $this->check( $io , $deleted , "DELETE /profiles/$profileKey (status=$deleteStatus)" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $this->deleteReturnedOld( $deleteResult ) , 'DELETE response contains the OLD document (proof of actual removal)' , $passed , $errors ) ;

            if( $deleted )
            {
                $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/profiles/$profileKey" ) ;

                [ $goneDoc , $goneStatus ] = $this->apiGetVerbose( $client , "/profiles/$profileKey" ) ;
                $gone = $goneStatus === 404 || ( $goneStatus === 200 && $goneDoc === null ) ;
                [ $passed , $errors ] = $this->check( $io , $gone , "profile no longer retrievable (GET status=$goneStatus)" , $passed , $errors ) ;
            }

            // =====================================================
            // Block B — profile-based user creation
            // =====================================================

            // A synthetic owner type : the fake person's additionalType and the
            // profile's expectedType only need to MATCH (the server compares
            // them). Kept context-free so this lib command stays decoupled from
            // any business schema.
            $ownerType = 'https://schema.oihana.xyz/TestOwner' ;

            // ----- Step 6 — Create a throwaway role (POST /roles)
            $io->section( 'Step 6 — Create a throwaway role (POST /roles)' ) ;

            $roleBody =
            [
                Schema::NAME  => "__test_profile_role_$suffix" ,
                Oihana::LEVEL => 10 , // low enough that the caller can always assign it
            ] ;

            [ $role , $roleStatus , $roleRaw ] = $this->apiPostVerbose( $client , '/roles' , $roleBody ) ;
            $roleKey = is_array( $role ) ? ( $role[ Schema::_KEY ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $roleStatus >= 200 && $roleStatus < 300 && $roleKey !== null , "POST /roles (status=$roleStatus, _key=$roleKey)" , $passed , $errors ) ;

            if( $roleKey )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/roles/$roleKey" ] ;
            }

            // ----- Step 7 — Insert a fake owner person (direct people insert)
            $io->section( 'Step 7 — Insert a fake owner person' ) ;

            $ownerId  = "__test_owner_$suffix" ;
            $ownerKey = null ;

            if( $this->peopleModel !== null )
            {
                try
                {
                    $inserted = $this->container->get( $this->peopleModel )->insert
                    ([
                        Arango::DOC =>
                        [
                            Schema::ID              => $ownerId ,
                            Schema::GIVEN_NAME      => 'Test' ,
                            Schema::FAMILY_NAME     => "Owner$suffix" ,
                            Schema::ADDITIONAL_TYPE => $ownerType ,
                        ] ,
                    ]) ;

                    $ownerKey = is_object( $inserted ) ? ( $inserted->_key ?? null ) : null ;
                }
                catch( Throwable $e )
                {
                    $io->writeln( '  <comment>  insert error:</comment> ' . $e->getMessage() ) ;
                }
            }

            [ $passed , $errors ] = $this->check( $io , $ownerKey !== null , "fake owner person inserted (_key=$ownerKey)" , $passed , $errors ) ;

            // ----- Step 8 — Create a profile bound to the role + expectedType
            $io->section( 'Step 8 — Create a profile (role + expectedType)' ) ;

            $bProfileKey = null ;

            if( $roleKey && $ownerKey )
            {
                $bProfileBody =
                [
                    Schema::NAME          => "__test_profile_b_$suffix" ,
                    Oihana::ROLE          => $roleKey ,
                    Oihana::EXPECTED_TYPE => $ownerType ,
                ] ;

                [ $bProfile , $bStatus , $bRaw ] = $this->apiPostVerbose( $client , '/profiles' , $bProfileBody ) ;
                $bProfileKey = is_array( $bProfile ) ? ( $bProfile[ Schema::_KEY ] ?? null ) : null ;

                [ $passed , $errors ] = $this->check( $io , $bStatus >= 200 && $bStatus < 300 && $bProfileKey !== null , "POST /profiles (status=$bStatus, _key=$bProfileKey)" , $passed , $errors ) ;

                if( $bProfileKey )
                {
                    $cleanup[] = [ HttpMethod::DELETE , "/profiles/$bProfileKey" ] ;
                }
            }

            // ----- Step 9 — Create a user via the profile
            $io->section( 'Step 9 — Create a user via the profile (POST /users { profile, owner })' ) ;

            $userKey = null ;

            if( $bProfileKey )
            {
                $userEmail = "__test_byprofile_$suffix@example.com" ;
                $userBody  =
                [
                    Schema::GIVEN_NAME                   => 'Test' ,
                    Schema::FAMILY_NAME                  => "ByProfile$suffix" ,
                    Schema::EMAIL                        => $userEmail ,
                    UsersController::PROFILE_KEY         => $bProfileKey ,
                    UsersController::OWNER_KEY           => $ownerKey ,
                    UsersController::SEND_INVITATION_KEY => false ,
                ] ;

                [ $createdUser , $userStatus , $userRaw ] = $this->apiPostVerbose( $client , '/users' , $userBody ) ;
                $userKey = is_array( $createdUser ) ? ( $createdUser[ Schema::_KEY ] ?? null ) : null ;

                // Robust teardown : if the response did not surface the _key (e.g.
                // a 500 raised while building the response, after the row was
                // created), recover it by email so cleanup never leaks the user.
                if( !$userKey )
                {
                    $userKey = $this->resolveUserKeyByEmail( $client , $userEmail ) ;
                }

                [ $passed , $errors ] = $this->check( $io , $userStatus >= 200 && $userStatus < 300 && $userKey !== null , "POST /users { profile, owner } (status=$userStatus, _key=$userKey)" , $passed , $errors ) ;

                if( !$userKey )
                {
                    $io->writeln( '  <comment>  response body:</comment> ' . substr( $userRaw , 0 , 400 ) ) ;
                }

                if( $userKey )
                {
                    // Safety-net only : Step 13 deletes this user (without a prior
                    // detach, on purpose, to probe the cascade) and drops this
                    // entry. If Step 13 is skipped, the cleanup still removes the
                    // user, and Step 0's Arango sweep collects any dangling edge.
                    $cleanup[] = [ HttpMethod::DELETE , "/users/$userKey" ] ;
                }
            }

            // ----- Step 10 — The profile role is assigned to the user
            $io->section( 'Step 10 — Profile role assigned' ) ;

            if( $userKey )
            {
                $userDoc = $this->apiGet( $client , "/users/$userKey" ) ;
                $roles   = ( is_array( $userDoc ) && is_array( $userDoc[ Oihana::ROLES ] ?? null ) ) ? $userDoc[ Oihana::ROLES ] : [] ;

                $hasRole = false ;

                foreach( $roles as $r )
                {
                    if( ( $r[ Schema::_KEY ] ?? null ) === $roleKey )
                    {
                        $hasRole = true ;
                        break ;
                    }
                }

                [ $passed , $errors ] = $this->check( $io , $hasRole , "profile role ($roleKey) assigned to the created user" , $passed , $errors ) ;
            }

            // ----- Step 11 — The business identity is attached
            $io->section( 'Step 11 — Business identity attached' ) ;

            if( $userKey )
            {
                $identities = $this->apiGet( $client , "/users/$userKey/identities" ) ;
                $identities = is_array( $identities ) ? $identities : [] ;

                $first   = $identities[ 0 ] ?? null ;
                $subject = is_array( $first ) ? ( $first[ Oihana::SUBJECT ] ?? null ) : null ;
                $subject = is_array( $subject ) ? $subject : [] ;

                [ $passed , $errors ] = $this->check( $io , count( $identities ) >= 1 , 'one identity attached' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $subject[ Schema::ID ]              ?? null ) === $ownerId   , "identity subject.id == $ownerId" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $subject[ Schema::ADDITIONAL_TYPE ] ?? null ) === $ownerType , 'identity subject.additionalType matches' , $passed , $errors ) ;
            }

            // ----- Step 12 — Validation guards on profile-based creation (422, 409)
            $io->section( 'Step 12 — Profile-based creation guards (422, 409)' ) ;

            if( $bProfileKey )
            {
                // Helper : POST /users expecting a refusal ; clean up if the guard
                // unexpectedly let a user through.
                $expectRefusal = function( array $body , string $label , int $expected = 422 ) use ( $client , $io , &$cleanup , &$passed , &$errors )
                {
                    [ $created , $status ] = $this->apiPostVerbose( $client , '/users' , $body ) ;

                    [ $passed , $errors ] = $this->check( $io , $status === $expected , "$label → $expected (got $status)" , $passed , $errors ) ;

                    $leakedKey = is_array( $created ) ? ( $created[ Schema::_KEY ] ?? null ) : null ;

                    if( $leakedKey )
                    {
                        $cleanup[] = [ HttpMethod::DELETE , "/users/$leakedKey" ] ;
                    }
                } ;

                // 12a — profile without owner
                $expectRefusal
                (
                    [
                        Schema::GIVEN_NAME => 'Test' , Schema::FAMILY_NAME => "NoOwner$suffix" ,
                        Schema::EMAIL => "__test_noowner_$suffix@example.com" ,
                        UsersController::PROFILE_KEY => $bProfileKey , UsersController::SEND_INVITATION_KEY => false ,
                    ] ,
                    'profile without owner'
                ) ;

                // 12b — owner of the wrong expectedType : a profile that expects a
                // different type than the fake owner carries.
                [ $wrongProfile , $wpStatus ] = $this->apiPostVerbose( $client , '/profiles' ,
                [
                    Schema::NAME          => "__test_profile_wrong_$suffix" ,
                    Oihana::ROLE          => $roleKey ,
                    Oihana::EXPECTED_TYPE => $ownerType . '/Other' ,
                ]) ;
                $wrongProfileKey = is_array( $wrongProfile ) ? ( $wrongProfile[ Schema::_KEY ] ?? null ) : null ;

                if( $wrongProfileKey )
                {
                    $cleanup[] = [ HttpMethod::DELETE , "/profiles/$wrongProfileKey" ] ;

                    $expectRefusal
                    (
                        [
                            Schema::GIVEN_NAME => 'Test' , Schema::FAMILY_NAME => "WrongType$suffix" ,
                            Schema::EMAIL => "__test_wrongtype_$suffix@example.com" ,
                            UsersController::PROFILE_KEY => $wrongProfileKey , UsersController::OWNER_KEY => $ownerKey , UsersController::SEND_INVITATION_KEY => false ,
                        ] ,
                        'owner of the wrong expectedType'
                    ) ;
                }

                // 12c — profile and roles[] provided together (mutually exclusive)
                $expectRefusal
                (
                    [
                        Schema::GIVEN_NAME => 'Test' , Schema::FAMILY_NAME => "ProfileAndRoles$suffix" ,
                        Schema::EMAIL => "__test_profileroles_$suffix@example.com" ,
                        UsersController::PROFILE_KEY => $bProfileKey , UsersController::OWNER_KEY => $ownerKey , Oihana::ROLES => [ $roleKey ] , UsersController::SEND_INVITATION_KEY => false ,
                    ] ,
                    'profile + roles[] together'
                ) ;

                // 12d — an owner who is already the identity of the account of Step 9
                if( $userKey )
                {
                    $expectRefusal
                    (
                        [
                            Schema::GIVEN_NAME => 'Test' , Schema::FAMILY_NAME => "TakenOwner$suffix" ,
                            Schema::EMAIL => "__test_takenowner_$suffix@example.com" ,
                            UsersController::PROFILE_KEY => $bProfileKey , UsersController::OWNER_KEY => $ownerKey , UsersController::SEND_INVITATION_KEY => false ,
                        ] ,
                        'owner of another account' ,
                        409
                    ) ;
                }
            }

            // ----- Step 13 — QB probe : does DELETE /users cascade the identity edge?
            $io->section( 'Step 13 — Identity edge cascade on user delete (QB probe)' ) ;

            if( $userKey )
            {
                $before = $this->countIdentityEdgesFrom( $userKey ) ;
                [ $passed , $errors ] = $this->check( $io , $before >= 1 , "identity edge present before delete (count=$before)" , $passed , $errors ) ;

                $delStatus = $this->apiDeleteStatus( $client , "/users/$userKey" ) ;
                [ $passed , $errors ] = $this->check( $io , $delStatus >= 200 && $delStatus < 300 , "DELETE /users/$userKey — no prior detach (status=$delStatus)" , $passed , $errors ) ;
                $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/users/$userKey" ) ;

                $remaining = $this->countIdentityEdgesFrom( $userKey ) ;
                [ $passed , $errors ] = $this->check( $io , $remaining === 0 , "DELETE /users cascades the user_has_identity edge (remaining=$remaining)" , $passed , $errors ) ;

                // Not cascaded today : remove the dangling edge so the run leaves
                // nothing behind. The red ✗ above is the signal that drives the
                // follow-up decision (add the cascade host-side, or require an
                // explicit detach before delete).
                if( $remaining > 0 )
                {
                    $dropped = $this->removeIdentityEdgesFrom( $userKey ) ;
                    $io->writeln( "  <comment>· identity edge NOT cascaded — removed $dropped dangling edge(s) manually</comment>" ) ;
                }
            }
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error : ' . $e->getMessage() ) ;
            $errors++ ;
        }

        // ----- Cleanup
        if( !empty( $cleanup ) || $ownerKey !== null )
        {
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

            // The fake owner person has no HTTP write route (people are read-only in
            // the application) — drop the synthetic fixture directly through the model.
            if( $ownerKey !== null && $this->peopleModel !== null )
            {
                try
                {
                    $this->container->get( $this->peopleModel )->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $ownerKey ]) ;
                    $io->writeln( "  <info>✓</info> dropped fake owner person $ownerKey" ) ;
                }
                catch( Throwable $e )
                {
                    $io->writeln( "  <comment>·</comment> drop owner $ownerKey → " . $e->getMessage() ) ;
                }
            }
        }

        // ----- Summary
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
    // Private — Arango helpers (cascade probe + sweep)
    // =========================================================================

    /**
     * Counts the `user_has_identity` edges originating from the given user.
     *
     * @return int The edge count, or -1 when the collection is not wired.
     */
    private function countIdentityEdgesFrom( string $userKey ) : int
    {
        if( $this->userHasIdentityCollection === null )
        {
            return -1 ;
        }

        try
        {
            $rows = $this->getDocuments
            (
                'FOR e IN @@collection FILTER e._from == @from COLLECT WITH COUNT INTO n RETURN n' ,
                [ '@collection' => $this->userHasIdentityCollection , 'from' => "users/$userKey" ] ,
                [] ,
                true
            ) ;

            return (int) ( $rows[ 0 ] ?? 0 ) ;
        }
        catch( Throwable )
        {
            return -1 ;
        }
    }

    /**
     * Removes the `user_has_identity` edges originating from the given user.
     *
     * @return int The number of edges removed.
     */
    private function removeIdentityEdgesFrom( string $userKey ) : int
    {
        if( $this->userHasIdentityCollection === null )
        {
            return 0 ;
        }

        try
        {
            $rows = $this->getDocuments
            (
                'FOR e IN @@collection FILTER e._from == @from REMOVE e IN @@collection RETURN 1' ,
                [ '@collection' => $this->userHasIdentityCollection , 'from' => "users/$userKey" ] ,
                [] ,
                true
            ) ;

            return count( $rows ) ;
        }
        catch( Throwable )
        {
            return 0 ;
        }
    }

    /**
     * Sweeps the Arango-only test residue with no HTTP write route : leftover
     * fake owners (`people` whose `id` starts with `__test_owner_`) and dangling
     * `user_has_identity` edges (source or target gone).
     */
    private function sweepArangoTestData( SymfonyStyle $io ) : void
    {
        if( $this->peopleCollection !== null )
        {
            $this->sweepTestPrefixed( $io , $this->peopleCollection , self::OWNER_PREFIX ) ;
        }

        $this->sweepDanglingEdges( $io , $this->userHasIdentityCollection ) ;
    }
}
