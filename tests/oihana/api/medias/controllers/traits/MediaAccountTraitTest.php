<?php

namespace tests\oihana\api\medias\controllers\traits ;

use oihana\api\medias\controllers\traits\MediaAccountTrait ;
use oihana\api\medias\interfaces\MediaCaller ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\enums\http\RequestAttribute ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Factory\ServerRequestFactory ;

/**
 * Who a record of the media library names : the account that calls, or the service.
 *
 * @package tests\oihana\api\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaAccountTrait::class )]
final class MediaAccountTraitTest extends TestCase
{
    /**
     * The identifier of the caller, given by the provider of identity.
     */
    private const string CALLER = 'u42' ;

    /**
     * @return array<string, array{mixed}>
     */
    public static function identifiers() :array
    {
        return
        [
            'an empty identifier' => [ ''   ] ,
            'no identifier'       => [ null ] ,
            'no text'             => [ 42   ] ,
        ] ;
    }

    /**
     * @return array<string, array{?object}>
     */
    public static function unreadable() :array
    {
        return
        [
            'an unknown user' => [ null                            ] ,
            'no key'          => [ (object) []                     ] ,
            'no text'         => [ (object) [ Schema::_KEY => 42 ] ] ,
        ] ;
    }

    /**
     * Only the `_key` is read : without fields, the users model answers the whole account, its roles included.
     */
    public function testTheKeyAloneIsReadByTheIdentifier() :void
    {
        $read = null ;

        $this->assertSame( '73005' , $this->account( self::CALLER , (object) [ Schema::_KEY => '73005' ] , $read ) ) ;

        $this->assertSame
        (
            [
                Arango::KEY          => Schema::IDENTIFIER ,
                Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
                Arango::VALUE        => self::CALLER ,
            ] ,
            $read
        ) ;
    }

    #[DataProvider( 'identifiers' )]
    public function testWithoutAnIdentifierNoAccountIsRead( mixed $identifier ) :void
    {
        $read = null ;

        $this->assertNull( $this->account( $identifier , (object) [ Schema::_KEY => '73005' ] , $read ) ) ;
        $this->assertNull( $read ) ;
    }

    #[DataProvider( 'unreadable' )]
    public function testAnAccountWithoutAKeyNamesNoOne( ?object $user ) :void
    {
        $this->assertNull( $this->account( self::CALLER , $user ) ) ;
    }

    public function testTheServiceThatCallsIsTheOneTheApplicationNames() :void
    {
        $this->assertNull( $this->controller()->readService() ) ;
        $this->assertNull( $this->controller( caller : $this->caller( null ) )->readService() ) ;
        $this->assertSame( '72002' , $this->controller( caller : $this->caller( '72002' ) )->readService() ) ;
    }

    /**
     * Reads the account of a request, and what the users model was asked.
     *
     * @param array<string, mixed>|null $read
     */
    private function account( mixed $identifier , ?object $user , ?array &$read = null ) :?string
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;

        $users->method( 'get' )->willReturnCallback
        (
            function( array $init ) use ( &$read , $user ) :?object
            {
                $read = $init ;
                return $user ;
            }
        ) ;

        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias' )->withAttribute( RequestAttribute::USER_ID , $identifier ) ;

        return $this->controller( $users )->readAccount( $request ) ;
    }

    private function caller( ?string $key ) :MediaCaller
    {
        return new readonly class( $key ) implements MediaCaller
        {
            public function __construct( private ?string $key ) {}

            public function verifiedKey() :?string
            {
                return $this->key ;
            }
        } ;
    }

    private function controller( ?Documents $users = null , ?MediaCaller $caller = null ) :object
    {
        return new class( $users , $caller )
        {
            use MediaAccountTrait
            {
                account as public readAccount ;
                service as public readService ;
            }

            public function __construct( ?Documents $users , ?MediaCaller $caller )
            {
                $this->serviceCall = $caller ;
                $this->usersModel  = $users ;
            }
        } ;
    }
}
