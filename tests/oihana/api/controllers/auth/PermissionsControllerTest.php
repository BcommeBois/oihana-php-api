<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\PermissionsController;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
use oihana\models\enums\ModelParam;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Essays `POST /permissions` : the `isPartOf` of the body is resolved to the
 * `_key` of its API — from an identifier, or from the default API when the body
 * names none — before the generic creation writes it.
 */
#[CoversClass( PermissionsController::class )]
final class PermissionsControllerTest extends TestCase
{
    /**
     * The body field carrying the parent API reference.
     */
    private const string IS_PART_OF = 'isPartOf' ;

    private const string API_IDENTIFIER = 'example-api' ;
    private const string API_KEY        = '71000001' ;

    /**
     * A body without `isPartOf` is written under the `_key` of the default API.
     */
    public function testAMissingApiIsTheDefaultOne() :void
    {
        $written = $this->post([ Schema::NAME => 'users:list' ]) ;

        $this->assertSame( self::API_KEY , $written[ self::IS_PART_OF ] ?? null ) ;
    }

    public function testAnApiIdentifierIsWrittenAsItsKey() :void
    {
        $written = $this->post([ Schema::NAME => 'users:list' , self::IS_PART_OF => self::API_IDENTIFIER ] , default : '' ) ;

        $this->assertSame( self::API_KEY , $written[ self::IS_PART_OF ] ?? null ) ;
    }

    /**
     * An API that cannot be resolved is left as sent, for the validation to judge.
     */
    public function testAnUnknownApiIsLeftAsSent() :void
    {
        $written = $this->post([ Schema::NAME => 'users:list' , self::IS_PART_OF => 'unknown-api' ] , default : '' ) ;

        $this->assertSame( 'unknown-api' , $written[ self::IS_PART_OF ] ?? null ) ;
    }

    /**
     * Without request, nothing is resolved : the generic creation receives no
     * `isPartOf`, not even the default one.
     */
    public function testWithoutRequestNothingIsResolved() :void
    {
        $written = null ;
        $model   = $this->permissionsModel( $written , $this->once() ) ;

        $this->assertNull( $this->controller( $model , self::API_IDENTIFIER )->post() ) ;
        $this->assertArrayNotHasKey( self::IS_PART_OF , $written ?? [] ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * An apis model knowing the fictional API by its key and its identifier.
     */
    private function apisModel() :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => ( $init[ Arango::VALUE ] ?? null ) === self::API_IDENTIFIER && ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER
                ? (object) [ Schema::_KEY => self::API_KEY ]
                : null
        ) ;

        return $model ;
    }

    /**
     * Builds the controller through its constructor.
     */
    private function controller( Documents $model , string $default ) :PermissionsController
    {
        return new PermissionsController
        (
            ControllerContainer::create() ,
            [
                ModelParam::MODEL                         => $model ,
                PermissionsController::APIS_MODEL         => $this->apisModel() ,
                PermissionsController::DEFAULT_IDENTIFIER => $default ,
            ]
        ) ;
    }

    /**
     * A permissions model that keeps the document it is asked to insert.
     *
     * @param array<string, mixed>|null $written    Filled with the inserted document.
     * @param InvocationOrder           $insertions How many insertions are expected.
     */
    private function permissionsModel( ?array &$written , InvocationOrder $insertions ) :Documents
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'insert' ])->getMock() ;

        $model->expects( $insertions )->method( 'insert' )->willReturnCallback
        (
            function( array $init ) use ( &$written ) :object
            {
                $written = (array) ( $init[ Arango::DOC ] ?? [] ) ;
                return (object) [ Schema::_KEY => '800001' , ...$written ] ;
            }
        ) ;

        return $model ;
    }

    /**
     * Posts the given body and answers the document the model was asked to insert.
     *
     * @param array<string, mixed> $body The body of the request.
     *
     * @return array<string, mixed>|null
     */
    private function post( array $body , string $default = self::API_IDENTIFIER ) :?array
    {
        $written = null ;
        $model   = $this->permissionsModel( $written , $this->once() ) ;

        $this->controller( $model , $default )->post( $this->request( $body ) , new Response() ) ;

        return $written ;
    }

    /**
     * The creation request with its body.
     *
     * @param array<string, mixed> $body The body of the request.
     */
    private function request( array $body ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'POST' , '/permissions' )->withParsedBody( $body ) ;
    }
}
