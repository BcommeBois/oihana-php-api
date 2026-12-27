<?php

namespace tests\oihana\api\auth ;

use RuntimeException ;

use oihana\api\auth\AccountPhotos ;
use oihana\api\init\AfterResponse ;
use oihana\arango\enums\Arango ;
use oihana\zitadel\ZitadelClient ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * Tests of {@see AccountPhotos} : Marie (`12`) has a photo in Zitadel, Paul (`7`) has none.
 *
 * @package tests\oihana\api\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( AccountPhotos::class )]
final class AccountPhotosTest extends TestCase
{
    private const string PHOTO = 'https://id.example.org/assets/v1/1/users/z12/avatar?v=3' ;

    private const string OLDER = 'https://id.example.org/assets/v1/1/users/z12/avatar?v=2' ;

    private AccountUsersModel $users ;

    protected function setUp() :void
    {
        $this->users = new AccountUsersModel
        ([
            '12' => [ '_key' => '12' , 'identifier' => 'z12' ] ,
            '7'  => [ '_key' => '7'  , 'identifier' => 'z7'  ] ,
        ]) ;
    }

    /**
     * A client of Zitadel that gives an answer, or fails.
     */
    private function zitadel( ?object $answer , bool $down = false ) :ZitadelClient
    {
        $client = static::getStubBuilder( ZitadelClient::class )->disableOriginalConstructor()->onlyMethods( [ 'getUser' ] )->getStub() ;

        $client->method( 'getUser' )->willReturnCallback( static fn( string $id ) :?object => match ( true )
        {
            $down          => throw new RuntimeException( 'Zitadel is down.' ) ,
            $id === 'z12'  => $answer ,
            default        => null ,
        } ) ;

        return $client ;
    }

    /**
     * What Zitadel answers of a person.
     *
     * @param array<string, mixed> $profile
     */
    private static function account( array $profile ) :object
    {
        return (object) [ 'user' => (object) [ 'id' => 'z12' , 'human' => (object) [ 'profile' => (object) $profile ] ] ] ;
    }

    public function testTheAddressIsKeptWhenThePersonSignsIn() :void
    {
        $photos = new AccountPhotos( $this->users , $this->zitadel( self::account( [ 'avatarUrl' => self::PHOTO ] ) ) ) ;

        $photos->refresh( '12' ) ;

        $this->assertSame( [ [ '12' , [ 'accountImage' => self::PHOTO ] ] ] , $this->users->written , 'the address, and nothing else' ) ;
        $this->assertSame( [ 12 => self::PHOTO ] , $photos->addresses( [ '12' , '7' ] ) ) ;

        $photos->refresh( '12' ) ;

        $this->assertCount( 1 , $this->users->written , 'the same address is not written twice' ) ;
    }

    public function testAnotherPhotoTakesItsPlace() :void
    {
        $this->users->users[ '12' ][ 'accountImage' ] = self::OLDER ;

        new AccountPhotos( $this->users , $this->zitadel( self::account( [ 'avatarUrl' => self::PHOTO ] ) ) )->refresh( '12' ) ;

        $this->assertSame( self::PHOTO , $this->users->users[ '12' ][ 'accountImage' ] ?? null ) ;
    }

    /**
     * Zitadel leaves the address out for a person without a photo ; a machine has no profile.
     *
     * @return array<string, array{ object }>
     */
    public static function withoutAPhoto() :array
    {
        return
        [
            'no photo'           => [ self::account( [ 'firstName' => 'Marie' ] ) ] ,
            'an empty address'   => [ self::account( [ 'avatarUrl' => '' ] ) ] ,
            'not in https'       => [ self::account( [ 'avatarUrl' => 'http://id.example.org/avatar' ] ) ] ,
            'not an address'     => [ self::account( [ 'avatarUrl' => 'javascript:alert(1)' ] ) ] ,
            'not a text'         => [ self::account( [ 'avatarUrl' => 12 ] ) ] ,
            'a machine'          => [ (object) [ 'user' => (object) [ 'id' => 'z12' , 'machine' => (object) [] ] ] ] ,
        ] ;
    }

    #[DataProvider( 'withoutAPhoto' )]
    public function testAPhotoTakenOutOfZitadelTakesItsAddressOut( object $answer ) :void
    {
        $this->users->users[ '12' ][ 'accountImage' ] = self::PHOTO ;

        new AccountPhotos( $this->users , $this->zitadel( $answer ) )->refresh( '12' ) ;

        $this->assertSame( [ [ '12' , [ 'accountImage' => null ] ] ] , $this->users->written ) ;
    }

    public function testWithoutAnAnswerTheAddressStays() :void
    {
        $this->users->users[ '12' ][ 'accountImage' ] = self::PHOTO ;

        $logger = new RecordingLogger() ;

        new AccountPhotos( $this->users , $this->zitadel( null )                          , logger : $logger )->refresh( '12' ) ;
        new AccountPhotos( $this->users , $this->zitadel( (object) [] )                   , logger : $logger )->refresh( '12' ) ;
        new AccountPhotos( $this->users )->refresh( '12' ) ;

        $this->assertSame( [] , $logger->lines ) ;

        new AccountPhotos( $this->users , $this->zitadel( null , down : true ) , logger : $logger )->refresh( '12' ) ;

        $this->assertCount( 1 , $logger->lines , 'the failure is logged, never thrown' ) ;
        $this->assertSame( [] , $this->users->written ) ;
    }

    public function testAnUnknownUserOrOneWithoutAnAccountIsLeftAlone() :void
    {
        $this->users->users[ '9' ] = [ '_key' => '9' ] ;

        $photos = new AccountPhotos( $this->users , $this->zitadel( self::account( [ 'avatarUrl' => self::PHOTO ] ) ) ) ;

        $photos->refresh( '9' ) ;
        $photos->refresh( '99' ) ;

        $this->assertSame( [] , $this->users->written ) ;
    }

    /**
     * Nobody waits for Zitadel to sign in.
     */
    public function testTheReadingWaitsForTheResponse() :void
    {
        $after = new AfterResponse( release : static function () :void {} ) ;

        new AccountPhotos( $this->users , $this->zitadel( self::account( [ 'avatarUrl' => self::PHOTO ] ) ) , $after )->refresh( '12' ) ;

        $this->assertSame( [] , $this->users->written ) ;

        $after->run() ;

        $this->assertCount( 1 , $this->users->written ) ;
    }

    public function testAPhotoLeftAsideIsNotGiven() :void
    {
        $this->users->users[ '12' ][ 'accountImage' ] = self::PHOTO ;

        $photos = new AccountPhotos( $this->users ) ;

        $photos->hide( '12' , true ) ;

        $this->assertSame( [] , $photos->addresses( [ '12' ] ) ) ;
        $this->assertSame( self::PHOTO , $this->users->users[ '12' ][ 'accountImage' ] ?? null , 'its address is kept' ) ;

        $photos->hide( '12' , false ) ;

        $this->assertSame( [ 12 => self::PHOTO ] , $photos->addresses( [ '12' ] ) ) ;
    }

    /**
     * The users are read at once, and only for what is needed.
     */
    public function testTheUsersAreReadAtOnce() :void
    {
        $photos = new AccountPhotos( $this->users ) ;

        $this->assertSame( [] , $photos->addresses( [] ) ) ;
        $this->assertSame( 0 , $this->users->lists , 'nobody to read' ) ;

        $photos->addresses( [ '12' , '7' , '12' ] ) ;

        $fields = $this->users->asked[ Arango::QUERY_FIELDS ] ?? null ;

        $this->assertSame( 1 , $this->users->lists ) ;
        $this->assertSame( 2 , $this->users->asked[ Arango::LIMIT ] ?? null ) ;
        $this->assertSame( [ [ '12' , '7' ] ] , array_values( (array) ( $this->users->asked[ Arango::BINDS ] ?? null ) ) ) ;
        $this->assertSame( [ '_key' , 'accountImage' , 'accountImageHidden' ] , is_array( $fields ) ? array_keys( $fields ) : null ) ;
    }

    /**
     * An address written by something else is checked too, before it is shown.
     */
    public function testAnAddressThatIsNotSafeIsNotGiven() :void
    {
        $this->users->users[ '12' ][ 'accountImage' ] = 'javascript:alert(1)' ;
        $this->users->users[ '7'  ][ 'accountImage' ] = 'http://id.example.org/avatar' ;

        $this->assertSame( [] , new AccountPhotos( $this->users )->addresses( [ '12' , '7' ] ) ) ;
    }
}
