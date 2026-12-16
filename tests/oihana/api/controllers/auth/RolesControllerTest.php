<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\RolesController;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;

use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\files\enums\FileMimeType;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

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
}
