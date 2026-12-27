<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\auth\CapabilityEnforcerInterface ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaReadableCatalogues ;

/**
 * The catalogues a person reads : those whose capability he holds on the object of the media library.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaReadableCatalogues' )]
final class MediaReadableCataloguesTest extends TestCase
{
    private function catalogues() :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'photos'  , 'Photos'  , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
            new Catalogue( 'secrets' , 'Secrets' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
        ]) ;
    }

    private function enforcer() :CapabilityEnforcerInterface
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            static fn( string $userId , string $object , string $capability ) :bool =>
                $userId === 'u42' && $object === '/medias' && in_array( $capability , [ 'catalogue.photos' , 'catalogue.posters' ] , true )
        ) ;

        return $enforcer ;
    }

    public function testOnlyTheCataloguesOfThePersonAreGiven() :void
    {
        $this->assertSame( [ 'photos' , 'posters' ] , mediaReadableCatalogues( $this->catalogues() , $this->enforcer() , 'u42' , '/medias' ) , 'a list, without a hole' ) ;
    }

    public function testACapabilityOnAnotherObjectOpensNothing() :void
    {
        $this->assertSame( [] , mediaReadableCatalogues( $this->catalogues() , $this->enforcer() , 'u42' , '/shops' ) ) ;
    }

    /**
     * @return array<string, array{ mixed }>
     */
    public static function nobody() :array
    {
        return
        [
            'no identifier'       => [ null ] ,
            'an empty identifier' => [ '' ] ,
            'not a text'          => [ 42 ] ,
        ] ;
    }

    #[DataProvider( 'nobody' )]
    public function testNobodyReadsNoCatalogue( mixed $userId ) :void
    {
        $enforcer = $this->createMock( CapabilityEnforcerInterface::class ) ;

        $enforcer->expects( $this->never() )->method( 'has' ) ;

        $this->assertSame( [] , mediaReadableCatalogues( $this->catalogues() , $enforcer , $userId , '/medias' ) ) ;
    }

    public function testWithoutAnEnforcerNoCatalogueIsRead() :void
    {
        $this->assertSame( [] , mediaReadableCatalogues( $this->catalogues() , null , 'u42' , '/medias' ) ) ;
    }
}
