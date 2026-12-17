<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\ServiceProtectionTrait;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Slim\Psr7\Factory\ServerRequestFactory;

use xyz\oihana\schema\auth\Service;

/**
 * Named fixture exposing the trait's private check, its services model given.
 */
class ServiceProtectionFixture
{
    /**
     * Creates the fixture.
     *
     * @param Documents $model The services model.
     */
    public function __construct( public Documents $model ) {}

    use ServiceProtectionTrait { getProtectionReason as public ; }
}

/**
 * Essays the refusal of a protected service : one protected service among the targeted ones is
 * enough, an unknown one is skipped, and no id is nothing to protect.
 *
 * The values are fictional.
 */
#[CoversTrait( ServiceProtectionTrait::class )]
final class ServiceProtectionTraitTest extends TestCase
{
    private const string PROTECTED_KEY = '100001' ;
    private const string FREE_KEY      = '100002' ;
    private const string UNKNOWN_KEY   = '100003' ;
    private const string NAMELESS_KEY  = '100004' ;

    public function testNoIdIsNothingToProtect() :void
    {
        $this->assertNull( $this->fixture()->getProtectionReason( null , [] , 'delete' ) ) ;
    }

    public function testAServiceThatIsNotProtectedIsFree() :void
    {
        $this->assertNull( $this->fixture()->getProtectionReason( null , [ Arango::ID => self::FREE_KEY ] , 'delete' ) ) ;
    }

    public function testAProtectedServiceIsRefusedByItsName() :void
    {
        $this->assertSame
        (
            'Cannot deactivate the protected service "fictional-service"' ,
            $this->fixture()->getProtectionReason( null , [ Arango::ID => self::PROTECTED_KEY ] , 'deactivate' )
        ) ;
    }

    /**
     * A protected service without a name is refused by its id ; the verb defaults to `modify`.
     */
    public function testAProtectedServiceWithoutNameIsRefusedByItsId() :void
    {
        $this->assertSame
        (
            'Cannot modify the protected service "' . self::NAMELESS_KEY . '"' ,
            $this->fixture()->getProtectionReason( null , [ Arango::ID => self::NAMELESS_KEY ] )
        ) ;
    }

    public function testAnUnknownServiceAmongSeveralIsSkipped() :void
    {
        $fixture = $this->fixture() ;

        $this->assertNull( $fixture->getProtectionReason( null , [ Arango::ID => [ self::UNKNOWN_KEY , self::FREE_KEY ] ] , 'delete' ) ) ;

        $this->assertSame
        (
            'Cannot delete the protected service "fictional-service"' ,
            $fixture->getProtectionReason( null , [ Arango::ID => [ self::UNKNOWN_KEY , self::FREE_KEY , self::PROTECTED_KEY ] ] , 'delete' )
        ) ;
    }

    /**
     * Without a route id, the services named by the `id` query parameter are checked.
     */
    public function testTheIdsOfTheQueryStringAreChecked() :void
    {
        $request = new ServerRequestFactory()
            ->createServerRequest( 'DELETE' , '/services' )
            ->withQueryParams( [ Arango::ID => self::FREE_KEY . ',' . self::PROTECTED_KEY ] ) ;

        $this->assertSame
        (
            'Cannot delete the protected service "fictional-service"' ,
            $this->fixture()->getProtectionReason( $request , [] , 'delete' )
        ) ;
    }

    /**
     * The fixture, its model answering the fictional services by their `_key`.
     */
    private function fixture() :ServiceProtectionFixture
    {
        $services =
        [
            self::PROTECTED_KEY => (object) [ Schema::_KEY => self::PROTECTED_KEY , Schema::NAME => 'fictional-service' , Service::PROTECTED => true ] ,
            self::FREE_KEY      => (object) [ Schema::_KEY => self::FREE_KEY      , Schema::NAME => 'fictional-free'    , Service::PROTECTED => false ] ,
            self::NAMELESS_KEY  => (object) [ Schema::_KEY => self::NAMELESS_KEY  , Service::PROTECTED => true ] ,
        ] ;

        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;

        $model->method( 'get' )->willReturnCallback( fn( array $init ) :?object => $services[ $init[ Arango::VALUE ] ?? '' ] ?? null ) ;

        return new ServiceProtectionFixture( $model ) ;
    }
}
