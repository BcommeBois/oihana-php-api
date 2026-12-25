<?php

namespace tests\oihana\api\medias\embeds ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\embeds\MediaEmbed ;
use oihana\api\medias\embeds\MediaEmbedAddress ;
use oihana\api\medias\embeds\SoundCloud ;

use xyz\oihana\schema\medias\AudioObject ;

final class SoundCloudTest extends TestCase
{
    /**
     * @return array<string, array{ string , string , string }>
     */
    public static function read() :array
    {
        return
        [
            'the page'                => [ 'https://soundcloud.com/forss/flickermood' , 'forss/flickermood' , 'https://soundcloud.com/forss/flickermood' ] ,
            'its tracking, its album' => [ 'https://www.soundcloud.com/forss/flickermood?si=abc&in=forss/sets/soulhack#t=0:12' , 'forss/flickermood' , 'https://soundcloud.com/forss/flickermood' ] ,
            'on a phone'              => [ 'https://m.soundcloud.com/forss/flickermood' , 'forss/flickermood' , 'https://soundcloud.com/forss/flickermood' ] ,
            'another case'            => [ 'https://soundcloud.com/Forss/FlickerMood' , 'forss/flickermood' , 'https://soundcloud.com/forss/flickermood' ] ,
            'a key, its case kept'    => [ 'https://soundcloud.com/Forss/flickermood/s-0A1b2C3d' , 'forss/flickermood' , 'https://soundcloud.com/forss/flickermood/s-0A1b2C3d' ] ,
        ] ;
    }

    /**
     * @return array<string, array{ string }>
     */
    public static function refused() :array
    {
        return
        [
            'the home page'            => [ 'https://soundcloud.com/' ] ,
            'a profile'                => [ 'https://soundcloud.com/forss' ] ,
            'the likes of a profile'   => [ 'https://soundcloud.com/forss/Likes' ] ,
            'an album'                 => [ 'https://soundcloud.com/forss/sets/soulhack' ] ,
            'a page of the site'       => [ 'https://soundcloud.com/Search/sounds' ] ,
            'not a key'                => [ 'https://soundcloud.com/forss/flickermood/comments' ] ,
            'more than a key'          => [ 'https://soundcloud.com/forss/flickermood/s-0A1b2C3d/more' ] ,
            'a sign'                   => [ 'https://soundcloud.com/forss/..%2Fme' ] ,
            'a short address'          => [ 'https://on.soundcloud.com/abc/def' ] ,
            'its player'               => [ 'https://w.soundcloud.com/player/?url=https%3A//api.soundcloud.com/tracks/293' ] ,
            'a host that begins alike' => [ 'https://soundcloud.com.example.org/forss/flickermood' ] ,
        ] ;
    }

    private static function readAddress( string $address ) :?MediaEmbed
    {
        $read = MediaEmbedAddress::from( $address ) ;

        self::assertNotNull( $read , 'the address itself is well formed' ) ;

        return new SoundCloud()->read( $read ) ;
    }

    #[ DataProvider( 'read' ) ]
    public function testAnAddressGivesTheMediaAndItsPage( string $address , string $identifier , string $page ) :void
    {
        $embed = self::readAddress( $address ) ;

        $this->assertSame( $identifier , $embed?->identifier ) ;
        $this->assertSame( $page , $embed->page ) ;
        $this->assertInstanceOf( SoundCloud::class , $embed->service ) ;
        $this->assertSame( $page , self::readAddress( $page )?->page , 'the page gives itself' ) ;
    }

    #[ DataProvider( 'refused' ) ]
    public function testWhatIsNotOneMediaOfTheSiteIsRefused( string $address ) :void
    {
        $this->assertNull( self::readAddress( $address ) ) ;
    }

    public function testTheSiteTellsWhatItIs() :void
    {
        $service = new SoundCloud() ;

        $this->assertSame( SoundCloud::NAME              , $service->name ) ;
        $this->assertSame( SoundCloud::LABEL             , $service->label ) ;
        $this->assertSame( AudioObject::getSchemaType() , $service->additionalType ) ;
        $this->assertStringStartsWith( 'https://' , $service->endpoint ) ;
    }
}
