<?php

namespace tests\oihana\api\controllers\auth\traits ;

use InvalidArgumentException ;

use oihana\api\auth\AccountPhotos ;
use oihana\api\controllers\auth\MeImageController ;
use oihana\api\controllers\auth\UsersImageController ;
use oihana\api\controllers\auth\traits\AccountPhotosTrait ;
use oihana\api\controllers\CallbackController ;
use oihana\api\middlewares\CheckJwtAuthentication ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use ReflectionProperty ;

use tests\oihana\api\auth\AccountUsersModel ;
use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests of {@see AccountPhotosTrait}, through the classes that use it.
 *
 * @package tests\oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( AccountPhotosTrait::class )]
final class AccountPhotosTraitTest extends TestCase
{
    /**
     * The one that signs a browser in, the one that opens the session of an application, and one that changes the choice.
     */
    private const array CLASSES = [ CallbackController::class , CheckJwtAuthentication::class , MeImageController::class ] ;

    /**
     * Returns the photos a class was given.
     */
    private static function photosOf( object $host ) :mixed
    {
        return new ReflectionProperty( $host , 'accountPhotos' )->getValue( $host ) ;
    }

    public function testThePhotosAreAnInstanceOrAService() :void
    {
        $photos    = new AccountPhotos( new AccountUsersModel( [] ) ) ;
        $container = ControllerContainer::create( [ AccountPhotos::class => $photos ] ) ;

        foreach ( self::CLASSES as $class )
        {
            $this->assertSame( $photos , self::photosOf( new $class( $container , [ $class::ACCOUNT_PHOTOS => $photos ] ) ) , $class ) ;
            $this->assertSame( $photos , self::photosOf( new $class( $container , [ $class::ACCOUNT_PHOTOS => AccountPhotos::class ] ) ) , $class ) ;
            $this->assertNull( self::photosOf( new $class( $container ) ) , $class ) ;
        }

        $this->assertSame( 'accountPhotos' , UsersImageController::ACCOUNT_PHOTOS ) ;
    }

    public function testAnythingElseIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MeImageController( ControllerContainer::create() , [ MeImageController::ACCOUNT_PHOTOS => new AccountUsersModel( [] ) ] ) ;
    }
}
