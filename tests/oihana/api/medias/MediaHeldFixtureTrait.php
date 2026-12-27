<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaHeldReader ;
use oihana\auth\CapabilityEnforcerInterface ;

/**
 * What a controller needs to give the records it holds their icon : a role `7` and a policy `21` that have one, and a reader
 * for `u42`, who reads the catalogue of the icons.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
trait MediaHeldFixtureTrait
{
    /**
     * The model of the policies.
     */
    private function heldPolicies() :MediaHeldModel
    {
        return new MediaHeldModel( [ '21' => self::heldIcon( '45' ) ] ) ;
    }

    /**
     * The model of the roles.
     */
    private function heldRoles() :MediaHeldModel
    {
        return new MediaHeldModel( [ '7' => self::heldIcon( '42' ) ] ) ;
    }

    /**
     * The reader of the icons.
     */
    private function heldReader() :MediaHeldReader
    {
        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            static fn( string $userId , string $object , string $capability ) :bool => [ $userId , $object , $capability ] === [ 'u42' , '/medias' , 'catalogue.icons' ]
        ) ;

        return new MediaHeldReader( new Catalogues( [ new Catalogue( 'icons' , 'Icons' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ] ) , '/medias' , $enforcer ) ;
    }

    /**
     * An icon, as its relation gives it.
     *
     * @return array<string, mixed>
     */
    private static function heldIcon( string $key ) :array
    {
        return
        [
            '_key'           => $key ,
            'name'           => 'Leaf' ,
            'catalogue'      => 'icons' ,
            'nature'         => 'hosted' ,
            'encodingFormat' => 'image/svg+xml' ,
            'contentUrl'     => "https://api.example.org/medias/$key/content" ,
        ] ;
    }

    /**
     * An icon, as it is shown.
     *
     * @return array<string, mixed>
     */
    private static function heldShown( string $key ) :array
    {
        return [ '_key' => $key , 'encodingFormat' => 'image/svg+xml' , 'contentUrl' => "https://api.example.org/medias/$key/content" ] ;
    }
}
