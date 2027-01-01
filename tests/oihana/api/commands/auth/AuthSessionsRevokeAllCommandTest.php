<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\auth\SessionsCloser;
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
 * The closing itself is the one of {@see SessionsCloser}, which has its own
 * tests. The dry-run / apply branching and the REVOKE-ALL prompt are
 * exercised by manual smoke-tests against a real Arango.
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
    // closer
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testTheCloserTellsTheZitadelOfTheCommandWithItsTimeout() :void
    {
        $command = $this->commandWithoutKernel() ;

        $zitadel = $this->makeZitadelMock( [ 'revokeSession' ] ) ;
        $zitadel->expects( $this->once() )->method( 'revokeSession' )->with( 'sid-aaa' , 7 )->willReturn( [ 'success' => true ] ) ;

        $this->setProtected( $command , 'zitadelClient' , $zitadel ) ;
        $command->zitadelPropagationTimeoutSeconds = 7 ;

        $closer = $this->invokePrivate( $command , 'closer' , [ $this->makeDocumentsMock( [ 'get' ] ) , $this->makeDocumentsMock( [ 'get' ] ) ] ) ;

        $this->assertInstanceOf( SessionsCloser::class , $closer ) ;
        $this->assertSame( 1 , $closer->tellZitadel( [ 'sid-aaa' ] ) ) ;
    }

    public function testThePhraseIsTheOneOfTheRoute() :void
    {
        $this->assertSame( 'REVOKE-ALL' , AuthSessionsRevokeAllCommand::CONFIRMATION_PHRASE ) ;
        $this->assertSame( SessionsCloser::CONFIRMATION_PHRASE , AuthSessionsRevokeAllCommand::CONFIRMATION_PHRASE ) ;
    }

    // =========================================================================
    // propagateToZitadel
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testPropagateToZitadelCountsSuccessesAndFailures() :void
    {
        $zitadel = $this->makeZitadelMock( [ 'revokeSession' ] ) ;
        $zitadel->method( 'revokeSession' )->willReturnOnConsecutiveCalls
        (
            [ 'success' => true  ] ,
            [ 'success' => false ] ,
            [ 'success' => true  ] ,
        ) ;

        $this->assertSame( [ 2 , 1 ] , $this->propagate( $zitadel , [ 'sid-aaa' , 'sid-bbb' , 'sid-ccc' ] ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testPropagateToZitadelTreatsThrowableAsFailure() :void
    {
        $zitadel = $this->makeZitadelMock( [ 'revokeSession' ] ) ;
        $zitadel->method( 'revokeSession' )->willThrowException( new \RuntimeException( 'network unreachable' ) ) ;

        $this->assertSame( [ 0 , 2 ] , $this->propagate( $zitadel , [ 'sid-aaa' , 'sid-bbb' ] ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testPropagateToZitadelReturnsZerosWhenClientMissing() :void
    {
        $this->assertSame( [ 0 , 0 ] , $this->propagate( null , [ 'sid-aaa' ] ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testPropagateToZitadelReturnsZerosWhenNothingToPropagate() :void
    {
        $this->assertSame( [ 0 , 0 ] , $this->propagate( $this->makeZitadelMock( [ 'revokeSession' ] ) , [] ) ) ;
    }

    /**
     * Closes sessions in Zitadel as the command does.
     *
     * @param ZitadelClient|null $zitadel The client of Zitadel.
     * @param list<string>       $sids    The sessions.
     *
     * @return array{0: int, 1: int} The sessions closed, and those that were not.
     *
     * @throws ReflectionException
     */
    private function propagate( ?ZitadelClient $zitadel , array $sids ) :array
    {
        $command = $this->commandWithoutKernel() ;
        $closer  = new SessionsCloser( $this->makeDocumentsMock( [ 'get' ] ) , $this->makeDocumentsMock( [ 'get' ] ) , $zitadel ) ;

        $this->setProtected( $command , 'zitadelClient' , $zitadel ) ;

        return $this->invokePrivate( $command , 'propagateToZitadel' , [ new BufferedOutput() , $closer , $sids ] ) ;
    }
}
