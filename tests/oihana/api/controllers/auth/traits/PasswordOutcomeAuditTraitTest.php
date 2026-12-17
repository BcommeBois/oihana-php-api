<?php

namespace tests\oihana\api\controllers\auth\traits;

use RuntimeException;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LogLevel;

use oihana\api\controllers\auth\traits\PasswordOutcomeAuditTrait;
use oihana\api\middlewares\ClientIp;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;

use org\schema\constants\Schema;

use Slim\Psr7\Factory\ServerRequestFactory;

use tests\oihana\api\middlewares\RecordingLogger;

use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\enumerations\AuditActionType;

/**
 * The audit entry of a password attempt, read on the document handed to the model.
 *
 * @package tests\oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( PasswordOutcomeAuditTrait::class )]
final class PasswordOutcomeAuditTraitTest extends TestCase
{
    /**
     * The event of the fixture surface.
     */
    private const string EVENT = 'password_tested' ;

    /**
     * The resource of the fixture surface.
     */
    private const string RESOURCE = 'tests' ;

    /**
     * The path of the fixture request.
     */
    private const string PATH = '/password-reset/confirm' ;

    /**
     * The address stamped on the fixture request.
     */
    private const string IP = '203.0.113.7' ;

    public function testWithoutAnAuditModelNothingIsWritten() :void
    {
        $surface = $this->surface( null ) ;

        $surface->audit( $this->request() , 'sub-1' , HttpStatusCode::NO_CONTENT , 'success' ) ;

        $this->assertSame( [] , $surface->journal->lines ) ;
    }

    /**
     * The document carries the surface's own event and resource, the caller's address and
     * path, and leaves the two Zitadel fields out when they are not given.
     */
    public function testTheEntryDescribesTheAttempt() :void
    {
        $spy = $this->capturingModel() ;

        $this->surface( $spy->model )->audit( $this->request() , 'sub-1' , HttpStatusCode::NO_CONTENT , 'success' ) ;

        $this->assertSame
        (
            [
                Schema::ADDITIONAL_TYPE => AuditActionType::UPDATE ,
                Schema::AGENT           => null ,
                Schema::IDENTIFIER      => 'sub-1' ,
                Oihana::EVENT           => self::EVENT ,
                Oihana::IP              => self::IP ,
                Oihana::METHOD          => HttpMethod::POST ,
                Oihana::OUTCOME         => 'success' ,
                Oihana::PATH            => self::PATH ,
                Oihana::RESOURCE        => self::RESOURCE ,
                Oihana::RESOURCE_ID     => null ,
                Oihana::STATUS_CODE     => HttpStatusCode::NO_CONTENT ,
            ] ,
            $spy->doc
        ) ;
    }

    /**
     * Without a request and without an identifier, the entry still goes : the path is empty
     * and the identifier is recorded as `null`.
     */
    public function testAnEntryWithoutRequestNorIdentifier() :void
    {
        $spy = $this->capturingModel() ;

        $this->surface( $spy->model )->audit( null , '' , HttpStatusCode::BAD_REQUEST , 'bad_request' ) ;

        $this->assertNull( $spy->doc[ Schema::IDENTIFIER ] ) ;
        $this->assertSame( '' , $spy->doc[ Oihana::PATH ] ) ;
    }

    /**
     * Zitadel's status and message are kept beside the outcome when they are given.
     */
    public function testTheZitadelStatusAndMessageAreKept() :void
    {
        $spy     = $this->capturingModel() ;
        $surface = $this->surface( $spy->model ) ;

        $surface->audit
        (
            $this->request() ,
            'sub-1' ,
            HttpStatusCode::BAD_REQUEST ,
            'password_policy' ,
            HttpStatusCode::BAD_REQUEST ,
            'Password is too short'
        ) ;

        [ $status , $message ] = $surface->zitadelFields() ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $spy->doc[ $status  ] ?? null ) ;
        $this->assertSame( 'Password is too short'     , $spy->doc[ $message ] ?? null ) ;
    }

    /**
     * A refused write is logged as a warning naming the event, and never thrown.
     */
    public function testARefusedWriteIsLoggedAndSwallowed() :void
    {
        $model = $this->getMockBuilder( Documents::class )
                      ->disableOriginalConstructor()
                      ->onlyMethods([ 'insert' ])
                      ->getMock() ;

        $model->expects( $this->once() )->method( 'insert' )->willThrowException( new RuntimeException( 'write refused' ) ) ;

        $surface = $this->surface( $model ) ;

        $surface->audit( $this->request() , 'sub-1' , HttpStatusCode::NO_CONTENT , 'success' ) ;

        $this->assertCount( 1 , $surface->journal->lines ) ;
        $this->assertSame( LogLevel::WARNING , $surface->journal->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Audit write failed for ' . self::EVENT . ': write refused' , $surface->journal->lines[ 0 ][ 'message' ] ) ;
    }

    // ----------------------------------------------------------------- helpers

    /**
     * A model remembering the document it was handed.
     */
    private function capturingModel() :object
    {
        $spy = new class
        {
            /**
             * The document handed to the last insert.
             *
             * @var array<string, mixed>
             */
            public array $doc = [] ;

            public ?Documents $model = null ;
        } ;

        $model = $this->createStub( Documents::class ) ;

        $model->method( 'insert' )->willReturnCallback
        (
            function( array $init = [] ) use ( $spy ) :object
            {
                $spy->doc = $init[ Arango::DOC ] ?? [] ;

                return (object) $spy->doc ;
            }
        ) ;

        $spy->model = $model ;

        return $spy ;
    }

    /**
     * A POST request on the fixture path, stamped with the caller's address.
     */
    private function request() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'POST' , self::PATH )
                                         ->withAttribute( ClientIp::ATTRIBUTE , self::IP ) ;
    }

    /**
     * A surface composing the trait, with its event, its resource and a journal.
     *
     * @param Documents|null $model The audit model, or `null`.
     */
    private function surface( ?Documents $model ) :object
    {
        return new class( $model )
        {
            use LoggerAwareTrait ,
                PasswordOutcomeAuditTrait ;

            /**
             * Creates the surface on the given audit model.
             *
             * @param Documents|null $model The audit model, or `null`.
             */
            public function __construct( ?Documents $model )
            {
                $this->auditLogsModel = $model ;
                $this->journal        = new RecordingLogger() ;

                $this->setLogger( $this->journal ) ;
            }

            public const string EVENT = 'password_tested' ;

            protected const string RESOURCE_NAME = 'tests' ;

            public RecordingLogger $journal ;

            /**
             * Writes the audit entry.
             */
            public function audit
            (
                ?ServerRequestInterface $request ,
                string                  $userId ,
                int                     $status ,
                string                  $outcome ,
                int                     $zitadelStatus  = 0 ,
                ?string                 $zitadelMessage = null
            )
            :void
            {
                $this->writeAudit( $request , $userId , $status , $outcome , $zitadelStatus , $zitadelMessage ) ;
            }

            /**
             * The two fields the trait keeps for Zitadel : its status, then its message.
             *
             * @return array{ 0: string , 1: string }
             */
            public function zitadelFields() :array
            {
                return [ self::AUDIT_FIELD_ZITADEL_STATUS , self::AUDIT_FIELD_ZITADEL_MESSAGE ] ;
            }
        } ;
    }
}
