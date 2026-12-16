<?php

namespace tests\oihana\api\middlewares;

use ReflectionClass;

use oihana\api\middlewares\AuditLog;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use stdClass;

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
     */
    private function post( string $path , array $body ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'POST' , $path )->withParsedBody( $body ) ;
    }
}
