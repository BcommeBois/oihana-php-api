<?php

namespace tests\oihana\api\commands\auth\traits ;

use oihana\api\commands\auth\traits\PermissionIndexTrait ;
use oihana\arango\models\Documents ;
use oihana\auth\enums\PermissionEffect ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\commands\auth\AuthSeedStore ;

use xyz\oihana\schema\constants\Oihana ;

/**
 * Tests the lookup that tells which permission guards a route.
 */
#[CoversTrait( PermissionIndexTrait::class )]
final class PermissionIndexTraitTest extends TestCase
{
    public function testWithoutAModelTheIndexIsEmpty() :void
    {
        $this->assertSame( [] , $this->index( null ) ) ;
    }

    public function testARouteIsNamedByItsMethodThenItsPath() :void
    {
        $store = $this->store([ [ 'articles:get' , '/articles/:id' , 'get' , PermissionEffect::ALLOW ] ]) ;

        $this->assertSame( [ 'GET /articles/:id' => 'articles:get' ] , $this->index( $store->documents( 'permissions' ) ) ) ;
    }

    public function testAnEffectKeepsOnlyItsPermissions() :void
    {
        $store = $this->store
        ([
            [ 'articles:list'   , '/articles' , 'GET'  , PermissionEffect::ALLOW ] ,
            [ 'articles:denied' , '/articles' , 'POST' , PermissionEffect::DENY  ] ,
        ]) ;

        $model = $store->documents( 'permissions' ) ;

        $this->assertCount( 2 , $this->index( $model ) ) ;
        $this->assertSame( [ 'GET /articles' => 'articles:list' ] , $this->index( $model , PermissionEffect::ALLOW ) ) ;
    }

    public function testEveryPageIsRead() :void
    {
        $permissions = [] ;

        for( $i = 0 ; $i < 1201 ; $i++ )
        {
            $permissions[] = [ "articles$i:list" , "/articles$i" , 'GET' , PermissionEffect::ALLOW ] ;
        }

        $this->assertCount( 1201 , $this->index( $this->store( $permissions )->documents( 'permissions' ) ) ) ;
    }

    public function testAPermissionWithoutPathIsLeftOut() :void
    {
        $store = $this->store([ [ 'articles:list' , null , 'GET' , PermissionEffect::ALLOW ] ]) ;

        $this->assertSame( [] , $this->index( $store->documents( 'permissions' ) ) ) ;
    }

    /**
     * Builds the index of a model.
     *
     * @return array<string, string>
     */
    private function index( ?Documents $model , ?string $effect = null ) :array
    {
        $consumer = new class
        {
            use PermissionIndexTrait ;

            /**
             * @return array<string, string>
             */
            public function read( ?Documents $model , ?string $effect ) :array
            {
                $this->permissionsModel = $model ;

                return $this->buildPermissionIndex( $effect ) ;
            }
        } ;

        return $consumer->read( $model , $effect ) ;
    }

    /**
     * A base that holds the given permissions.
     *
     * @param list<array{string, string|null, string, string}> $permissions Their subject, path, method and effect.
     */
    private function store( array $permissions ) :AuthSeedStore
    {
        $store = new AuthSeedStore() ;

        foreach( $permissions as $i => [ $subject , $object , $action , $effect ] )
        {
            $store->documents[ 'permissions' ][ "p$i" ] = [ Oihana::SUBJECT => $subject , Oihana::OBJECT => $object , Oihana::ACTION => $action , Oihana::EFFECT => $effect ] ;
        }

        return $store ;
    }
}
