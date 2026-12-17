<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\ServiceProtectionTrait;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use oihana\enums\http\HttpStatusCode;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

use xyz\oihana\schema\auth\Service;

/**
 * Named fixture exposing the trait's private methods, its services model given. Its `fail()`
 * stands for the one of a controller : it writes the code and the details on the response.
 */
class ServiceProtectionFixture
{
    /**
     * Creates the fixture.
     *
     * @param Documents $model The services model.
     */
    public function __construct( public Documents $model ) {}

    use ServiceProtectionTrait
    {
        getProtectionReason    as public ;
        isDeactivation         as public ;
        refuseProtectedService as public ;
    }

    /**
     * The refusal of a controller, reduced to its code and its details.
     *
     * @param Request|null    $request  The PSR-7 request.
     * @param Response|null   $response The PSR-7 response.
     * @param string|int|null $code     The HTTP status.
     * @param string|null     $details  The details of the refusal.
     */
    public function fail( ?Request $request , ?Response $response , string|int|null $code = 400 , ?string $details = null ) :?Response
    {
        return $response?->withStatus( (int) $code )->withHeader( 'X-Details' , (string) $details ) ;
    }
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
        $this->assertNull( $this->fixture()->getProtectionReason( null , [] , ServiceProtectionFixture::VERB_DELETE ) ) ;
    }

    public function testAServiceThatIsNotProtectedIsFree() :void
    {
        $this->assertNull( $this->fixture()->getProtectionReason( null , [ Arango::ID => self::FREE_KEY ] , ServiceProtectionFixture::VERB_DELETE ) ) ;
    }

    public function testAProtectedServiceIsRefusedByItsName() :void
    {
        $this->assertSame
        (
            'Cannot deactivate the protected service "fictional-service"' ,
            $this->fixture()->getProtectionReason( null , [ Arango::ID => self::PROTECTED_KEY ] , ServiceProtectionFixture::VERB_DEACTIVATE )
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

        $this->assertNull( $fixture->getProtectionReason( null , [ Arango::ID => [ self::UNKNOWN_KEY , self::FREE_KEY ] ] , ServiceProtectionFixture::VERB_DELETE ) ) ;

        $this->assertSame
        (
            'Cannot delete the protected service "fictional-service"' ,
            $fixture->getProtectionReason( null , [ Arango::ID => [ self::UNKNOWN_KEY , self::FREE_KEY , self::PROTECTED_KEY ] ] , ServiceProtectionFixture::VERB_DELETE )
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
            $this->fixture()->getProtectionReason( $request , [] , ServiceProtectionFixture::VERB_DELETE )
        ) ;
    }

    /**
     * A body deactivates the service when it sets `active` to a false value ; a body without
     * `active`, or one that activates, does not.
     */
    public function testABodyDeactivatesWhenItSetsActiveToFalse() :void
    {
        $fixture = $this->fixture() ;

        $this->assertTrue ( $fixture->isDeactivation( [ Schema::ACTIVE => false ] ) ) ;
        $this->assertTrue ( $fixture->isDeactivation( [ Schema::ACTIVE => 0     ] ) ) ;
        $this->assertFalse( $fixture->isDeactivation( [ Schema::ACTIVE => true  ] ) ) ;
        $this->assertFalse( $fixture->isDeactivation( [ Schema::NAME   => 'x'   ] ) ) ;
        $this->assertFalse( $fixture->isDeactivation( null ) ) ;
    }

    /**
     * A protected service is refused with a 403 written on the response received ; a free
     * one is let through.
     */
    public function testAProtectedServiceIsRefusedWithA403() :void
    {
        $fixture  = $this->fixture() ;
        $response = new SlimResponse() ;

        $refusal = $fixture->refuseProtectedService( null , $response , [ Arango::ID => self::PROTECTED_KEY ] , ServiceProtectionFixture::VERB_DEACTIVATE ) ;

        $this->assertSame( HttpStatusCode::FORBIDDEN , $refusal?->getStatusCode() ) ;
        $this->assertSame( 'Cannot deactivate the protected service "fictional-service"' , $refusal?->getHeaderLine( 'X-Details' ) ) ;

        $this->assertNull( $fixture->refuseProtectedService( null , $response , [ Arango::ID => self::FREE_KEY ] , ServiceProtectionFixture::VERB_DELETE ) ) ;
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
