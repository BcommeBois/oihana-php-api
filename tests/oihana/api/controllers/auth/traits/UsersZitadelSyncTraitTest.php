<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\UsersZitadelSyncTrait;
use oihana\api\enums\ApiReason;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use RuntimeException;

use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use tests\oihana\api\middlewares\RecordingLogger;

/**
 * Named fixture exposing the two Zitadel synchronisation steps of
 * {@see UsersZitadelSyncTrait}, with the client and the logger they read, and
 * a `fail()` stub that keeps what the trait failed with.
 */
class UsersZitadelSyncFixture
{
    use UsersZitadelSyncTrait
    {
        enrichWithZitadel     as public ;
        syncIdentityToZitadel as public ;
    }

    /**
     * Wires the Zitadel client and the logger the trait reads.
     */
    public function __construct
    (
        public ?ZitadelClient   $zitadelClient = null ,
        public ?LoggerInterface $logger        = null ,
    )
    {}

    /**
     * The details the trait failed with.
     */
    public ?string $failedDetails = null ;

    /**
     * The options the trait failed with.
     *
     * @var array<string, mixed>
     */
    public array $failedOptions = [] ;

    /**
     * Keeps what the trait failed with, and answers a response carrying the status.
     *
     * @param array<string, mixed> $options
     */
    public function fail
    (
        ?Request  $request          ,
        ?Response $response         ,
        ?int      $code     = null  ,
        ?string   $details  = null  ,
        array     $options  = []
    )
    :?Response
    {
        $this->failedDetails = $details ;
        $this->failedOptions = $options ;

        return $response?->withStatus( $code ?? 500 ) ;
    }
}

/**
 * Essays the two OIDC synchronisation steps of the user lifecycle on their own.
 *
 * On creation, the request body is enriched with the Zitadel user id — found by
 * email or freshly created — and a creation Zitadel gives no id to is flagged
 * as refused. On update, a name change is pushed to the Zitadel profile first,
 * and every path that must not touch Arango (no client, a refusal, a failure)
 * answers an error response ; every path that needs no Zitadel call answers `null`.
 */
#[CoversTrait( UsersZitadelSyncTrait::class )]
class UsersZitadelSyncTraitTest extends TestCase
{
    // =========================================================================
    // enrichWithZitadel
    // =========================================================================

    public function testNothingIsEnrichedWithoutAClientOrARequest() :void
    {
        $request = $this->creationRequest( [ Schema::EMAIL => 'alice@example.com' ] ) ;

        $this->assertSame( [ $request , null , false ] , new UsersZitadelSyncFixture()->enrichWithZitadel( $request ) ) ;
        $this->assertSame( [ null , null , false ] , new UsersZitadelSyncFixture( $this->silentClient() )->enrichWithZitadel( null ) ) ;
    }

    public function testABodyThatIsNotAnArrayIsLeftAlone() :void
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/users' ) ;

        $this->assertSame( [ $request , null , false ] , new UsersZitadelSyncFixture( $this->silentClient() )->enrichWithZitadel( $request ) ) ;
    }

    public function testAnIdentifierAlreadyGivenIsKept() :void
    {
        $request = $this->creationRequest( [ Schema::EMAIL => 'alice@example.com' , Schema::IDENTIFIER => 'zid-alice' ] ) ;

        $this->assertSame( [ $request , null , false ] , new UsersZitadelSyncFixture( $this->silentClient() )->enrichWithZitadel( $request ) ) ;
    }

    /**
     * A body without email asks Zitadel nothing : it is left to the model validation.
     */
    public function testABodyWithoutEmailAsksZitadelNothing() :void
    {
        $request = $this->creationRequest( [ Schema::GIVEN_NAME => 'Alice' ] ) ;

        $this->assertSame( [ $request , null , false ] , new UsersZitadelSyncFixture( $this->silentClient() )->enrichWithZitadel( $request ) ) ;
    }

    public function testAMatchWithoutIdIsFlaggedAndWarned() :void
    {
        $client = $this->clientMock() ;

        $client->expects( $this->once() )->method( 'findUserByEmail' )->willReturn( (object) [ 'state' => 'USER_STATE_ACTIVE' ] ) ;
        $client->expects( $this->never() )->method( 'createUser' ) ;

        $logger  = new RecordingLogger() ;
        $request = $this->creationRequest( [ Schema::EMAIL => 'bob@example.com' ] ) ;

        $this->assertSame( [ $request , null , true ] , new UsersZitadelSyncFixture( $client , $logger )->enrichWithZitadel( $request ) ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertStringContainsString( 'findUserByEmail(bob@example.com) returned a payload without an id' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    public function testAFreshAccountIsCreatedWithAVerifiedEmail() :void
    {
        $client = $this->clientMock() ;

        $client->expects( $this->once() )->method( 'findUserByEmail' )->with( 'alice@example.com' )->willReturn( null ) ;
        $client->expects( $this->once() )
               ->method( 'createUser' )
               ->with( 'alice@example.com' , 'Alice' , 'Martin' , true )
               ->willReturn( (object) [ 'userId' => 'zid-alice' ] ) ;

        [ $enriched , $state , $refused ] = new UsersZitadelSyncFixture( $client )->enrichWithZitadel
        (
            $this->creationRequest( [ Schema::EMAIL => 'alice@example.com' , Schema::GIVEN_NAME => 'Alice' , Schema::FAMILY_NAME => 'Martin' ] )
        ) ;

        $this->assertSame( 'zid-alice' , $enriched?->getParsedBody()[ Schema::IDENTIFIER ] ?? null ) ;
        $this->assertNull( $state ) ;
        $this->assertFalse( $refused ) ;
    }

    /**
     * The v2 create-response shape (`userId`) is read on a search result too.
     */
    public function testAMatchCarryingAUserIdIsLinked() :void
    {
        $client = $this->clientMock() ;

        $client->expects( $this->once() )->method( 'findUserByEmail' )->willReturn( (object) [ 'userId' => 'zid-bob' ] ) ;
        $client->expects( $this->never() )->method( 'createUser' ) ;

        [ $enriched , $state , $refused ] = new UsersZitadelSyncFixture( $client )->enrichWithZitadel( $this->creationRequest( [ Schema::EMAIL => 'bob@example.com' ] ) ) ;

        $this->assertSame( 'zid-bob' , $enriched?->getParsedBody()[ Schema::IDENTIFIER ] ?? null ) ;
        $this->assertSame( '' , $state ) ;
        $this->assertFalse( $refused ) ;
    }

    public function testACreationZitadelRefusesIsFlaggedAndWarned() :void
    {
        $client = $this->clientMock() ;

        $client->expects( $this->once() )->method( 'findUserByEmail' )->willReturn( null ) ;
        $client->expects( $this->once() )->method( 'createUser' )->willReturn( null ) ;

        $logger  = new RecordingLogger() ;
        $request = $this->creationRequest( [ Schema::EMAIL => 'alice@example.com' ] ) ;

        $this->assertSame( [ $request , null , true ] , new UsersZitadelSyncFixture( $client , $logger )->enrichWithZitadel( $request ) ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertStringContainsString( 'createUser(alice@example.com) returned null' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    // =========================================================================
    // syncIdentityToZitadel : no Zitadel call
    // =========================================================================

    public function testABodyThatIsNotAnArrayOrNoTargetNeedsNoSync() :void
    {
        $fixture = new UsersZitadelSyncFixture( $this->silentClient() ) ;

        $this->assertNull( $fixture->syncIdentityToZitadel( $this->updateRequest() , $this->makeResponse() , 'Alice' , $this->linkedUser() ) ) ;
        $this->assertNull( $fixture->syncIdentityToZitadel( $this->updateRequest() , $this->makeResponse() , [ Schema::GIVEN_NAME => 'Alicia' ] , null ) ) ;
    }

    public function testABodyWithoutNamesNeedsNoSync() :void
    {
        $this->assertNull( $this->syncWith( [ 'description' => 'Editor' ] ) ) ;
    }

    /**
     * An invalid name is left to the model validation, which answers its own 422.
     */
    public function testAnInvalidNameIsLeftToTheValidation() :void
    {
        $this->assertNull( $this->syncWith( [ Schema::GIVEN_NAME  => '' ] ) ) ;
        $this->assertNull( $this->syncWith( [ Schema::FAMILY_NAME => str_repeat( 'a' , 101 ) ] ) ) ;
        $this->assertNull( $this->syncWith( [ Schema::FAMILY_NAME => 42 ] ) ) ;
    }

    public function testUnchangedNamesNeedNoSync() :void
    {
        $this->assertNull( $this->syncWith( [ Schema::GIVEN_NAME => 'Alice' , Schema::FAMILY_NAME => 'Martin' ] ) ) ;
    }

    // =========================================================================
    // syncIdentityToZitadel : Zitadel call
    // =========================================================================

    /**
     * Both names are sent together, the unchanged one read from the current user.
     */
    public function testAChangedNameIsPushedWithTheOtherOne() :void
    {
        $client = $this->clientMock() ;

        $client->expects( $this->once() )
               ->method( 'updateUserProfile' )
               ->with( 'zid-alice' , 'Alice' , 'Durand' )
               ->willReturn( [ ZitadelOutput::SUCCESS => true , ZitadelOutput::STATUS => 200 ] ) ;

        $this->assertNull( $this->syncWith( [ Schema::FAMILY_NAME => 'Durand' ] , $client ) ) ;
    }

    public function testAGivenNameChangeKeepsTheCurrentFamilyName() :void
    {
        $client = $this->clientMock() ;

        $client->expects( $this->once() )
               ->method( 'updateUserProfile' )
               ->with( 'zid-alice' , 'Alicia' , 'Martin' )
               ->willReturn( [ ZitadelOutput::SUCCESS => true ] ) ;

        $this->assertNull( $this->syncWith( [ Schema::GIVEN_NAME => 'Alicia' ] , $client ) ) ;
    }

    public function testALinkedUserWithoutAClientAnswers503() :void
    {
        $fixture = new UsersZitadelSyncFixture() ;
        $denied  = $fixture->syncIdentityToZitadel( $this->updateRequest() , $this->makeResponse() , [ Schema::GIVEN_NAME => 'Alicia' ] , $this->linkedUser() ) ;

        $this->assertSame( HttpStatusCode::SERVICE_UNAVAILABLE , $denied?->getStatusCode() ) ;
        $this->assertSame( [ Output::REASON => ApiReason::ZITADEL_NOT_CONFIGURED ] , $fixture->failedOptions ) ;
    }

    public function testAnUnlinkedUserIsRenamedInArangoAlone() :void
    {
        $fixture = new UsersZitadelSyncFixture( $this->silentClient() ) ;

        $this->assertNull( $fixture->syncIdentityToZitadel( $this->updateRequest() , $this->makeResponse() , [ Schema::GIVEN_NAME => 'Alicia' ] , (object) [ Schema::GIVEN_NAME => 'Alice' ] ) ) ;
    }

    public function testAZitadelFailureAnswers502() :void
    {
        $client = $this->clientMock() ;

        $client->expects( $this->once() )->method( 'updateUserProfile' )->willThrowException( new RuntimeException( 'timeout' ) ) ;

        $fixture = new UsersZitadelSyncFixture( $client ) ;
        $denied  = $fixture->syncIdentityToZitadel( $this->updateRequest() , $this->makeResponse() , [ Schema::GIVEN_NAME => 'Alicia' ] , $this->linkedUser() ) ;

        $this->assertSame( HttpStatusCode::BAD_GATEWAY , $denied?->getStatusCode() ) ;
        $this->assertSame( 'Zitadel profile sync failed: timeout' , $fixture->failedDetails ) ;
        $this->assertSame( [ Output::REASON => ApiReason::ZITADEL_SYNC_FAILED ] , $fixture->failedOptions ) ;
    }

    public function testAZitadelRefusalAnswers502WithItsStatus() :void
    {
        $client = $this->clientMock() ;

        $client->expects( $this->once() )
               ->method( 'updateUserProfile' )
               ->willReturn( [ ZitadelOutput::SUCCESS => false , ZitadelOutput::STATUS => 400 ] ) ;

        $fixture = new UsersZitadelSyncFixture( $client ) ;
        $denied  = $fixture->syncIdentityToZitadel( $this->updateRequest() , $this->makeResponse() , [ Schema::GIVEN_NAME => 'Alicia' ] , $this->linkedUser() ) ;

        $this->assertSame( HttpStatusCode::BAD_GATEWAY , $denied?->getStatusCode() ) ;
        $this->assertSame( 'Zitadel profile sync failed (status 400)' , $fixture->failedDetails ) ;
        $this->assertSame( [ Output::REASON => ApiReason::ZITADEL_SYNC_FAILED ] , $fixture->failedOptions ) ;
    }

    public function testARefusalWithoutStatusSaysSo() :void
    {
        $client = $this->clientMock() ;

        $client->expects( $this->once() )->method( 'updateUserProfile' )->willReturn( [] ) ;

        $fixture = new UsersZitadelSyncFixture( $client ) ;

        $fixture->syncIdentityToZitadel( $this->updateRequest() , $this->makeResponse() , [ Schema::GIVEN_NAME => 'Alicia' ] , $this->linkedUser() ) ;

        $this->assertSame( 'Zitadel profile sync failed (status ?)' , $fixture->failedDetails ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A Zitadel client mock on which the test sets its own expectations.
     */
    private function clientMock() :ZitadelClient
    {
        return $this->getMockBuilder( ZitadelClient::class )
                    ->disableOriginalConstructor()
                    ->onlyMethods([ 'findUserByEmail' , 'createUser' , 'updateUserProfile' ])
                    ->getMock() ;
    }

    /**
     * A creation request carrying the given body.
     *
     * @param array<string, mixed> $body
     */
    private function creationRequest( array $body ) :Request
    {
        return new ServerRequestFactory()->createServerRequest( 'POST' , '/users' )->withParsedBody( $body ) ;
    }

    /**
     * The user Alice Martin, linked to Zitadel.
     */
    private function linkedUser() :object
    {
        return (object)
        [
            Schema::GIVEN_NAME  => 'Alice' ,
            Schema::FAMILY_NAME => 'Martin' ,
            Schema::IDENTIFIER  => 'zid-alice' ,
        ] ;
    }

    private function makeResponse() :Response
    {
        return new ResponseFactory()->createResponse() ;
    }

    /**
     * A Zitadel client that must never be called.
     */
    private function silentClient() :ZitadelClient
    {
        $client = $this->clientMock() ;

        $client->expects( $this->never() )->method( 'findUserByEmail' ) ;
        $client->expects( $this->never() )->method( 'createUser' ) ;
        $client->expects( $this->never() )->method( 'updateUserProfile' ) ;

        return $client ;
    }

    /**
     * Runs the name sync of an update of Alice carrying the given body.
     *
     * @param array<string, mixed> $body
     */
    private function syncWith( array $body , ?ZitadelClient $client = null ) :?Response
    {
        return new UsersZitadelSyncFixture( $client ?? $this->silentClient() )->syncIdentityToZitadel
        (
            $this->updateRequest() ,
            $this->makeResponse()  ,
            $body ,
            $this->linkedUser()
        ) ;
    }

    private function updateRequest() :Request
    {
        return new ServerRequestFactory()->createServerRequest( 'PATCH' , '/users/alice-key' ) ;
    }
}
