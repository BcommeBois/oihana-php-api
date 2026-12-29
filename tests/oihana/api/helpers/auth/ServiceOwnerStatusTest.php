<?php

namespace tests\oihana\api\helpers\auth ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\auth\User ;
use xyz\oihana\schema\constants\ServiceOwnerStatus ;
use xyz\oihana\schema\constants\UserStatus ;

use function oihana\api\helpers\auth\serviceOwnerStatus ;

/**
 * The state of the account that owns a service. Only an account that says it is active is.
 */
#[CoversFunction( 'oihana\api\helpers\auth\serviceOwnerStatus' )]
final class ServiceOwnerStatusTest extends TestCase
{
    /**
     * @return array<string, array{ 0: object|null, 1: string }>
     */
    public static function accounts() :array
    {
        return
        [
            'active'            => [ (object) [ User::STATUS => UserStatus::ACTIVE   ] , ServiceOwnerStatus::ACTIVE   ] ,
            'an active user'    => [ new User([ User::STATUS => UserStatus::ACTIVE   ]) , ServiceOwnerStatus::ACTIVE  ] ,
            'disabled'          => [ (object) [ User::STATUS => UserStatus::DISABLED ] , ServiceOwnerStatus::DISABLED ] ,
            'another state'     => [ (object) [ User::STATUS => 'suspended'          ] , ServiceOwnerStatus::DISABLED ] ,
            'a null state'      => [ (object) [ User::STATUS => null                 ] , ServiceOwnerStatus::DISABLED ] ,
            'without a state'   => [ (object) []                                       , ServiceOwnerStatus::DISABLED ] ,
            'no longer there'   => [ null                                              , ServiceOwnerStatus::DELETED  ] ,
        ] ;
    }

    #[DataProvider( 'accounts' )]
    public function testTheStateOfTheOwner( ?object $account , string $expected ) :void
    {
        $this->assertSame( $expected , serviceOwnerStatus( $account ) ) ;
    }
}
