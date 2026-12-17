<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\RolesController;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;

use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\auth\enums\RoleLevel;
use oihana\controllers\enums\Skin;
use oihana\exceptions\http\Error409;
use oihana\files\enums\FileMimeType;
use oihana\models\enums\ModelParam;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\Role;
use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\Oihana;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use ReflectionClass;
use RuntimeException;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

/**
 * Tests for the RolesController protection and level enforcement logic.
 *
 * Verifies that system/protected roles cannot be deleted or renamed,
 * and that role level hierarchy is enforced on all operations.
 */
#[CoversClass( RolesController::class )]
#[AllowMockObjectsWithoutExpectations]
class RolesControllerTest extends TestCase
{
    /**
     * Creates a RolesController with mocked model and usersModel.
     *
     * @param stdClass|null $role         The role returned by model->get().
     * @param bool          $exists       The value returned by model->exist().
     * @param stdClass|null $result       The value returned by model->delete() or model->update().
     * @param int           $currentLevel The max level of the simulated current user.
     */
    private function createController
    (
        ?stdClass $role         = null ,
        bool      $exists       = false ,
        ?stdClass $result       = null ,
        int       $currentLevel = 1000
    )
    :RolesController
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' , 'delete' , 'update' , 'insert' ])
            ->getMock() ;

        $model->method( 'get' )->willReturn( $role ) ;
        $model->method( 'exist' )->willReturn( $exists ) ;
        $model->method( 'delete' )->willReturn( $result ) ;
        $model->method( 'update' )->willReturn( $result ) ;
        $model->method( 'insert' )->willReturn( $result ) ;

        // Mock usersModel to return a user with the given max level
        $usersModel = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $currentUser = new stdClass() ;
        $currentUser->roles = [ (object) [ 'level' => $currentLevel ] ] ;

        $usersModel->method( 'get' )->willReturn( $currentUser ) ;

        $ref        = new ReflectionClass( RolesController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'model' )->setValue( $controller , $model ) ;
        $ref->getProperty( 'usersModel' )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'validator' )->setValue( $controller , new Validator() ) ;

        return $controller ;
    }

    /**
     * Creates a RolesController with separate mocks for the two distinct
     * `model->get()` call shapes used by the controller:
     *
     * - `get([VALUE => $id])`                   → returns the targeted role
     * - `get([KEY => 'name', VALUE => $name])`  → returns the role currently holding that name
     *
     * Used by the uniqueness-check tests where both lookups happen on the
     * same call chain and need to return different documents.
     */
    private function createControllerWithNameLookup
    (
        ?stdClass $targetRole       ,
        ?stdClass $existingNameRole ,
        int       $currentLevel = 1000
    )
    :RolesController
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' , 'delete' , 'update' , 'insert' ])
            ->getMock() ;

        $model->method( 'get' )->willReturnCallback
        (
            function( array $init = [] ) use ( $targetRole , $existingNameRole )
            {
                $key = $init[ Arango::KEY ] ?? null ;

                // Uniqueness lookup keys on `name` — return the role
                // currently holding that name (or null if none).
                if( $key === 'name' )
                {
                    return $existingNameRole ;
                }

                // Default lookup keys on `_key` (the route id) — return
                // the targeted role.
                return $targetRole ;
            }
        ) ;

        // Mock usersModel to return a user with the given max level
        $usersModel = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $currentUser = new stdClass() ;
        $currentUser->roles = [ (object) [ 'level' => $currentLevel ] ] ;

        $usersModel->method( 'get' )->willReturn( $currentUser ) ;

        $ref        = new ReflectionClass( RolesController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'model' )->setValue( $controller , $model ) ;
        $ref->getProperty( 'usersModel' )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'validator' )->setValue( $controller , new Validator() ) ;

        return $controller ;
    }

    /**
     * Creates a test role object.
     */
    private function createRole
    (
        string $key       = '1' ,
        string $name      = 'test' ,
        int    $level     = 0 ,
        bool   $protected = false ,
        bool   $system    = false
    )
    :stdClass
    {
        $role = new stdClass() ;
        $role->_key      = $key ;
        $role->name      = $name ;
        $role->level     = $level ;
        $role->protected = $protected ;
        $role->system    = $system ;

        return $role ;
    }

    /**
     * Creates a request with the userId attribute set (simulating JWT authentication).
     */
    private function createAuthRequest( string $method , string $uri , ?array $body = null ) :ServerRequestInterface
    {
        $request = ( new ServerRequestFactory() )->createServerRequest( $method , $uri ) ;
        $request = $request->withAttribute( RequestAttribute::USER_ID , 'test-user-id' ) ;

        if( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        return $request ;
    }

    // =========================================================================
    // DELETE : Protection
    // =========================================================================

    public function testDeleteProtectedRoleReturnsForbidden() :void
    {
        $role       = $this->createRole( '1' , 'superadmin' , level: 1000 , protected: true , system: true ) ;
        $controller = $this->createController( role: $role ) ;

        $request = $this->createAuthRequest( 'DELETE' , '/roles/1' ) ;

        $this->assertEquals( 403 , $controller->delete( $request , new Response() , [ Arango::ID => '1' ] )->getStatusCode() ) ;
    }

    public function testDeleteSystemRoleReturnsForbidden() :void
    {
        $role       = $this->createRole( '2' , 'admin' , level: 100 , system: true ) ;
        $controller = $this->createController( role: $role ) ;

        $request = $this->createAuthRequest( 'DELETE' , '/roles/2' ) ;

        $this->assertEquals( 403 , $controller->delete( $request , new Response() , [ Arango::ID => '2' ] )->getStatusCode() ) ;
    }

    // =========================================================================
    // DELETE : Level enforcement
    // =========================================================================

    public function testDeleteHigherLevelRoleReturnsForbidden() :void
    {
        $role       = $this->createRole( '5' , 'director' , level: 500 ) ;
        $controller = $this->createController( role: $role , currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'DELETE' , '/roles/5' ) ;

        $this->assertEquals( 403 , $controller->delete( $request , new Response() , [ Arango::ID => '5' ] )->getStatusCode() ) ;
    }

    public function testDeleteEqualLevelRoleReturnsForbidden() :void
    {
        // Strict hierarchy on DELETE — a user cannot remove a peer-level
        // role because suppression is strictly more destructive than the
        // modification (which intentionally remains laxer with `>`). See
        // RolesController::checkProtection for the `>=` guard.
        $role       = $this->createRole( '3' , 'editor' , level: 50 ) ;
        $controller = $this->createController( role: $role , currentLevel: 50 ) ;

        $request = $this->createAuthRequest( 'DELETE' , '/roles/3' ) ;

        $this->assertEquals( 403 , $controller->delete( $request , new Response() , [ Arango::ID => '3' ] )->getStatusCode() ) ;
    }

    public function testDeleteLowerLevelRoleDelegatesToParent() :void
    {
        $role       = $this->createRole( '3' , 'viewer' , level: 10 ) ;
        $deleted    = (object) [ '_key' => '3' ] ;
        $controller = $this->createController( role: $role , exists: true , result: $deleted , currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'DELETE' , '/roles/3' ) ;

        $this->assertEquals( 200 , $controller->delete( $request , new Response() , [ Arango::ID => '3' ] )->getStatusCode() ) ;
    }

    // =========================================================================
    // POST : Level enforcement
    // =========================================================================

    public function testPostHigherLevelRoleReturnsForbidden() :void
    {
        $controller = $this->createController( currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'POST' , '/roles' , [ 'name' => 'director' , 'level' => 500 ] ) ;

        $this->assertEquals( 403 , $controller->post( $request , new Response() )->getStatusCode() ) ;
    }

    public function testPostEqualLevelRoleDoesNotReturnForbidden() :void
    {
        $created    = (object) [ '_key' => '10' ] ;
        $controller = $this->createController( exists: false , result: $created , currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'POST' , '/roles' , [ 'name' => 'peer' , 'level' => 100 ] ) ;

        $this->assertNotEquals( 403 , $controller->post( $request , new Response() )->getStatusCode() ) ;
    }

    public function testPostLowerLevelRoleDoesNotReturnForbidden() :void
    {
        $created    = (object) [ '_key' => '11' ] ;
        $controller = $this->createController( exists: false , result: $created , currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'POST' , '/roles' , [ 'name' => 'viewer' , 'level' => 10 ] ) ;

        $this->assertNotEquals( 403 , $controller->post( $request , new Response() )->getStatusCode() ) ;
    }

    // =========================================================================
    // POST : Reserved top tier
    // =========================================================================

    public function testPostReservedTopLevelByNonTopUserReturnsForbidden() :void
    {
        // The controller's maxLevel defaults to RoleLevel::MAX_DEFAULT (1000)
        // because newInstanceWithoutConstructor skips the init array. A caller
        // below the top tier must be refused even though the generic
        // hierarchical check would also block this — the reserved-top check
        // must run first (regression: it used to be unreachable when placed
        // after the generic guard).
        $controller = $this->createController( currentLevel: 999 ) ;

        $request = $this->createAuthRequest( 'POST' , '/roles' , [ 'name' => 'fake-superadmin' , 'level' => 1000 ] ) ;

        $this->assertEquals( 403 , $controller->post( $request , new Response() )->getStatusCode() ) ;
    }

    public function testPostReservedTopLevelByTopUserDoesNotReturnForbidden() :void
    {
        // A caller already at the top tier may legitimately create another
        // role at the same top tier — the reservation only blocks promotion
        // from below.
        $created    = (object) [ '_key' => '99' ] ;
        $controller = $this->createController( exists: false , result: $created , currentLevel: 1000 ) ;

        $request = $this->createAuthRequest( 'POST' , '/roles' , [ 'name' => 'sibling-superadmin' , 'level' => 1000 ] ) ;

        $this->assertNotEquals( 403 , $controller->post( $request , new Response() )->getStatusCode() ) ;
    }

    // =========================================================================
    // PATCH : Level enforcement
    // =========================================================================

    public function testPatchHigherLevelRoleReturnsForbidden() :void
    {
        $role       = $this->createRole( '5' , 'director' , level: 500 ) ;
        $controller = $this->createController( role: $role , currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'PATCH' , '/roles/5' , [ 'color' => '#FF0000' ] ) ;

        $this->assertEquals( 403 , $controller->patch( $request , new Response() , [ Arango::ID => '5' ] )->getStatusCode() ) ;
    }

    public function testPatchSetHigherLevelReturnsForbidden() :void
    {
        $role       = $this->createRole( '3' , 'editor' , level: 50 ) ;
        $controller = $this->createController( role: $role , currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'PATCH' , '/roles/3' , [ 'level' => 500 ] ) ;

        $this->assertEquals( 403 , $controller->patch( $request , new Response() , [ Arango::ID => '3' ] )->getStatusCode() ) ;
    }

    public function testPatchSetEqualLevelDoesNotReturnForbidden() :void
    {
        $role       = $this->createRole( '3' , 'editor' , level: 50 ) ;
        $updated    = (object) [ '_key' => '3' ] ;
        $controller = $this->createController( role: $role , exists: true , result: $updated , currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'PATCH' , '/roles/3' , [ 'level' => 100 ] ) ;

        $this->assertNotEquals( 403 , $controller->patch( $request , new Response() , [ Arango::ID => '3' ] )->getStatusCode() ) ;
    }

    public function testPatchPromoteToReservedTopLevelByNonTopUserReturnsForbidden() :void
    {
        // Same regression as the POST counterpart : the reserved-top guard
        // must fire before the generic level > maxLevel check, otherwise
        // the test would return either 403 for the wrong reason (above max)
        // or pass through unguarded when the caller is exactly at maxLevel.
        $role       = $this->createRole( '3' , 'editor' , level: 50 ) ;
        $controller = $this->createController( role: $role , currentLevel: 999 ) ;

        $request = $this->createAuthRequest( 'PATCH' , '/roles/3' , [ 'level' => 1000 ] ) ;

        $this->assertEquals( 403 , $controller->patch( $request , new Response() , [ Arango::ID => '3' ] )->getStatusCode() ) ;
    }

    // =========================================================================
    // PATCH : System role protection (unchanged)
    // =========================================================================

    // =========================================================================
    // POST + PATCH : Name uniqueness
    // =========================================================================

    public function testPostDuplicateNameReturnsConflict() :void
    {
        // POST a name that already maps to another role in Arango. The
        // controller's assertUniqueName runs model->get([KEY => name, VALUE
        // => candidate]) and sees an existing role with a _key different
        // from null (POST has no exclusion key) → 409.
        $existing   = $this->createRole( '50' , 'editor' , level: 30 ) ;
        $controller = $this->createControllerWithNameLookup( null , $existing , currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'POST' , '/roles' , [ 'name' => 'Editor' , 'level' => 20 ] ) ;

        $this->assertEquals( 409 , $controller->post( $request , new Response() )->getStatusCode() ) ;
    }

    public function testPatchToDuplicateNameReturnsConflict() :void
    {
        // PATCH role _key=3 with a name already held by role _key=50.
        // The exclude key is the PATCHed role's own _key — so a different
        // role holding the candidate name produces the conflict.
        $target     = $this->createRole( '3'  , 'viewer' , level: 50 ) ;
        $other      = $this->createRole( '50' , 'editor' , level: 30 ) ;
        $controller = $this->createControllerWithNameLookup( $target , $other , currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'PATCH' , '/roles/3' , [ 'name' => 'editor' ] ) ;

        $this->assertEquals( 409 , $controller->patch( $request , new Response() , [ Arango::ID => '3' ] )->getStatusCode() ) ;
    }

    public function testPatchSelfRenameDoesNotReturnConflict() :void
    {
        // PATCH role _key=3 with its own canonical name. The lookup finds
        // the same _key as the exclude key → no conflict, the request must
        // delegate to parent::patch().
        $target     = $this->createRole( '3' , 'viewer' , level: 50 ) ;
        $controller = $this->createControllerWithNameLookup( $target , $target , currentLevel: 100 ) ;

        $request = $this->createAuthRequest( 'PATCH' , '/roles/3' , [ 'name' => 'viewer' ] ) ;

        $this->assertNotEquals( 409 , $controller->patch( $request , new Response() , [ Arango::ID => '3' ] )->getStatusCode() ) ;
    }

    public function testPatchSystemRoleNameReturnsForbidden() :void
    {
        $role       = $this->createRole( '1' , 'superadmin' , level: 1000 , system: true ) ;
        $controller = $this->createController( role: $role ) ;

        $request = $this->createAuthRequest( 'PATCH' , '/roles/1' , [ 'name' => 'renamed' ] ) ;

        $this->assertEquals( 403 , $controller->patch( $request , new Response() , [ Arango::ID => '1' ] )->getStatusCode() ) ;
    }

    public function testPatchSystemRoleColorDoesNotReturnForbidden() :void
    {
        $role       = $this->createRole( '1' , 'superadmin' , level: 1000 , system: true ) ;
        $updated    = (object) [ '_key' => '1' ] ;
        $controller = $this->createController( role: $role , exists: true , result: $updated ) ;

        $request = $this->createAuthRequest( 'PATCH' , '/roles/1' , [ 'color' => '#FF0000' ] ) ;

        $this->assertNotEquals( 403 , $controller->patch( $request , new Response() , [ Arango::ID => '1' ] )->getStatusCode() ) ;
    }

    // =========================================================================
    // POST : JSON only
    // =========================================================================

    /**
     * The identifier pin and the default permissions read the new `_key` back
     * from the JSON response : a request asking for CBOR is refused before
     * anything is written, and the refusal is written in JSON.
     */
    public function testPostAskingForCborAnswers406AndWritesNothing() :void
    {
        $controller = $this->createController() ;

        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' , 'insert' ])
            ->getMock() ;

        $model->expects( $this->never() )->method( 'insert' ) ;

        new ReflectionClass( RolesController::class )->getProperty( 'model' )->setValue( $controller , $model ) ;

        $request = $this->createAuthRequest( 'POST' , '/roles' , [ 'name' => 'fictional-role' , 'level' => 10 ] )
            ->withHeader( HttpHeader::ACCEPT , FileMimeType::CBOR ) ;

        $response = $controller->post( $request , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertSame( HttpStatusCode::NOT_ACCEPTABLE , $response->getStatusCode() ) ;
        $this->assertIsArray( $body ) ;
        $this->assertSame( 'This route answers in JSON only' , $body[ 'details' ] ?? null ) ;
    }

    // =========================================================================
    // Constructor
    // =========================================================================

    /**
     * Every dependency is read from the container by the id its init key names,
     * and the default role and the top level come from the init.
     */
    public function testTheConstructorWiresTheDependenciesFromTheInit() :void
    {
        $model              = $this->rolesModel() ;
        $usersModel         = $this->usersModelOfLevel( 100 ) ;
        $roleHasPermissions = $this->roleHasPermissions() ;

        $controller = new RolesController
        (
            ControllerContainer::create
            ([
                'roles'       => $model ,
                'users'       => $usersModel ,
                'permissions' => $roleHasPermissions ,
            ]) ,
            [
                ModelParam::MODEL                    => 'roles' ,
                RolesController::USERS_MODEL          => 'users' ,
                RolesController::ROLE_HAS_PERMISSIONS => 'permissions' ,
                RolesController::DEFAULT_ROLE         => 'member' ,
                RolesController::MAX_LEVEL            => '500' ,
            ]
        ) ;

        $properties = new ReflectionClass( $controller ) ;

        $this->assertSame( $model              , $controller->model ) ;
        $this->assertSame( $usersModel         , $properties->getProperty( 'usersModel'         )->getValue( $controller ) ) ;
        $this->assertSame( $roleHasPermissions , $properties->getProperty( 'roleHasPermissions' )->getValue( $controller ) ) ;
        $this->assertSame( 'member'            , $properties->getProperty( 'defaultRole'        )->getValue( $controller ) ) ;
        $this->assertSame( 500                 , $properties->getProperty( 'maxLevel'           )->getValue( $controller ) ) ;
    }

    public function testTheConstructorFallsBackOnTheGuestRoleAndTheDefaultTopLevel() :void
    {
        $controller = new RolesController( ControllerContainer::create() , [ ModelParam::MODEL => $this->rolesModel() ] ) ;
        $properties = new ReflectionClass( $controller ) ;

        $this->assertSame( 'guest'                 , $properties->getProperty( 'defaultRole' )->getValue( $controller ) ) ;
        $this->assertSame( RoleLevel::MAX_DEFAULT  , $properties->getProperty( 'maxLevel'    )->getValue( $controller ) ) ;
        $this->assertNull( $properties->getProperty( 'roleHasPermissions' )->getValue( $controller ) ) ;
    }

    // =========================================================================
    // DELETE : the other paths
    // =========================================================================

    /**
     * Without route id, no role is checked : the generic deletion answers that
     * nothing was named.
     */
    public function testDeleteWithoutIdIsLeftToTheGenericDeletion() :void
    {
        $response = $this->constructController( $this->rolesModel() )->delete( $this->createAuthRequest( 'DELETE' , '/roles' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'No document ID provided.' ) ;
    }

    /**
     * An unknown role among several is skipped, and the protected one after it is
     * still refused.
     */
    public function testDeleteSkipsAnUnknownRoleAndChecksTheNextOne() :void
    {
        $model = $this->rolesModel( fn( array $init ) :?stdClass => ( $init[ Arango::VALUE ] ?? null ) === '2' ? $this->createRole( '2' , 'owner' , level: 10 , protected: true ) : null ) ;

        $model->expects( $this->never() )->method( 'delete' ) ;

        $response = $this->constructController( $model )->delete( $this->createAuthRequest( 'DELETE' , '/roles' ) , new Response() , [ Arango::ID => [ '1' , '2' ] ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot delete the protected role "owner"' ) ;
    }

    /**
     * 🚨 The ids of the query string are checked like the id of the route : a protected
     * role named by `?id=` is refused, and nothing is deleted.
     */
    public function testDeleteChecksTheIdsOfTheQueryString() :void
    {
        $model = $this->rolesModel( fn( array $init ) :?stdClass => ( $init[ Arango::VALUE ] ?? null ) === '1' ? $this->createRole( '1' , 'superadmin' , level: 1000 , protected: true , system: true ) : null ) ;

        $model->expects( $this->never() )->method( 'delete' ) ;

        $request  = $this->createAuthRequest( 'DELETE' , '/roles' )->withQueryParams( [ Arango::ID => '3,1' ] ) ;
        $response = $this->constructController( $model )->delete( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot delete the protected role "superadmin"' ) ;
    }

    /**
     * 🚨 A caller whose level cannot be read deletes nothing.
     */
    public function testDeleteAnswers500WhenTheLevelOfTheCallerCannotBeRead() :void
    {
        $model = $this->rolesModel() ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $response = $this->constructController( $model , $this->failingUsersModel() )->delete( $this->createAuthRequest( 'DELETE' , '/roles/3' ) , new Response() , [ Arango::ID => '3' ] ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the base is down' ) ;
    }

    // =========================================================================
    // PATCH : the protected role and the CLI-only flags
    // =========================================================================

    public function testPatchTheLevelOfAProtectedRoleReturnsForbidden() :void
    {
        $model = $this->rolesModel( fn() :stdClass => $this->createRole( '2' , 'owner' , level: 10 , protected: true ) ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $request  = $this->createAuthRequest( 'PATCH' , '/roles/2' , [ Oihana::LEVEL => 20 ] ) ;
        $response = $this->constructController( $model )->patch( $request , new Response() , [ Arango::ID => '2' ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot change the level of the protected role "owner"' ) ;
    }

    public function testPatchTheDefaultFlagOfAProtectedRoleReturnsForbidden() :void
    {
        $model = $this->rolesModel( fn() :stdClass => $this->createRole( '2' , 'owner' , level: 10 , protected: true ) ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $request  = $this->createAuthRequest( 'PATCH' , '/roles/2' , [ Oihana::DEFAULT => true ] ) ;
        $response = $this->constructController( $model )->patch( $request , new Response() , [ Arango::ID => '2' ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot change the default flag of the protected role "owner"' ) ;
    }

    /**
     * 🚨 The three CLI-only flags are dropped from the body before the write : a
     * sneaky `system: true` never escalates a regular role.
     */
    public function testPatchDropsTheCliOnlyFlagsBeforeTheWrite() :void
    {
        $written = null ;

        $model = $this->rolesModel( fn() :stdClass => $this->createRole( '3' , 'editor' , level: 50 ) ) ;
        $model->method( 'exist' )->willReturn( true ) ;

        $model->expects( $this->once() )->method( 'update' )->willReturnCallback
        (
            function( array $init ) use ( &$written ) :stdClass
            {
                $written = (array) ( $init[ Arango::DOC ] ?? [] ) ;
                return $this->createRole( '3' , 'editor' , level: 50 ) ;
            }
        ) ;

        $body =
        [
            'color'           => '#FF0000' ,
            Oihana::SYSTEM    => true ,
            Oihana::PROTECTED => true ,
            Oihana::DEFAULT   => true ,
        ] ;

        $response = $this->constructController( $model )->patch( $this->createAuthRequest( 'PATCH' , '/roles/3' , $body ) , new Response() , [ Arango::ID => '3' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertIsArray( $written ) ;
        $this->assertArrayNotHasKey( Oihana::SYSTEM    , $written ) ;
        $this->assertArrayNotHasKey( Oihana::PROTECTED , $written ) ;
        $this->assertArrayNotHasKey( Oihana::DEFAULT   , $written ) ;
    }

    public function testPatchAnswers500WhenTheRoleCannotBeRead() :void
    {
        $model = $this->rolesModel( fn() => throw new RuntimeException( 'the base is down' ) ) ;

        $response = $this->constructController( $model )->patch( $this->createAuthRequest( 'PATCH' , '/roles/3' , [ 'color' => '#FF0000' ] ) , new Response() , [ Arango::ID => '3' ] ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the base is down' ) ;
    }

    // =========================================================================
    // POST : the identifier and the default permissions
    // =========================================================================

    /**
     * The new role gets its prefixed identifier, and every permission of the
     * default role that carries a `_key` is copied to it — one already linked is
     * not an error.
     */
    public function testPostPinsTheIdentifierAndCopiesTheDefaultPermissions() :void
    {
        $model = $this->creationModel
        ([
            (object) [ Schema::_KEY => 'p1' ] ,
            (object) [ Schema::NAME => 'without-key' ] ,
            (object) [ Schema::_KEY => 'p2' ] ,
        ]) ;

        $model->expects( $this->once() )
              ->method( 'update' )
              ->with([ Arango::KEY => Schema::_KEY , Arango::VALUE => '10' , Arango::DOC => [ Schema::IDENTIFIER => RolesController::IDENTIFIER_PREFIX . '10' ] ]) ;

        $linked = [] ;

        $roleHasPermissions = $this->roleHasPermissions() ;

        $roleHasPermissions->expects( $this->exactly( 2 ) )->method( 'insertEdge' )->willReturnCallback
        (
            function( string $from , string $to ) use ( &$linked ) :?object
            {
                $linked[] = [ $from , $to ] ;

                if( $to === 'p2' )
                {
                    throw new Error409() ;
                }

                return (object) [] ;
            }
        ) ;

        $logger   = new RecordingLogger() ;
        $response = $this->constructController( $model , roleHasPermissions : $roleHasPermissions , logger : $logger )->post( $this->creationRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [ [ '10' , 'p1' ] , [ '10' , 'p2' ] ] , $linked ) ;
        $this->assertSame( LogLevel::INFO , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( 'Copied 1 permissions (1 already there) from "guest" to new role "10"' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    /**
     * A pin that fails is logged, and the default permissions are still copied.
     */
    public function testPostLogsAPinThatFailsAndStillCopiesThePermissions() :void
    {
        $model = $this->creationModel([ (object) [ Schema::_KEY => 'p1' ] ]) ;
        $model->method( 'update' )->willThrowException( new RuntimeException( 'the base is down' ) ) ;

        $roleHasPermissions = $this->roleHasPermissions() ;
        $roleHasPermissions->expects( $this->once() )->method( 'insertEdge' )->with( '10' , 'p1' ) ;

        $logger   = new RecordingLogger() ;
        $response = $this->constructController( $model , roleHasPermissions : $roleHasPermissions , logger : $logger )->post( $this->creationRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( 'Failed to pin identifier on role "10": the base is down' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    /**
     * A default role without permissions copies nothing, and says so.
     */
    public function testPostWithADefaultRoleWithoutPermissionsCopiesNothing() :void
    {
        $roleHasPermissions = $this->roleHasPermissions() ;
        $roleHasPermissions->expects( $this->never() )->method( 'insertEdge' ) ;

        $logger   = new RecordingLogger() ;
        $response = $this->constructController( $this->creationModel( [] ) , roleHasPermissions : $roleHasPermissions , logger : $logger )->post( $this->creationRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( 'No permissions to copy from default role "guest"' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    /**
     * Without the edges model, the default role is not even read.
     */
    public function testPostWithoutEdgesModelCopiesNothing() :void
    {
        $reads = [] ;

        $model = $this->creationModel( [] , $reads ) ;

        $response = $this->constructController( $model )->post( $this->creationRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertNotContains( 'guest' , $reads ) ;
    }

    /**
     * 🚨 A caller whose level cannot be read creates nothing.
     */
    public function testPostAnswers500WhenTheLevelOfTheCallerCannotBeRead() :void
    {
        $model = $this->rolesModel() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $response = $this->constructController( $model , $this->failingUsersModel() )->post( $this->creationRequest() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the base is down' ) ;
    }

    /**
     * A uniqueness check that cannot read is logged and lets the creation go on :
     * the unique index on `name` is left to refuse a duplicate.
     */
    public function testPostGoesOnWhenTheUniquenessCheckCannotRead() :void
    {
        $model = $this->rolesModel
        (
            fn( array $init ) :?object => match( true )
            {
                ( $init[ Arango::KEY ] ?? null ) === Schema::NAME => throw new RuntimeException( 'the base is down' ) ,
                default                                           => $this->createRole( '10' , 'viewer' , level: 10 ) ,
            } ,
            inserted : $this->createRole( '10' , 'viewer' , level: 10 )
        ) ;

        $logger   = new RecordingLogger() ;
        $response = $this->constructController( $model , logger : $logger )->post( $this->creationRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( 'Uniqueness check failed for role name "viewer": the base is down' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    // =========================================================================
    // Helpers of the paths above
    // =========================================================================

    /**
     * Asserts a failure response with its status and details.
     */
    private function assertFailure( ?ResponseInterface $response , int $code , string $details ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( $code , $response->getStatusCode() ) ;
        $this->assertSame( $details , json_decode( (string) $response->getBody() , true )[ Output::DETAILS ] ?? null ) ;
    }

    /**
     * Builds the controller through its constructor, the dependencies given as instances.
     *
     * @param Documents          $model              The roles model.
     * @param Documents|null     $usersModel         The users model ; a caller of the top level by default.
     * @param Edges|null         $roleHasPermissions The role → permissions edges.
     * @param LoggerInterface|null $logger           The logger.
     */
    private function constructController
    (
        Documents        $model                      ,
        ?Documents       $usersModel         = null  ,
        ?Edges           $roleHasPermissions = null  ,
        ?LoggerInterface $logger             = null
    )
    :RolesController
    {
        return new RolesController
        (
            ControllerContainer::create( $logger ? [ LoggerInterface::class => $logger ] : [] ) ,
            [
                ModelParam::MODEL                     => $model ,
                RolesController::USERS_MODEL          => $usersModel ?? $this->usersModelOfLevel( RoleLevel::MAX_DEFAULT ) ,
                RolesController::ROLE_HAS_PERMISSIONS => $roleHasPermissions ,
            ]
        ) ;
    }

    /**
     * A roles model for a creation : the name `viewer` is free, the new role `10`
     * reads back, and the default role `guest` holds the given permissions.
     *
     * @param array<int, object> $permissions The permissions of the default role.
     * @param array<int, mixed>  $reads       Filled with the value of every read.
     */
    private function creationModel( array $permissions , ?array &$reads = null ) :Documents
    {
        $reads = [] ;

        return $this->rolesModel
        (
            function( array $init ) use ( $permissions , &$reads ) :?object
            {
                $value   = $init[ Arango::VALUE ] ?? null ;
                $reads[] = $value ;

                return match( true )
                {
                    $value === 'guest' && ( $init[ Arango::SKIN ] ?? null ) === Skin::FULL => (object) [ Schema::NAME => 'guest' , Role::PERMISSIONS => $permissions ] ,
                    $value === '10'                                                         => $this->createRole( '10' , 'viewer' , level: 10 ) ,
                    default                                                                 => null ,
                } ;
            } ,
            inserted : $this->createRole( '10' , 'viewer' , level: 10 )
        ) ;
    }

    /**
     * The creation request of the role `viewer`, its name sent untrimmed.
     */
    private function creationRequest() :ServerRequestInterface
    {
        return $this->createAuthRequest( 'POST' , '/roles' , [ Schema::NAME => ' Viewer ' , Oihana::LEVEL => 10 ] ) ;
    }

    /**
     * A users model whose reads fail.
     */
    private function failingUsersModel() :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;
        $model->method( 'get' )->willThrowException( new RuntimeException( 'the base is down' ) ) ;

        return $model ;
    }

    /**
     * A role → permissions edges double.
     */
    private function roleHasPermissions() :Edges
    {
        return $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'insertEdge' ])->getMock() ;
    }

    /**
     * A roles model double, its reads answered by the given callback when any.
     *
     * @param callable|null $get      What a read answers.
     * @param object|null   $inserted What an insertion answers.
     */
    private function rolesModel( ?callable $get = null , ?object $inserted = null ) :Documents
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'exist' , 'delete' , 'update' , 'insert' ])->getMock() ;

        if( $get !== null )
        {
            $model->method( 'get' )->willReturnCallback( $get ) ;
        }

        if( $inserted !== null )
        {
            $model->method( 'insert' )->willReturn( $inserted ) ;
        }

        return $model ;
    }

    /**
     * A users model answering a caller of the given level.
     */
    private function usersModelOfLevel( int $level ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;
        $model->method( 'get' )->willReturn( (object) [ User::ROLES => [ (object) [ Role::LEVEL => $level ] ] ] ) ;

        return $model ;
    }
}
