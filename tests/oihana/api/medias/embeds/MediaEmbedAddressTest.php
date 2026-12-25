<?php

namespace tests\oihana\api\medias\embeds ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\embeds\MediaEmbedAddress ;

final class MediaEmbedAddressTest extends TestCase
{
    public function testAnAddressIsCutIntoItsParts() :void
    {
        $address = MediaEmbedAddress::from( "  HTTPS://WWW.Example.org//One/two/?v=a%20b&v=c&empty#t=12 \n" ) ;

        $this->assertNotNull( $address ) ;
        $this->assertSame( 'www.example.org' , $address->host ) ;
        $this->assertSame( [ 'One' , 'two' ] , $address->segments , 'without the empty ones, their case kept' ) ;
        $this->assertSame( 'a b'             , $address->query( 'v' ) , 'decoded, the first one' ) ;
        $this->assertSame( ''                , $address->query( 'empty' ) ) ;
        $this->assertNull( $address->query( 't' ) , 'a fragment is not a query' ) ;
    }

    public function testAnAddressMayHaveNoPath() :void
    {
        foreach ( [ 'https://example.org' , 'https://example.org/' , 'https://example.org?v=1' , 'https://example.org#t' ] as $address )
        {
            $this->assertSame( [] , MediaEmbedAddress::from( $address )?->segments , $address ) ;
        }
    }

    /**
     * @return array<string, array{ string }>
     */
    public static function foreign() :array
    {
        return
        [
            'nothing'              => [ '' ] ,
            'a word'               => [ 'youtube' ] ,
            'no scheme'            => [ 'www.youtube.com/watch?v=jNQXAC9IVRw' ] ,
            'http'                 => [ 'http://www.youtube.com/watch?v=jNQXAC9IVRw' ] ,
            'another scheme'       => [ 'file:///etc/passwd' ] ,
            'a script'             => [ 'javascript:alert(1)//https://youtu.be/jNQXAC9IVRw' ] ,
            'a user'               => [ 'https://youtube.com@example.org/watch?v=jNQXAC9IVRw' ] ,
            'an empty user'        => [ 'https://@youtu.be/jNQXAC9IVRw' ] ,
            'a password'           => [ 'https://a:b@youtu.be/jNQXAC9IVRw' ] ,
            'a port'               => [ 'https://youtu.be:8443/jNQXAC9IVRw' ] ,
            'its own port'         => [ 'https://youtu.be:443/jNQXAC9IVRw' ] ,
            'a network address'    => [ 'https://[::1]/watch?v=jNQXAC9IVRw' ] ,
            'a backslash'          => [ 'https://youtube.com\\@example.org/watch' ] ,
            'a backslash, further' => [ 'https://youtube.com/\\example.org' ] ,
            'a letter that looks'  => [ 'https://уoutube.com/watch?v=jNQXAC9IVRw' ] ,
            'a line break'         => [ "https://youtu.be/jNQXAC9IVRw\nhttps://example.org" ] ,
            'a frame'              => [ '<iframe src="https://www.youtube.com/embed/jNQXAC9IVRw"></iframe>' ] ,
            'too long'             => [ 'https://youtu.be/' . str_repeat( 'a' , MediaEmbedAddress::MAX_LENGTH ) ] ,
        ] ;
    }

    #[ DataProvider( 'foreign' ) ]
    public function testWhatIsNotAPlainAddressGivesNone( string $address ) :void
    {
        $this->assertNull( MediaEmbedAddress::from( $address ) ) ;
    }

    public function testTheLongestAddressIsRead() :void
    {
        $start = 'https://example.org/' ;

        $this->assertNotNull( MediaEmbedAddress::from( $start . str_repeat( 'a' , MediaEmbedAddress::MAX_LENGTH - strlen( $start ) ) ) ) ;
    }
}
