<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaResource} and {@see MediaResources} : the types of resource that receive media, declared in the
 * code.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaResource::class )]
#[CoversClass( MediaResources::class )]
final class MediaResourcesTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private static function posters() :array
    {
        return [ MediaResource::COLLECTION => 'posters' , MediaResource::MODEL => 'models:posters' , MediaResource::PATH => '/posters' ] ;
    }

    public function testReadsTheTypesInTheOrderOfTheirDeclaration() :void
    {
        $resources = MediaResources::fromArray( [ 'posters' => self::posters() , 'shops' => [ ...self::posters() , MediaResource::PATH => '/places/shops' ] ] ) ;

        $this->assertSame( [ 'posters' , 'shops' ] , $resources->keys() ) ;
        $this->assertTrue( $resources->has( 'shops' ) ) ;
        $this->assertFalse( $resources->has( 'avatars' ) ) ;
        $this->assertSame( '/places/shops' , $resources->get( 'shops' )?->path ) ;
        $this->assertSame( 'models:posters' , $resources->get( 'posters' )?->model ) ;
        $this->assertNull( $resources->get( 'avatars' ) ) ;
        $this->assertCount( 2 , $resources->values() ) ;
    }

    public function testTheNameOfAResourceIsInNameUnlessTheTypeSaysAnother() :void
    {
        $this->assertSame( 'name'  , MediaResource::fromArray( 'posters' , self::posters() )->name ) ;
        $this->assertSame( 'title' , MediaResource::fromArray( 'posters' , [ ...self::posters() , MediaResource::NAME => 'title' ] )->name ) ;
    }

    public function testATypeTellsItsLabelAndThePropertiesItShows() :void
    {
        $plain  = MediaResource::fromArray( 'posters' , self::posters() ) ;
        $poster = MediaResource::fromArray( 'posters' , [ ...self::posters() , MediaResource::ALTERNATE_NAME => [ 'en' => 'Posters' ] , MediaResource::FIELDS => [ 'image' => false , 'photos' => true ] ] ) ;

        $this->assertNull( $plain->shows( 'image' ) , 'it does not tell' ) ;
        $this->assertTrue( $poster->shows( 'image' ) ) ;
        $this->assertTrue( $poster->shows( 'photos' ) ) ;
        $this->assertFalse( $poster->shows( 'notice' ) ) ;
        $this->assertFalse( MediaResource::fromArray( 'posters' , [ ...self::posters() , MediaResource::FIELDS => [] ] )->shows( 'image' ) , 'it shows none' ) ;

        $this->assertSame
        (
            [ 'posters' , [ 'en' => 'Posters' ] , [ 'image' => false , 'photos' => true ] , '/posters' ] ,
            [ $poster->type()->_key , $poster->type()->alternateName , $poster->type()->fields , $poster->type()->path ]
        ) ;
        $this->assertSame( [ null , null ] , [ $plain->type()->alternateName , $plain->type()->fields ] ) ;
        $this->assertSame( 'Posters' , MediaResource::fromArray( 'posters' , [ ...self::posters() , MediaResource::ALTERNATE_NAME => 'Posters' ] )->type()->alternateName ) ;
    }

    public function testATypeTellsTheFieldThatNamesTheSameResourceEverywhere() :void
    {
        $this->assertNull( MediaResource::fromArray( 'posters' , self::posters() )->identifier , 'none unless told' ) ;
        $this->assertSame( 'sku' , MediaResource::fromArray( 'posters' , [ ...self::posters() , MediaResource::IDENTIFIER => 'sku' ] )->identifier ) ;
    }

    public function testATypeIsReadWithAnAccountUnlessItSaysOtherwise() :void
    {
        $this->assertFalse( MediaResource::fromArray( 'posters' , self::posters() )->open ) ;
        $this->assertFalse( new MediaResource( 'posters' , 'posters' , 'models:posters' , '/posters' )->open ) ;
        $this->assertTrue( MediaResource::fromArray( 'posters' , [ ...self::posters() , MediaResource::OPEN => true ] )->open ) ;
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unreadableIdentifiers() :array
    {
        return [ 'empty' => [ '' ] , 'a path' => [ 'offer.sku' ] , 'a number' => [ 12 ] , 'a list' => [ [ 'sku' ] ] ] ;
    }

    #[DataProvider( 'unreadableIdentifiers' )]
    public function testAFieldThatCannotIdentifyIsRefused( mixed $identifier ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessageMatches( '/posters.*identif/' ) ;

        MediaResource::fromArray( 'posters' , [ ...self::posters() , MediaResource::IDENTIFIER => $identifier ] ) ;
    }

    public function testNoTypeIsAValidRegister() :void
    {
        $this->assertSame( [] , MediaResources::fromArray( [] )->keys() ) ;
    }

    public function testATypeIsDeclaredOnce() :void
    {
        $poster = MediaResource::fromArray( 'posters' , self::posters() ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        new MediaResources( [ $poster , $poster ] ) ;
    }

    /**
     * @return array<string, array{0: int|string, 1: mixed}>
     */
    public static function unreadableDeclarations() :array
    {
        return
        [
            'a key not a text'         => [ 0 , self::posters() ] ,
            'a declaration not a table' => [ 'posters' , '/posters' ] ,
            'a key in uppercase'       => [ 'Posters' , self::posters() ] ,
            'an unknown key'           => [ 'posters' , [ ...self::posters() , 'paht' => '/posters' ] ] ,
            'no model'                 => [ 'posters' , [ MediaResource::COLLECTION => 'posters' , MediaResource::PATH => '/posters' ] ] ,
            'an empty model'           => [ 'posters' , [ ...self::posters() , MediaResource::MODEL => ' ' ] ] ,
            'a collection with a slash' => [ 'posters' , [ ...self::posters() , MediaResource::COLLECTION => 'posters/1' ] ] ,
            'a path without a slash'   => [ 'posters' , [ ...self::posters() , MediaResource::PATH => 'posters' ] ] ,
            'a path ending in a slash' => [ 'posters' , [ ...self::posters() , MediaResource::PATH => '/posters/' ] ] ,
            'a name not a text'        => [ 'posters' , [ ...self::posters() , MediaResource::NAME => 42 ] ] ,
            'a name that is no field'  => [ 'posters' , [ ...self::posters() , MediaResource::NAME => 'name.fr' ] ] ,
            'an empty name'            => [ 'posters' , [ ...self::posters() , MediaResource::NAME => '' ] ] ,
            'a label not a text'       => [ 'posters' , [ ...self::posters() , MediaResource::ALTERNATE_NAME => 42 ] ] ,
            'an empty label'           => [ 'posters' , [ ...self::posters() , MediaResource::ALTERNATE_NAME => '' ] ] ,
            'a label of no language'   => [ 'posters' , [ ...self::posters() , MediaResource::ALTERNATE_NAME => [ 'Posters' ] ] ] ,
            'open neither true nor false' => [ 'posters' , [ ...self::posters() , MediaResource::OPEN => 'true' ] ] ,
            'fields not a table'       => [ 'posters' , [ ...self::posters() , MediaResource::FIELDS => 'image' ] ] ,
            'fields without a name'    => [ 'posters' , [ ...self::posters() , MediaResource::FIELDS => [ 'image' ] ] ] ,
            'a field that is no name'  => [ 'posters' , [ ...self::posters() , MediaResource::FIELDS => [ 'Image' => false ] ] ] ,
            'a field neither one nor a list' => [ 'posters' , [ ...self::posters() , MediaResource::FIELDS => [ 'image' => 1 ] ] ] ,
        ] ;
    }

    #[DataProvider( 'unreadableDeclarations' )]
    public function testAnUnreadableDeclarationIsRefused( int|string $key , mixed $definition ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        MediaResources::fromArray( [ $key => $definition ] ) ;
    }
}
