<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\MediaShareLinkSigner ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaShareLinkSigner} : the addresses of the share links, and the passes of their passwords.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareLinkSigner::class )]
final class MediaShareLinkSignerTest extends TestCase
{
    private const int NOW = 1800000000 ;

    /**
     * @return array<string, array{mixed}>
     */
    public static function unreadable() :array
    {
        return
        [
            'shares that are no table'          => [ 'on' ] ,
            'a secret not a text'               => [ [ 'linkSecret' => 1 ] ] ,
            'an address without its token'      => [ [ 'linkUrl' => 'https://app.example.org/l' ] ] ,
            'days not a number'                 => [ [ 'expires' => '30' ] ] ,
            'no day'                            => [ [ 'expires' => 0 ] ] ,
            'a default longer than the longest' => [ [ 'expires' => 40 , 'maxExpires' => 30 ] ] ,
        ] ;
    }

    private static function link( string $key = '9001' , string $salt = 'aa' , ?string $password = null ) :object
    {
        return (object) [ '_key' => $key , 'salt' => $salt , 'password' => $password ] ;
    }

    public function testReadsTheConfiguration() :void
    {
        $signer = MediaShareLinkSigner::fromConfig( [ 'shares' => [ 'linkSecret' => 'secret' , 'linkUrl' => 'https://app.example.org/l/{token}' , 'expires' => 7 , 'maxExpires' => 14 , 'passTtl' => 60 ] ] ) ;

        $this->assertTrue( $signer->enabled() ) ;
        $this->assertSame( [ 7 , 14 , 60 ] , [ $signer->expires , $signer->maxExpires , $signer->passTtl ] ) ;
        $this->assertFalse( MediaShareLinkSigner::fromConfig( null )->enabled() ) ;
        $this->assertFalse( MediaShareLinkSigner::fromConfig( [] )->enabled() ) ;
        $this->assertFalse( MediaShareLinkSigner::fromConfig( [ 'shares' => [ 'linkSecret' => '  ' ] ] )->enabled() , 'blanks are no secret' ) ;
    }

    #[DataProvider( 'unreadable' )]
    public function testAConfigurationThatCannotBeReadIsRefused( mixed $shares ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        MediaShareLinkSigner::fromConfig( [ 'shares' => $shares ] ) ;
    }

    public function testTheTokenOfALinkOpensItAndNoOther() :void
    {
        $signer = new MediaShareLinkSigner( 'secret' , 'https://app.example.org/l/{token}' ) ;
        $token  = (string) $signer->token( self::link() ) ;

        $this->assertMatchesRegularExpression( '/^9001-[A-Za-z0-9_-]{43}$/' , $token ) ;
        $this->assertSame( $token , $signer->token( self::link() ) , 'made again, the same' ) ;
        $this->assertSame( 'https://app.example.org/l/' . $token , $signer->address( self::link() ) ) ;
        $this->assertSame( '9001' , $signer->keyOf( $token ) ) ;
        $this->assertTrue( $signer->opens( $token , self::link() ) ) ;

        $this->assertFalse( $signer->opens( $token , self::link( '9002' ) ) , 'another link' ) ;
        $this->assertFalse( $signer->opens( $token , self::link( salt : 'bb' ) ) , 'another salt' ) ;
        $this->assertFalse( new MediaShareLinkSigner( 'other' )->opens( $token , self::link() ) , 'another secret' ) ;
        $this->assertFalse( $signer->opens( '9001-' . str_repeat( 'A' , 43 ) , self::link() ) ) ;
        $this->assertNull( $signer->keyOf( '9001' ) ) ;
        $this->assertNull( $signer->keyOf( $token . "\n" ) , 'nothing after the signature' ) ;
        $this->assertNull( $signer->keyOf( '../9001-' . str_repeat( 'A' , 43 ) ) ) ;
    }

    public function testWithoutASecretNothingIsMadeNorOpened() :void
    {
        $signer = new MediaShareLinkSigner() ;

        $this->assertNull( $signer->token( self::link() ) ) ;
        $this->assertNull( $signer->address( self::link() ) ) ;
        $this->assertNull( $signer->pass( self::link() , self::NOW ) ) ;
        $this->assertFalse( $signer->opens( '' , self::link() ) ) ;
        $this->assertNull( new MediaShareLinkSigner( 'secret' )->token( (object) [ '_key' => '9001' ] ) , 'a link without its salt' ) ;
    }

    public function testAPassHoldsUntilItsEndAndFallsWithItsLink() :void
    {
        $signer = new MediaShareLinkSigner( 'secret' , passTtl : 60 ) ;
        $link   = self::link( password : 'hash' ) ;
        $pass   = (string) $signer->pass( $link , self::NOW ) ;

        $this->assertTrue ( $signer->passes( $pass , $link , self::NOW + 59 ) ) ;
        $this->assertFalse( $signer->passes( $pass , $link , self::NOW + 60 ) , 'ended' ) ;
        $this->assertFalse( $signer->passes( $pass , self::link( password : 'other' ) , self::NOW ) , 'another password' ) ;
        $this->assertFalse( $signer->passes( $pass , self::link( '9002' , password : 'hash' ) , self::NOW ) , 'another link' ) ;
        $this->assertFalse( $signer->passes( $pass , self::link( salt : 'bb' , password : 'hash' ) , self::NOW ) , 'another address' ) ;
        $this->assertFalse( $signer->passes( ( self::NOW + 9999 ) . strstr( $pass , '-' ) , $link , self::NOW ) , 'its end moved' ) ;
        $this->assertFalse( $signer->passes( (string) $signer->token( $link ) , $link , self::NOW ) , 'a token is no pass' ) ;
        $this->assertFalse( $signer->passes( '' , $link , self::NOW ) ) ;
    }

    public function testTheSealOfACodeIsThatOfItsLinkAndOfNoOther() :void
    {
        $signer = new MediaShareLinkSigner( 'secret' ) ;
        $seal   = $signer->code( self::link() , '482913' ) ;

        $this->assertIsString( $seal ) ;
        $this->assertStringNotContainsString( '482913' , $seal ) ;
        $this->assertSame( $seal , $signer->code( self::link() , '482913' ) ) ;
        $this->assertNotSame( $seal , $signer->code( self::link() , '482914' ) ) ;
        $this->assertNotSame( $seal , $signer->code( self::link( '9002' ) , '482913' ) ) ;
        $this->assertNotSame( $seal , $signer->code( self::link( salt : 'bb' ) , '482913' ) ) ;
        $this->assertNotSame( $seal , new MediaShareLinkSigner( 'other' )->code( self::link() , '482913' ) ) ;
        $this->assertNull( new MediaShareLinkSigner()->code( self::link() , '482913' ) ) ;
    }
}
