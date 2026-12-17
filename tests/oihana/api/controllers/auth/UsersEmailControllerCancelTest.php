<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UsersEmailController;
use oihana\api\enums\ApiReason;
use oihana\api\enums\EmailChangeResult;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionMethod;

/**
 * Guards the cancellation of a pending email change when the Zitadel client is missing.
 *
 * Cancelling rolls Zitadel back to the current address, which is what invalidates the
 * verification code sent to the new one. Clearing the Arango columns alone would answer a
 * success while that code stays valid : a user linked to Zitadel is answered 503 instead,
 * and nothing is written. A user never linked to Zitadel keeps its Arango-only cancellation.
 *
 * `cancelEmailChange()` is called directly : the route adds a level-hierarchy guard that has
 * nothing to do with Zitadel. The values are fictional.
 */
#[CoversClass( UsersEmailController::class )]
#[AllowMockObjectsWithoutExpectations]
final class UsersEmailControllerCancelTest extends TestCase
{
    public function testCancellingForALinkedUserWithoutZitadelAnswers503AndWritesNothing() :void
    {
        $users = $this->usersModel( identifier : '200001' ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        $result = $this->cancel( $users ) ;

        $this->assertFalse( $result[ EmailChangeResult::OK ] ?? null ) ;
        $this->assertSame( HttpStatusCode::SERVICE_UNAVAILABLE , $result[ Output::STATUS ] ?? null ) ;
        $this->assertSame( ApiReason::ZITADEL_NOT_CONFIGURED , $result[ Output::REASON ] ?? null ) ;
    }

    public function testCancellingForAnUnlinkedUserClearsArangoAlone() :void
    {
        $users = $this->usersModel( identifier : null ) ;
        $users->expects( $this->once() )->method( 'update' )->willReturn( (object) [] ) ;

        $result = $this->cancel( $users ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ?? null ) ;
    }

    /**
     * Cancels the pending change of user `42` on a controller without a Zitadel client.
     *
     * @return array<mixed>
     */
    private function cancel( Documents $users ) :array
    {
        $reflection = new ReflectionClass( UsersEmailController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'usersModel'    )->setValue( $controller , $users ) ;
        $reflection->getProperty( 'zitadelClient' )->setValue( $controller , null ) ;

        $result = new ReflectionMethod( $controller , 'cancelEmailChange' )->invoke( $controller , '42' ) ;

        $this->assertIsArray( $result ) ;

        return $result ;
    }

    /**
     * A users model answering a user with a pending email change.
     */
    private function usersModel( ?string $identifier ) :Documents&MockObject
    {
        $users = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' , 'update' ] )
            ->getMock() ;

        $users->method( 'get' )->willReturn( (object)
        [
            '_key'         => '42' ,
            'identifier'   => $identifier ,
            'email'        => 'jeanne.martin@example.com' ,
            'pendingEmail' => 'jeanne.dupont@example.com' ,
        ]) ;

        return $users ;
    }
}
