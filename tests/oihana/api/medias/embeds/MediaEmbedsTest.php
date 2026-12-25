<?php

namespace tests\oihana\api\medias\embeds ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\embeds\SoundCloud ;
use oihana\api\medias\embeds\Vimeo ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaConfig ;

final class MediaEmbedsTest extends TestCase
{
    public function testEverySiteIsKeptUnlessTheInstanceSaysOtherwise() :void
    {
        foreach ( [ [] , [ MediaConfig::EMBEDS => [] ] ] as $medias )
        {
            $embeds = MediaEmbeds::fromConfig( $medias ) ;

            $this->assertSame( [ YouTube::NAME , Vimeo::NAME , SoundCloud::NAME ] , array_keys( $embeds->services ) ) ;
            $this->assertSame( [] , $embeds->issues ) ;
        }
    }

    public function testEverySiteIsUnderItsName() :void
    {
        foreach ( MediaEmbeds::all() as $name => $service )
        {
            $this->assertSame( $name , $service->name ) ;
            $this->assertMatchesRegularExpression( '/^[a-z]+$/' , $name ) ;
        }
    }

    public function testAnInstanceKeepsSomeSites() :void
    {
        $embeds = MediaEmbeds::fromConfig( [ MediaConfig::EMBEDS => [ MediaConfig::SERVICES => [ Vimeo::NAME , YouTube::NAME , Vimeo::NAME ] ] ] ) ;

        $this->assertSame( [ YouTube::NAME , Vimeo::NAME ] , array_keys( $embeds->services ) , 'in the order of the library' ) ;
        $this->assertSame( [] , $embeds->issues ) ;
        $this->assertTrue( $embeds->knows( Vimeo::NAME ) ) ;
        $this->assertFalse( $embeds->knows( SoundCloud::NAME ) ) ;
        $this->assertNull( $embeds->read( 'https://soundcloud.com/forss/flickermood' ) , 'a site left out is not read' ) ;
    }

    public function testAnInstanceMayKeepNone() :void
    {
        $embeds = new MediaEmbeds( [] ) ;

        $this->assertSame( [] , $embeds->services ) ;
        $this->assertSame( [] , $embeds->issues ) ;
    }

    public function testANameThatIsNotKnownIsLeftOutAndSaid() :void
    {
        $embeds = new MediaEmbeds( [ 'YouTube' , 12 , Vimeo::NAME ] ) ;

        $this->assertSame( [ Vimeo::NAME ] , array_keys( $embeds->services ) ) ;
        $this->assertCount( 2 , $embeds->issues ) ;
        $this->assertStringContainsString( '"YouTube"' , $embeds->issues[ 0 ] ) ;
        $this->assertStringContainsString( 'youtube, vimeo, soundcloud' , $embeds->issues[ 0 ] ) ;
        $this->assertStringContainsString( '12' , $embeds->issues[ 1 ] ) ;
    }

    /**
     * @return array<string, array{ array<string, mixed> }>
     */
    public static function unreadable() :array
    {
        return
        [
            'the table is a text'    => [ [ MediaConfig::EMBEDS => YouTube::NAME ] ] ,
            'the table is a false'   => [ [ MediaConfig::EMBEDS => false ] ] ,
            'the services, a text'   => [ [ MediaConfig::EMBEDS => [ MediaConfig::SERVICES => YouTube::NAME ] ] ] ,
            'the services, by a key' => [ [ MediaConfig::EMBEDS => [ MediaConfig::SERVICES => [ YouTube::NAME => true ] ] ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $medias
     */
    #[ DataProvider( 'unreadable' ) ]
    public function testASettingThatCannotBeReadKeepsNoSite( array $medias ) :void
    {
        $embeds = MediaEmbeds::fromConfig( $medias ) ;

        $this->assertSame( [] , $embeds->services ) ;
        $this->assertCount( 1 , $embeds->issues ) ;
    }

    public function testTheSiteOfAnAddressIsFound() :void
    {
        $embeds = new MediaEmbeds() ;

        $this->assertSame( YouTube::NAME    , $embeds->read( 'https://youtu.be/jNQXAC9IVRw' )?->service->name ) ;
        $this->assertSame( Vimeo::NAME      , $embeds->read( 'https://vimeo.com/76979871' )?->service->name ) ;
        $this->assertSame( SoundCloud::NAME , $embeds->read( 'https://soundcloud.com/forss/flickermood' )?->service->name ) ;
        $this->assertNull( $embeds->read( 'https://example.org/video' ) ) ;
        $this->assertNull( $embeds->read( 'not an address' ) ) ;
    }

    public function testAMediaIsCalledByItsSiteAndItsIdentifier() :void
    {
        $embed = new MediaEmbeds()->read( 'https://vimeo.com/76979871/0a1b2c3d4e' ) ;

        $this->assertSame( 'Vimeo 76979871' , $embed?->label() , 'without its key' ) ;
    }

    public function testTheNamesTheInstanceDoesNotKeepAreTold() :void
    {
        $embeds = new MediaEmbeds( [ YouTube::NAME ] ) ;

        $this->assertSame( [] , $embeds->unknown( [] ) ) ;
        $this->assertSame( [] , $embeds->unknown( [ YouTube::NAME ] ) ) ;
        $this->assertSame( [ Vimeo::NAME , 'elsewhere' ] , $embeds->unknown( [ Vimeo::NAME , YouTube::NAME , 'elsewhere' ] ) , 'one not kept as one not known, in their order' ) ;
    }
}
