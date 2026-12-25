<?php

namespace tests\oihana\api\medias\embeds ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\embeds\MediaEmbed ;
use oihana\api\medias\embeds\MediaEmbedAddress ;
use oihana\api\medias\embeds\Vimeo ;

use xyz\oihana\schema\medias\VideoObject ;

final class VimeoTest extends TestCase
{
    /**
     * @return array<string, array{ string , string , string }>
     */
    public static function read() :array
    {
        return
        [
            'the page'                  => [ 'https://vimeo.com/76979871' , '76979871' , 'https://vimeo.com/76979871' ] ,
            'its tracking, its start'   => [ 'https://www.vimeo.com/76979871?share=copy#t=12s' , '76979871' , 'https://vimeo.com/76979871' ] ,
            'in a channel'              => [ 'https://vimeo.com/channels/staffpicks/76979871' , '76979871' , 'https://vimeo.com/76979871' ] ,
            'in a group'                => [ 'https://vimeo.com/groups/short-films/videos/76979871' , '76979871' , 'https://vimeo.com/76979871' ] ,
            'in a showcase'             => [ 'https://vimeo.com/showcase/1234/video/76979871' , '76979871' , 'https://vimeo.com/76979871' ] ,
            'its player'                => [ 'https://player.vimeo.com/video/76979871?dnt=1' , '76979871' , 'https://vimeo.com/76979871' ] ,
            'a key'                     => [ 'https://vimeo.com/76979871/0a1b2c3d4e' , '76979871' , 'https://vimeo.com/76979871/0a1b2c3d4e' ] ,
            'a key, in the player'      => [ 'https://player.vimeo.com/video/76979871?h=0a1b2c3d4e' , '76979871' , 'https://vimeo.com/76979871/0a1b2c3d4e' ] ,
            'a key that is not one'     => [ 'https://player.vimeo.com/video/76979871?h=../../me' , '76979871' , 'https://vimeo.com/76979871' ] ,
        ] ;
    }

    /**
     * @return array<string, array{ string }>
     */
    public static function refused() :array
    {
        return
        [
            'the home page'            => [ 'https://vimeo.com/' ] ,
            'an author'                => [ 'https://vimeo.com/staff' ] ,
            'a showcase'               => [ 'https://vimeo.com/showcase/1234' ] ,
            'a channel'                => [ 'https://vimeo.com/channels/staffpicks' ] ,
            'zero'                     => [ 'https://vimeo.com/0' ] ,
            'too many digits'          => [ 'https://vimeo.com/123456789012345678901' ] ,
            'more than a key'          => [ 'https://vimeo.com/76979871/0a1b2c3d4e/more' ] ,
            'a key with a sign'        => [ 'https://vimeo.com/76979871/0a1b%2Fmore' ] ,
            'a host that begins alike' => [ 'https://vimeo.com.example.org/76979871' ] ,
        ] ;
    }

    private static function readAddress( string $address ) :?MediaEmbed
    {
        $read = MediaEmbedAddress::from( $address ) ;

        self::assertNotNull( $read , 'the address itself is well formed' ) ;

        return new Vimeo()->read( $read ) ;
    }

    #[ DataProvider( 'read' ) ]
    public function testAnAddressGivesTheMediaAndItsPage( string $address , string $identifier , string $page ) :void
    {
        $embed = self::readAddress( $address ) ;

        $this->assertSame( $identifier , $embed?->identifier ) ;
        $this->assertSame( $page , $embed->page ) ;
        $this->assertInstanceOf( Vimeo::class , $embed->service ) ;
        $this->assertSame( $page , self::readAddress( $page )?->page , 'the page gives itself' ) ;
    }

    #[ DataProvider( 'refused' ) ]
    public function testWhatIsNotOneMediaOfTheSiteIsRefused( string $address ) :void
    {
        $this->assertNull( self::readAddress( $address ) ) ;
    }

    public function testTheSiteTellsWhatItIs() :void
    {
        $service = new Vimeo() ;

        $this->assertSame( Vimeo::NAME              , $service->name ) ;
        $this->assertSame( Vimeo::LABEL             , $service->label ) ;
        $this->assertSame( VideoObject::getSchemaType() , $service->additionalType ) ;
        $this->assertStringStartsWith( 'https://' , $service->endpoint ) ;
    }
}
