<?php

namespace tests\oihana\api\middlewares;

use ReflectionClass;

use oihana\api\middlewares\AuditLog;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use stdClass;
use RuntimeException;

use oihana\api\middlewares\ClientIp;
use oihana\enums\http\RequestAttribute;

use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\enumerations\AuditActionType;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Tests what the AuditLog middleware stores from the body of a write.
 *
 * The middleware is built without its DI-heavy constructor, and its `audit_logs` model is a real
 * `Documents` subclass whose `insert()` captures the document instead of writing it — the pattern
 * of the services model fixture of `RateLimitTest`.
 */
#[CoversClass( AuditLog::class )]
class AuditLogTest extends TestCase
{
    public function testTheConstructorReadsItsSettings() :void
    {
        $middleware = new AuditLog
        (
            ControllerContainer::create() ,
            [
                AuditLog::ENABLED          => 1 ,
                AuditLog::PURGE_AFTER      => '30' ,
                AuditLog::EXCLUDE_PATHS    => [ '/health' ] ,
                AuditLog::SENSITIVE_FIELDS => [ 'password' , 3 ] ,

                AuditLog::PATH_SENSITIVE_FIELDS => [ '/orders/*' => [ 'email' , 3 ] , '/things' => 'name' ] ,
            ]
        ) ;

        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertTrue( $read( 'enabled' ) ) ;
        $this->assertSame( 30 , $read( 'purgeAfter' ) ) ;
        $this->assertSame( [ '/health' ] , $read( 'excludePaths' ) ) ;
        $this->assertSame( [ 'password' ] , $read( 'sensitiveFields' ) ) ;
        $this->assertSame( [ '/orders/*' => [ 'email' ] , '/things' => [] ] , $read( 'pathSensitiveFields' ) ) ;
    }

    public function testWithoutSettingsTheConstructorAuditsNothing() :void
    {
        $middleware = new AuditLog( ControllerContainer::create() , [ AuditLog::SENSITIVE_FIELDS => 'password' ] ) ;

        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertFalse( $read( 'enabled' ) ) ;
        $this->assertSame( 0 , $read( 'purgeAfter' ) ) ;
        $this->assertSame( [] , $read( 'excludePaths' ) ) ;
        $this->assertSame( AuditLog::DEFAULT_SENSITIVE_FIELDS , $read( 'sensitiveFields' ) ) ;
        $this->assertNull( $read( 'auditLogsModel' ) ) ;
    }

    /**
     * What is written, and as what : a refusal, a removal, a change, a creation, a link.
     *
     * @return array<string, array{0: string, 1: string, 2: int, 3: string}>
     */
    public static function actions() :array
    {
        return
        [
            'a refusal'  => [ 'GET'    , '/products'                  , 403 , AuditActionType::REJECT ] ,
            'a removal'  => [ 'DELETE' , '/products/7'                , 204 , AuditActionType::DELETE ] ,
            'a patch'    => [ 'PATCH'  , '/products/7'                , 200 , AuditActionType::UPDATE ] ,
            'a put'      => [ 'PUT'    , '/products/7'                , 200 , AuditActionType::UPDATE ] ,
            'a creation' => [ 'POST'   , '/products'                  , 201 , AuditActionType::CREATE ] ,
            'a link'     => [ 'POST'   , '/users/42/roles/admin'      , 201 , AuditActionType::ADD    ] ,
        ] ;
    }

    #[DataProvider( 'actions' )]
    public function testEachActionIsWrittenWithItsType( string $method , string $path , int $status , string $type ) :void
    {
        $document = $this->journal( new ServerRequestFactory()->createServerRequest( $method , $path ) , $status ) ;

        $this->assertSame( $type , $document[ Schema::ADDITIONAL_TYPE ] ?? null ) ;
        $this->assertSame( $status , $document[ Oihana::STATUS_CODE ] ?? null ) ;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int, 3: array<string, mixed>}>
     */
    public static function silences() :array
    {
        return
        [
            'a pre-flight'       => [ 'OPTIONS' , '/products'   , 204 , [] ] ,
            'an excluded path'   => [ 'DELETE'  , '/health/ping' , 204 , [ 'excludePaths' => [ '/health/*' ] ] ] ,
            'a read'             => [ 'GET'     , '/products'   , 200 , [] ] ,
            'a failed write'     => [ 'POST'    , '/products'   , 422 , [] ] ,
            'a disabled journal' => [ 'DELETE'  , '/products/7' , 204 , [ 'enabled' => false ] ] ,
        ] ;
    }

    /**
     * A read, a write that failed and a journal switched off write nothing.
     *
     * @param string               $method     The HTTP method.
     * @param string               $path       The path of the request.
     * @param int                  $status     The status of the answer.
     * @param array<string, mixed> $properties The properties of the middleware set before the run.
     *
     * @return void
     */
    #[DataProvider( 'silences' )]
    public function testWhatIsNotAnActionIsNotWritten( string $method , string $path , int $status , array $properties ) :void
    {
        $this->assertNull( $this->journal( new ServerRequestFactory()->createServerRequest( $method , $path ) , $status , $properties ) ) ;
    }

    public function testTheCallerTheAddressAndThePurgeDateAreWritten() :void
    {
        $users = $this->createStub( Documents::class ) ;
        $users->method( 'get' )->willReturn( (object) [ '_key' => '42' ] ) ;

        $request = new ServerRequestFactory()->createServerRequest( 'DELETE' , '/products/7' )
            ->withAttribute( RequestAttribute::USER_ID , 'zitadel-42' )
            ->withAttribute( ClientIp::ATTRIBUTE , '192.0.2.8' ) ;

        $document = $this->journal( $request , 204 , [ 'usersModel' => $users , 'purgeAfter' => 30 ] ) ;

        $this->assertNotNull( $document ) ;
        $this->assertSame( '42' , $document[ Schema::AGENT ] ) ;
        $this->assertSame( 'zitadel-42' , $document[ Schema::IDENTIFIER ] ) ;
        $this->assertSame( '192.0.2.8' , $document[ Oihana::IP ] ) ;
        $this->assertSame( 'products' , $document[ Oihana::RESOURCE ] ) ;
        $this->assertSame( '7' , $document[ Oihana::RESOURCE_ID ] ) ;
        $this->assertEqualsWithDelta( time() + 30 * 86400 , strtotime( $document[ 'purgeAt' ] ) , 5 ) ;
    }

    /**
     * The journal names the account by its `_key` : nothing else is read of it.
     *
     * @return void
     */
    public function testTheKeyAloneOfTheCallerIsRead() :void
    {
        $read  = null ;
        $users = $this->createStub( Documents::class ) ;

        $users->method( 'get' )->willReturnCallback
        (
            function( array $init ) use ( &$read ) :object
            {
                $read = $init ;
                return (object) [ Schema::_KEY => '42' ] ;
            }
        ) ;

        $request = new ServerRequestFactory()->createServerRequest( 'DELETE' , '/products/7' )->withAttribute( RequestAttribute::USER_ID , 'zitadel-42' ) ;

        $document = $this->journal( $request , 204 , [ 'usersModel' => $users ] ) ;

        $this->assertSame( '42' , $document[ Schema::AGENT ] ?? null ) ;

        $this->assertSame
        (
            [
                Arango::KEY          => Schema::IDENTIFIER ,
                Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
                Arango::VALUE        => 'zitadel-42' ,
            ] ,
            $read
        ) ;
    }

    public function testACallerWithoutAnAccountIsWrittenWithoutAKey() :void
    {
        $users = $this->createStub( Documents::class ) ;
        $users->method( 'get' )->willReturn( null ) ;

        $request = new ServerRequestFactory()->createServerRequest( 'DELETE' , '/products/7' )->withAttribute( RequestAttribute::USER_ID , 'zitadel-42' ) ;

        $document = $this->journal( $request , 204 , [ 'usersModel' => $users ] ) ;

        $this->assertNotNull( $document ) ;
        $this->assertNull( $document[ Schema::AGENT ] ) ;
        $this->assertSame( 'zitadel-42' , $document[ Schema::IDENTIFIER ] ) ;
    }

    /**
     * The journal never fails the request : a write that fails is only logged.
     *
     * @return void
     */
    public function testAJournalThatCannotBeWrittenLetsTheAnswerThrough() :void
    {
        $logs = $this->createStub( Documents::class ) ;
        $logs->method( 'insert' )->willThrowException( new RuntimeException( 'Arango down' ) ) ;

        $logger = new RecordingLogger() ;

        $reflection = new ReflectionClass( AuditLog::class ) ;
        $middleware = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'enabled'        )->setValue( $middleware , true  ) ;
        $reflection->getProperty( 'auditLogsModel' )->setValue( $middleware , $logs ) ;
        $middleware->setLogger( $logger ) ;

        $handler = $this->createStub( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( 204 ) ) ;

        $response = $middleware->process( new ServerRequestFactory()->createServerRequest( 'DELETE' , '/products/7' ) , $handler ) ;

        $this->assertSame( 204 , $response->getStatusCode() ) ;
        $this->assertSame( 'Audit log failed: Arango down' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    public function testABodyWithoutSecretIsStoredAsIs() :void
    {
        $body = [ 'name' => 'Sales managers' , 'level' => 50 ] ;

        $document = $this->audit( $this->post( '/roles' , $body ) ) ;

        $this->assertSame( $body , $document[ Schema::OBJECT ] ?? null ) ;
    }

    public function testAnInitListReplacesTheDefaultFields() :void
    {
        $document = $this->audit
        (
            $this->post( '/things' , [ 'name' => 'hidden' , 'code' => 'kept' ] ) ,
            [ AuditLog::SENSITIVE_FIELDS => [ 'name' ] ]
        ) ;

        $this->assertSame( [ 'code' => 'kept' ] , $document[ Schema::OBJECT ] ?? null ) ;
    }

    public function testAFieldIsRemovedOnSomePathsOnly() :void
    {
        $init = [ AuditLog::PATH_SENSITIVE_FIELDS => [ '/orders/*/links' => [ 'email' ] ] ] ;
        $body = [ 'name' => 'Oak' , 'email' => 'jane.doe@example.org' , 'password' => 'secret' ] ;

        $this->assertSame( [ 'name' => 'Oak' ] , $this->audit( $this->post( '/orders/12/links' , $body ) , $init )[ Schema::OBJECT ] ?? null ) ;
        $this->assertSame( [ 'name' => 'Oak' , 'email' => 'jane.doe@example.org' ] , $this->audit( $this->post( '/orders' , $body ) , $init )[ Schema::OBJECT ] ?? null ) ;
    }

    /**
     * A refused write tells who, what and when, without the body ; the same one, accepted, keeps it.
     *
     * @return void
     */
    public function testTheBodyOfARefusedWriteIsNotKept() :void
    {
        foreach( [ 'POST' , 'PATCH' , 'PUT' ] as $method )
        {
            $request = new ServerRequestFactory()->createServerRequest( $method , '/appointments/12' )->withParsedBody([ 'report' => 'A text written by hand' ]) ;
            $refused = $this->journal( $request , 403 ) ;

            $this->assertSame( AuditActionType::REJECT , $refused[ Schema::ADDITIONAL_TYPE ] ?? null , $method ) ;
            $this->assertSame( '/appointments/12'      , $refused[ Oihana::PATH ] ?? null            , $method ) ;
            $this->assertArrayNotHasKey( Schema::OBJECT , $refused                                   , $method ) ;

            $this->assertArrayHasKey( Schema::OBJECT , (array) $this->journal( $request , 200 ) , $method ) ;
        }
    }

    public function testANonArrayBodyStoresNoObject() :void
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/roles' ) ;

        $document = $this->audit( $request ) ;

        $this->assertIsArray( $document ) ;
        $this->assertArrayNotHasKey( Schema::OBJECT , $document ) ;
    }

    public function testAPasswordChangeLosesItsPasswords() :void
    {
        $document = $this->audit
        (
            $this->post( '/me/password' , [ 'currentPassword' => 'old-secret' , 'newPassword' => 'new-secret' ] )
        ) ;

        $this->assertSame( [] , $document[ Schema::OBJECT ] ?? null ) ;
    }

    public function testAVerificationCodeIsRemovedAndTheRestKept() :void
    {
        $document = $this->audit
        (
            $this->post( '/me/email/confirm' , [ 'userId' => '4242' , 'code' => '123456' ] )
        ) ;

        $this->assertSame( [ 'userId' => '4242' ] , $document[ Schema::OBJECT ] ?? null ) ;
    }

    /**
     * Runs one request through the middleware and returns the document it stored, if any.
     *
     * @param ServerRequestInterface $request The request to audit.
     * @param array<string, mixed>   $init    Optional init overrides applied to the middleware.
     *
     * @return array<string, mixed>|null The captured document.
     */
    private function audit( ServerRequestInterface $request , array $init = [] ) :?array
    {
        $captured = new stdClass() ;
        $captured->document = null ;

        $model = new class( $captured ) extends Documents
        {
            public function __construct( private stdClass $captured )
            {
                // no-op : the Documents parent constructor would require DI
            }

            public function insert( array $init = [] ) :?object
            {
                $this->captured->document = $init[ Arango::DOC ] ?? null ;
                return new stdClass() ;
            }
        } ;

        $reflection = new ReflectionClass( AuditLog::class ) ;
        $middleware = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'enabled'        )->setValue( $middleware , true   ) ;
        $reflection->getProperty( 'auditLogsModel' )->setValue( $middleware , $model ) ;

        if( array_key_exists( AuditLog::SENSITIVE_FIELDS , $init ) )
        {
            $reflection->getProperty( 'sensitiveFields' )->setValue( $middleware , $init[ AuditLog::SENSITIVE_FIELDS ] ) ;
        }

        if( array_key_exists( AuditLog::PATH_SENSITIVE_FIELDS , $init ) )
        {
            $reflection->getProperty( 'pathSensitiveFields' )->setValue( $middleware , $init[ AuditLog::PATH_SENSITIVE_FIELDS ] ) ;
        }

        $handler = $this->createStub( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( 200 ) ) ;

        $middleware->process( $request , $handler ) ;

        return is_array( $captured->document ) ? $captured->document : null ;
    }

    /**
     * Builds a POST request carrying an already parsed body.
     *
     * @param string               $path The request path.
     * @param array<string, mixed> $body The parsed body.
     *
     * @return ServerRequestInterface
     */
    private function post( string $path , array $body ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'POST' , $path )->withParsedBody( $body ) ;
    }

    /**
     * Runs a request answered with the given status through an enabled journal, and returns
     * the document it wrote, or null when it wrote nothing.
     *
     * @param ServerRequestInterface $request    The request to audit.
     * @param int                    $status     The status of the answer.
     * @param array<string, mixed>   $properties Properties of the middleware set before the run.
     *
     * @return array<string, mixed>|null
     */
    private function journal( ServerRequestInterface $request , int $status , array $properties = [] ) :?array
    {
        $captured = new stdClass() ;
        $captured->document = null ;

        $logs = $this->createStub( Documents::class ) ;
        $logs->method( 'insert' )->willReturnCallback( function( array $init ) use ( $captured ) { $captured->document = $init[ Arango::DOC ] ?? null ; return null ; } ) ;

        $reflection = new ReflectionClass( AuditLog::class ) ;
        $middleware = $reflection->newInstanceWithoutConstructor() ;

        foreach( [ 'enabled' => true , 'auditLogsModel' => $logs , ...$properties ] as $name => $value )
        {
            $reflection->getProperty( $name )->setValue( $middleware , $value ) ;
        }

        $handler = $this->createStub( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( $status ) ) ;

        $middleware->process( $request , $handler ) ;

        return is_array( $captured->document ) ? $captured->document : null ;
    }
}
