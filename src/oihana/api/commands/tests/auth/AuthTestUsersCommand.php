<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;
use oihana\api\commands\traits\EagerServicesTrait;
use oihana\api\enums\ApiReason;
use oihana\api\enums\SensitiveBodyField;

use oihana\arango\auth\CasbinPolicySync;
use oihana\arango\enums\Arango;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\api\commands\tests\traits\ApiTestRateLimitTrait;
use oihana\api\controllers\auth\UsersController;
use oihana\memcached\traits\MemcachedInitTrait;
use oihana\zitadel\ZitadelClient;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;
use xyz\oihana\schema\auth\Invitation;
use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\InvitationStatus;
use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\constants\UserStatus;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use function oihana\auth\helpers\casbinSafeSubject;

/**
 * Integration test for /users + per-skin role projection + DELETE cascade.
 *
 * Read phase (sections 0-5) :
 * - GET /users                                 (list, skin=DEFAULT via SKIN_METHODS)
 * - GET /users/{id}                            (single, skin=FULL via SKIN_METHODS)
 * - GET /me                                    (current user, skin=FULL)
 * - GET /users/{id}/roles                      (sub-endpoint, rich projection)
 * - GET /users/{id}/permissions/effective      (sub-endpoint, tuple format)
 *
 * Cascade phase (sections 6-9) :
 * - POST   /users (sendInvitation=false) — ephemeral throwaway user
 * - POST   /users/{id}/roles/{roleKey}            (attach a role we own)
 * - POST   /users/{id}/permissions/{permKey}      (attach a direct permission)
 * - direct Arango insert                          (fake active session row)
 * - sanity AQL queries                            (edges + sessions + rbac populated)
 * - DELETE /users/{id}                            (the cascade trigger)
 * - deep AQL queries                              (every trace must be gone /
 *                                                  the session must be revoked +
 *                                                  anonymised in place).
 *
 * The cascade phase proves :
 *   1. user_has_roles / user_has_permissions are purged through the Users
 *      `afterDelete` signal, by the `OnDeleteVertex` listener each edge model
 *      connects once declared under `AQL::EDGES` in the users model.
 *   2. The `rbac` collection (Casbin) no longer holds any row keyed on the
 *      deleted user's identifier — neither direct `p, <userId>, ...` policies
 *      nor `g, <userId>, <roleId>, ...` groupings — thanks to
 *      `CasbinPolicySync::registerUserDelete`.
 *   3. Every session bound to the user is `active=false` + `revokedAt` set +
 *      identifier hashed + tokenHash null — the JWT cannot keep validating.
 *
 * Usage :
 * ```shell
 * bin/console.php command:auth:test:users --token <access_token>
 * bin/console.php command:auth:test:users --token <access_token> --url https://my-api.localhost
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestUsersCommand extends Kernel
{
    /**
     * Creates a new AuthTestUsersCommand instance.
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
        $this->initializeEagers   ( $init ) ;
        $this->initializeMemcached( $init , $container ) ;

        $this->invitationsCollection         = is_string( $init[ self::INVITATIONS_COLLECTION         ] ?? null ) ? $init[ self::INVITATIONS_COLLECTION         ] : null ;
        $this->permissionsCollection         = is_string( $init[ self::PERMISSIONS_COLLECTION         ] ?? null ) ? $init[ self::PERMISSIONS_COLLECTION         ] : null ;
        $this->rbacCollection                = is_string( $init[ self::RBAC_COLLECTION                ] ?? null ) ? $init[ self::RBAC_COLLECTION                ] : null ;
        $this->sessionsCollection            = is_string( $init[ self::SESSIONS_COLLECTION            ] ?? null ) ? $init[ self::SESSIONS_COLLECTION            ] : null ;
        $this->sessionsModel                 = is_string( $init[ self::SESSIONS_MODEL                 ] ?? null ) ? $init[ self::SESSIONS_MODEL                 ] : null ;
        $this->userHasPermissionsCollection  = is_string( $init[ self::USER_HAS_PERMISSIONS_COLLECTION ] ?? null ) ? $init[ self::USER_HAS_PERMISSIONS_COLLECTION ] : null ;
        $this->userHasPermissionsEdge        = is_string( $init[ self::USER_HAS_PERMISSIONS_EDGE      ] ?? null ) ? $init[ self::USER_HAS_PERMISSIONS_EDGE      ] : null ;
        $this->userHasRolesCollection        = is_string( $init[ self::USER_HAS_ROLES_COLLECTION      ] ?? null ) ? $init[ self::USER_HAS_ROLES_COLLECTION      ] : null ;
        $this->usersCollection               = is_string( $init[ self::USERS_COLLECTION               ] ?? null ) ? $init[ self::USERS_COLLECTION               ] : null ;
        $this->usersModel                    = is_string( $init[ self::USERS_MODEL                    ] ?? null ) ? $init[ self::USERS_MODEL                    ] : null ;
    }

    use ApiAssertionsTrait    ,
        ApiClientTrait        ,
        ApiTestRateLimitTrait ,
        ArangoTrait           ,
        EagerServicesTrait    ,
        MemcachedInitTrait    ;

    public const string INVITATIONS_COLLECTION         = 'invitationsCollection' ;
    public const string PERMISSIONS_COLLECTION         = 'permissionsCollection' ;
    public const string RBAC_COLLECTION                = 'rbacCollection' ;
    public const string SESSIONS_COLLECTION            = 'sessionsCollection' ;
    public const string SESSIONS_MODEL                 = 'sessionsModel' ;
    public const string USER_HAS_PERMISSIONS_COLLECTION = 'userHasPermissionsCollection' ;
    public const string USER_HAS_PERMISSIONS_EDGE      = 'userHasPermissionsEdge' ;
    public const string USER_HAS_ROLES_COLLECTION      = 'userHasRolesCollection' ;
    public const string USERS_COLLECTION               = 'usersCollection' ;
    public const string USERS_MODEL                    = 'usersModel' ;

    /**
     * The name of the role the superadmin guard protects.
     */
    private const string SUPERADMIN_ROLE_NAME = 'superadmin' ;

    protected ?string $invitationsCollection         = null ;
    protected ?string $permissionsCollection         = null ;
    protected ?string $rbacCollection                = null ;
    protected ?string $sessionsCollection            = null ;
    protected ?string $sessionsModel                 = null ;
    protected ?string $userHasPermissionsCollection  = null ;
    protected ?string $userHasPermissionsEdge        = null ;
    protected ?string $userHasRolesCollection        = null ;
    protected ?string $usersCollection               = null ;
    protected ?string $usersModel                    = null ;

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

        $io->title( 'Users Integration Test' ) ;

        $client = $this->buildApiClient( $input , $io ) ;

        if( $client === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // Reset Memcached rate-limit counters before the run so a long
        // test suite does not 429 itself out of the publicAuth.userId
        // (1 / 5 min) or routes.write (300 / min) windows. The flush
        // is global ; in dev it just costs a JWKS re-fetch on the
        // first /me call (≤ 50 ms). Sessions are stored in Arango,
        // not Memcached, so they are unaffected.
        $this->resetRateLimitCounters( $io ) ;

        $io->writeln( '' ) ;

        $cleanup = [] ;
        $errors  = 0 ;
        $passed  = 0 ;

        // Hoisted out of the try block so the post-step cleanup path
        // (level-guard test peer that HTTP DELETE refuses to remove)
        // can still drop the row via the Documents model.
        $peerKey = null ;

        try
        {
            // ========================================================
            // Step 0 : Verify authentication via /me
            // ========================================================

            $io->section( 'Step 0 — Verify authentication' ) ;

            $me = $this->apiGet( $client , '/me' ) ;

            if( !$me || empty( $me[ Schema::_KEY ] ) )
            {
                $io->error( 'Authentication failed — /me did not return a user' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $myKey = $me[ Schema::_KEY ] ;
            $io->writeln( "  <info>✓</info> Authenticated as <comment>" . ( $me[ Schema::EMAIL ] ?? $me[ Schema::_KEY ] ) . "</comment>" ) ;

            // ========================================================
            // Step 1 : GET /users (list)
            // ========================================================

            $io->section( 'Step 1 — GET /users (list)' ) ;

            [ $usersList , $listStatus ] = $this->apiGetVerbose( $client , '/users?limit=100' ) ;

            $listIsArray = is_array( $usersList ) ;
            [ $passed , $errors ] = $this->check( $io , $listIsArray , "GET /users returns array (status=$listStatus)" , $passed , $errors ) ;

            $myUserInList = null ;

            if( $listIsArray )
            {
                [ $passed , $errors ] = $this->check( $io , count( $usersList ) >= 1 , 'list contains at least one user' , $passed , $errors ) ;

                foreach( $usersList as $row )
                {
                    if( ( $row[ Schema::_KEY ] ?? null ) === $myKey )
                    {
                        $myUserInList = $row ;
                        break ;
                    }
                }

                [ $passed , $errors ] = $this->check( $io , $myUserInList !== null , "current user $myKey appears in list" , $passed , $errors ) ;
            }

            // ========================================================
            // Step 2 : GET /users/{id} (single, skin=FULL via SKIN_METHODS)
            // ========================================================

            $io->section( 'Step 2 — GET /users/{id}' ) ;

            [ $userFull , $userStatus ] = $this->apiGetVerbose( $client , "/users/$myKey" ) ;

            [ $passed , $errors ] = $this->check( $io , is_array( $userFull ) , "GET /users/$myKey (status=$userStatus)" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , ( $userFull[ Schema::_KEY ] ?? null ) === $myKey , '_key matches' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , !empty( $userFull[ Schema::EMAIL ] ) , 'email present' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , !empty( $userFull[ Schema::IDENTIFIER ] ) , 'identifier (Zitadel sub) present' , $passed , $errors ) ;

            // ========================================================
            // Step 3 — Per-skin role projection (SIGNATURE TEST)
            //
            // Validates the buildEdgeVariable skin propagation
            // (commit fbbeccd99) + Field::SKINS markers on
            // user_has_roles sub-fields (commit 7aace725d).
            //
            // - skin=DEFAULT → roles[i] flat (no permissions[]) BUT counts present
            // - skin=FULL    → roles[i] rich (permissions[] hydrated)
            // ========================================================

            $io->section( 'Step 3 — Per-skin role projection on /users vs /users/{id}' ) ;

            $rolesInList = $myUserInList[ Oihana::ROLES ] ?? null ;
            $rolesInFull = $userFull[ Oihana::ROLES ] ?? null ;

            // 3a — DEFAULT skin (list)
            $io->writeln( '  <comment>3a</comment> /users (skin=DEFAULT)' ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $rolesInList ) && count( $rolesInList ) >= 1 , '  roles[] present in list response' , $passed , $errors ) ;

            if( is_array( $rolesInList ) && count( $rolesInList ) >= 1 )
            {
                $r0 = $rolesInList[ 0 ] ;

                [ $passed , $errors ] = $this->check( $io , !empty( $r0[ Schema::_KEY ] ) , '  roles[0]._key present (base flat field)' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , !empty( $r0[ Schema::NAME ] ) , '  roles[0].name present (base flat field)' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , !empty( $r0[ Oihana::COLOR ] ) , '  roles[0].color present (base flat field)' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , isset( $r0[ Oihana::LEVEL ] ) , '  roles[0].level present (base flat field)' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , isset( $r0[ Oihana::PERMISSIONS_COUNT ] ) , '  roles[0].permissionsCount present (DEFAULT skin)' , $passed , $errors ) ;

                // Critical : sub-edges should NOT be hydrated on DEFAULT
                $hasPerms = array_key_exists( Oihana::PERMISSIONS , $r0 ) ;

                [ $passed , $errors ] = $this->check( $io , !$hasPerms , '  roles[0].permissions ABSENT (FULL-gated, must not leak on DEFAULT)' , $passed , $errors ) ;
            }

            // 3b — FULL skin (single get)
            $io->writeln( '' ) ;
            $io->writeln( '  <comment>3b</comment> /users/{id} (skin=FULL via SKIN_METHODS)' ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $rolesInFull ) && count( $rolesInFull ) >= 1 , '  roles[] present in single response' , $passed , $errors ) ;

            if( is_array( $rolesInFull ) && count( $rolesInFull ) >= 1 )
            {
                $r0 = $rolesInFull[ 0 ] ;

                [ $passed , $errors ] = $this->check( $io , !empty( $r0[ Schema::_KEY ] ) , '  roles[0]._key present' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , isset( $r0[ Oihana::PERMISSIONS ] ) && is_array( $r0[ Oihana::PERMISSIONS ] ) , '  roles[0].permissions[] PRESENT (FULL skin enables it)' , $passed , $errors ) ;

                if( isset( $r0[ Oihana::PERMISSIONS ] ) && count( $r0[ Oihana::PERMISSIONS ] ) >= 1 )
                {
                    $p0 = $r0[ Oihana::PERMISSIONS ][ 0 ] ;
                    [ $passed , $errors ] = $this->check( $io , !empty( $p0[ Oihana::SUBJECT ] ) && !empty( $p0[ Oihana::OBJECT ] ) && !empty( $p0[ Oihana::ACTION ] ) , '  roles[0].permissions[0] hydrated as Permission (subject + object + action)' , $passed , $errors ) ;
                }
            }

            // ========================================================
            // Step 4 — Sub-endpoints (rich projection, independent
            // from users.php Documents model)
            // ========================================================

            $io->section( 'Step 4 — Sub-endpoints (independent rich projections)' ) ;

            $subRoles = $this->apiGet( $client , "/users/$myKey/roles" ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $subRoles ) && count( $subRoles ) >= 1 , "GET /users/$myKey/roles returns array" , $passed , $errors ) ;

            if( is_array( $subRoles ) && count( $subRoles ) >= 1 )
            {
                $r0 = $subRoles[ 0 ] ;
                [ $passed , $errors ] = $this->check( $io , isset( $r0[ Oihana::PERMISSIONS ] ) , '/users/{id}/roles[0].permissions present (sub-endpoint always rich)' , $passed , $errors ) ;
            }

            $effPerms = $this->apiGet( $client , "/users/$myKey/permissions/effective" ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $effPerms ) && count( $effPerms ) >= 1 , "GET /users/$myKey/permissions/effective returns tuples" , $passed , $errors ) ;

            if( is_array( $effPerms ) && count( $effPerms ) >= 1 )
            {
                $t0 = $effPerms[ 0 ] ;
                $hasTuple = ( isset( $t0[ Oihana::SUBJECT ] ) || isset( $t0[ 0 ] ) ) ;
                [ $passed , $errors ] = $this->check( $io , $hasTuple , 'effective[0] looks like a tuple (subject/object/action/effect)' , $passed , $errors ) ;
            }

            // ========================================================
            // Step 5 — /me consistency with /users/{id}
            // ========================================================

            $io->section( 'Step 5 — /me consistency with /users/{id}' ) ;

            $meRoles = $me[ Oihana::ROLES ] ?? null ;
            [ $passed , $errors ] = $this->check( $io , is_array( $meRoles ) && count( $meRoles ) >= 1 , '/me roles[] present' , $passed , $errors ) ;

            if( is_array( $meRoles ) && count( $meRoles ) >= 1 )
            {
                $r0 = $meRoles[ 0 ] ;
                [ $passed , $errors ] = $this->check( $io , isset( $r0[ Oihana::PERMISSIONS ] ) , '/me roles[0].permissions present (FULL skin via MeController)' , $passed , $errors ) ;
            }

            // ========================================================
            // Step 6 — Cascade lifecycle: create ephemeral user
            // (sendInvitation=false so Zitadel does not auto-mail)
            // ========================================================

            $io->section( 'Step 6 — Create ephemeral user (POST /users, sendInvitation=false)' ) ;

            $suffix = bin2hex( random_bytes( 4 ) ) ;
            // example.com is RFC-2606 reserved AND universally accepted by
            // email validators ; .test is reserved too but Zitadel rejects it.
            $tmpEmail = "__test_users_$suffix@example.com" ;

            $userBody =
            [
                Schema::GIVEN_NAME                   => 'Test' ,
                Schema::FAMILY_NAME                  => "Cascade$suffix" ,
                Schema::EMAIL                        => $tmpEmail ,
                UsersController::SEND_INVITATION_KEY => false ,
            ] ;

            [ $createdUser , $createStatus , $createRaw ] = $this->apiPostVerbose( $client , '/users' , $userBody ) ;
            $tmpKey        = is_array( $createdUser ) ? ( $createdUser[ Schema::_KEY ]      ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $createStatus >= 200 && $createStatus < 300 && $tmpKey !== null , "POST /users (status=$createStatus, _key=$tmpKey)" , $passed , $errors ) ;

            if( !$tmpKey )
            {
                $io->writeln( "  <comment>  request body:</comment> " . json_encode( $userBody , JSON_UNESCAPED_SLASHES ) ) ;
                $io->writeln( "  <comment>  response body:</comment> " . substr( $createRaw , 0 , 400 ) ) ;
                $io->error( 'Cannot continue cascade phase — user creation failed' ) ;
                $errors++ ;
            }

            if( $tmpKey )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/users/$tmpKey" ] ;

                // Identifier is FULL-skin gated and may not surface on the POST
                // response — re-read the persisted doc which is always FULL on
                // /users/{id} (see Arango::SKIN_METHODS in users.php).
                $tmpFull       = $this->apiGet( $client , "/users/$tmpKey" ) ;
                $tmpIdentifier = is_array( $tmpFull ) ? ( $tmpFull[ Schema::IDENTIFIER ] ?? null ) : null ;

                $identifierOk = !empty( $tmpIdentifier ) ;

                [ $passed , $errors ] = $this->check( $io , $identifierOk , 'identifier (Zitadel sub) persisted on the user vertex' , $passed , $errors ) ;

                // ----- Lifecycle defaults forced server-side at POST.
                //       activated stays false until the first OIDC callback,
                //       status starts at 'active' (mutable admin gate),
                //       invitationStatus starts at 'none' for sendInvitation=false,
                //       loginsCount starts at 0 (bumped on each login).
                [ $passed , $errors ] = $this->check( $io , ( $tmpFull[ Oihana::ACTIVATED ] ?? null ) === false                          , '  lifecycle defaults: activated=false on creation' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $tmpFull[ Oihana::STATUS ]    ?? null ) === UserStatus::ACTIVE             , "  lifecycle defaults: status='active' on creation"  , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $tmpFull[ Oihana::INVITATION_STATUS ] ?? null ) === InvitationStatus::NONE , "  lifecycle defaults: invitationStatus='none' (sendInvitation=false)" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , (int) ( $tmpFull[ Oihana::LOGINS_COUNT ] ?? -1 ) === 0                       , '  lifecycle defaults: loginsCount=0 on creation'    , $passed , $errors ) ;

                if( !$identifierOk )
                {
                    // Most likely cause : Zitadel `createUser` returned null
                    // (rejected email, missing perms, network glitch). The
                    // controller swallows the failure silently — re-surface
                    // the hint so Marc can root-cause without crawling the
                    // API logs. We then inject a SYNTHETIC identifier so the
                    // cascade rbac assertion stays meaningful even when
                    // Zitadel is not wired up — Casbin only cares about
                    // having a non-empty subject string.
                    $io->writeln( '  <comment>  Zitadel did not assign an identifier (createUser silently failed).</comment>' ) ;
                    $io->writeln( '  <comment>  hint:</comment> check api/logs for "Zitadel" warnings around the POST timestamp.' ) ;
                    $io->writeln( '  <comment>  fallback:</comment> injecting a synthetic identifier so the rbac cascade test is still meaningful.' ) ;

                    $tmpIdentifier = 'test-user-' . $suffix ;

                    try
                    {
                        $this->container->get( $this->usersModel )->update
                        ([
                            Arango::KEY        => Schema::_KEY ,
                            Arango::VALUE      => $tmpKey ,
                            Arango::CONDITIONS => [] ,
                            Arango::DOC        => [ Schema::IDENTIFIER => $tmpIdentifier ] ,
                        ]) ;
                    }
                    catch( Throwable $e )
                    {
                        $io->writeln( "  <error>  failed to inject synthetic identifier:</error> " . $e->getMessage() ) ;
                        $tmpIdentifier = null ;
                    }
                }

                // ----- Pick a role we own that is STRICTLY below our own
                //       max level — anything attached to /me is by
                //       definition ours to grant. The strict inequality is
                //       required because the level-hierarchy guard now
                //       forbids DELETE on a peer (same-level user) ; if we
                //       cloned our highest role onto the throwaway user,
                //       Step 8 would 403 instead of cascading the delete.
                $callerRoles = is_array( $meRoles ) ? $meRoles : [] ;
                $callerMax   = 0 ;

                foreach( $callerRoles as $r )
                {
                    $rl = (int) ( $r[ Oihana::LEVEL ] ?? 0 ) ;
                    if( $rl > $callerMax )
                    {
                        $callerMax = $rl ;
                    }
                }

                $roleKey       = null ;
                $roleKeyLevel  = -1 ;

                // Prefer a non-system role whose level is strictly under
                // the caller's max. We query GET /roles globally rather
                // than /me, because the caller does not necessarily own
                // a sub-level role themselves — a pure-superadmin caller
                // only has [superadmin] in /me, and cloning that onto
                // the throwaway user would create a peer that the
                // level-hierarchy guard would refuse to delete in
                // Step 8.
                //
                // The controller's validateRoleAssignment rule still
                // applies on the POST /users/{id}/roles/{roleId}
                // attachment : role.level ≤ caller.maxLevel. Since we
                // search for level < callerMax, attachment is always
                // allowed for the caller.
                $allRoles = $this->apiGet( $client , '/roles?limit=100' ) ;

                if( is_array( $allRoles ) )
                {
                    foreach( $allRoles as $r )
                    {
                        $rk   = $r[ Schema::_KEY ] ?? null ;
                        $rl   = (int) ( $r[ Oihana::LEVEL ] ?? 0 ) ;
                        $rsys = (bool) ( $r[ Oihana::SYSTEM ] ?? false ) ;

                        if( $rk && !$rsys && $rl < $callerMax && $rl > $roleKeyLevel )
                        {
                            $roleKey      = $rk ;
                            $roleKeyLevel = $rl ;
                        }
                    }

                    if( $roleKey === null )
                    {
                        foreach( $allRoles as $r )
                        {
                            $rk = $r[ Schema::_KEY ] ?? null ;
                            $rl = (int) ( $r[ Oihana::LEVEL ] ?? 0 ) ;

                            if( $rk && $rl < $callerMax && $rl > $roleKeyLevel )
                            {
                                $roleKey      = $rk ;
                                $roleKeyLevel = $rl ;
                            }
                        }
                    }
                }

                if( $roleKey !== null )
                {
                    $io->writeln( "  <comment>·</comment> picked role <comment>$roleKey</comment> (level $roleKeyLevel < caller max $callerMax)" ) ;
                }
                else
                {
                    // No sub-level role available — the throwaway user
                    // keeps only the default `guest` role (assigned at
                    // POST time by UsersController::assignDefaultRole),
                    // which is enough to drive Step 7's "user_has_roles
                    // populated" sanity check + Step 8's delete cascade.
                    $io->writeln( '  <comment>·</comment> no sublevel role available — keeping default-only assignment (guest)' ) ;
                }

                // ----- Pick an owned permission to attach directly
                $ownedPermKey = $this->pickOwnedPermissionKey( $client , $effPerms ?? [] ) ;
                [ $passed , $errors ] = $this->check( $io , $ownedPermKey !== null , 'resolved an owned permission to attach' , $passed , $errors ) ;

                if( $roleKey )
                {
                    $attachRoleStatus = $this->apiPostStatus( $client , "/users/$tmpKey/roles/$roleKey" , [] ) ;
                    [ $passed , $errors ] = $this->check( $io , $attachRoleStatus >= 200 && $attachRoleStatus < 300 , "POST /users/$tmpKey/roles/$roleKey (status=$attachRoleStatus)" , $passed , $errors ) ;
                }

                if( $ownedPermKey )
                {
                    $attachPermStatus = $this->apiPostStatus( $client , "/users/$tmpKey/permissions/$ownedPermKey" , [] ) ;
                    [ $passed , $errors ] = $this->check( $io , $attachPermStatus >= 200 && $attachPermStatus < 300 , "POST /users/$tmpKey/permissions/$ownedPermKey (status=$attachPermStatus)" , $passed , $errors ) ;
                }

                // ----- Inject a fake active session row directly via the
                //       Sessions Documents model (real PKCE login round-trip
                //       is out of scope for this command).
                $sessionKey = $this->insertFakeSession( $io , $tmpKey , (string) $tmpIdentifier ) ;
                [ $passed , $errors ] = $this->check( $io , $sessionKey !== null , 'inserted fake active session row for the ephemeral user' , $passed , $errors ) ;

                // ----- Diagnostic : isolate the null-strip bug. Call
                //       $sessionsModel->update directly with the SAME payload
                //       shape that the controller cascade uses, then fetch
                //       and verify if the nulls actually landed. If this
                //       fails, the bug is in the framework's update pipeline
                //       (compress / bind / AQL). If it passes, the bug is in
                //       how the controller calls update (and we need to look
                //       there).
                if( $sessionKey !== null )
                {
                    try
                    {
                        $sessionsModel = $this->container->get( $this->sessionsModel ) ;

                        $sessionsModel->update
                        ([
                            Arango::KEY        => Schema::_KEY ,
                            Arango::VALUE      => $sessionKey ,
                            Arango::CONDITIONS => [] ,
                            Arango::DOC        =>
                            [
                                Session::TOKEN_HASH => null ,
                                Session::USER_AGENT => null ,
                            ] ,
                        ]) ;

                        $diag = $this->fetchSessionByKey( $sessionKey ) ;

                        $tokenPresent = is_array( $diag ) && array_key_exists( Session::TOKEN_HASH , $diag ) ;
                        $uaPresent    = is_array( $diag ) && array_key_exists( Session::USER_AGENT , $diag ) ;
                        $tokenValue   = $tokenPresent ? $diag[ Session::TOKEN_HASH ] : '<missing>' ;
                        $uaValue      = $uaPresent    ? $diag[ Session::USER_AGENT ] : '<missing>' ;

                        $io->writeln( '  <comment>diagnostic (isolated update with CONDITIONS=[]):</comment>' ) ;
                        $io->writeln( '    tokenHash → ' . ( $tokenPresent ? json_encode( $tokenValue ) : '<missing>' ) ) ;
                        $io->writeln( '    userAgent → ' . ( $uaPresent    ? json_encode( $uaValue    ) : '<missing>' ) ) ;

                        $tokenAnonymised = !$tokenPresent || $tokenValue === null ;
                        $uaAnonymised    = !$uaPresent    || $uaValue    === null ;

                        if( $tokenAnonymised && $uaAnonymised )
                        {
                            $io->writeln( '    <info>✓ framework correctly anonymizes nulls (null in DB or attribute removed)</info>' ) ;
                        }
                        else
                        {
                            $io->writeln( '    <error>✗ framework kept the original value — null assignment is being dropped</error>' ) ;
                        }

                        // Restore the fake session for the cascade test.
                        $sessionsModel->update
                        ([
                            Arango::KEY   => Schema::_KEY ,
                            Arango::VALUE => $sessionKey ,
                            Arango::DOC   =>
                            [
                                Session::TOKEN_HASH => 'restored-hash-' . bin2hex( random_bytes( 6 ) ) ,
                                Session::USER_AGENT => 'AuthTestUsersCommand/1.0' ,
                            ] ,
                        ]) ;
                    }
                    catch( Throwable $e )
                    {
                        $io->writeln( '  <error>  diagnostic update threw:</error> ' . $e->getMessage() ) ;
                    }
                }

                // ========================================================
                // Step 7 — Pre-DELETE sanity (every cascade target populated)
                // ========================================================

                $io->section( 'Step 7 — Pre-DELETE sanity (edges + sessions + rbac populated)' ) ;

                $userId         = 'users/' . $tmpKey ;
                // Mirror casbinSafeSubject() : Zitadel identifiers are
                // usually purely numeric (e.g. 370258340657234766), and
                // Casbin prefixes them with "n_" to dodge PHP's automatic
                // coercion of numeric strings to int when used as array keys.
                // The rbac lookup must apply the same prefix or it finds zero
                // rows and the cascade assertion is a false negative.
                $userIdentifier = casbinSafeSubject( (string) $tmpIdentifier ) ;

                $edgeQuery    = 'FOR e IN @@collection FILTER e._from == @userId OR e._to == @userId COLLECT WITH COUNT INTO total RETURN total' ;
                $sessionQuery = 'FOR s IN @@collection FILTER s.userId == @userKey COLLECT WITH COUNT INTO total RETURN total' ;
                $rbacQuery    = 'FOR r IN @@collection FILTER r.v0 == @identifier OR r.v1 == @identifier COLLECT WITH COUNT INTO total RETURN total' ;

                $uhrCountBefore = $this->getDocuments( $edgeQuery    , [ '@collection' => $this->userHasRolesCollection       , 'userId' => $userId ] , [] , true )[ 0 ] ?? -1 ;
                $uhpCountBefore = $this->getDocuments( $edgeQuery    , [ '@collection' => $this->userHasPermissionsCollection , 'userId' => $userId ] , [] , true )[ 0 ] ?? -1 ;
                $sesCountBefore = $this->getDocuments( $sessionQuery , [ '@collection' => $this->sessionsCollection             , 'userKey' => $tmpKey ] , [] , true )[ 0 ] ?? -1 ;
                $rbacBefore     = $this->getDocuments( $rbacQuery    , [ '@collection' => $this->rbacCollection                 , 'identifier' => $userIdentifier ] , [] , true )[ 0 ] ?? -1 ;

                // sendInvitation=false : the controller MUST NOT have triggered
                // dispatchAutoInvitation, so no invitation row exists for this
                // user. Hard guarantee for "dormant user, admin invites later".
                $invitationQuery = 'FOR i IN @@collection FILTER i.object == @userKey COLLECT WITH COUNT INTO total RETURN total' ;
                $invitationsForFalse = $this->getDocuments( $invitationQuery , [ '@collection' => $this->invitationsCollection , 'userKey' => $tmpKey ] , [] , true )[ 0 ] ?? -1 ;

                [ $passed , $errors ] = $this->check( $io , $uhrCountBefore >= 1 , "user_has_roles populated for $userId (found=$uhrCountBefore)" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , $uhpCountBefore >= 1 , "user_has_permissions populated for $userId (found=$uhpCountBefore)" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , $sesCountBefore >= 1 , "sessions populated for $tmpKey (found=$sesCountBefore)" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , $rbacBefore     >= 1 , "rbac populated for subject=$userIdentifier (found=$rbacBefore)" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , $invitationsForFalse === 0 , "no invitation created for sendInvitation=false user (found=$invitationsForFalse)" , $passed , $errors ) ;

                // ========================================================
                // Step 8 — DELETE /users/{id} (cascade trigger)
                // ========================================================

                $io->section( 'Step 8 — DELETE /users/{id}' ) ;

                [ , $delStatus , $delRaw ] = $this->apiDeleteVerbose( $client , "/users/$tmpKey" ) ;
                $deleted = $delStatus >= 200 && $delStatus < 300 ;

                [ $passed , $errors ] = $this->check( $io , $deleted , "DELETE /users/$tmpKey (status=$delStatus)" , $passed , $errors ) ;

                if( !$deleted )
                {
                    $io->writeln( "  <comment>  response body:</comment> " . substr( $delRaw , 0 , 400 ) ) ;
                }

                if( $deleted )
                {
                    $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/users/$tmpKey" ) ;

                    [ $afterDoc , $afterStatus ] = $this->apiGetVerbose( $client , "/users/$tmpKey" ) ;
                    $gone = $afterStatus === HttpStatusCode::NOT_FOUND || ( $afterStatus === HttpStatusCode::OK && $afterDoc === null ) ;
                    [ $passed , $errors ] = $this->check( $io , $gone , "GET /users/$tmpKey after delete → resource is gone (status=$afterStatus)" , $passed , $errors ) ;

                    // ========================================================
                    // Step 9 — Deep cascade verify (Arango edges + rbac + sessions)
                    // ========================================================

                    $io->section( 'Step 9 — Deep cascade verify (edges + rbac + sessions revoked & anonymised)' ) ;

                    $uhrCountAfter = $this->getDocuments( $edgeQuery , [ '@collection' => $this->userHasRolesCollection       , 'userId' => $userId ] , [] , true )[ 0 ] ?? -1 ;
                    $uhpCountAfter = $this->getDocuments( $edgeQuery , [ '@collection' => $this->userHasPermissionsCollection , 'userId' => $userId ] , [] , true )[ 0 ] ?? -1 ;
                    $rbacAfter     = $this->getDocuments( $rbacQuery , [ '@collection' => $this->rbacCollection                 , 'identifier' => $userIdentifier ] , [] , true )[ 0 ] ?? -1 ;

                    [ $passed , $errors ] = $this->check( $io , $uhrCountAfter === 0 , "user_has_roles purged for $userId (found=$uhrCountAfter)" , $passed , $errors ) ;
                    [ $passed , $errors ] = $this->check( $io , $uhpCountAfter === 0 , "user_has_permissions purged for $userId (found=$uhpCountAfter)" , $passed , $errors ) ;
                    [ $passed , $errors ] = $this->check( $io , $rbacAfter     === 0 , "rbac purged for subject=$userIdentifier (found=$rbacAfter)" , $passed , $errors ) ;

                    // Sessions stay in place (audit trail) but every PII field
                    // must be neutered + active=false + revokedAt set.
                    $session = $this->fetchSession( $tmpKey ) ;

                    [ $passed , $errors ] = $this->check( $io , $session !== null , 'session for the deleted user is still present (audit trail kept)' , $passed , $errors ) ;

                    if( $session !== null )
                    {
                        // For the anonymised fields we accept either explicit
                        // null OR missing-key (`keepNull: false` in Arango
                        // would remove them) — both shapes mean "no PII".
                        // Note : do NOT use `?? 'sentinel' === null` here, the
                        // null-coalescing operator collapses null and missing
                        // into the same fallback, so the comparison can never
                        // be `=== null`. The previous version of this test
                        // was broken for that reason.
                        $tokenAnonymised = !isset( $session[ Session::TOKEN_HASH ] ) ;
                        $uaAnonymised    = !isset( $session[ Session::USER_AGENT ] ) ;

                        [ $passed , $errors ] = $this->check( $io , ( $session[ Schema::ACTIVE ] ?? null ) === false , '  session.active === false (revoked)' , $passed , $errors ) ;
                        [ $passed , $errors ] = $this->check( $io , !empty( $session[ Session::REVOKED_AT ] ) , '  session.revokedAt set' , $passed , $errors ) ;
                        [ $passed , $errors ] = $this->check( $io , $tokenAnonymised , '  session.tokenHash null or absent (anonymised)' , $passed , $errors ) ;
                        [ $passed , $errors ] = $this->check( $io , $uaAnonymised , '  session.userAgent null or absent (anonymised)' , $passed , $errors ) ;
                        [ $passed , $errors ] = $this->check( $io , !empty( $session[ Schema::IDENTIFIER ] ) && $session[ Schema::IDENTIFIER ] !== $tmpIdentifier , '  session.identifier hashed (≠ original)' , $passed , $errors ) ;

                        // IPv4 must be truncated to its /24 subnet : last
                        // octet → 0. Empty / missing / IPv6 IPs are
                        // returned untouched by `truncateIpToSlash24` so
                        // the assertion only fires when an IPv4 was
                        // present on the original row.
                        $persistedIp = $session[ Session::IP ] ?? null ;

                        if( is_string( $persistedIp ) && preg_match( '/^\d+\.\d+\.\d+\.\d+$/' , $persistedIp ) === 1 )
                        {
                            [ $passed , $errors ] = $this->check( $io , str_ends_with( $persistedIp , '.0' ) , "  session.ip truncated to /24 ($persistedIp ends with .0)" , $passed , $errors ) ;
                        }
                        else
                        {
                            $io->writeln( '  <comment>·</comment> session.ip empty/missing/non-IPv4 — /24 truncation assertion skipped' ) ;
                        }
                    }
                }
            }

            // ========================================================
            // Step 10 — sendInvitation=true : invitation row materialised
            // ========================================================
            //
            // Spawns a SECOND ephemeral user, this time with the implicit
            // sendInvitation=true (default), and asserts that
            // `dispatchAutoInvitation` produced a `invitations` row in
            // `pending` state with a token + expiresAt. The actual SMTP
            // send is best-effort and not asserted here — the persisted
            // invitation row is the source of truth (a UI can resend the
            // mail from there via POST /users/{id}/invite).

            $io->section( 'Step 10 — sendInvitation=true creates a pending invitation' ) ;

            $suffixB    = bin2hex( random_bytes( 4 ) ) ;
            $emailB     = "__test_users_invite_$suffixB@example.com" ;
            $bodyB      =
            [
                Schema::GIVEN_NAME                   => 'Test' ,
                Schema::FAMILY_NAME                  => "Invite$suffixB" ,
                Schema::EMAIL                        => $emailB ,
                UsersController::SEND_INVITATION_KEY => true ,
            ] ;

            // Bump the timeout for this one POST : the controller's
            // `dispatchAutoInvitation` runs the SMTP send synchronously and
            // a slow / hanging SMTP server can keep the connection open
            // long enough to trip the default 15-second client timeout,
            // which leaves the response body half-written and the test
            // unable to extract `_key` cleanly. 60 seconds is enough
            // headroom for any reasonable mail server.
            $longClient = $this->buildBearerClient
            (
                (string) $this->resolvedBaseUrl ,
                (string) $this->resolvedToken   ,
                60 ,
            ) ;

            [ $createdB , $createBStatus , $createBRaw ] = $this->apiPostVerbose( $longClient , '/users' , $bodyB ) ;

            // STRICT JSON parse : the response body must be a single,
            // well-formed JSON envelope. A previous bug (resolved 2026-04-26)
            // had dispatchAutoInvitation share the response body stream
            // with the invite controller, which produced TWO concatenated
            // JSON objects in the body — invalid for any strict parser
            // (NextJS / fetch). The controller now rebuilds the body with
            // a fresh stream + the FULL-skin user, so json_decode must
            // succeed cleanly on the FIRST attempt without any regex
            // fallback. We also assert the body is exactly one JSON
            // object (no trailing characters) to catch any future
            // regression.
            $tmpKeyB    = is_array( $createdB ) ? ( $createdB[ Schema::_KEY ] ?? null ) : null ;
            $bodyClean  = is_string( $createBRaw ) && $createBRaw !== '' && json_decode( $createBRaw , true ) !== null && substr_count( trim( $createBRaw ) , '}{' ) === 0 ;

            [ $passed , $errors ] = $this->check( $io , $createBStatus >= 200 && $createBStatus < 300 && $tmpKeyB !== null , "POST /users sendInvitation=true (status=$createBStatus, _key=$tmpKeyB)" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $bodyClean , 'POST response body is a single, well-formed JSON envelope (no double-write regression)' , $passed , $errors ) ;

            if( !$tmpKeyB || !$bodyClean )
            {
                $io->writeln( "  <comment>  response body:</comment> " . substr( $createBRaw , 0 , 400 ) ) ;
            }

            if( $tmpKeyB )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/users/$tmpKeyB" ] ;

                // The POST response must already include the FULL-skin user
                // (roles[] hydrated with permissions[]) so the UI doesn't
                // need to refetch on /users/{id} after a successful POST.
                $hydratedRoles = is_array( $createdB ) && isset( $createdB[ Oihana::ROLES ] ) && is_array( $createdB[ Oihana::ROLES ] ) ? $createdB[ Oihana::ROLES ] : [] ;
                [ $passed , $errors ] = $this->check( $io , count( $hydratedRoles ) >= 1 , 'POST response carries hydrated roles[] (FULL-skin refetch)' , $passed , $errors ) ;

                // Invitation row should now exist for this user. We expect
                // exactly 1 row in `pending` state, with a token and an
                // `endTime` timestamp set.
                $invitationListQuery = 'FOR i IN @@collection FILTER i.object == @userKey RETURN i' ;
                $invitations         = $this->getDocuments( $invitationListQuery , [ '@collection' => $this->invitationsCollection , 'userKey' => $tmpKeyB ] , [] , true ) ;
                $invitation          = $invitations[ 0 ] ?? null ;

                [ $passed , $errors ] = $this->check( $io , count( $invitations ) === 1 , "exactly 1 invitation row created for user $tmpKeyB (found=" . count( $invitations ) . ')' , $passed , $errors ) ;

                if( $invitation !== null )
                {
                    $invitationDoc = is_object( $invitation ) ? json_decode( json_encode( $invitation ) , true ) : ( is_array( $invitation ) ? $invitation : [] ) ;

                    [ $passed , $errors ] = $this->check( $io , ( $invitationDoc[ Schema::ACTION_STATUS ] ?? null ) === Invitation::ACTION_STATUS_PENDING , "  invitation.actionStatus === 'pending'" , $passed , $errors ) ;
                    [ $passed , $errors ] = $this->check( $io , !empty( $invitationDoc[ Oihana::TOKEN ] )   , '  invitation.token populated' , $passed , $errors ) ;
                    // Expiration date lives in `endTime` (Schema.org Action
                    // convention used by InviteAction → Invitation), not in
                    // a custom `expiresAt` field. Same convention as the
                    // session model uses `expiresAt` because Session does
                    // not extend Action — easy to mix up.
                    [ $passed , $errors ] = $this->check( $io , !empty( $invitationDoc[ Schema::END_TIME ] ) , '  invitation.endTime set (Action expiration)' , $passed , $errors ) ;
                }

                // Mirror : the user document carries invitationStatus='pending'
                // after the auto-invite — the admin UI list reads this single
                // field instead of N+1-querying the invitations collection.
                // The mirror is written once the email left : 'none' when the
                // mail server refused it.
                $expectedB = $this->expectedInvitationStatus( $io , $tmpKeyB ) ;
                $userBFull = $this->apiGet( $client , "/users/$tmpKeyB" ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $userBFull ) && ( $userBFull[ Oihana::INVITATION_STATUS ] ?? null ) === $expectedB , "  user.invitationStatus mirrored to '$expectedB' after auto-invite" , $passed , $errors ) ;

                // ========================================================
                // Step 11 — DELETE cascade soft-cancels the invitation
                // ========================================================

                $io->section( 'Step 11 — DELETE user cascades soft-cancel on the pending invitation' ) ;

                [ , $delBStatus ] = $this->apiDeleteVerbose( $client , "/users/$tmpKeyB" ) ;
                $deletedB = $delBStatus >= 200 && $delBStatus < 300 ;

                [ $passed , $errors ] = $this->check( $io , $deletedB , "DELETE /users/$tmpKeyB (status=$delBStatus)" , $passed , $errors ) ;

                if( $deletedB )
                {
                    $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/users/$tmpKeyB" ) ;

                    $invitationsAfter = $this->getDocuments( $invitationListQuery , [ '@collection' => $this->invitationsCollection , 'userKey' => $tmpKeyB ] , [] , true ) ;
                    $afterDoc         = ( $invitationsAfter[ 0 ] ?? null ) ;
                    $afterAssoc       = is_object( $afterDoc ) ? json_decode( json_encode( $afterDoc ) , true ) : ( is_array( $afterDoc ) ? $afterDoc : [] ) ;

                    [ $passed , $errors ] = $this->check( $io , count( $invitationsAfter ) === 1 , 'invitation row preserved after user delete (audit trail kept)' , $passed , $errors ) ;
                    [ $passed , $errors ] = $this->check( $io , ( $afterAssoc[ Schema::ACTION_STATUS ] ?? null ) === Invitation::ACTION_STATUS_CANCELLED , "  invitation.actionStatus flipped to 'cancelled' by DELETE cascade" , $passed , $errors ) ;
                }
            }

            // ========================================================
            // Step 12 — POST with an already-used email returns 409
            // ========================================================
            //
            // Locks down the unicity invariant : two POST /users with the
            // same email MUST NOT both succeed, otherwise we end up with
            // two distinct Arango user docs sharing one Zitadel identifier
            // (Zitadel itself dedupes by email but Arango does not). The
            // controller's pre-check returns a 409 with a clear UX
            // message ("re-invite the existing user") before the unique
            // index even gets a chance to bark.

            $io->section( 'Step 12 — POST with an already-used email returns 409' ) ;

            $suffixC = bin2hex( random_bytes( 4 ) ) ;
            $emailC  = "__test_users_unicity_$suffixC@example.com" ;
            $bodyC   =
            [
                Schema::GIVEN_NAME                   => 'Test' ,
                Schema::FAMILY_NAME                  => "Unicity$suffixC" ,
                Schema::EMAIL                        => $emailC ,
                UsersController::SEND_INVITATION_KEY => false ,
            ] ;

            // First POST : must succeed.
            [ $createdC , $createCStatus , $createCRaw ] = $this->apiPostVerbose( $client , '/users' , $bodyC ) ;
            $tmpKeyC = is_array( $createdC ) ? ( $createdC[ Schema::_KEY ] ?? null ) : null ;

            if( $tmpKeyC === null && is_string( $createCRaw ) && preg_match( '/"_key"\s*:\s*"(\d+)"/' , $createCRaw , $match ) )
            {
                $tmpKeyC = $match[ 1 ] ;
            }

            [ $passed , $errors ] = $this->check( $io , $createCStatus >= 200 && $createCStatus < 300 && $tmpKeyC !== null , "first POST /users (status=$createCStatus, _key=$tmpKeyC)" , $passed , $errors ) ;

            if( $tmpKeyC )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/users/$tmpKeyC" ] ;

                // Second POST with the same email : must fail with 409.
                $duplicateStatus = $this->apiPostStatus( $client , '/users' , $bodyC ) ;
                [ $passed , $errors ] = $this->check( $io , $duplicateStatus === HttpStatusCode::CONFLICT , "second POST /users with same email → 409 Conflict (got $duplicateStatus)" , $passed , $errors ) ;

                // And no second user vertex was created.
                $listQuery   = 'FOR u IN @@collection FILTER u.email == @email COLLECT WITH COUNT INTO total RETURN total' ;
                $emailCount  = $this->getDocuments( $listQuery , [ '@collection' => $this->usersCollection , 'email' => $emailC ] , [] , true )[ 0 ] ?? -1 ;

                [ $passed , $errors ] = $this->check( $io , $emailCount === 1 , "exactly 1 user vertex carries email=$emailC (found=$emailCount)" , $passed , $errors ) ;
            }

            // ========================================================
            // Step 13 — DELETE /users/{id}/invite mirrors invitationStatus='cancelled'
            // ========================================================
            //
            // The DELETE-user cascade in Step 11 also soft-cancels invitations,
            // but it removes the user vertex along the way so the user-side
            // mirror cannot be observed afterwards. Step 13 exercises the
            // standalone admin "cancel invitation" route on a live user that
            // stays around — confirming the materialization survives without
            // the cascade and that subsequent reads see the up-to-date state.

            $io->section( "Step 13 — DELETE /users/{id}/invite mirrors invitationStatus='cancelled'" ) ;

            $suffixD = bin2hex( random_bytes( 4 ) ) ;
            $emailD  = "__test_users_cancel_$suffixD@example.com" ;
            $bodyD   =
            [
                Schema::GIVEN_NAME                   => 'Test' ,
                Schema::FAMILY_NAME                  => "Cancel$suffixD" ,
                Schema::EMAIL                        => $emailD ,
                UsersController::SEND_INVITATION_KEY => true ,
            ] ;

            [ $createdD , $createDStatus , $createDRaw ] = $this->apiPostVerbose( $client , '/users' , $bodyD ) ;
            $tmpKeyD = is_array( $createdD ) ? ( $createdD[ Schema::_KEY ] ?? null ) : null ;

            if( $tmpKeyD === null && is_string( $createDRaw ) && preg_match( '/"_key"\s*:\s*"(\d+)"/' , $createDRaw , $match ) )
            {
                $tmpKeyD = $match[ 1 ] ;
            }

            [ $passed , $errors ] = $this->check( $io , $createDStatus >= 200 && $createDStatus < 300 && $tmpKeyD !== null , "POST /users (sendInvitation=true, status=$createDStatus, _key=$tmpKeyD)" , $passed , $errors ) ;

            if( $tmpKeyD )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/users/$tmpKeyD" ] ;

                // Sanity : the auto-invite already mirrored 'pending' on the user
                // — or 'none' when the mail server refused the email.
                $expectedD = $this->expectedInvitationStatus( $io , $tmpKeyD ) ;
                $userDPre  = $this->apiGet( $client , "/users/$tmpKeyD" ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $userDPre ) && ( $userDPre[ Oihana::INVITATION_STATUS ] ?? null ) === $expectedD , "  user.invitationStatus='$expectedD' before cancel" , $passed , $errors ) ;

                // DELETE /users/{id}/invite — soft-cancel only, user stays.
                [ , $cancelStatus ] = $this->apiDeleteVerbose( $client , "/users/$tmpKeyD/invite" ) ;
                [ $passed , $errors ] = $this->check( $io , $cancelStatus >= 200 && $cancelStatus < 300 , "DELETE /users/$tmpKeyD/invite (status=$cancelStatus)" , $passed , $errors ) ;

                // The user-side mirror must now read 'cancelled'.
                $userDPost = $this->apiGet( $client , "/users/$tmpKeyD" ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $userDPost ) && ( $userDPost[ Oihana::INVITATION_STATUS ] ?? null ) === InvitationStatus::CANCELLED , "  user.invitationStatus mirrored to 'cancelled' after DELETE invite" , $passed , $errors ) ;
            }

            // ========================================================
            // Step 14 — Self-protection guard (cannot delete self)
            // ========================================================
            //
            // The API enforces a hard guarantee that a user cannot
            // delete their own account, even with the matching
            // permission. Lockout protection — the UI is expected to
            // hide / disable the toggle on the caller's own row, but
            // the server is the source of truth.
            //
            // The endpoint responds with 403 + `reason: cannot_delete_self`
            // so the UI can surface a specific message rather than the
            // generic "forbidden".
            //
            // The matching self-disable guard now lives on the
            // dedicated `PATCH /users/{id}/status` route — covered by
            // Step 7 of `bun auth:test:users:status`. PATCH /users/{id}
            // itself rejects any `status` body at the validation rule
            // layer via `Rules::PROHIBITED` (422), so the legacy
            // self-disable branch on the generic patch is gone.

            $io->section( 'Step 14 — Self-protection guard (cannot delete self)' ) ;

            // DELETE self → 403 + reason
            [ $selfDeleteBody , $selfDeleteStatus ] = $this->apiDeleteVerbose( $client , "/users/$myKey" ) ;

            [ $passed , $errors ] = $this->check( $io , $selfDeleteStatus === HttpStatusCode::FORBIDDEN , "DELETE /users/$myKey on self → 403 (got $selfDeleteStatus)" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , is_array( $selfDeleteBody ) && ( $selfDeleteBody[ Output::REASON ] ?? null ) === ApiReason::CANNOT_DELETE_SELF , "  body.reason === 'cannot_delete_self'" , $passed , $errors ) ;

            // Sanity: caller still exists in /users after the rejected DELETE.
            [ , $myselfStillStatus ] = $this->apiGetVerbose( $client , "/users/$myKey" ) ;
            [ $passed , $errors ] = $this->check( $io , $myselfStillStatus === HttpStatusCode::OK , '  caller still resolvable on GET /users/{me} (not deleted)' , $passed , $errors ) ;

            // ========================================================
            // Step 16 — Strict role-level hierarchy guard
            //
            // Validates `LevelHierarchyGuardTrait` enforcement on
            // PATCH / DELETE /users/{id} :
            //   actor.maxLevel > target.maxLevel  ⇒ allowed
            //   actor.maxLevel ≤ target.maxLevel  ⇒ 403 (level_hierarchy_violation)
            //
            // Self-PATCH / self-DELETE are exempt from the rule
            // (self-DELETE is covered separately in Step 14 ; the
            // matching self-disable lives on the dedicated
            // PATCH /users/{id}/status route — see
            // `bun auth:test:users:status` Step 7). The guard never
            // compares the caller against their own document.
            //
            // Strategy : create an ephemeral peer with the SAME max
            // level as the caller and assert that mutations are
            // rejected with the expected reason + actor_level +
            // target_level body fields.
            // ========================================================

            $io->section( 'Step 16 — Strict role-level hierarchy guard' ) ;

            // 16a — `maxLevel` is materialized on /me + /users/{id} +
            //        list responses (computed via Alter::MAP from
            //        roles[].level — see users.php DI).
            $myMax = is_array( $me ) ? ( $me[ Oihana::MAX_LEVEL ] ?? null ) : null ;
            [ $passed , $errors ] = $this->check( $io , is_int( $myMax ) , "/me exposes maxLevel as int (got " . var_export( $myMax , true ) . ")" , $passed , $errors ) ;

            $myselfFull        = $this->apiGet( $client , "/users/$myKey" ) ;
            $myMaxOnUserDetail = is_array( $myselfFull ) ? ( $myselfFull[ Oihana::MAX_LEVEL ] ?? null ) : null ;
            [ $passed , $errors ] = $this->check( $io , $myMaxOnUserDetail === $myMax , "/users/$myKey exposes the same maxLevel ($myMaxOnUserDetail vs $myMax)" , $passed , $errors ) ;

            $myInList    = null ;
            $listForList = $this->apiGet( $client , '/users?limit=100' ) ;

            if( is_array( $listForList ) )
            {
                foreach( $listForList as $row )
                {
                    if( ( $row[ Schema::_KEY ] ?? null ) === $myKey )
                    {
                        $myInList = $row ;
                        break ;
                    }
                }
            }

            $myMaxOnList = is_array( $myInList ) ? ( $myInList[ Oihana::MAX_LEVEL ] ?? null ) : null ;
            [ $passed , $errors ] = $this->check( $io , $myMaxOnList === $myMax , "/users (list) exposes maxLevel on each row ($myMaxOnList)" , $passed , $errors ) ;

            // 16b — Provision an ephemeral peer (same maxLevel as caller).
            //        Skip the rest of the step if the caller has no role
            //        we can re-attach (not realistic for superadmin /
            //        admin / developer but the guard is still safe).
            $callerHighestRoleKey   = null ;
            $callerHighestRoleLevel = -1 ;
            $callerHighestRoleName  = null ;

            $callerRolesForLevel = is_array( $me[ Oihana::ROLES ] ?? null ) ? $me[ Oihana::ROLES ] : [] ;

            foreach( $callerRolesForLevel as $r )
            {
                $rk = $r[ Schema::_KEY ]  ?? null ;
                $rl = (int) ( $r[ Oihana::LEVEL ] ?? 0 ) ;

                if( $rk !== null && $rl > $callerHighestRoleLevel )
                {
                    $callerHighestRoleKey   = $rk ;
                    $callerHighestRoleLevel = $rl ;
                    $callerHighestRoleName  = is_array( $r ) && is_string( $r[ Schema::NAME ] ?? null ) ? $r[ Schema::NAME ] : null ;
                }
            }

            if( $callerHighestRoleKey === null )
            {
                $io->writeln( '  <comment>·</comment> Skipped — caller has no role to clone onto a peer ; level guard cannot be exercised.' ) ;
            }
            else
            {
                $io->writeln( "  <comment>·</comment> Caller maxLevel = $myMax — cloning role <comment>$callerHighestRoleKey</comment> (level $callerHighestRoleLevel) onto a peer" ) ;

                // A superadmin caller clones the superadmin role : the peer is then
                // refused by the superadmin guard, which answers before the level
                // one and which no capability lifts. The level guard itself needs
                // an admin token to be exercised.
                $peerIsSuperadmin = $callerHighestRoleName === self::SUPERADMIN_ROLE_NAME ;
                $expectedReason   = $peerIsSuperadmin ? ApiReason::SUPERADMIN_IMMUTABLE_VIA_API : ApiReason::LEVEL_HIERARCHY_VIOLATION ;

                if( $peerIsSuperadmin )
                {
                    $io->writeln( '  <comment>·</comment> The peer holds the superadmin role : the superadmin guard answers first — run with an admin token to exercise level_hierarchy_violation.' ) ;
                }

                $peerSuffix = bin2hex( random_bytes( 4 ) ) ;
                $peerEmail  = "__test_levelguard_$peerSuffix@example.com" ;

                $peerBody =
                [
                    Schema::GIVEN_NAME                   => 'Peer' ,
                    Schema::FAMILY_NAME                  => "Level$peerSuffix" ,
                    Schema::EMAIL                        => $peerEmail ,
                    UsersController::SEND_INVITATION_KEY => false ,
                ] ;

                [ $createdPeer , $peerStatus ] = $this->apiPostVerbose( $client , '/users' , $peerBody ) ;
                $peerKey = is_array( $createdPeer ) ? ( $createdPeer[ Schema::_KEY ] ?? null ) : null ;

                [ $passed , $errors ] = $this->check( $io , $peerKey !== null , "POST /users (peer, status=$peerStatus, _key=$peerKey)" , $passed , $errors ) ;

                if( $peerKey !== null )
                {
                    $attachStatus = $this->apiPostStatus( $client , "/users/$peerKey/roles/$callerHighestRoleKey" , [] ) ;
                    [ $passed , $errors ] = $this->check( $io , $attachStatus >= 200 && $attachStatus < 300 , "POST /users/$peerKey/roles/$callerHighestRoleKey → $attachStatus (peer is now level=$callerHighestRoleLevel)" , $passed , $errors ) ;

                    $peerFull    = $this->apiGet( $client , "/users/$peerKey" ) ;
                    $peerMax     = is_array( $peerFull ) ? ( $peerFull[ Oihana::MAX_LEVEL ] ?? null ) : null ;
                    [ $passed , $errors ] = $this->check( $io , $peerMax === $callerHighestRoleLevel , "/users/$peerKey exposes maxLevel=$peerMax (expected $callerHighestRoleLevel)" , $passed , $errors ) ;

                    // 16c — DELETE peer → 403 + reason + actor_level + target_level
                    [ $delBody , $delStatus ] = $this->apiDeleteVerbose( $client , "/users/$peerKey" ) ;
                    [ $passed , $errors ] = $this->check( $io , $delStatus === HttpStatusCode::FORBIDDEN                                                                       , "DELETE /users/$peerKey on peer → 403 (got $delStatus)"                  , $passed , $errors ) ;
                    [ $passed , $errors ] = $this->check( $io , is_array( $delBody ) && ( $delBody[ Output::REASON ]                ?? null ) === $expectedReason             , "  body.reason === '$expectedReason'"                                    , $passed , $errors ) ;

                    if( !$peerIsSuperadmin )
                    {
                        [ $passed , $errors ] = $this->check( $io , is_array( $delBody ) && ( $delBody[ UsersController::ACTOR_LEVEL ]  ?? null ) === $myMax                  , "  body.actor_level === $myMax"                                      , $passed , $errors ) ;
                        [ $passed , $errors ] = $this->check( $io , is_array( $delBody ) && ( $delBody[ UsersController::TARGET_LEVEL ] ?? null ) === $callerHighestRoleLevel , "  body.target_level === $callerHighestRoleLevel"                    , $passed , $errors ) ;
                    }

                    // 16d — PATCH peer → same 403 + same reason
                    [ $patchBody , $patchStatus ] = $this->apiPatchVerbose( $client , "/users/$peerKey" , [ Schema::GIVEN_NAME => 'BlockedRename' ] ) ;
                    [ $passed , $errors ] = $this->check( $io , $patchStatus === HttpStatusCode::FORBIDDEN                                                                            , "PATCH /users/$peerKey {givenName} on peer → 403 (got $patchStatus)" , $passed , $errors ) ;
                    [ $passed , $errors ] = $this->check( $io , is_array( $patchBody ) && ( $patchBody[ Output::REASON ] ?? null ) === $expectedReason , "  body.reason === '$expectedReason'"                                      , $passed , $errors ) ;

                    // 16e — Sanity : peer is still active, untouched
                    $peerAfter = $this->apiGet( $client , "/users/$peerKey" ) ;
                    [ $passed , $errors ] = $this->check( $io , is_array( $peerAfter ) && ( $peerAfter[ Schema::GIVEN_NAME ] ?? null ) === 'Peer'             , '  peer still has the original givenName (PATCH was rejected)'        , $passed , $errors ) ;
                    [ $passed , $errors ] = $this->check( $io , is_array( $peerAfter ) && ( $peerAfter[ Oihana::STATUS ]     ?? null ) === UserStatus::ACTIVE , '  peer still status=active (DELETE was rejected, peer not removed)' , $passed , $errors ) ;

                    // 16f — Bypass capability
                    //
                    // The bypass permission cannot be self-granted via
                    // HTTP : `MODE_PERMISSION` on the user_has_permissions
                    // edge requires the caller to already own the
                    // permission they want to assign — chicken-and-egg.
                    // We bootstrap the grant directly through the Edges
                    // model (signals still fire and sync the rbac
                    // policy), exercise the DELETE through the HTTP
                    // route, then reverse the bootstrap so the database
                    // ends the test exactly as it started.
                    if( $peerIsSuperadmin )
                    {
                        $io->writeln( '  <comment>16f</comment> bypass capability path — skipped : the bypass lifts the level guard, not the superadmin one.' ) ;
                    }
                    else
                    {
                        $io->writeln( '  <comment>16f</comment> bypass capability path (direct-edge bootstrap)' ) ;

                        $bypassQuery = 'FOR p IN @@collection FILTER p.subject == @subject LIMIT 1 RETURN p._key' ;
                        $bypassRows  = $this->getDocuments
                        (
                            $bypassQuery ,
                            [
                                '@collection' => $this->permissionsCollection ,
                                'subject'     => 'users:bypass.level.hierarchy' ,
                            ] ,
                            [] ,
                            true
                        ) ;
                        $bypassPermKey = $bypassRows[ 0 ] ?? null ;

                        [ $passed , $errors ] = $this->check( $io , $bypassPermKey !== null , '    bypass permission row resolved in /permissions' , $passed , $errors ) ;

                        if( $bypassPermKey !== null )
                        {
                            // Force CasbinPolicySync resolution BEFORE the
                            // edge insert. Container is lazy by default —
                            // if the sync service is never resolved during
                            // a request, its signal handlers never bind to
                            // the Edges models, and a direct insert here
                            // would silently skip the rbac policy write.
                            // This is a CLI-only concern : HTTP requests
                            // boot the auth middleware which transitively
                            // resolves the sync service early.
                            try
                            {
                                $this->container->get( CasbinPolicySync::class ) ;
                            }
                            catch( Throwable $e )
                            {
                                $io->writeln( "    <comment>·</comment> CasbinPolicySync not available: " . $e->getMessage() ) ;
                            }

                            $userHasPerms   = $this->container->get( $this->userHasPermissionsEdge ) ;
                            $bypassEdgeKey  = null ;
                            $bypassEdgeFrom = $this->usersCollection . '/' . $myKey ;
                            $bypassEdgeTo   = $this->permissionsCollection . '/' . $bypassPermKey ;

                            // ---- Bootstrap : direct edge insert. Signals
                            //      fire and write the corresponding `p,
                            //      n_<userId>, <domain>, /users,
                            //      PARAM:bypass.level.hierarchy, allow`
                            //      policy into the rbac collection. The
                            //      next HTTP request creates a fresh
                            //      Enforcer that reads rbac and sees the
                            //      grant.
                            try
                            {
                                $bypassEdge = $userHasPerms->insert
                                ([
                                    Arango::DOC =>
                                    [
                                        Schema::_FROM => $bypassEdgeFrom ,
                                        Schema::_TO   => $bypassEdgeTo   ,
                                    ],
                                ]) ;

                                $bypassEdgeKey = is_object( $bypassEdge ) ? ( $bypassEdge->_key ?? null ) : null ;
                            }
                            catch( Throwable $e )
                            {
                                $io->writeln( "    <error>·</error> direct edge insert failed: " . $e->getMessage() ) ;
                            }

                            [ $passed , $errors ] = $this->check( $io , $bypassEdgeKey !== null , "    direct insert of user_has_permissions edge (myKey=$myKey, permKey=$bypassPermKey)" , $passed , $errors ) ;

                            if( $bypassEdgeKey !== null )
                            {
                                // Verify the signal actually fired and the
                                // rbac policy is now materialised on the
                                // caller's identifier. Without this check
                                // the next assertion (DELETE → 200) would
                                // fail with no clear root cause.
                                $myIdentifier  = $me[ Schema::IDENTIFIER ] ?? null ;
                                $callerSubject = is_string( $myIdentifier ) && $myIdentifier !== ''
                                    ? casbinSafeSubject( $myIdentifier )
                                    : null ;

                                if( $callerSubject !== null )
                                {
                                    $bypassPolicyQuery = 'FOR r IN @@collection FILTER r.v0 == @v0 AND r.v3 == @v3 COLLECT WITH COUNT INTO total RETURN total' ;
                                    $bypassPolicyRows  = $this->getDocuments
                                    (
                                        $bypassPolicyQuery ,
                                        [
                                            '@collection' => $this->rbacCollection ,
                                            'v0'          => $callerSubject ,
                                            'v3'          => 'PARAM:bypass.level.hierarchy' ,
                                        ] ,
                                        [] ,
                                        true
                                    ) ;
                                    $bypassPolicyCountAfterInsert = $bypassPolicyRows[ 0 ] ?? -1 ;

                                    [ $passed , $errors ] = $this->check( $io , $bypassPolicyCountAfterInsert >= 1 , "    rbac carries the bypass policy on $callerSubject after edge insert (count=$bypassPolicyCountAfterInsert) — signals wired" , $passed , $errors ) ;
                                }

                                // Retry DELETE through the API. With the
                                // bypass policy in rbac, the level guard
                                // skips the check and the standard cascade
                                // runs : 200 + Zitadel sync + edges purged
                                // + rbac wiped for the peer.
                                [ , $delStatus2 ] = $this->apiDeleteVerbose( $client , "/users/$peerKey" ) ;
                                [ $passed , $errors ] = $this->check( $io , $delStatus2 >= 200 && $delStatus2 < 300 , "    DELETE /users/$peerKey with bypass → $delStatus2 (guard skipped, cascade ran)" , $passed , $errors ) ;

                                if( $delStatus2 >= 200 && $delStatus2 < 300 )
                                {
                                    // Peer is gone via HTTP — disable the
                                    // post-test cleanup fallback to avoid
                                    // a second (no-op) DB delete.
                                    $peerKey = null ;
                                }

                                // ---- Tear-down : revert the bootstrap.
                                //      Edge delete fires the `afterDelete`
                                //      signal which removes the policy
                                //      from rbac (CasbinPolicySync). The
                                //      database returns to its pre-test
                                //      state — no parasite policy, no
                                //      lingering grant on the caller.
                                try
                                {
                                    $userHasPerms->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $bypassEdgeKey ]) ;
                                    $io->writeln( "    <info>✓</info> direct delete of user_has_permissions edge $bypassEdgeKey (signals purge the rbac policy)" ) ;
                                }
                                catch( Throwable $e )
                                {
                                    $errors++ ;
                                    $io->writeln( "    <error>✗</error> direct edge delete FAILED — caller may still hold the bypass grant ! Error: " . $e->getMessage() ) ;
                                }

                                // ---- Verify base is clean : no rbac row
                                //      keyed on caller's identifier with
                                //      action `PARAM:bypass.level.hierarchy`.
                                $myIdentifier = $me[ Schema::IDENTIFIER ] ?? null ;

                                if( is_string( $myIdentifier ) && $myIdentifier !== '' )
                                {
                                    $callerSubject = casbinSafeSubject( $myIdentifier ) ;

                                    $bypassPolicyQuery = 'FOR r IN @@collection FILTER r.v0 == @v0 AND r.v3 == @v3 COLLECT WITH COUNT INTO total RETURN total' ;
                                    $bypassPolicyRows  = $this->getDocuments
                                    (
                                        $bypassPolicyQuery ,
                                        [
                                            '@collection' => $this->rbacCollection ,
                                            'v0'          => $callerSubject ,
                                            'v3'          => 'PARAM:bypass.level.hierarchy' ,
                                        ] ,
                                        [] ,
                                        true
                                    ) ;
                                    $bypassPolicyCount = $bypassPolicyRows[ 0 ] ?? -1 ;

                                    [ $passed , $errors ] = $this->check( $io , $bypassPolicyCount === 0 , "    rbac no longer carries any bypass.level.hierarchy policy on $callerSubject (count=$bypassPolicyCount)" , $passed , $errors ) ;
                                }
                            }
                        }
                    }
                }
            }

            // ========================================================
            // Step 17 — POST /invitations/accept-password
            //
            // Public endpoint that proxies set-password to Zitadel for
            // the NextJS UI. Validates the four mapping outcomes the
            // controller exposes :
            //   - 204 No Content  : password set with a fresh code
            //   - 410 Gone        : code already consumed (replay)
            //   - 410 Gone        : verification code malformed/invalid
            //   - 400 Bad Request : missing verificationCode in the body
            //
            // Uses ZitadelClient::requestPasswordResetCode() to obtain
            // a fresh code in clear text — Zitadel only exposes the
            // plaintext code through that single round-trip, so the
            // test must request it explicitly per scenario. The first
            // verified scenario (17.4) consumes the code ; 17.5
            // re-uses the same value to assert the replay path.
            //
            // The endpoint is in the auth passthrough list, so the
            // bearer is ignored ; we keep it for transport simplicity.
            // ========================================================

            $io->section( 'Step 17 — POST /invitations/accept-password' ) ;

            // 17.1 — Provision an ephemeral target user. sendInvitation
            //         is true so the lifecycle reaches `pending` and the
            //         row is registered Zitadel-side ; without that
            //         registration, `requestPasswordResetCode` would
            //         404 on the OIDC backend.
            $accSuffix = bin2hex( random_bytes( 4 ) ) ;
            $accEmail  = "__test_accept_password_$accSuffix@example.com" ;

            [ $accUser , $accCreateStatus ] = $this->apiPostVerbose
            (
                $client ,
                '/users' ,
                [
                    Schema::GIVEN_NAME                   => 'Accept' ,
                    Schema::FAMILY_NAME                  => "Password$accSuffix" ,
                    Schema::EMAIL                        => $accEmail ,
                    UsersController::SEND_INVITATION_KEY => true ,
                ]
            ) ;

            $accKey = is_array( $accUser ) ? ( $accUser[ Schema::_KEY ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $accCreateStatus >= 200 && $accCreateStatus < 300 && $accKey !== null , "POST /users (sendInvitation=true, status=$accCreateStatus, _key=$accKey)" , $passed , $errors ) ;

            if( $accKey !== null )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/users/$accKey" ] ;

                // 17.2 — Resolve the Zitadel identifier — accept-password
                //         takes the Zitadel `userId`, not the Arango _key.
                $accFull       = $this->apiGet( $client , "/users/$accKey" ) ;
                $accIdentifier = is_array( $accFull ) ? ( $accFull[ Schema::IDENTIFIER ] ?? null ) : null ;

                [ $passed , $errors ] = $this->check( $io , !empty( $accIdentifier ) , "  resolved Zitadel identifier for the new user ($accIdentifier)" , $passed , $errors ) ;

                if( !empty( $accIdentifier ) )
                {
                    // 17.3 — Request a fresh verification code in
                    //         plaintext via the Zitadel client.
                    $verificationCode = null ;

                    try
                    {
                        $zitadel          = $this->container->get( ZitadelClient::class ) ;
                        $verificationCode = $zitadel->requestPasswordResetCode( (string) $accIdentifier ) ;
                    }
                    catch( Throwable $e )
                    {
                        $io->writeln( "  <comment>·</comment> requestPasswordResetCode failed: " . $e->getMessage() ) ;
                    }

                    [ $passed , $errors ] = $this->check( $io , is_string( $verificationCode ) && $verificationCode !== '' , '  ZitadelClient::requestPasswordResetCode returned a plaintext code' , $passed , $errors ) ;

                    if( is_string( $verificationCode ) && $verificationCode !== '' )
                    {
                        // The body Zitadel will accept — must satisfy
                        // the instance password policy. The default
                        // policy of a development instance
                        // requires upper + lower + digit + symbol +
                        // 8 chars. `Aa1!aaaa` matches it and is a
                        // throwaway value for this test only.
                        $accPassword = 'Aa1!aaaa' ;

                        // 17.4 — Happy path : POST with the fresh code.
                        [ $okBody , $okStatus ] = $this->apiPostVerbose
                        (
                            $client ,
                            '/invitations/accept-password' ,
                            [
                                Oihana::USER_ID                       => $accIdentifier ,
                                SensitiveBodyField::VERIFICATION_CODE => $verificationCode ,
                                SensitiveBodyField::PASSWORD          => $accPassword ,
                            ]
                        ) ;

                        [ $passed , $errors ] = $this->check( $io , $okStatus === HttpStatusCode::NO_CONTENT , "  POST /invitations/accept-password (fresh code) → 204 (got $okStatus)" , $passed , $errors ) ;
                        [ $passed , $errors ] = $this->check( $io , $okBody === null || $okBody === '' || ( is_array( $okBody ) && count( $okBody ) === 0 ) , '  204 carries no body (or an empty one)' , $passed , $errors ) ;

                        // 17.5 — Replay : same code → 410 Gone. The
                        //         code is single-use, Zitadel marks
                        //         it as consumed on the first call.
                        [ , $replayStatus ] = $this->apiPostVerbose
                        (
                            $client ,
                            '/invitations/accept-password' ,
                            [
                                Oihana::USER_ID                       => $accIdentifier ,
                                SensitiveBodyField::VERIFICATION_CODE => $verificationCode ,
                                SensitiveBodyField::PASSWORD          => $accPassword ,
                            ]
                        ) ;

                        [ $passed , $errors ] = $this->check( $io , $replayStatus === 410 , "  POST /invitations/accept-password (same code replay) → 410 (got $replayStatus)" , $passed , $errors ) ;
                    }

                    // 17.6 — Invalid code → 410.
                    [ , $invalidStatus ] = $this->apiPostVerbose
                    (
                        $client ,
                        '/invitations/accept-password' ,
                        [
                            Oihana::USER_ID                       => $accIdentifier ,
                            SensitiveBodyField::VERIFICATION_CODE => 'FAKE_INVALID_CODE_NOT_ACCEPTED' ,
                            SensitiveBodyField::PASSWORD          => 'Aa1!aaaa' ,
                        ]
                    ) ;

                    [ $passed , $errors ] = $this->check( $io , $invalidStatus === 410 , "  POST /invitations/accept-password (FAKE code) → 410 (got $invalidStatus)" , $passed , $errors ) ;
                }

                // 17.7 — Missing verificationCode → 400 Bad Request.
                //         Tested with a dummy userId so the controller
                //         falls into the body-validation branch, not
                //         the Zitadel call.
                [ , $missingStatus ] = $this->apiPostVerbose
                (
                    $client ,
                    '/invitations/accept-password' ,
                    [
                        Oihana::USER_ID              => $accIdentifier ?? 'dummy' ,
                        SensitiveBodyField::PASSWORD => 'Aa1!aaaa' ,
                    ]
                ) ;

                [ $passed , $errors ] = $this->check( $io , $missingStatus === HttpStatusCode::BAD_REQUEST , "  POST /invitations/accept-password (missing verificationCode) → 400 (got $missingStatus)" , $passed , $errors ) ;
            }

            // ========================================================
            // Step 18 — PATCH /users/{id} names sync to Zitadel + email blocked
            //
            // U2 chantier (2026-04-30) : a PATCH that touches givenName
            // / familyName must propagate to Zitadel `human.profile`
            // before the Arango mirror is updated. The email field is
            // rejected by the model rules (Rules::PROHIBITED) — its
            // change goes through the dedicated /me/email and
            // /users/{id}/email routes (future phase).
            // ========================================================

            $io->section( 'Step 18 — PATCH /users/{id} names sync + email blocked' ) ;

            $u2Suffix = bin2hex( random_bytes( 4 ) ) ;
            $u2Email  = "__test_u2_$u2Suffix@example.com" ;

            // 18.1 — Provision an ephemeral target. sendInvitation=true
            //         is required so Zitadel actually registers the
            //         user — without that, the Zitadel sync in 18.3
            //         would 404 on a synthetic identifier.
            [ $u2User , $u2CreateStatus ] = $this->apiPostVerbose
            (
                $client ,
                '/users' ,
                [
                    Schema::GIVEN_NAME                   => 'OldGiven' ,
                    Schema::FAMILY_NAME                  => "OldFamily$u2Suffix" ,
                    Schema::EMAIL                        => $u2Email ,
                    UsersController::SEND_INVITATION_KEY => true ,
                ]
            ) ;

            $u2Key = is_array( $u2User ) ? ( $u2User[ Schema::_KEY ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $u2CreateStatus >= 200 && $u2CreateStatus < 300 && $u2Key !== null , "POST /users (status=$u2CreateStatus, _key=$u2Key)" , $passed , $errors ) ;

            if( $u2Key !== null )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/users/$u2Key" ] ;

                $u2Full       = $this->apiGet( $client , "/users/$u2Key" ) ;
                $u2Identifier = is_array( $u2Full ) ? ( $u2Full[ Schema::IDENTIFIER ] ?? null ) : null ;

                [ $passed , $errors ] = $this->check( $io , !empty( $u2Identifier ) , "  resolved Zitadel identifier ($u2Identifier)" , $passed , $errors ) ;

                // 18.2 — PATCH email is rejected by Rules::PROHIBITED.
                $newEmail = "__test_u2_renamed_$u2Suffix@example.com" ;

                [ $emailBody , $emailStatus ] = $this->apiPatchVerbose
                (
                    $client ,
                    "/users/$u2Key" ,
                    [ Schema::EMAIL => $newEmail ]
                ) ;

                [ $passed , $errors ] = $this->check( $io , $emailStatus === HttpStatusCode::BAD_REQUEST || $emailStatus === 422             , "  PATCH {email} → 400/422 (got $emailStatus)" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $emailBody ) && isset( $emailBody[ Output::ERRORS ][ Schema::EMAIL ] ) , "    body.errors.email present (Rules::PROHIBITED)" , $passed , $errors ) ;

                // Sanity : email unchanged in Arango.
                $u2AfterEmail = $this->apiGet( $client , "/users/$u2Key" ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $u2AfterEmail ) && ( $u2AfterEmail[ Schema::EMAIL ] ?? null ) === $u2Email , "    email unchanged in Arango ($u2Email)" , $passed , $errors ) ;

                // 18.3 — PATCH givenName + familyName syncs Zitadel +
                //         updates Arango.
                $newGiven  = "NewGiven$u2Suffix" ;
                $newFamily = "NewFamily$u2Suffix" ;

                [ , $namesStatus ] = $this->apiPatchVerbose
                (
                    $client ,
                    "/users/$u2Key" ,
                    [
                        Schema::GIVEN_NAME  => $newGiven ,
                        Schema::FAMILY_NAME => $newFamily ,
                    ]
                ) ;

                [ $passed , $errors ] = $this->check( $io , $namesStatus >= 200 && $namesStatus < 300 , "  PATCH {givenName, familyName} → $namesStatus" , $passed , $errors ) ;

                $u2AfterNames = $this->apiGet( $client , "/users/$u2Key" ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $u2AfterNames ) && ( $u2AfterNames[ Schema::GIVEN_NAME ]  ?? null ) === $newGiven  , "    Arango givenName updated ($newGiven)"  , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $u2AfterNames ) && ( $u2AfterNames[ Schema::FAMILY_NAME ] ?? null ) === $newFamily , "    Arango familyName updated ($newFamily)" , $passed , $errors ) ;

                // 18.4 — Zitadel side reflects the new names. The v1
                //         search endpoint is cached/eventually
                //         consistent on some setups — getUser by ID is
                //         direct.
                if( !empty( $u2Identifier ) )
                {
                    try
                    {
                        $zitadel = $this->container->get( ZitadelClient::class ) ;
                        $zUser   = $zitadel->getUser( (string) $u2Identifier ) ;

                        // Zitadel v1 user-by-id wraps the user under
                        // `user` and uses v1 names (`firstName` /
                        // `lastName`). Some shapes also expose the
                        // user directly at the top level.
                        $zHuman = is_object( $zUser )
                            ? ( $zUser->user->human ?? $zUser->human ?? null )
                            : null ;

                        $zGiven  = is_object( $zHuman )
                            ? ( $zHuman->profile->firstName ?? $zHuman->profile->givenName  ?? null )
                            : null ;

                        $zFamily = is_object( $zHuman )
                            ? ( $zHuman->profile->lastName  ?? $zHuman->profile->familyName ?? null )
                            : null ;

                        [ $passed , $errors ] = $this->check( $io , $zGiven  === $newGiven  , "    Zitadel profile firstName/givenName  matches ($zGiven)"   , $passed , $errors ) ;
                        [ $passed , $errors ] = $this->check( $io , $zFamily === $newFamily , "    Zitadel profile lastName/familyName  matches ($zFamily)" , $passed , $errors ) ;
                    }
                    catch( Throwable $e )
                    {
                        $io->writeln( "    <comment>·</comment> Zitadel getUser failed: " . $e->getMessage() ) ;
                        $errors++ ;
                    }
                }

                // 18.5 — PATCH unchanged values stays a 2xx — no Zitadel
                //         call should fire, but we cannot directly
                //         observe that here. We just check the no-op
                //         is harmless.
                [ , $noopStatus ] = $this->apiPatchVerbose
                (
                    $client ,
                    "/users/$u2Key" ,
                    [
                        Schema::GIVEN_NAME  => $newGiven ,
                        Schema::FAMILY_NAME => $newFamily ,
                    ]
                ) ;

                [ $passed , $errors ] = $this->check( $io , $noopStatus >= 200 && $noopStatus < 300 , "  PATCH same values (no-op) → $noopStatus" , $passed , $errors ) ;

                // 18.6 — Mixed body : names + forbidden email → 422,
                //         names also NOT applied (atomic rejection).
                $mixedNewGiven = "MixedGiven$u2Suffix" ;
                [ , $mixedStatus ] = $this->apiPatchVerbose
                (
                    $client ,
                    "/users/$u2Key" ,
                    [
                        Schema::GIVEN_NAME => $mixedNewGiven ,
                        Schema::EMAIL      => "__test_u2_mixed_$u2Suffix@example.com" ,
                    ]
                ) ;

                [ $passed , $errors ] = $this->check( $io , $mixedStatus === HttpStatusCode::BAD_REQUEST || $mixedStatus === 422 , "  PATCH {givenName, email} → 400/422 (atomic rejection, got $mixedStatus)" , $passed , $errors ) ;

                $u2AfterMixed = $this->apiGet( $client , "/users/$u2Key" ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $u2AfterMixed ) && ( $u2AfterMixed[ Schema::GIVEN_NAME ] ?? null ) === $newGiven , "    givenName NOT applied ($newGiven preserved, no partial write)" , $passed , $errors ) ;
            }

            // ========================================================
            // Step 19 — PATCH /me (current user edits their own profile)
            //
            // U-PATCH-ME chantier (2026-05-01) : the authenticated user
            // can edit givenName / familyName on themselves through
            // PATCH /me. The endpoint delegates to UsersController::patch
            // (same Zitadel sync, same Rules::PROHIBITED on email) but
            // adds a hard refusal of `status` (anti self-disable
            // lockout — even a superadmin must not be able to disable
            // themselves through any path).
            // ========================================================

            $io->section( 'Step 19 — PATCH /me names sync + status forbidden' ) ;

            $meSuffix = bin2hex( random_bytes( 4 ) ) ;

            // Snapshot the caller's profile so the test can restore it
            // after the run — repeated runs would otherwise overwrite
            // the superadmin's name on every invocation.
            $meBefore             = $this->apiGet( $client , '/me' ) ;
            $meKey                = is_array( $meBefore ) ? ( $meBefore[ Schema::_KEY ]      ?? null ) : null ;
            $meOriginalGiven      = is_array( $meBefore ) ? ( $meBefore[ Schema::GIVEN_NAME ] ?? null ) : null ;
            $meOriginalFamily     = is_array( $meBefore ) ? ( $meBefore[ Schema::FAMILY_NAME ] ?? null ) : null ;
            $meOriginalIdentifier = is_array( $meBefore ) ? ( $meBefore[ Schema::IDENTIFIER ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $meKey !== null && $meOriginalGiven !== null , "GET /me snapshot ($meOriginalGiven $meOriginalFamily, _key=$meKey)" , $passed , $errors ) ;

            if( $meKey !== null )
            {
                // 19.1 — PATCH /me { givenName, familyName } → 2xx,
                //        Arango updated, Zitadel updated.
                $meNewGiven  = "MeGiven$meSuffix" ;
                $meNewFamily = "MeFamily$meSuffix" ;

                [ , $meStatus ] = $this->apiPatchVerbose
                (
                    $client ,
                    '/me' ,
                    [
                        Schema::GIVEN_NAME  => $meNewGiven ,
                        Schema::FAMILY_NAME => $meNewFamily ,
                    ]
                ) ;

                [ $passed , $errors ] = $this->check( $io , $meStatus >= 200 && $meStatus < 300 , "  PATCH /me {givenName, familyName} → $meStatus" , $passed , $errors ) ;

                $meAfterNames = $this->apiGet( $client , '/me' ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $meAfterNames ) && ( $meAfterNames[ Schema::GIVEN_NAME ]  ?? null ) === $meNewGiven  , "    /me givenName updated ($meNewGiven)"  , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $meAfterNames ) && ( $meAfterNames[ Schema::FAMILY_NAME ] ?? null ) === $meNewFamily , "    /me familyName updated ($meNewFamily)" , $passed , $errors ) ;

                // Zitadel side reflects the change.
                if( !empty( $meOriginalIdentifier ) )
                {
                    try
                    {
                        $zitadel = $this->container->get( ZitadelClient::class ) ;
                        $zUser   = $zitadel->getUser( (string) $meOriginalIdentifier ) ;

                        $zHuman = is_object( $zUser )
                            ? ( $zUser->user->human ?? $zUser->human ?? null )
                            : null ;

                        $zGiven  = is_object( $zHuman )
                            ? ( $zHuman->profile->firstName ?? $zHuman->profile->givenName  ?? null )
                            : null ;

                        $zFamily = is_object( $zHuman )
                            ? ( $zHuman->profile->lastName  ?? $zHuman->profile->familyName ?? null )
                            : null ;

                        [ $passed , $errors ] = $this->check( $io , $zGiven  === $meNewGiven  , "    Zitadel profile firstName/givenName  matches ($zGiven)"   , $passed , $errors ) ;
                        [ $passed , $errors ] = $this->check( $io , $zFamily === $meNewFamily , "    Zitadel profile lastName/familyName  matches ($zFamily)" , $passed , $errors ) ;
                    }
                    catch( Throwable $e )
                    {
                        $io->writeln( "    <comment>·</comment> Zitadel getUser failed: " . $e->getMessage() ) ;
                        $errors++ ;
                    }
                }

                // 19.2 — PATCH /me { email } → 400/422 + body.errors.email
                //        (delegated rule, same behaviour as /users/{id}).
                [ $meEmailBody , $meEmailStatus ] = $this->apiPatchVerbose
                (
                    $client ,
                    '/me' ,
                    [ Schema::EMAIL => "__test_me_$meSuffix@example.com" ]
                ) ;

                [ $passed , $errors ] = $this->check( $io , $meEmailStatus === HttpStatusCode::BAD_REQUEST || $meEmailStatus === 422             , "  PATCH /me {email} → 400/422 (got $meEmailStatus)" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $meEmailBody ) && isset( $meEmailBody[ Output::ERRORS ][ Schema::EMAIL ] ) , "    body.errors.email present (Rules::PROHIBITED, delegated)" , $passed , $errors ) ;

                // 19.3 — PATCH /me { status: "disabled" } → 422 +
                //        body.errors.status. Critical : the caller is
                //        the superadmin running the suite — without
                //        the /me-specific guard, this PATCH would
                //        succeed and lock out the test runner.
                [ $meStatusBody , $meStatusStatus ] = $this->apiPatchVerbose
                (
                    $client ,
                    '/me' ,
                    [ Oihana::STATUS => UserStatus::DISABLED ]
                ) ;

                [ $passed , $errors ] = $this->check( $io , $meStatusStatus === HttpStatusCode::BAD_REQUEST || $meStatusStatus === 422 , "  PATCH /me {status} → 400/422 (got $meStatusStatus)" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $meStatusBody ) && isset( $meStatusBody[ Output::ERRORS ][ Oihana::STATUS ] ) , "    body.errors.status present (anti self-disable)" , $passed , $errors ) ;

                // 19.4 — Mixed body : givenName + status → 422 atomic,
                //        givenName NOT applied (refusal happens before
                //        any model write).
                $mixedMeGiven = "MixedMe$meSuffix" ;
                [ , $meMixedStatus ] = $this->apiPatchVerbose
                (
                    $client ,
                    '/me' ,
                    [
                        Schema::GIVEN_NAME => $mixedMeGiven ,
                        Oihana::STATUS     => UserStatus::DISABLED ,
                    ]
                ) ;

                [ $passed , $errors ] = $this->check( $io , $meMixedStatus === HttpStatusCode::BAD_REQUEST || $meMixedStatus === 422 , "  PATCH /me {givenName, status} → 400/422 (atomic, got $meMixedStatus)" , $passed , $errors ) ;

                $meAfterMixed = $this->apiGet( $client , '/me' ) ;
                [ $passed , $errors ] = $this->check( $io , is_array( $meAfterMixed ) && ( $meAfterMixed[ Schema::GIVEN_NAME ] ?? null ) === $meNewGiven , "    givenName NOT applied ($meNewGiven preserved, no partial write)" , $passed , $errors ) ;

                // 19.5 — Sanity : the caller's status is still 'active'
                //         after all the rejected attempts above. If the
                //         /me guard ever regresses the test runner
                //         itself would be locked out on the next call.
                [ $passed , $errors ] = $this->check( $io , is_array( $meAfterMixed ) && ( $meAfterMixed[ Oihana::STATUS ] ?? null ) === UserStatus::ACTIVE , "    caller status still 'active' (no self-disable leaked through)" , $passed , $errors ) ;

                // 19.6 — Restore the original names so repeated runs
                //         observe a clean snapshot. Best-effort : a
                //         failure is a warning, not a fatal regression.
                if( $meOriginalGiven !== null && $meOriginalFamily !== null )
                {
                    [ , $restoreStatus ] = $this->apiPatchVerbose
                    (
                        $client ,
                        '/me' ,
                        [
                            Schema::GIVEN_NAME  => $meOriginalGiven ,
                            Schema::FAMILY_NAME => $meOriginalFamily ,
                        ]
                    ) ;

                    if( $restoreStatus < 200 || $restoreStatus >= 300 )
                    {
                        $io->writeln( "    <comment>·</comment> restore PATCH /me → $restoreStatus (caller now has $meNewGiven $meNewFamily)" ) ;
                    }
                    else
                    {
                        $io->writeln( "  <info>✓</info> restored caller names ($meOriginalGiven $meOriginalFamily)" ) ;
                    }
                }
            }

            // ========================================================
            // Step 20 — POST /users re-links an EXISTING Zitadel account
            //           by email (regression guard)
            // ========================================================
            //
            // Reproduces the real-world scenario : an email already exists
            // in Zitadel (e.g. the person can already log in) but has no
            // Arango user document yet. POST /users must reuse that Zitadel
            // account — copy its id into `identifier` — instead of leaving
            // the new vertex unlinked. The bug this guards : the found-
            // existing branch read `->userId` on a Management v1 search
            // result (which only carries `->id`), so `identifier` was left
            // empty and the user could never log in.
            //
            // Staging the precondition without a ZitadelClient : create the
            // pair (Zitadel account + Arango doc) via POST, then drop ONLY
            // the Arango doc directly through the model — bypassing the API
            // DELETE cascade, which would otherwise also delete the Zitadel
            // account. The email then lives in Zitadel alone.

            $io->section( 'Step 20 — POST /users re-links an existing Zitadel account by email' ) ;

            $suffixZ = bin2hex( random_bytes( 4 ) ) ;
            $emailZ  = "__test_users_relink_$suffixZ@example.com" ;
            $bodyZ   =
            [
                Schema::GIVEN_NAME                   => 'Test' ,
                Schema::FAMILY_NAME                  => "Relink$suffixZ" ,
                Schema::EMAIL                        => $emailZ ,
                UsersController::SEND_INVITATION_KEY => false ,
            ] ;

            [ $createdZ , $createZStatus ] = $this->apiPostVerbose( $client , '/users' , $bodyZ ) ;
            $keyZ1 = is_array( $createdZ ) ? ( $createdZ[ Schema::_KEY ] ?? null ) : null ;

            [ $passed , $errors ] = $this->check( $io , $createZStatus >= 200 && $createZStatus < 300 && $keyZ1 !== null , "first POST /users (status=$createZStatus, _key=$keyZ1)" , $passed , $errors ) ;

            if( $keyZ1 )
            {
                $cleanup[] = [ HttpMethod::DELETE , "/users/$keyZ1" ] ;

                $fullZ1 = $this->apiGet( $client , "/users/$keyZ1" ) ;
                $idZ1   = is_array( $fullZ1 ) ? ( $fullZ1[ Schema::IDENTIFIER ] ?? null ) : null ;

                if( empty( $idZ1 ) )
                {
                    // Same caveat as Step 6 : when Zitadel `createUser` is
                    // unavailable in this environment, there is no real id to
                    // re-link, so the regression cannot be exercised. Skip.
                    $io->writeln( '  <comment>·</comment> Zitadel assigned no identifier (createUser unavailable) — re-link guard skipped.' ) ;
                }
                else
                {
                    // Drop ONLY the Arango vertex (no API cascade → Zitadel
                    // account survives), staging the "Zitadel-only email".
                    $relinkReady = false ;

                    try
                    {
                        $this->container->get( $this->usersModel )->delete
                        ([
                            Arango::KEY   => Schema::_KEY ,
                            Arango::VALUE => $keyZ1 ,
                        ]) ;

                        $cleanup     = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/users/$keyZ1" ) ;
                        $relinkReady = true ;
                    }
                    catch( Throwable $e )
                    {
                        $io->writeln( '  <error>  failed to drop the Arango doc directly:</error> ' . $e->getMessage() ) ;
                        $errors++ ;
                    }

                    $orphanQuery = 'FOR u IN @@collection FILTER u.email == @email COLLECT WITH COUNT INTO total RETURN total' ;
                    $orphanCount = $this->getDocuments( $orphanQuery , [ '@collection' => $this->usersCollection , 'email' => $emailZ ] , [] , true )[ 0 ] ?? -1 ;

                    [ $passed , $errors ] = $this->check( $io , $relinkReady && $orphanCount === 0 , "Arango doc dropped directly, Zitadel account kept (arango email count=$orphanCount)" , $passed , $errors ) ;

                    if( $relinkReady && $orphanCount === 0 )
                    {
                        // Second POST, SAME email : found-existing branch must
                        // re-link to the SAME Zitadel id (->id), not mint a new
                        // account. Before the fix, idZ2 would be empty here.
                        [ $createdZ2 , $createZ2Status ] = $this->apiPostVerbose( $client , '/users' , $bodyZ ) ;
                        $keyZ2 = is_array( $createdZ2 ) ? ( $createdZ2[ Schema::_KEY ] ?? null ) : null ;

                        [ $passed , $errors ] = $this->check( $io , $createZ2Status >= 200 && $createZ2Status < 300 && $keyZ2 !== null , "second POST /users same email (status=$createZ2Status, _key=$keyZ2)" , $passed , $errors ) ;

                        if( $keyZ2 )
                        {
                            $cleanup[] = [ HttpMethod::DELETE , "/users/$keyZ2" ] ;

                            $fullZ2 = $this->apiGet( $client , "/users/$keyZ2" ) ;
                            $idZ2   = is_array( $fullZ2 ) ? ( $fullZ2[ Schema::IDENTIFIER ] ?? null ) : null ;

                            [ $passed , $errors ] = $this->check( $io , !empty( $idZ2 ) && $idZ2 === $idZ1 , "re-link: identifier reused from the existing Zitadel account (idZ1=$idZ1, idZ2=$idZ2)" , $passed , $errors ) ;
                            [ $passed , $errors ] = $this->check( $io , $keyZ2 !== $keyZ1 , '  fresh Arango doc created (new _key, no 409)' , $passed , $errors ) ;

                            // DELETE via the API now cascades the Zitadel
                            // account away (identifier present) — full cleanup.
                            [ , $delZStatus ] = $this->apiDeleteVerbose( $client , "/users/$keyZ2" ) ;

                            if( $delZStatus >= 200 && $delZStatus < 300 )
                            {
                                $cleanup = $this->dropCleanup( $cleanup , HttpMethod::DELETE , "/users/$keyZ2" ) ;
                            }
                        }
                    }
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

        $sessionKey = $sessionKey ?? null ;

        if( !empty( $cleanup ) || $sessionKey !== null || $peerKey !== null )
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

            // The fake session row stays in the DB after DELETE /users (it is
            // revoked + anonymised in place, not removed). Drop it explicitly
            // so repeated test runs do not accumulate orphaned rows.
            if( $sessionKey !== null )
            {
                try
                {
                    $this->container->get( $this->sessionsModel )->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $sessionKey ]) ;
                    $io->writeln( "  <info>✓</info> dropped fake session row $sessionKey" ) ;
                }
                catch( Throwable $e )
                {
                    $io->writeln( "  <comment>·</comment> drop session $sessionKey → " . $e->getMessage() ) ;
                }
            }

            // Step 16 created an ephemeral peer user that HTTP DELETE
            // refuses to remove (the test relies on that refusal). Drop
            // the row directly via the Users Documents model so repeated
            // runs do not accumulate orphaned peers — and explicitly
            // sync Zitadel first so the OIDC side is cleaned too.
            //
            // The Documents model purges the Arango edges + the Casbin
            // rbac rows of the peer on its afterDelete signal only once
            // the eager services have wired their listeners : the
            // console resolves nothing on its own. It never calls
            // Zitadel — that's the controller's responsibility on the
            // HTTP path. Skipping the OIDC delete here would leak a
            // human user on every test run (caught 2026-04-30). The
            // checks after the deletion prove nothing of the peer stays.
            if( $peerKey !== null )
            {
                try
                {
                    $peerDoc = $this->container->get( $this->usersModel )->get([ Arango::VALUE => $peerKey ]) ;
                    $peerIdentifier = $peerDoc->identifier ?? null ;

                    if( !empty( $peerIdentifier ) )
                    {
                        try
                        {
                            $this->container->get( ZitadelClient::class )->deleteUser( (string) $peerIdentifier ) ;
                            $io->writeln( "  <info>✓</info> Zitadel user $peerIdentifier deleted (peer cascade)" ) ;
                        }
                        catch( Throwable $e )
                        {
                            $io->writeln( "  <comment>·</comment> Zitadel delete failed for peer $peerIdentifier — " . $e->getMessage() ) ;
                        }
                    }

                    $this->loadEagers( $this->container ) ;

                    $this->container->get( $this->usersModel )->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $peerKey ]) ;
                    $io->writeln( "  <info>✓</info> dropped level-guard peer row $peerKey (DB-level, HTTP DELETE was blocked by the guard as expected)" ) ;

                    [ $passed , $errors ] = $this->checkPeerLeftNothing( $io , (string) $peerKey , is_string( $peerIdentifier ) ? $peerIdentifier : null , $passed , $errors ) ;
                }
                catch( Throwable $e )
                {
                    $io->writeln( "  <comment>·</comment> drop peer $peerKey → " . $e->getMessage() ) ;
                }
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
    // Private — Cascade helpers
    // =========================================================================

    /**
     * Checks that the level-guard peer, deleted through the users model, left nothing behind : no
     * `user_has_roles` or `user_has_permissions` edge on its vertex, no `rbac` row on its Casbin subject.
     *
     * The deletion goes through the model, not through `DELETE /users/{id}` : the cascade runs only when
     * the eager services wired their listeners before it. A leftover is a failure of the run, where it
     * would otherwise wait for the next doctor of the rights.
     *
     * @param SymfonyStyle $io             The console style.
     * @param string       $peerKey        The `_key` of the deleted peer.
     * @param string|null  $peerIdentifier The Zitadel identifier of the peer, null when it had none.
     * @param int          $passed         The checks passed so far.
     * @param int          $errors         The checks failed so far.
     *
     * @return array{0:int,1:int} The checks passed and failed, this one counted.
     */
    private function checkPeerLeftNothing( SymfonyStyle $io , string $peerKey , ?string $peerIdentifier , int $passed , int $errors ) :array
    {
        $userId    = $this->usersCollection . '/' . $peerKey ;
        $edgeQuery = 'FOR e IN @@collection FILTER e._from == @userId OR e._to == @userId COLLECT WITH COUNT INTO total RETURN total' ;
        $rbacQuery = 'FOR r IN @@collection FILTER r.v0 == @identifier OR r.v1 == @identifier COLLECT WITH COUNT INTO total RETURN total' ;

        foreach( [ $this->userHasRolesCollection , $this->userHasPermissionsCollection ] as $collection )
        {
            if( $collection === null )
            {
                continue ;
            }

            $count = $this->getDocuments( $edgeQuery , [ '@collection' => $collection , 'userId' => $userId ] , [] , true )[ 0 ] ?? -1 ;

            [ $passed , $errors ] = $this->check( $io , $count === 0 , "  $collection purged for the dropped peer $userId (found=$count)" , $passed , $errors ) ;
        }

        if( $peerIdentifier !== null && $peerIdentifier !== '' && $this->rbacCollection !== null )
        {
            $subject = casbinSafeSubject( $peerIdentifier ) ;
            $count   = $this->getDocuments( $rbacQuery , [ '@collection' => $this->rbacCollection , 'identifier' => $subject ] , [] , true )[ 0 ] ?? -1 ;

            [ $passed , $errors ] = $this->check( $io , $count === 0 , "  rbac purged for the dropped peer subject=$subject (found=$count)" , $passed , $errors ) ;
        }

        return [ $passed , $errors ] ;
    }

    /**
     * The `invitationStatus` a user must carry after an auto-invitation : `pending` once the
     * email left, `none` when the mail server refused it — `UsersInviteController` mirrors the
     * pending state only after a successful send. Says so on screen, so that a mail server
     * refusing the test addresses (`@example.com`, reserved by RFC 2606) is not taken for a
     * broken mirror.
     */
    private function expectedInvitationStatus( SymfonyStyle $io , mixed $userKey ) :string
    {
        $label = is_scalar( $userKey ) ? (string) $userKey : '?' ;

        $invitations = $this->getDocuments
        (
            'FOR i IN @@collection FILTER i.object == @userKey RETURN i' ,
            [ '@collection' => $this->invitationsCollection , 'userKey' => $userKey ] ,
            [] ,
            true
        ) ;

        $invitation = $invitations[ 0 ] ?? null ;
        $invitation = is_object( $invitation ) ? (array) $invitation : ( is_array( $invitation ) ? $invitation : [] ) ;

        $sentCount = $invitation[ Invitation::SENT_COUNT ] ?? 0 ;

        if( is_numeric( $sentCount ) && $sentCount > 0 )
        {
            return InvitationStatus::PENDING ;
        }

        $io->writeln( "  <comment>·</comment> the invitation email of user $label was not sent (the mail server refused it) : the mirror stays '" . InvitationStatus::NONE . "' by design" ) ;

        return InvitationStatus::NONE ;
    }

    /**
     * Direct-insert a synthetic active session row for the cascade test.
     *
     * The real PKCE login round-trip is too heavy for an integration test —
     * we just need an active session bound to the ephemeral user so we can
     * later assert that DELETE /users/{id} flips it to revoked + anonymised.
     *
     * Uses the Sessions Documents model from the container so the insert
     * goes through the same validation / signal pipeline as a regular write
     * (and so we never have to hand-roll AQL with object binds).
     *
     * @return string|null The new session `_key`, or null if the insert failed.
     */
    private function insertFakeSession( SymfonyStyle $io , string $userKey , string $userIdentifier ) :?string
    {
        try
        {
            $sessionsModel = $this->container->get( $this->sessionsModel ) ;

            $now   = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
            $until = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + 3600 ) ;

            $doc =
            [
                Schema::NAME        => '__test_session' ,
                Session::USER_ID    => $userKey ,
                Schema::IDENTIFIER  => $userIdentifier ,
                Session::CLIENT_ID  => 'test-client' ,
                Session::IP         => '203.0.113.42' ,
                Session::USER_AGENT => 'AuthTestUsersCommand/1.0' ,
                Session::TOKEN_HASH => 'fake-token-hash-' . bin2hex( random_bytes( 8 ) ) ,
                Schema::ACTIVE      => true ,
                Session::METADATA   => (object) [] ,
                Schema::CREATED     => $now ,
                Schema::MODIFIED    => $now ,
                Session::EXPIRES_AT => $until ,
            ] ;

            $inserted = $sessionsModel->insert([ Arango::DOC => $doc ]) ;

            if( is_object( $inserted ) )
            {
                return $inserted->_key ?? null ;
            }

            return null ;
        }
        catch( Throwable $e )
        {
            $io->writeln( "  <comment>  insert error:</comment> " . $e->getMessage() ) ;
            return null ;
        }
    }

    /**
     * Fetch a single session by its `_key`, normalised as an associative array.
     *
     * @return array<string, mixed>|null
     */
    private function fetchSessionByKey( string $sessionKey ) :?array
    {
        try
        {
            $query = 'FOR s IN @@collection FILTER s._key == @key LIMIT 1 RETURN s' ;
            $rows  = $this->getDocuments( $query , [ '@collection' => $this->sessionsCollection , 'key' => $sessionKey ] , [] , true ) ;
            $row   = $rows[ 0 ] ?? null ;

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
     * Fetch every session bound to the given user, normalised as an
     * associative array. Returns the first row (one session per test run).
     *
     * @return array<string, mixed>|null
     */
    private function fetchSession( string $userKey ) :?array
    {
        try
        {
            $query = 'FOR s IN @@collection FILTER s.userId == @userKey LIMIT 1 RETURN s' ;
            $rows  = $this->getDocuments( $query , [ '@collection' => $this->sessionsCollection , 'userKey' => $userKey ] , [] , true ) ;
            $row   = $rows[ 0 ] ?? null ;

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

}
