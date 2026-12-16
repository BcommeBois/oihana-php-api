<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthSessionsRevokeAllCommand;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

use stdClass;

use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Tests for {@see AuthSessionsRevokeAllCommand}, focused on the helpers
 * that drive the panic revocation : superadmin extraction, sid-based
 * propagation listing, and Zitadel propagation aggregation.
 *
 * The dry-run / apply branching, the REVOKE-ALL prompt and the AQL bulk
 * UPDATE statements are exercised by manual smoke-tests against a real
 * Arango — they cannot be unit-tested without standing up a full
 * database fixture, and the AQL surface is intentionally tiny and
 * string-isolated for review.
 *
 * `getMockBuilder( ... )->disableOriginalConstructor()->onlyMethods([
 * ... ])` is the right pattern for `Documents` and `Edges` here :
 * `createMock()` fails on these classes in PHPUnit 12 because some of
 * their trait-derived methods carry signatures that the generator
 * cannot replicate verbatim (typed defaults that PHP rejects in the
 * generated mock). `onlyMethods` skips that path entirely.
 */
#[CoversClass( AuthSessionsRevokeAllCommand::class )]
#[AllowMockObjectsWithoutExpectations]
class AuthSessionsRevokeAllCommandTest extends TestCase
{
    /**
     * @throws ReflectionException
     */
    private function commandWithoutKernel() :AuthSessionsRevokeAllCommand
    {
        return new ReflectionClass( AuthSessionsRevokeAllCommand::class )
            ->newInstanceWithoutConstructor() ;
    }

    private function setProtected( AuthSessionsRevokeAllCommand $command , string $property , mixed $value ) :void
    {
        $reflection = new ReflectionClass( $command ) ;
        $prop       = $reflection->getProperty( $property ) ;
        $prop->setValue( $command , $value ) ;
    }

    /**
     * @throws ReflectionException
     */
    private function invokePrivate( AuthSessionsRevokeAllCommand $command , string $method , array $args = [] ) :mixed
    {
        return new ReflectionMethod( $command , $method )->invokeArgs( $command , $args ) ;
    }

    private function makeDocumentsMock( array $methods )
    {
        return $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( $methods )
            ->getMock() ;
    }

    private function makeEdgesMock( array $methods )
    {
        return $this->getMockBuilder( Edges::class )
            ->disableOriginalConstructor()
            ->onlyMethods( $methods )
            ->getMock() ;
    }

    private function makeZitadelMock( array $methods )
    {
        return $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods( $methods )
            ->getMock() ;
    }

    private function edge( string $from , string $to ) :stdClass
    {
        $e        = new stdClass() ;
        $e->_from = $from ;
        $e->_to   = $to ;

        return $e ;
    }

    private function session( string $key , ?string $sid , bool $active = true ) :stdClass
    {
        $s         = new stdClass() ;
        $s->_key   = $key ;
        $s->id     = $sid ;
        $s->active = $active ;

        return $s ;
    }

    // =========================================================================
    // fetchSuperadminUserKeys
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testFetchSuperadminUserKeysExtractsKeysFromEdges() :void
    {
        $command = $this->commandWithoutKernel() ;

        $role       = new stdClass() ;
        $role->_key = 'sa-key' ;

        $rolesModel = $this->makeDocumentsMock( [ 'get' ] ) ;
        $rolesModel->method( 'get' )->willReturn( $role ) ;
        $rolesModel->collection = 'roles' ;

        $userHasRoles = $this->makeEdgesMock( [ 'list' ] ) ;
        $userHasRoles->method( 'list' )->willReturn(
        [
            $this->edge( 'users/alice' , 'roles/sa-key' ) ,
            $this->edge( 'users/bob'   , 'roles/sa-key' ) ,
        ]) ;

        $this->setProtected( $command , 'rolesModel'   , $rolesModel ) ;
        $this->setProtected( $command , 'userHasRoles' , $userHasRoles ) ;
        $command->superadminRoleName = 'superadmin' ;

        $keys = $this->invokePrivate( $command , 'fetchSuperadminUserKeys' ) ;

        $this->assertSame( [ 'alice' , 'bob' ] , $keys ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testFetchSuperadminUserKeysReturnsEmptyWhenRoleMissing() :void
    {
        $command = $this->commandWithoutKernel() ;

        $rolesModel = $this->makeDocumentsMock( [ 'get' ] ) ;
        $rolesModel->method( 'get' )->willReturn( null ) ;

        $userHasRoles = $this->makeEdgesMock( [ 'list' ] ) ;

        $this->setProtected( $command , 'rolesModel'   , $rolesModel ) ;
        $this->setProtected( $command , 'userHasRoles' , $userHasRoles ) ;
        $command->superadminRoleName = 'superadmin' ;

        $keys = $this->invokePrivate( $command , 'fetchSuperadminUserKeys' ) ;

        $this->assertSame( [] , $keys ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testFetchSuperadminUserKeysDedupesAndIgnoresMalformedEdges() :void
    {
        $command = $this->commandWithoutKernel() ;

        $role       = new stdClass() ;
        $role->_key = 'sa-key' ;

        $malformed        = new stdClass() ;
        $malformed->_from = '' ;
        $malformed->_to   = 'roles/sa-key' ;

        $rolesModel = $this->makeDocumentsMock( [ 'get' ] ) ;
        $rolesModel->method( 'get' )->willReturn( $role ) ;
        $rolesModel->collection = 'roles' ;

        $userHasRoles = $this->makeEdgesMock( [ 'list' ] ) ;
        $userHasRoles->method( 'list' )->willReturn(
        [
            $this->edge( 'users/alice' , 'roles/sa-key' ) ,
            $this->edge( 'users/alice' , 'roles/sa-key' ) , // duplicate
            $malformed ,
        ]) ;

        $this->setProtected( $command , 'rolesModel'   , $rolesModel ) ;
        $this->setProtected( $command , 'userHasRoles' , $userHasRoles ) ;
        $command->superadminRoleName = 'superadmin' ;

        $keys = $this->invokePrivate( $command , 'fetchSuperadminUserKeys' ) ;

        $this->assertSame( [ 'alice' ] , $keys ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testFetchSuperadminUserKeysReturnsEmptyWhenRoleHasNoKey() :void
    {
        $command = $this->commandWithoutKernel() ;

        $role       = new stdClass() ;
        $role->name = 'superadmin' ;
        // _key intentionally missing : the Role schema is preserved
        // but the alter() pipeline returned an object without a key.

        $rolesModel = $this->makeDocumentsMock( [ 'get' ] ) ;
        $rolesModel->method( 'get' )->willReturn( $role ) ;
        $rolesModel->collection = 'roles' ;

        $userHasRoles = $this->makeEdgesMock( [ 'list' ] ) ;

        $this->setProtected( $command , 'rolesModel'   , $rolesModel ) ;
        $this->setProtected( $command , 'userHasRoles' , $userHasRoles ) ;
        $command->superadminRoleName = 'superadmin' ;

        $keys = $this->invokePrivate( $command , 'fetchSuperadminUserKeys' ) ;

        $this->assertSame( [] , $keys ) ;
    }

    // =========================================================================
    // listSessionsWithSid
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testListSessionsWithSidKeepsOnlyRowsWithNonEmptySid() :void
    {
        $command = $this->commandWithoutKernel() ;

        $sessionsModel = $this->makeDocumentsMock( [ 'list' ] ) ;
        $sessionsModel->method( 'list' )->willReturn(
        [
            $this->session( 's1' , 'sid-aaa' ) ,
            $this->session( 's2' , null      ) , // no sid
            $this->session( 's3' , ''        ) , // empty sid
            $this->session( 's4' , 'sid-bbb' ) ,
        ]) ;

        $this->setProtected( $command , 'sessionsModel' , $sessionsModel ) ;

        $rows = $this->invokePrivate( $command , 'listSessionsWithSid' , [ [] ] ) ;

        $this->assertCount( 2 , $rows ) ;
        $this->assertSame( 's1'      , $rows[ 0 ][ 'sessionKey' ] ) ;
        $this->assertSame( 'sid-aaa' , $rows[ 0 ][ 'sid'        ] ) ;
        $this->assertSame( 's4'      , $rows[ 1 ][ 'sessionKey' ] ) ;
        $this->assertSame( 'sid-bbb' , $rows[ 1 ][ 'sid'        ] ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testListSessionsWithSidReturnsEmptyWhenModelMissing() :void
    {
        $command = $this->commandWithoutKernel() ;

        $rows = $this->invokePrivate( $command , 'listSessionsWithSid' , [ [] ] ) ;

        $this->assertSame( [] , $rows ) ;
    }

    // =========================================================================
    // propagateToZitadel
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testPropagateToZitadelCountsSuccessesAndFailures() :void
    {
        $command = $this->commandWithoutKernel() ;

        $zitadel = $this->makeZitadelMock( [ 'revokeSession' ] ) ;
        $zitadel->method( 'revokeSession' )->willReturnOnConsecutiveCalls(
            [ 'success' => true  ] ,
            [ 'success' => false ] ,
            [ 'success' => true  ] ,
        ) ;

        $this->setProtected( $command , 'zitadelClient' , $zitadel ) ;
        $command->zitadelPropagationTimeoutSeconds = 2 ;

        $rows =
        [
            [ 'sessionKey' => 's1' , 'sid' => 'sid-aaa' ] ,
            [ 'sessionKey' => 's2' , 'sid' => 'sid-bbb' ] ,
            [ 'sessionKey' => 's3' , 'sid' => 'sid-ccc' ] ,
        ] ;

        [ $ok , $ko ] = $this->invokePrivate
        (
            $command ,
            'propagateToZitadel' ,
            [ new BufferedOutput() , $rows ]
        ) ;

        $this->assertSame( 2 , $ok ) ;
        $this->assertSame( 1 , $ko ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testPropagateToZitadelTreatsThrowableAsFailure() :void
    {
        $command = $this->commandWithoutKernel() ;

        $zitadel = $this->makeZitadelMock( [ 'revokeSession' ] ) ;
        $zitadel->method( 'revokeSession' )->willThrowException( new \RuntimeException( 'network unreachable' ) ) ;

        $this->setProtected( $command , 'zitadelClient' , $zitadel ) ;
        $command->zitadelPropagationTimeoutSeconds = 2 ;

        $rows =
        [
            [ 'sessionKey' => 's1' , 'sid' => 'sid-aaa' ] ,
            [ 'sessionKey' => 's2' , 'sid' => 'sid-bbb' ] ,
        ] ;

        [ $ok , $ko ] = $this->invokePrivate
        (
            $command ,
            'propagateToZitadel' ,
            [ new BufferedOutput() , $rows ]
        ) ;

        $this->assertSame( 0 , $ok ) ;
        $this->assertSame( 2 , $ko ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testPropagateToZitadelReturnsZerosWhenClientMissing() :void
    {
        $command = $this->commandWithoutKernel() ;

        [ $ok , $ko ] = $this->invokePrivate
        (
            $command ,
            'propagateToZitadel' ,
            [ new BufferedOutput() , [ [ 'sessionKey' => 's1' , 'sid' => 'sid-aaa' ] ] ]
        ) ;

        $this->assertSame( 0 , $ok ) ;
        $this->assertSame( 0 , $ko ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testPropagateToZitadelReturnsZerosWhenNoRowsToPropagate() :void
    {
        $command = $this->commandWithoutKernel() ;

        $zitadel = $this->makeZitadelMock( [ 'revokeSession' ] ) ;
        $this->setProtected( $command , 'zitadelClient' , $zitadel ) ;

        [ $ok , $ko ] = $this->invokePrivate
        (
            $command ,
            'propagateToZitadel' ,
            [ new BufferedOutput() , [] ]
        ) ;

        $this->assertSame( 0 , $ok ) ;
        $this->assertSame( 0 , $ko ) ;
    }
}
