<?php

namespace tests\oihana\api\controllers\auth\traits;

use Exception;

use oihana\api\controllers\auth\traits\UsersProfileCreationTrait;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\clients\exceptions\enums\ErrorCode;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\exceptions\http\Error409;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use Psr\Log\LoggerInterface;

use ReflectionClass;

use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use tests\oihana\api\controllers\ControllerContainer;
use xyz\oihana\schema\auth\Role;
use xyz\oihana\schema\business\UserProfile;

/**
 * Named fixture exposing the trait's private helpers as public so the test
 * can drive them directly. Cf. the PHPUnit-friendly trait fixture pattern
 * used across the auth trait tests.
 *
 * It wires the profiles and people models and the `user_has_identity` edges,
 * and carries a `fail()` stub that keeps the details the trait failed with.
 */
class UsersProfileCreationFixture
{
    use UsersProfileCreationTrait
    {
        attachIdentity                 as public ;
        failWhenOwnerIsTaken           as public ;
        initializeUsersProfileCreation as public ;
        resolveProfile                 as public ;
        resolveProfileRoleKey          as public ;
    }

    /**
     * Wires the models the trait reads.
     */
    public function __construct
    (
        ?Documents $userProfilesModel = null ,
        ?Documents $peopleModel       = null ,
        ?Edges     $userHasIdentity   = null ,
    )
    {
        $this->userProfilesModel = $userProfilesModel ;
        $this->peopleModel       = $peopleModel ;
        $this->userHasIdentity   = $userHasIdentity ;
    }

    /**
     * The details the trait failed with.
     */
    public ?string $failedDetails = null ;

    /**
     * The logger of the host class.
     */
    public ?LoggerInterface $logger = null ;

    /**
     * What the trait added to the response it failed with.
     *
     * @var array<string, mixed>
     */
    public array $failedOptions = [] ;

    /**
     * Keeps the details and the options the trait failed with, and answers a response carrying the status.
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
 * Covers the profile-based path of `POST /users` :
 *
 * - {@see UsersProfileCreationTrait::resolveProfileRoleKey()} — the
 *   normalization that recovers the scalar role `_key` whatever shape the
 *   profiles model projects `role` in (raw string when the JOIN misses, a Role
 *   object, or a one-element list when the JOIN matches) ;
 * - {@see UsersProfileCreationTrait::resolveProfile()} — a profile and its
 *   owner go together, the profile must exist and carry a role, the owner must
 *   exist and be of the type the profile expects ; every refusal is a 422 ;
 * - {@see UsersProfileCreationTrait::failWhenOwnerIsTaken()} — an owner who
 *   already has an account is refused, a 409 ;
 * - {@see UsersProfileCreationTrait::attachIdentity()} — the owner is linked
 *   as the account's business identity, and a link refused because they were
 *   taken meanwhile leaves the account without identity ;
 * - the resolution of the three dependencies from the init.
 */
#[CoversTrait( UsersProfileCreationTrait::class )]
class UsersProfileCreationTraitTest extends TestCase
{
    private function fixture() :UsersProfileCreationFixture
    {
        return new UsersProfileCreationFixture() ;
    }

    // =========================================================================
    // resolveProfileRoleKey
    // =========================================================================

    public function testReturnsScalarStringUnchanged() :void
    {
        $this->assertSame( 'editor' , $this->fixture()->resolveProfileRoleKey( 'editor' ) ) ;
    }

    public function testReturnsNullForEmptyOrNonString() :void
    {
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( '' ) ) ;
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( null ) ) ;
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( [] ) ) ;
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( 42 ) ) ;
    }

    public function testRecoversKeyFromJoinedObject() :void
    {
        $role = (object) [ '_key' => 'editor' , 'name' => 'Editor' , Role::LEVEL => 10 ] ;

        $this->assertSame( 'editor' , $this->fixture()->resolveProfileRoleKey( $role ) ) ;
    }

    public function testRecoversKeyFromOneElementObjectList() :void
    {
        $role = [ (object) [ '_key' => 'editor' , 'name' => 'Editor' ] ] ;

        $this->assertSame( 'editor' , $this->fixture()->resolveProfileRoleKey( $role ) ) ;
    }

    public function testRecoversKeyFromOneElementArrayList() :void
    {
        $role = [ [ '_key' => 'editor' , 'name' => 'Editor' ] ] ;

        $this->assertSame( 'editor' , $this->fixture()->resolveProfileRoleKey( $role ) ) ;
    }

    public function testReturnsNullWhenJoinedShapeHasNoUsableKey() :void
    {
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( (object) [ 'name' => 'Editor' ] ) ) ;
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( [ (object) [ '_key' => '' ] ] ) ) ;
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( [ [ 'name' => 'Editor' ] ] ) ) ;
    }

    // =========================================================================
    // resolveProfile
    // =========================================================================

    public function testABodyWithoutProfileNorOwnerIsARegularCreation() :void
    {
        $this->assertSame( [ null , null , null ] , $this->resolve( [ 'email' => 'alice@example.com' ] ) ) ;
        $this->assertSame( [ null , null , null ] , $this->fixture()->resolveProfile( 'not an array' , $this->makeRequest() , $this->makeResponse() ) ) ;
    }

    public function testAProfileWithoutOwnerIsRefused() :void
    {
        $this->assertRefused( $this->fixture() , [ UsersProfileCreationFixture::PROFILE_KEY => 'seller' ] , '"profile" and "owner" must be provided together.' , ApiReason::PROFILE_OWNER_REQUIRED ) ;
    }

    public function testAnOwnerWithoutProfileIsRefused() :void
    {
        $this->assertRefused( $this->fixture() , [ UsersProfileCreationFixture::OWNER_KEY => 'person-alice' ] , '"profile" and "owner" must be provided together.' , ApiReason::PROFILE_OWNER_REQUIRED ) ;
    }

    public function testAnUnknownProfileIsRefused() :void
    {
        $fixture = new UsersProfileCreationFixture( $this->modelServing( null ) , $this->modelServing( $this->alice() ) ) ;

        $this->assertRefused( $fixture , $this->profileBody() , 'Profile "seller" not found.' , ApiReason::PROFILE_UNKNOWN ) ;
    }

    public function testAProfileWithoutRoleIsRefused() :void
    {
        $fixture = new UsersProfileCreationFixture( $this->modelServing( (object) [ UserProfile::EXPECTED_TYPE => 'Employee' ] ) , $this->modelServing( $this->alice() ) ) ;

        $this->assertRefused( $fixture , $this->profileBody() , 'Profile "seller" has no role to assign.' , ApiReason::PROFILE_WITHOUT_ROLE ) ;
    }

    public function testAnUnknownOwnerIsRefused() :void
    {
        $fixture = new UsersProfileCreationFixture( $this->modelServing( $this->sellerProfile() ) , $this->modelServing( null ) ) ;

        $this->assertRefused( $fixture , $this->profileBody() , 'Owner "person-alice" not found.' , ApiReason::PROFILE_OWNER_UNKNOWN ) ;
    }

    public function testAnOwnerOfAnotherTypeIsRefused() :void
    {
        $fixture = new UsersProfileCreationFixture( $this->modelServing( $this->sellerProfile() ) , $this->modelServing( (object) [ 'additionalType' => 'Customer' ] ) ) ;

        $this->assertRefused( $fixture , $this->profileBody() , 'Owner "person-alice" is not a "Employee".' , ApiReason::PROFILE_OWNER_MISMATCH , [ ApiRefusalField::EXPECTED_TYPE => 'Employee' ] ) ;
    }

    public function testTheProfileGivesTheRoleAndTheOwnerToLink() :void
    {
        $profiles = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;
        $people   = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;

        $profiles->expects( $this->once() )->method( 'get' )->with([ Arango::VALUE => 'seller' ])->willReturn( $this->sellerProfile() ) ;
        $people  ->expects( $this->once() )->method( 'get' )->with([ Arango::VALUE => 'person-alice' ])->willReturn( $this->alice() ) ;

        $this->assertSame
        (
            [ [ 'role-seller' ] , 'person-alice' , null ] ,
            new UsersProfileCreationFixture( $profiles , $people )->resolveProfile( $this->profileBody() , $this->makeRequest() , $this->makeResponse() )
        ) ;
    }

    public function testAProfileWithoutExpectedTypeAcceptsAnyOwner() :void
    {
        $fixture = new UsersProfileCreationFixture( $this->modelServing( (object) [ 'role' => 'role-seller' ] ) , $this->modelServing( (object) [] ) ) ;

        $this->assertSame( [ [ 'role-seller' ] , 'person-alice' , null ] , $this->resolve( $this->profileBody() , $fixture ) ) ;
    }

    // =========================================================================
    // attachIdentity
    // =========================================================================

    public function testTheOwnerIsLinkedAsTheBusinessIdentity() :void
    {
        $edges = $this->userHasIdentityMock() ;

        $edges->expects( $this->once() )->method( 'insertEdge' )->with( 'alice-key' , 'person-alice' ) ;

        new UsersProfileCreationFixture( userHasIdentity: $edges )->attachIdentity( 'alice-key' , 'person-alice' ) ;
    }

    /**
     * The account is already made when the link is refused : it stays, and the log tells it has no identity.
     */
    #[DataProvider( 'takenMeanwhile' )]
    public function testAnOwnerTakenMeanwhileLeavesTheAccountWithoutIdentity( Exception $exception ) :void
    {
        $edges  = $this->userHasIdentityMock() ;
        $logger = $this->createMock( LoggerInterface::class ) ;

        $edges ->expects( $this->once() )->method( 'insertEdge' )->willThrowException( $exception ) ;
        $logger->expects( $this->once() )->method( 'warning' )->with( $this->stringContains( '"alice-key" is created without identity' ) ) ;

        $fixture         = new UsersProfileCreationFixture( userHasIdentity: $edges ) ;
        $fixture->logger = $logger ;

        $fixture->attachIdentity( 'alice-key' , 'person-alice' ) ;
    }

    /**
     * The two ways a link is refused : by the model, and by the unique index.
     *
     * @return array<string, array{0: Exception}>
     */
    public static function takenMeanwhile() :array
    {
        return
        [
            'by the model' => [ new Error409( 'Conflict' ) ] ,
            'by the index' => [ new ArangoException( 'unique constraint violated' , ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED , HttpStatusCode::CONFLICT ) ] ,
        ] ;
    }

    public function testAnotherFailureOfTheBaseIsNotHidden() :void
    {
        $edges = $this->userHasIdentityMock() ;

        $edges->expects( $this->once() )->method( 'insertEdge' )->willThrowException( new ArangoException( 'The base is away' ) ) ;

        $this->expectException( ArangoException::class ) ;
        $this->expectExceptionMessage( 'The base is away' ) ;

        new UsersProfileCreationFixture( userHasIdentity: $edges )->attachIdentity( 'alice-key' , 'person-alice' ) ;
    }

    public function testWithoutTheEdgesNothingIsLinked() :void
    {
        $fixture = $this->fixture() ;

        $fixture->attachIdentity( 'alice-key' , 'person-alice' ) ;

        $this->assertNull( $fixture->failedDetails ) ;
    }

    // =========================================================================
    // failWhenOwnerIsTaken
    // =========================================================================

    public function testAnOwnerWhoHasAnAccountIsRefused() :void
    {
        $fixture  = new UsersProfileCreationFixture( userHasIdentity: $this->identityHolding( true ) ) ;
        $response = $fixture->failWhenOwnerIsTaken( 'person-alice' , $this->makeRequest() , $this->makeResponse() ) ;

        $this->assertSame( HttpStatusCode::CONFLICT , $response?->getStatusCode() ) ;
        $this->assertSame( 'Owner "person-alice" is already the identity of another account.' , $fixture->failedDetails ) ;
        $this->assertSame( [ Output::REASON => ApiReason::IDENTITY_ALREADY_TAKEN ] , $fixture->failedOptions ) ;
    }

    public function testAFreeOwnerIsNotRefused() :void
    {
        $this->assertNull( new UsersProfileCreationFixture( userHasIdentity: $this->identityHolding( false ) )->failWhenOwnerIsTaken( 'person-alice' , $this->makeRequest() , $this->makeResponse() ) ) ;
    }

    public function testWithoutOwnerOrEdgesNobodyIsRefused() :void
    {
        $this->assertNull( new UsersProfileCreationFixture( userHasIdentity: $this->identityHolding( true ) )->failWhenOwnerIsTaken( null , $this->makeRequest() , $this->makeResponse() ) ) ;
        $this->assertNull( $this->fixture()->failWhenOwnerIsTaken( 'person-alice' , $this->makeRequest() , $this->makeResponse() ) ) ;
    }

    // =========================================================================
    // initializeUsersProfileCreation
    // =========================================================================

    public function testTheDependenciesAreResolvedFromTheContainer() :void
    {
        $profiles = $this->modelServing( null ) ;
        $people   = $this->modelServing( null ) ;
        $edges    = new ReflectionClass( Edges::class )->newInstanceWithoutConstructor() ;

        $container = ControllerContainer::create
        ([
            'profiles' => $profiles ,
            'people'   => $people ,
            'identity' => $edges ,
        ]) ;

        $fixture = $this->fixture() ;

        $this->assertSame
        (
            $fixture ,
            $fixture->initializeUsersProfileCreation
            (
                [
                    UsersProfileCreationFixture::USER_PROFILES_MODEL => 'profiles' ,
                    UsersProfileCreationFixture::PEOPLE_MODEL        => 'people' ,
                    UsersProfileCreationFixture::USER_HAS_IDENTITY   => 'identity' ,
                ] ,
                $container
            )
        ) ;

        $properties = new ReflectionClass( $fixture ) ;

        $this->assertSame( $profiles , $properties->getProperty( 'userProfilesModel' )->getValue( $fixture ) ) ;
        $this->assertSame( $people   , $properties->getProperty( 'peopleModel'       )->getValue( $fixture ) ) ;
        $this->assertSame( $edges    , $properties->getProperty( 'userHasIdentity'   )->getValue( $fixture ) ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * The person Alice, an employee.
     */
    private function alice() :object
    {
        return (object) [ 'additionalType' => 'Employee' ] ;
    }

    /**
     * Asserts the body is refused with a 422, the given details, reason and values.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $values
     */
    private function assertRefused( UsersProfileCreationFixture $fixture , array $body , string $details , string $reason , array $values = [] ) :void
    {
        [ $roleKeys , $ownerKey , $error ] = $this->resolve( $body , $fixture ) ;

        $this->assertNull( $roleKeys ) ;
        $this->assertNull( $ownerKey ) ;
        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $error?->getStatusCode() ) ;
        $this->assertSame( $details , $fixture->failedDetails ) ;
        $this->assertSame( [ Output::REASON => $reason , ...$values ] , $fixture->failedOptions ) ;
    }

    /**
     * The `user_has_identity` edges, where every person has an account, or none.
     */
    private function identityHolding( bool $taken ) :Edges
    {
        $edges = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'existEdgeTo' ])->getStub() ;

        $edges->method( 'existEdgeTo' )->willReturn( $taken ) ;

        return $edges ;
    }

    private function makeRequest() :Request
    {
        return new ServerRequestFactory()->createServerRequest( 'POST' , '/users' ) ;
    }

    private function makeResponse() :Response
    {
        return new ResponseFactory()->createResponse() ;
    }

    /**
     * A model serving the given document, whatever is asked.
     */
    private function modelServing( ?object $document ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturn( $document ) ;

        return $model ;
    }

    /**
     * The body of a creation from the `seller` profile, owned by Alice.
     *
     * @return array<string, string>
     */
    private function profileBody() :array
    {
        return
        [
            UsersProfileCreationFixture::PROFILE_KEY => 'seller' ,
            UsersProfileCreationFixture::OWNER_KEY   => 'person-alice' ,
        ] ;
    }

    /**
     * Resolves the profile of the given body.
     *
     * @param array<string, mixed> $body
     *
     * @return array{0: array<string>|null, 1: string|null, 2: Response|null}
     */
    private function resolve( array $body , ?UsersProfileCreationFixture $fixture = null ) :array
    {
        return ( $fixture ?? $this->fixture() )->resolveProfile( $body , $this->makeRequest() , $this->makeResponse() ) ;
    }

    /**
     * The `seller` profile as the profiles model projects it : its role joined, an employee expected.
     */
    private function sellerProfile() :object
    {
        return (object) [ UserProfile::ROLE => [ (object) [ '_key' => 'role-seller' ] ] , UserProfile::EXPECTED_TYPE => 'Employee' ] ;
    }

    /**
     * A `user_has_identity` edges mock on which the test sets its own expectation.
     */
    private function userHasIdentityMock() :Edges
    {
        return $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'insertEdge' ])->getMock() ;
    }
}
