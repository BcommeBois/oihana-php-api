<?php

namespace tests\oihana\api\medias\controllers\traits ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use ReflectionObject ;

/**
 * The accounts of a test of a controller of the media library : the user `u42` (its `sub`) is the user `73005`, the
 * user `73006` exists too ; the service `72002` (`showcase-site`) calls when a test says so.
 *
 * @package tests\oihana\api\medias\controllers\traits
 * @author  Marc Alcaraz
 */
trait MediaAccountsStubTrait
{
    /**
     * The `_key` of the user whose `sub` is `u42`.
     */
    protected const string USER = '73005' ;

    /**
     * The `_key` of another user.
     */
    protected const string OTHER_USER = '73006' ;

    /**
     * The `_key` of the service.
     */
    protected const string SERVICE = '72002' ;

    /**
     * Gives the controller the users model, and the service that calls when `$m2m` is true — the caller is then no
     * user : the `sub` of a service names no account.
     *
     * @template T of object
     *
     * @param T    $controller The controller.
     * @param bool $m2m        Whether the service calls.
     *
     * @return T
     */
    protected function withAccounts( object $controller , bool $m2m = false ) :object
    {
        $reflection = new ReflectionObject( $controller ) ;

        $reflection->getProperty( 'usersModel' )->setValue( $controller , $this->usersStub( $m2m ) ) ;

        if ( $m2m )
        {
            $reflection->getProperty( 'serviceCall' )->setValue( $controller , new ServiceCall()->identify( self::SERVICE , 'showcase-site' ) ) ;
        }

        return $controller ;
    }

    /**
     * The users model : `u42` is found as {@see self::USER} — no one when a service calls — ; {@see self::USER} and
     * {@see self::OTHER_USER} exist.
     */
    private function usersStub( bool $m2m ) :Documents
    {
        $users = $this->createStub( Documents::class ) ;

        $users->method( 'get' )->willReturnCallback
        (
            fn( array $init = [] ) :?object => !$m2m && ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER && ( $init[ Arango::VALUE ] ?? null ) === 'u42'
                ? (object) [ Schema::_KEY => self::USER ]
                : null
        ) ;

        $users->method( 'existByKey' )->willReturnCallback
        (
            fn( string $key ) :bool => in_array( $key , [ self::USER , self::OTHER_USER ] , true )
        ) ;

        return $users ;
    }
}
