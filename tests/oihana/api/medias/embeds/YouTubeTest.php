<?php

namespace tests\oihana\api\medias\embeds ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\embeds\MediaEmbed ;
use oihana\api\medias\embeds\MediaEmbedAddress ;
use oihana\api\medias\embeds\YouTube ;

use xyz\oihana\schema\medias\VideoObject ;

final class YouTubeTest extends TestCase
{
    /**
     * @return array<string, array{ string , string , string }>
     */
    public static function read() :array
    {
        return
        [
            'the page'                => [ 'https://www.youtube.com/watch?v=jNQXAC9IVRw' , 'jNQXAC9IVRw' , 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ] ,
            'its tracking, its start' => [ 'https://youtu.be/jNQXAC9IVRw?si=abc&t=12' , 'jNQXAC9IVRw' , 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ] ,
            'in a playlist'           => [ 'https://www.youtube.com/watch?list=PLabc&v=jNQXAC9IVRw&index=2' , 'jNQXAC9IVRw' , 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ] ,
            'on a phone'              => [ 'https://m.youtube.com/watch?v=jNQXAC9IVRw' , 'jNQXAC9IVRw' , 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ] ,
            'its music'               => [ 'https://music.youtube.com/watch?v=jNQXAC9IVRw' , 'jNQXAC9IVRw' , 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ] ,
            'its player'              => [ 'https://www.youtube-nocookie.com/embed/jNQXAC9IVRw?rel=0' , 'jNQXAC9IVRw' , 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ] ,
            'a live'                  => [ 'https://youtube.com/live/jNQXAC9IVRw' , 'jNQXAC9IVRw' , 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ] ,
            'the former player'       => [ 'https://www.youtube.com/v/jNQXAC9IVRw' , 'jNQXAC9IVRw' , 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ] ,
            'a short'                 => [ 'https://youtube.com/shorts/jNQXAC9IVRw?feature=share' , 'jNQXAC9IVRw' , 'https://www.youtube.com/shorts/jNQXAC9IVRw' ] ,
            'a dash and a line'       => [ 'https://youtu.be/-a_b-c_d-e_' , '-a_b-c_d-e_' , 'https://www.youtube.com/watch?v=-a_b-c_d-e_' ] ,
        ] ;
    }

    /**
     * @return array<string, array{ string }>
     */
    public static function refused() :array
    {
        return
        [
            'the home page'            => [ 'https://www.youtube.com/' ] ,
            'a playlist'               => [ 'https://www.youtube.com/playlist?list=PLabc' ] ,
            'the player of a playlist' => [ 'https://www.youtube.com/embed/videoseries?list=PLabc' ] ,
            'a channel'                => [ 'https://www.youtube.com/@jawed' ] ,
            'a channel, by its number' => [ 'https://www.youtube.com/channel/UC4QobU6STFB0P71PMvOGN5A' ] ,
            'a page with a video'      => [ 'https://www.youtube.com/redirect?v=jNQXAC9IVRw' ] ,
            'no identifier'            => [ 'https://www.youtube.com/watch' ] ,
            'too short'                => [ 'https://youtu.be/jNQXAC9IVR' ] ,
            'too long'                 => [ 'https://youtu.be/jNQXAC9IVRww' ] ,
            'a line break at the end'  => [ 'https://www.youtube.com/watch?v=jNQXAC9IVRw%0A' ] ,
            'an address inside'        => [ 'https://www.youtube.com/watch?v=jNQXAC9IVRw%26url%3Dhttps' ] ,
            'one segment too many'     => [ 'https://youtu.be/jNQXAC9IVRw/more' ] ,
            'a host that begins alike' => [ 'https://youtube.com.example.org/watch?v=jNQXAC9IVRw' ] ,
            'a host that ends alike'   => [ 'https://notyoutube.com/watch?v=jNQXAC9IVRw' ] ,
            'a host with a last dot'   => [ 'https://youtube.com./watch?v=jNQXAC9IVRw' ] ,
            'the machine itself'       => [ 'https://localhost/watch?v=jNQXAC9IVRw' ] ,
            'a network address'        => [ 'https://169.254.169.254/watch?v=jNQXAC9IVRw' ] ,
        ] ;
    }

    private static function readAddress( string $address ) :?MediaEmbed
    {
        $read = MediaEmbedAddress::from( $address ) ;

        self::assertNotNull( $read , 'the address itself is well formed' ) ;

        return new YouTube()->read( $read ) ;
    }

    #[ DataProvider( 'read' ) ]
    public function testAnAddressGivesTheMediaAndItsPage( string $address , string $identifier , string $page ) :void
    {
        $embed = self::readAddress( $address ) ;

        $this->assertSame( $identifier , $embed?->identifier ) ;
        $this->assertSame( $page , $embed->page ) ;
        $this->assertInstanceOf( YouTube::class , $embed->service ) ;
        $this->assertSame( $page , self::readAddress( $page )?->page , 'the page gives itself' ) ;
    }

    #[ DataProvider( 'refused' ) ]
    public function testWhatIsNotOneMediaOfTheSiteIsRefused( string $address ) :void
    {
        $this->assertNull( self::readAddress( $address ) ) ;
    }

    public function testTheSiteTellsWhatItIs() :void
    {
        $service = new YouTube() ;

        $this->assertSame( YouTube::NAME              , $service->name ) ;
        $this->assertSame( YouTube::LABEL             , $service->label ) ;
        $this->assertSame( VideoObject::getSchemaType() , $service->additionalType ) ;
        $this->assertStringStartsWith( 'https://' , $service->endpoint ) ;
    }
}
