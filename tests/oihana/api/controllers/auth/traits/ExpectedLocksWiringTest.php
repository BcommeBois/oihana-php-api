<?php

namespace tests\oihana\api\controllers\auth\traits ;

use ReflectionProperty ;

use oihana\api\auth\ExpectedAccountLocks ;
use oihana\api\controllers\auth\MeSessionsController ;
use oihana\api\controllers\auth\traits\UserTokensRevokerTrait ;
use oihana\api\controllers\auth\UsersSessionsController ;
use oihana\api\controllers\auth\UserStatusController ;

use oihana\controllers\Controller ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached ;
use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Every controller that closes the sessions of an account in Zitadel announces the lock it sets.
 */
#[CoversTrait( UserTokensRevokerTrait::class )]
final class ExpectedLocksWiringTest extends TestCase
{
    /**
     * @param class-string<Controller> $class The controller.
     */
    #[TestWith([ MeSessionsController::class    ])]
    #[TestWith([ UsersSessionsController::class ])]
    #[TestWith([ UserStatusController::class    ])]
    public function testTheControllerReadsWhereTheLocksAreAnnounced( string $class ) :void
    {
        $locks      = new ExpectedAccountLocks( new InMemoryMemcached() ) ;
        $controller = new $class( ControllerContainer::create( [ 'locks' => $locks ] ) , [ $class::EXPECTED_LOCKS => 'locks' ] ) ;

        $this->assertSame( $locks , new ReflectionProperty( $controller , 'expectedLocks' )->getValue( $controller ) ) ;
    }
}
