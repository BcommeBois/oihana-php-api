<?php

namespace tests\oihana\api\privacy ;

use InvalidArgumentException ;

use oihana\api\privacy\PrivacyKind ;
use oihana\api\privacy\PrivacyPlace ;
use oihana\api\privacy\PrivacyRegistry ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Where the data of people are : what a declaration refuses, and the collections nobody spoke of.
 *
 * @package tests\oihana\api\privacy
 * @author  Marc Alcaraz
 */
#[CoversClass( PrivacyKind::class )]
#[CoversClass( PrivacyPlace::class )]
#[CoversClass( PrivacyRegistry::class )]
final class PrivacyRegistryTest extends TestCase
{
    /**
     * @return array<string, array{ 0 : list<PrivacyPlace> , 1 : string }>
     */
    public static function refused() :array
    {
        $sessions = static fn( array $match , array $except = [] ) :PrivacyPlace => new PrivacyPlace( 'sessions' , new PrivacyModel( 'sessions' ) , $match , except : $except ) ;

        return
        [
            'an unknown kind'          => [ [ $sessions( [ 'userId' => 'robots.identifier' ] ) ] , 'The place "sessions" looks for "robots.identifier", unknown.' ] ,
            'an unknown kind left out' => [ [ $sessions( [ 'userId' => 'users' ] , [ 'agent' => 'robots' ] ) ] , 'The place "sessions" looks for "robots", unknown.' ] ,
            'no path'                  => [ [ $sessions( [] ) ] , 'The place "sessions" does not tell where the person is.' ] ,
            'the same name twice'      => [ [ $sessions( [ 'userId' => 'users' ] ) , $sessions( [ 'userId' => 'users' ] ) ] , 'Two places are named "sessions".' ] ,
            'said to hold nothing'     => [ [ new PrivacyPlace( 'lands' , new PrivacyModel( 'countries' ) , [ 'id' => 'users' ] ) ] , 'The place "lands" reads a collection said to hold no data.' ] ,
        ] ;
    }

    public function testACollectionNobodySpokeOfIsTold() :void
    {
        $registry = self::registry
        ([
            new PrivacyPlace( 'acts'   , new PrivacyModel( 'audit' ) , [ 'agent' => 'users' ] ) ,
            new PrivacyPlace( 'others' , new PrivacyModel( 'audit' ) , [ 'resourceId' => 'users' ] ) ,
        ]) ;

        $this->assertSame( [ 'newsletter' ] , $registry->undeclared( [ 'audit' , 'countries' , 'newsletter' ] ) ) ;
        $this->assertSame( [] , $registry->undeclared( [ 'audit' ] ) ) ;
    }

    public function testAPlaceWithoutFieldsIsOnlyCounted() :void
    {
        $model = new PrivacyModel( 'quotes' ) ;

        $this->assertFalse( new PrivacyPlace( 'quotes' , $model , [ 'seller' => 'users' ] )->isListed() ) ;
        $this->assertTrue( new PrivacyPlace( 'quotes' , $model , [ 'seller' => 'users' ] , [ 'name' => 'default' ] )->isListed() ) ;
    }

    /**
     * @param list<PrivacyPlace> $places
     */
    #[DataProvider( 'refused' )]
    public function testAWrongDeclarationIsRefused( array $places , string $message ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( $message ) ;

        self::registry( $places ) ;
    }

    public function testAnAddressIsTheOneGivenOrTheOneAKindDeclares() :void
    {
        $registry = new PrivacyRegistry( [ 'users' => new PrivacyKind( new PrivacyModel( 'users' ) , emails : [ 'email' ] ) ] , [] ) ;

        $this->assertTrue( $registry->isEmail( PrivacyPlace::EMAIL ) ) ;
        $this->assertTrue( $registry->isEmail( 'users.email' ) ) ;

        foreach( [ 'users' , 'users.identifier' , 'people.email' , 'people' ] as $source )
        {
            $this->assertFalse( $registry->isEmail( $source ) , $source ) ;
        }
    }

    public function testTheAttributesThePlacesNeedAreGivenOnce() :void
    {
        $registry = self::registry
        ([
            new PrivacyPlace( 'sessions'  , new PrivacyModel( 'sessions' )  , [ 'identifier' => 'users.identifier' , 'userId' => [ 'users' , 'users.identifier' ] ] ) ,
            new PrivacyPlace( 'favorites' , new PrivacyModel( 'favorites' ) , [ '_from' => 'users._id' ] , except : [ 'agent' => 'users.name' ] ) ,
            new PrivacyPlace( 'old'       , new PrivacyModel( 'old' )       , [ 'agent' => 'usersOld.code' , 'email' => PrivacyPlace::EMAIL ] ) ,
        ]) ;

        $this->assertSame( [ 'identifier' , '_id' , 'name' ] , $registry->attributesOf( 'users' ) ) ;
        $this->assertSame( [ 'code' ] , $registry->attributesOf( 'usersOld' ) ) ;
    }

    /**
     * @param list<PrivacyPlace> $places
     */
    private static function registry( array $places ) :PrivacyRegistry
    {
        return new PrivacyRegistry
        (
            [ 'users' => new PrivacyKind( new PrivacyModel( 'users' ) ) , 'usersOld' => new PrivacyKind( new PrivacyModel( 'users_old' ) ) ] ,
            $places ,
            [ 'countries' ]
        ) ;
    }
}
