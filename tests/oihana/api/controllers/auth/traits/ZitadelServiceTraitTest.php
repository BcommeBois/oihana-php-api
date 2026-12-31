<?php

namespace tests\oihana\api\controllers\auth\traits;

use RuntimeException;

use oihana\api\controllers\auth\ServicesController;
use oihana\api\controllers\auth\traits\ZitadelServiceTrait;
use oihana\api\enums\ApiReason;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\enums\Output;
use oihana\enums\http\HttpStatusCode;
use oihana\exceptions\http\Error409;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Log\LogLevel;

use ReflectionClass;
use ReflectionMethod;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;

use tests\oihana\api\http\RefusalAssertionTrait;
use tests\oihana\api\middlewares\RecordingLogger;

use xyz\oihana\schema\auth\Keyfile;
use xyz\oihana\schema\auth\Service;
use xyz\oihana\schema\constants\Oihana;

/**
 * Guards the Zitadel side of a service the routes leave to the shared trait : the rollbacks of a
 * creation Zitadel refuses halfway, the policies attached after it, the keyfile served without its
 * settings, and the failures of a key rotation.
 *
 * The host is a `ServicesController` built without its constructor. A few protected methods no route
 * can reach with the given arguments — the client or the keyfile already checked by the caller — are
 * called through reflection ; each says so.
 *
 * The values are fictional.
 */
#[CoversTrait( ZitadelServiceTrait::class )]
final class ZitadelServiceTraitTest extends TestCase
{
    use RefusalAssertionTrait ;

    private const string SERVICE_KEY      = '100001' ;
    private const string USER_ID          = '200001' ;
    private const string OLD_KEY_ID       = '300001' ;
    private const string NEW_KEY_ID       = '300002' ;
    private const string PROJECT_ID       = '400001' ;
    private const string POLICY_KEY       = '700001' ;
    private const string OTHER_KEY        = '700002' ;
    private const string THIRD_KEY        = '700003' ;
    private const string FORGOTTEN_KEY_ID = '300003' ;

    /**
     * The methods of the Zitadel client a test doubles.
     */
    private const array ZITADEL_METHODS =
    [
        'createMachineUser'         ,
        'createUserKey'             ,
        'deleteServiceAccount'      ,
        'deleteUserKey'             ,
        'getLastServiceErrorBody'   ,
        'getLastServiceErrorStatus' ,
        'grantUserOnProject'        ,
        'listUserKeys'              ,
    ] ;

    /**
     * The logger of the host, kept to read what it was told.
     */
    private RecordingLogger $logger ;

    protected function setUp() :void
    {
        $this->logger = new RecordingLogger() ;
    }

    // ---------------------------------------------------------------- policies

    public function testThePoliciesAreLeftOutWithoutTheEdgesModel() :void
    {
        $response = $this->complete( $this->host( $this->documents() , $this->acceptingZitadel() ) , [ self::POLICY_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertNotLogged( LogLevel::WARNING ) ;
    }

    /**
     * An edge that already exists is no failure ; an edge that cannot be written is logged and the
     * others are still attached.
     */
    public function testAPolicyAlreadyAttachedIsIgnoredAndAFailingOneLogged() :void
    {
        $attached = [] ;

        $edges = $this->getMockBuilder( Edges::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'insertEdge' ] )
            ->getMock() ;

        $edges->expects( $this->exactly( 3 ) )->method( 'insertEdge' )->willReturnCallback( function( string $from , string $to ) use ( &$attached ) :object
        {
            if( $to === self::POLICY_KEY )
            {
                throw new Error409() ;
            }

            if( $to === self::OTHER_KEY )
            {
                throw new RuntimeException( 'fictional edge failure' ) ;
            }

            $attached[] = $from . '/' . $to ;

            return (object) [] ;
        }) ;

        $response = $this->complete
        (
            $this->host( $this->documents() , $this->acceptingZitadel() , $edges ) ,
            [ self::POLICY_KEY , self::OTHER_KEY , self::THIRD_KEY ]
        ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [ self::SERVICE_KEY . '/' . self::THIRD_KEY ] , $attached ) ;
        $this->assertSame( [ 'Failed to attach policy ' . self::OTHER_KEY . ' to service ' . self::SERVICE_KEY . ': fictional edge failure' ] , $this->messages( LogLevel::WARNING ) ) ;
    }

    // ---------------------------------------------------------------- creation

    /**
     * Reached through reflection : `completeServiceCreation()` runs only once its callers checked the client.
     */
    public function testNoServiceIsCreatedWithoutAClient() :void
    {
        $host = $this->host( $this->documents() , null ) ;

        $this->assertNull( new ReflectionMethod( $host , 'createServiceInZitadel' )->invoke( $host , self::SERVICE_KEY , 'fictional-service' ) ) ;
    }

    public function testAProjectGrantRefusedRemovesTheMachineUserAndTheRow() :void
    {
        $model = $this->documentsMock() ;
        $model->expects( $this->once() )->method( 'delete' )->with( [ Arango::VALUE => self::SERVICE_KEY ] ) ;

        $zitadel = $this->zitadelMock( status : HttpStatusCode::FORBIDDEN ) ;
        $zitadel->method( 'createMachineUser'  )->willReturn( (object) [ Oihana::USER_ID => self::USER_ID ] ) ;
        $zitadel->method( 'grantUserOnProject' )->willReturn( null ) ;
        $zitadel->expects( $this->once()  )->method( 'deleteServiceAccount' )->with( self::USER_ID ) ;
        $zitadel->expects( $this->never() )->method( 'createUserKey' ) ;

        $response = $this->complete( $this->host( $model , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_GATEWAY , 'Zitadel refused the service creation' ) ;
        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::WARNING , 'project grant failed for "fictional-service" — rolling back machine user ' . self::USER_ID . ': HTTP 403' ) ;
    }

    public function testAUserKeyRefusedRemovesTheMachineUserAndTheRow() :void
    {
        $model = $this->documentsMock() ;
        $model->expects( $this->once() )->method( 'delete' )->with( [ Arango::VALUE => self::SERVICE_KEY ] ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->method( 'createMachineUser'  )->willReturn( (object) [ Oihana::USER_ID => self::USER_ID ] ) ;
        $zitadel->method( 'grantUserOnProject' )->willReturn( (object) [] ) ;
        $zitadel->method( 'createUserKey'      )->willReturn( null ) ;
        $zitadel->expects( $this->once() )->method( 'deleteServiceAccount' )->with( self::USER_ID ) ;

        $response = $this->complete( $this->host( $model , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_GATEWAY , 'Zitadel refused the service creation' ) ;
        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::WARNING , 'user key creation failed for "fictional-service" — rolling back machine user ' . self::USER_ID . ': HTTP unknown (transport failure)' ) ;
    }

    public function testACreationThatThrowsIsLoggedAndTheRowRemoved() :void
    {
        $model = $this->documentsMock() ;
        $model->expects( $this->once() )->method( 'delete' ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createMachineUser' )->willThrowException( new RuntimeException( 'fictional transport failure' ) ) ;

        $response = $this->complete( $this->host( $model , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_GATEWAY , 'Zitadel refused the service creation' ) ;
        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::WARNING , 'Zitadel Service Account creation failed: fictional transport failure' ) ;
    }

    public function testARowThatCannotBeRemovedAgainIsLoggedAsAnError() :void
    {
        $model = $this->documents() ;
        $model->method( 'delete' )->willThrowException( new RuntimeException( 'fictional write failure' ) ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createMachineUser' )->willReturn( null ) ;

        $response = $this->complete( $this->host( $model , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_GATEWAY , 'Zitadel refused the service creation' ) ;
        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::ERROR , '(' . self::SERVICE_KEY . ') Zitadel refused to create could not be deleted — it is left without a Zitadel account: fictional write failure' ) ;
    }

    // ---------------------------------------------------------------- keyfile

    /**
     * Without its connection settings the keyfile is served as Zitadel minted it, and the gap is logged.
     */
    public function testAKeyfileIsServedAsMintedWhenTheSettingsAreMissing() :void
    {
        $response = $this->complete( $this->host( $this->documents() , $this->acceptingZitadel() , settings : false ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        $keyfile = $this->decoded( $response )[ Output::RESULT ][ Service::KEYFILE ] ?? [] ;

        $this->assertSame( 'fictional-private-key' , $keyfile[ Keyfile::KEY ] ?? null ) ;
        $this->assertArrayNotHasKey( Keyfile::ISSUER , $keyfile ) ;
        $this->assertLogged( LogLevel::WARNING , 'issuer / apiBaseUrl / projectId missing' ) ;
    }

    /**
     * Reached through reflection : every caller hands over the keyfile Zitadel returned, never null.
     */
    public function testNoKeyfileIsNothingToEnrich() :void
    {
        $host = $this->host( $this->documents() , null ) ;

        $this->assertNull( new ReflectionMethod( $host , 'enrichKeyfile' )->invoke( $host , null ) ) ;
    }

    /**
     * Reached through reflection : `completeServiceCreation()` injects only a keyfile it holds.
     */
    public function testNoKeyfileLeavesTheResponseUntouched() :void
    {
        $host     = $this->host( $this->documents() , null ) ;
        $response = new Response() ;

        $this->assertSame( $response , new ReflectionMethod( $host , 'injectKeyfileInResponse' )->invoke( $host , $response , null ) ) ;
    }

    /**
     * Reached through reflection : a body that cannot be read is already refused by `completeServiceCreation()`.
     */
    public function testAResponseThatCannotBeReadIsReturnedUntouched() :void
    {
        $host = $this->host( $this->documents() , null ) ;

        $response = $this->createStub( ResponseInterface::class ) ;
        $response->method( 'getBody' )->willThrowException( new RuntimeException( 'fictional stream failure' ) ) ;

        $this->assertSame( $response , new ReflectionMethod( $host , 'injectKeyfileInResponse' )->invoke( $host , $response , [ Keyfile::KEY_ID => self::NEW_KEY_ID ] ) ) ;
    }

    // ---------------------------------------------------------------- rotation

    /**
     * Reached through reflection : `performKeyRotation()` checks the client before it rotates.
     */
    public function testNoKeyIsRotatedWithoutAClient() :void
    {
        $host = $this->host( $this->documents() , null ) ;

        $this->assertNull( new ReflectionMethod( $host , 'rotateServiceKey' )->invoke( $host , $this->service() ) ) ;
    }

    /**
     * The previous key Zitadel refuses to revoke stays valid beside the new one : logged, the new key served.
     */
    public function testAPreviousKeyZitadelRefusesToRevokeIsLoggedAndTheNewKeyServed() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;

        $zitadel = $this->zitadelMock( status : HttpStatusCode::INTERNAL_SERVER_ERROR ) ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->expects( $this->once() )->method( 'deleteUserKey' )->with( self::USER_ID , self::OLD_KEY_ID )->willReturn( false ) ;

        $response = $this->rotate( $this->host( $model , $zitadel ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( self::NEW_KEY_ID , $this->decoded( $response )[ Output::RESULT ][ Service::KEY_ID ] ?? null ) ;
        $this->assertFalse( $this->decoded( $response )[ Output::RESULT ][ ServicesController::PREVIOUS_KEY_REVOKED ] ?? null ) ;
        $this->assertLogged( LogLevel::WARNING , '(keyId: ' . self::OLD_KEY_ID . ') — it stays active beside the new one: HTTP 500' ) ;
    }

    /**
     * `clientId` mirrors `keyId` on the row : the answer says the same, not the one that was read before.
     */
    public function testARotationAnswersTheClientIdOfTheNewKey() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->method( 'deleteUserKey' )->willReturn( true ) ;

        $result = $this->decoded( $this->rotate( $this->host( $model , $zitadel ) ) )[ Output::RESULT ] ?? [] ;

        $this->assertSame( self::NEW_KEY_ID , $result[ Service::KEY_ID    ] ?? null ) ;
        $this->assertSame( self::NEW_KEY_ID , $result[ Service::CLIENT_ID ] ?? null ) ;
    }

    /**
     * Two rotations cross : the second one runs whole while the first one waits for its new key.
     */
    public function testTwoRotationsThatCrossLeaveOneKeyTheOneOfTheRow() :void
    {
        $row     = $this->service() ;
        $keys    = [ self::OLD_KEY_ID ] ;
        $minted  = 0 ;
        $crossed = null ;
        $host    = null ;

        $model = $this->documents() ;
        $model->method( 'get'    )->willReturnCallback( static fn() :object => clone $row ) ;
        $model->method( 'update' )->willReturnCallback( static function( array $init ) use ( $row ) :?object
        {
            if( $row->keyId !== $init[ Arango::BINDS ][ 'oldKeyId' ] )
            {
                return null ;
            }

            $row->keyId = $init[ Arango::DOC ][ Service::KEY_ID ] ;

            return clone $row ;
        }) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'listUserKeys'  )->willReturnCallback( static function() use ( &$keys ) :array { return array_map( static fn( string $id ) :object => (object) [ 'id' => $id ] , $keys ) ; } ) ;
        $zitadel->method( 'deleteUserKey' )->willReturnCallback( static function( string $userId , string $keyId ) use ( &$keys ) :bool { $keys = array_values( array_diff( $keys , [ $keyId ] ) ) ; return true ; } ) ;
        $zitadel->method( 'createUserKey' )->willReturnCallback( function() use ( &$keys , &$minted , &$crossed , &$host ) :object
        {
            $id     = 'fictional-key-' . ++$minted ;
            $keys[] = $id ;

            if( $minted === 1 )
            {
                $crossed = $this->rotate( $host ) ;
            }

            return (object) [ Service::KEY_ID => $id , Service::KEYFILE => [ Keyfile::KEY_ID => $id ] ] ;
        }) ;

        $host  = $this->host( $model , $zitadel ) ;
        $first = $this->rotate( $host ) ;

        $this->assertSame( HttpStatusCode::OK , $crossed?->getStatusCode() ) ;
        $this->assertRefusal( $first , HttpStatusCode::CONFLICT , ApiReason::SERVICE_KEY_CHANGED ) ;
        $this->assertSame( 'fictional-key-2' , $row->keyId ) ;
        $this->assertSame( [ 'fictional-key-2' ] , $keys ) ;
    }

    /**
     * The row is written only while it holds the key that was read, one rotation at a time.
     */
    public function testANewKeyIsRecordedOnlyOverTheOneThatWasRead() :void
    {
        $model = $this->documentsMock( $this->service() ) ;
        $model->expects( $this->once() )->method( 'update' )->willReturnCallback( function( array $init ) :object
        {
            $this->assertSame( [ 'doc.keyId == @oldKeyId' ]       , $init[ Arango::CONDITIONS ] ) ;
            $this->assertSame( [ 'oldKeyId' => self::OLD_KEY_ID ] , $init[ Arango::BINDS ] ) ;
            $this->assertTrue( $init[ Arango::OPTIONS ]->exclusive ) ;

            return $this->service() ;
        }) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->method( 'deleteUserKey' )->willReturn( true ) ;

        $response = $this->rotate( $this->host( $model , $zitadel ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertTrue( $this->decoded( $response )[ Output::RESULT ][ ServicesController::PREVIOUS_KEY_REVOKED ] ?? null ) ;
    }

    /**
     * A key left behind by a former rotation goes with the one of the row ; the list is read before the new key exists.
     */
    public function testEveryKeyListedBeforeTheNewOneIsDeleted() :void
    {
        $calls = [] ;
        $model = $this->documents( $this->service() ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'listUserKeys' )->willReturnCallback( static function() use ( &$calls ) :array
        {
            $calls[] = 'list' ;

            return [ (object) [ 'id' => self::FORGOTTEN_KEY_ID ] , (object) [ 'id' => self::OLD_KEY_ID ] , (object) [] ] ;
        }) ;
        $zitadel->method( 'createUserKey' )->willReturnCallback( function() use ( &$calls ) :object { $calls[] = 'create' ; return $this->mintedKey() ; } ) ;
        $zitadel->method( 'deleteUserKey' )->willReturnCallback( static function( string $userId , string $keyId ) use ( &$calls ) :bool { $calls[] = $keyId ; return true ; } ) ;

        $this->rotate( $this->host( $model , $zitadel ) ) ;

        $this->assertSame( [ 'list' , 'create' , self::OLD_KEY_ID , self::FORGOTTEN_KEY_ID ] , $calls ) ;
    }

    /**
     * One key that cannot be deleted stops neither the next one nor the answer.
     */
    public function testAKeyWhoseDeletionThrowsDoesNotStopTheNext() :void
    {
        $deleted = [] ;
        $model   = $this->documents( $this->service() ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->method( 'listUserKeys'  )->willReturn( [ (object) [ 'id' => self::FORGOTTEN_KEY_ID ] ] ) ;
        $zitadel->method( 'deleteUserKey' )->willReturnCallback( static function( string $userId , string $keyId ) use ( &$deleted ) :bool
        {
            if( $keyId === self::OLD_KEY_ID )
            {
                throw new RuntimeException( 'fictional transport failure' ) ;
            }

            $deleted[] = $keyId ;

            return true ;
        }) ;

        $response = $this->rotate( $this->host( $model , $zitadel ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertFalse( $this->decoded( $response )[ Output::RESULT ][ ServicesController::PREVIOUS_KEY_REVOKED ] ?? null ) ;
        $this->assertSame( [ self::FORGOTTEN_KEY_ID ] , $deleted ) ;
        $this->assertLogged( LogLevel::WARNING , 'it stays active beside the new one: fictional transport failure' ) ;
    }

    public function testAnEarlierKeyThatIsGoneAlreadyCountsAsDeleted() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;

        $zitadel = $this->zitadel( status : HttpStatusCode::NOT_FOUND ) ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->method( 'deleteUserKey' )->willReturn( false ) ;

        $response = $this->rotate( $this->host( $model , $zitadel ) ) ;

        $this->assertTrue( $this->decoded( $response )[ Output::RESULT ][ ServicesController::PREVIOUS_KEY_REVOKED ] ?? null ) ;
        $this->assertSame( [] , $this->messages( LogLevel::WARNING ) ) ;
    }

    /**
     * Without the list, a key left behind by a former rotation may still work : the answer never tells the contrary.
     */
    public function testAListZitadelRefusesLeavesTheKeyOfTheRowToDelete() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->method( 'listUserKeys'  )->willThrowException( new RuntimeException( 'fictional refusal' ) ) ;
        $zitadel->expects( $this->once() )->method( 'deleteUserKey' )->with( self::USER_ID , self::OLD_KEY_ID )->willReturn( true ) ;

        $response = $this->rotate( $this->host( $model , $zitadel ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertFalse( $this->decoded( $response )[ Output::RESULT ][ ServicesController::PREVIOUS_KEY_REVOKED ] ?? null ) ;
        $this->assertLogged( LogLevel::WARNING , 'could not be listed, only the one on its row is deleted: fictional refusal' ) ;
    }

    /**
     * The base wrote the key, and its answer was lost : the key is the one of the row, it is served.
     */
    public function testAKeyRecordedByAWriteWhoseAnswerWasLostIsServed() :void
    {
        $written = $this->service() ;

        $written->keyId = self::NEW_KEY_ID ;

        $model = $this->documents() ;
        $model->method( 'get'    )->willReturnOnConsecutiveCalls( $this->service() , $this->service() , $written ) ; // the owner, the key, then the row again
        $model->method( 'update' )->willThrowException( new RuntimeException( 'fictional lost answer' ) ) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->expects( $this->once() )->method( 'deleteUserKey' )->with( self::USER_ID , self::OLD_KEY_ID )->willReturn( true ) ;

        $response = $this->rotate( $this->host( $model , $zitadel ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( self::NEW_KEY_ID , $this->decoded( $response )[ Output::RESULT ][ Service::KEY_ID ] ?? null ) ;
    }

    public function testARowThatCannotBeReadAgainAnswers502AndTheNewKeyIsDeleted() :void
    {
        $reads = 0 ;
        $model = $this->documents() ;
        $model->method( 'update' )->willReturn( null ) ;
        $model->method( 'get'    )->willReturnCallback( function() use ( &$reads ) :object
        {
            return ++$reads <= 2 ? $this->service() : throw new RuntimeException( 'fictional read failure' ) ;
        }) ;

        $zitadel = $this->zitadelMock() ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->expects( $this->once() )->method( 'deleteUserKey' )->with( self::USER_ID , self::NEW_KEY_ID )->willReturn( true ) ;

        $response = $this->rotate( $this->host( $model , $zitadel ) ) ;

        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::WARNING , 'cannot be read again: fictional read failure' ) ;
    }

    public function testARotationThatThrowsAnswers502() :void
    {
        $model = $this->documentsMock( $this->service() ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createUserKey' )->willThrowException( new RuntimeException( 'fictional transport failure' ) ) ;

        $response = $this->rotate( $this->host( $model , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_GATEWAY , 'The key rotation failed, the previous key stays valid' ) ;
        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::WARNING , 'Zitadel keyfile rotation failed for "fictional-service": fictional transport failure' ) ;
    }

    /**
     * A new key that can be neither recorded nor deleted is logged with its id, so it can be removed by hand.
     */
    public function testANewKeyThatCannotBeDeletedEitherIsLoggedWithItsId() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->method( 'update' )->willThrowException( new RuntimeException( 'fictional write failure' ) ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->method( 'deleteUserKey' )->willThrowException( new RuntimeException( 'fictional transport failure' ) ) ;

        $response = $this->rotate( $this->host( $model , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_GATEWAY , 'The key rotation failed, the previous key stays valid' ) ;
        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::WARNING , '(fictional write failure ; fictional transport failure) — it could NOT be deleted on Zitadel (keyId: ' . self::NEW_KEY_ID . ')' ) ;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A Zitadel client accepting the three calls of a creation.
     */
    private function acceptingZitadel() :ZitadelClient&Stub
    {
        $zitadel = $this->zitadel() ;

        $zitadel->method( 'createMachineUser'  )->willReturn( (object) [ Oihana::USER_ID => self::USER_ID ] ) ;
        $zitadel->method( 'grantUserOnProject' )->willReturn( (object) [] ) ;
        $zitadel->method( 'createUserKey'      )->willReturn( $this->mintedKey() ) ;

        return $zitadel ;
    }

    /**
     * A failure : its status and its `details`.
     */
    private function assertFailure( ResponseInterface $response , int $status , string $details ) :void
    {
        $this->assertSame( $status , $response->getStatusCode() ) ;
        $this->assertSame( $details , $this->decoded( $response )[ Output::DETAILS ] ?? null ) ;
    }

    /**
     * A line of the given level contains the fragment.
     */
    private function assertLogged( string $level , string $fragment ) :void
    {
        foreach( $this->messages( $level ) as $message )
        {
            if( str_contains( $message , $fragment ) )
            {
                $this->addToAssertionCount( 1 ) ;
                return ;
            }
        }

        $this->fail( "no $level log line contains \"$fragment\"" ) ;
    }

    /**
     * No line of the given level was logged.
     */
    private function assertNotLogged( string $level ) :void
    {
        $this->assertSame( [] , $this->messages( $level ) ) ;
    }

    /**
     * Calls the protected end of a creation, as `post()` does after a successful insert.
     *
     * @param list<string> $policyKeys The policies to attach.
     */
    private function complete( ServicesController $host , array $policyKeys = [] ) :ResponseInterface
    {
        $created = json_encode
        ([
            Output::STATUS => 'success' ,
            Output::RESULT => [ Schema::_KEY => self::SERVICE_KEY , Schema::NAME => 'fictional-service' ] ,
        ]) ;

        $response = new ReflectionMethod( $host , 'completeServiceCreation' )->invoke
        (
            $host ,
            new ServerRequestFactory()->createServerRequest( 'POST' , '/services' ) ,
            new Response()->withBody( new StreamFactory()->createStream( (string) $created ) ) ,
            'fictional-service' ,
            $policyKeys
        ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        return $response ;
    }

    /**
     * The JSON body of a response, as an array.
     *
     * @return array<array-key, mixed>
     */
    private function decoded( ResponseInterface $response ) :array
    {
        $body = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $body ) ? $body : [] ;
    }

    /**
     * The services model, `get()` answering the given document ; null when it is missing, or when the test says what it answers.
     */
    private function documents( ?object $service = null ) :Documents&Stub
    {
        $model = static::getStubBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'delete' , 'get' , 'update' ] )
            ->getStub() ;

        if( $service !== null )
        {
            $model->method( 'get' )->willReturn( $service ) ;
        }

        return $model ;
    }

    /**
     * The services model, `get()` answering the given document, its calls counted by the test ; null as in {@see self::documents()}.
     */
    private function documentsMock( ?object $service = null ) :Documents&MockObject
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'delete' , 'get' , 'update' ] )
            ->getMock() ;

        if( $service !== null )
        {
            $model->method( 'get' )->willReturn( $service ) ;
        }

        return $model ;
    }

    /**
     * A `ServicesController` built without its constructor, the recording logger set.
     *
     * @param bool $settings Whether the connection settings of the keyfile are set.
     */
    private function host( Documents $model , ?ZitadelClient $zitadel , ?Edges $edges = null , bool $settings = true ) :ServicesController
    {
        $reflection = new ReflectionClass( ServicesController::class ) ;
        $host       = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'model'              )->setValue( $host , $model   ) ;
        $reflection->getProperty( 'zitadelClient'      )->setValue( $host , $zitadel ) ;
        $reflection->getProperty( 'serviceHasPolicies' )->setValue( $host , $edges   ) ;

        if( $settings )
        {
            $reflection->getProperty( 'apiBaseUrl'       )->setValue( $host , 'https://api.example.com'  ) ;
            $reflection->getProperty( 'zitadelIssuer'    )->setValue( $host , 'https://auth.example.com' ) ;
            $reflection->getProperty( 'zitadelProjectId' )->setValue( $host , self::PROJECT_ID           ) ;
        }

        $host->setLogger( $this->logger ) ;

        return $host ;
    }

    /**
     * The messages logged at the given level.
     *
     * @return list<string>
     */
    private function messages( string $level ) :array
    {
        return array_values( array_map
        (
            fn( array $line ) :string => $line[ 'message' ] ,
            array_filter( $this->logger->lines , fn( array $line ) :bool => $line[ 'level' ] === $level )
        )) ;
    }

    /**
     * A key as `ZitadelClient::createUserKey()` returns it.
     */
    private function mintedKey() :object
    {
        return (object)
        [
            Service::KEY_ID  => self::NEW_KEY_ID ,
            Service::KEYFILE =>
            [
                Keyfile::TYPE    => 'serviceaccount' ,
                Keyfile::KEY_ID  => self::NEW_KEY_ID ,
                Keyfile::KEY     => 'fictional-private-key' ,
                Keyfile::USER_ID => self::USER_ID ,
            ] ,
        ] ;
    }

    /**
     * Rotates the key of the service through the public route.
     */
    private function rotate( ServicesController $host ) :ResponseInterface
    {
        $response = $host->rotateKey
        (
            new ServerRequestFactory()->createServerRequest( 'POST' , '/services/' . self::SERVICE_KEY . '/rotate-key' ) ,
            new Response() ,
            [ Arango::ID => self::SERVICE_KEY ]
        ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        return $response ;
    }

    /**
     * A service document linked to Zitadel.
     */
    private function service() :object
    {
        return (object)
        [
            Schema::_KEY       => self::SERVICE_KEY ,
            Schema::NAME       => 'fictional-service' ,
            Schema::IDENTIFIER => self::USER_ID ,
            Service::KEY_ID    => self::OLD_KEY_ID ,
            Service::CLIENT_ID => self::OLD_KEY_ID ,
        ] ;
    }

    /**
     * A Zitadel client whose last refused call answered the given status.
     */
    private function zitadel( int $status = 0 ) :ZitadelClient&Stub
    {
        $zitadel = static::getStubBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods( self::ZITADEL_METHODS )
            ->getStub() ;

        $zitadel->method( 'getLastServiceErrorStatus' )->willReturn( $status ) ;
        $zitadel->method( 'getLastServiceErrorBody'   )->willReturn( null ) ;

        return $zitadel ;
    }

    /**
     * A Zitadel client whose last refused call answered the given status, its calls counted by the test.
     */
    private function zitadelMock( int $status = 0 ) :ZitadelClient&MockObject
    {
        $zitadel = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods( self::ZITADEL_METHODS )
            ->getMock() ;

        $zitadel->method( 'getLastServiceErrorStatus' )->willReturn( $status ) ;
        $zitadel->method( 'getLastServiceErrorBody'   )->willReturn( null ) ;

        return $zitadel ;
    }
}
