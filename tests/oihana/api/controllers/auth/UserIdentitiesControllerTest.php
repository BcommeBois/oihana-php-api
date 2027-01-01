<?php

namespace tests\oihana\api\controllers\auth ;

use Closure ;

use oihana\api\controllers\auth\UserIdentitiesController ;
use oihana\api\enums\ApiReason ;
use oihana\api\enums\ApiRefusalField ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\controllers\EdgesController ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\exceptions\http\Error409 ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\http\RefusalAssertionTrait ;

use xyz\oihana\schema\auth\Role ;
use xyz\oihana\schema\auth\User ;

/**
 * Tests the rules an account and its business identities keep : an account below the caller, one identity of each type, one account
 * for each person.
 *
 * The links are held in memory, so that a request sees what the ones before it wrote — and what another one writes meanwhile.
 */
#[CoversClass( UserIdentitiesController::class )]
class UserIdentitiesControllerTest extends TestCase
{
    use RefusalAssertionTrait ;

    /**
     * The type of a salesperson.
     */
    private const string SELLER = 'https://schema.example.com/Seller' ;

    /**
     * The type of a contact of a customer.
     */
    private const string CONTACT = 'https://schema.example.com/Contact' ;

    /**
     * The accounts.
     */
    private const string PAUL = '1' ;
    private const string LEA  = '2' ;

    /**
     * The persons : two salespersons, two contacts, one without a type, one of both types.
     */
    private const string SELLER_PAUL  = '10' ;
    private const string SELLER_KARIM = '11' ;
    private const string CONTACT_ONE  = '20' ;
    private const string CONTACT_TWO  = '21' ;
    private const string UNTYPED      = '30' ;
    private const string UNTYPED_TWO  = '31' ;
    private const string BOTH         = '40' ;

    /**
     * The level of the accounts.
     *
     * @var array<string, int>
     */
    private array $levels = [ self::PAUL => 10 , self::LEA => 100 ] ;

    /**
     * The links, as `[ account , person ]`.
     *
     * @var list<array{0: string, 1: string}>
     */
    private array $links = [] ;

    /**
     * What another request does right before the link is written.
     */
    private ?Closure $meanwhile = null ;

    /**
     * The types of the persons.
     *
     * @var array<string, mixed>
     */
    private array $types =
    [
        self::SELLER_PAUL  => self::SELLER ,
        self::SELLER_KARIM => self::SELLER ,
        self::CONTACT_ONE  => self::CONTACT ,
        self::CONTACT_TWO  => self::CONTACT ,
        self::UNTYPED      => null ,
        self::UNTYPED_TWO  => null ,
        self::BOTH         => [ self::CONTACT , self::SELLER ] ,
    ] ;

    // =========================================================================
    // What is accepted
    // =========================================================================

    public function testAPersonIsLinkedToAnAccountWithoutIdentity() :void
    {
        $response = $this->attach( self::PAUL , self::SELLER_PAUL ) ;

        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
        $this->assertSame( [ [ self::PAUL , self::SELLER_PAUL ] ] , $this->links ) ;
    }

    public function testAnAccountIsASalespersonAndAContact() :void
    {
        $this->links = [ [ self::PAUL , self::SELLER_PAUL ] ] ;

        $this->assertSame( HttpStatusCode::CREATED , $this->attach( self::PAUL , self::CONTACT_ONE )->getStatusCode() ) ;
        $this->assertSame( [ [ self::PAUL , self::SELLER_PAUL ] , [ self::PAUL , self::CONTACT_ONE ] ] , $this->links ) ;
    }

    public function testTwoAccountsHaveAnIdentityOfTheSameType() :void
    {
        $this->links = [ [ self::PAUL , self::SELLER_PAUL ] ] ;

        $this->assertSame( HttpStatusCode::CREATED , $this->attach( self::LEA , self::SELLER_KARIM )->getStatusCode() ) ;
    }

    public function testAPersonWithoutATypeIsNotHeldByTheRuleOfTheTypes() :void
    {
        $this->links = [ [ self::PAUL , self::UNTYPED ] ] ;

        $this->assertSame( HttpStatusCode::CREATED , $this->attach( self::PAUL , self::UNTYPED_TWO )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::CREATED , $this->attach( self::PAUL , self::SELLER_PAUL )->getStatusCode() ) ;
    }

    public function testAnIdentityIsReplacedOnceTheFormerOneIsRemoved() :void
    {
        $this->links = [ [ self::PAUL , self::SELLER_PAUL ] ] ;

        $controller = $this->controller() ;
        $removed    = $controller->delete( $this->request() , new Response() , $this->route( self::PAUL , self::SELLER_PAUL ) ) ;

        $this->assertInstanceOf( ResponseInterface::class , $removed ) ;
        $this->assertSame( HttpStatusCode::OK , $removed->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::CREATED , $this->attach( self::PAUL , self::SELLER_KARIM )->getStatusCode() ) ;
        $this->assertSame( [ [ self::PAUL , self::SELLER_KARIM ] ] , $this->links ) ;
    }

    // =========================================================================
    // What is refused
    // =========================================================================

    public function testASecondPersonOfTheSameTypeIsRefused() :void
    {
        $this->links = [ [ self::PAUL , self::SELLER_PAUL ] ] ;

        $response = $this->attach( self::PAUL , self::SELLER_KARIM ) ;

        $this->assertRefusal( $response , HttpStatusCode::CONFLICT , ApiReason::IDENTITY_TYPE_ALREADY_HELD , [ ApiRefusalField::IDENTITY_TYPE => self::SELLER ] ) ;
        $this->assertSame( [ [ self::PAUL , self::SELLER_PAUL ] ] , $this->links ) ;
    }

    public function testTheContactOfASecondCustomerIsRefused() :void
    {
        $this->links = [ [ self::PAUL , self::CONTACT_ONE ] ] ;

        $this->assertRefusal( $this->attach( self::PAUL , self::CONTACT_TWO ) , HttpStatusCode::CONFLICT , ApiReason::IDENTITY_TYPE_ALREADY_HELD , [ ApiRefusalField::IDENTITY_TYPE => self::CONTACT ] ) ;
    }

    public function testAPersonOfSeveralTypesIsRefusedForTheOneTheAccountHas() :void
    {
        $this->links = [ [ self::PAUL , self::SELLER_PAUL ] ] ;

        $this->assertRefusal( $this->attach( self::PAUL , self::BOTH ) , HttpStatusCode::CONFLICT , ApiReason::IDENTITY_TYPE_ALREADY_HELD , [ ApiRefusalField::IDENTITY_TYPE => self::SELLER ] ) ;
    }

    public function testThePersonOfAnotherAccountIsRefused() :void
    {
        $this->links = [ [ self::PAUL , self::SELLER_PAUL ] ] ;

        $this->assertRefusal( $this->attach( self::LEA , self::SELLER_PAUL ) , HttpStatusCode::CONFLICT , ApiReason::IDENTITY_ALREADY_TAKEN ) ;
        $this->assertSame( [ [ self::PAUL , self::SELLER_PAUL ] ] , $this->links ) ;
    }

    public function testTheSamePersonTwiceOnAnAccountIsRefused() :void
    {
        $this->links = [ [ self::PAUL , self::SELLER_PAUL ] ] ;

        $this->assertRefusal( $this->attach( self::PAUL , self::SELLER_PAUL ) , HttpStatusCode::CONFLICT , ApiReason::IDENTITY_ALREADY_ATTACHED ) ;
    }

    /**
     * An account that broke the rule before it was kept loses nothing, and gives one of its identities back.
     */
    public function testAnAccountThatAlreadyHasTwoIdentitiesOfATypeGivesOneBack() :void
    {
        $this->links = [ [ self::PAUL , self::SELLER_PAUL ] , [ self::PAUL , self::SELLER_KARIM ] ] ;

        $removed = $this->controller()->delete( $this->request() , new Response() , $this->route( self::PAUL , self::SELLER_KARIM ) ) ;

        $this->assertInstanceOf( ResponseInterface::class , $removed ) ;
        $this->assertSame( HttpStatusCode::OK , $removed->getStatusCode() ) ;
        $this->assertSame( [ [ self::PAUL , self::SELLER_PAUL ] ] , $this->links ) ;
    }

    // =========================================================================
    // The level of the account
    // =========================================================================

    /**
     * The levels a caller of level 100 does not reach.
     *
     * @return array<string, array{0: int}>
     */
    public static function levelsOutOfReach() :array
    {
        return [ 'the same' => [ 100 ] , 'above' => [ 1000 ] ] ;
    }

    #[DataProvider( 'levelsOutOfReach' )]
    public function testAnAccountThatIsNotBelowTheCallerReceivesNoIdentity( int $level ) :void
    {
        $this->levels[ self::PAUL ] = $level ;

        $response = $this->controller()->post( $this->request( self::LEA ) , new Response() , $this->route( self::PAUL , self::SELLER_PAUL ) ) ;

        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::LEVEL_HIERARCHY_VIOLATION , [ ApiRefusalField::ACTOR_LEVEL => 100 , ApiRefusalField::TARGET_LEVEL => $level ] ) ;
        $this->assertSame( [] , $this->links ) ;
    }

    #[DataProvider( 'levelsOutOfReach' )]
    public function testAnAccountThatIsNotBelowTheCallerKeepsItsIdentity( int $level ) :void
    {
        $this->levels[ self::PAUL ] = $level ;
        $this->links                = [ [ self::PAUL , self::SELLER_PAUL ] ] ;

        $response = $this->controller()->delete( $this->request( self::LEA ) , new Response() , $this->route( self::PAUL , self::SELLER_PAUL ) ) ;

        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::LEVEL_HIERARCHY_VIOLATION , [ ApiRefusalField::ACTOR_LEVEL => 100 , ApiRefusalField::TARGET_LEVEL => $level ] ) ;
        $this->assertSame( [ [ self::PAUL , self::SELLER_PAUL ] ] , $this->links ) ;
    }

    /**
     * The refusal of the level comes first : what the account already has is not told.
     */
    public function testTheLevelIsComparedBeforeTheOtherRules() :void
    {
        $this->levels[ self::PAUL ] = 1000 ;
        $this->links                = [ [ self::PAUL , self::SELLER_PAUL ] ] ;

        $response = $this->controller()->post( $this->request( self::LEA ) , new Response() , $this->route( self::PAUL , self::SELLER_KARIM ) ) ;

        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::LEVEL_HIERARCHY_VIOLATION , [ ApiRefusalField::ACTOR_LEVEL => 100 , ApiRefusalField::TARGET_LEVEL => 1000 ] ) ;
    }

    /**
     * Below the caller, or their own : nobody is above their own level.
     */
    #[TestWith( [ self::PAUL ] )]
    #[TestWith( [ self::LEA  ] )]
    public function testAnAccountWithinReachReceivesAnIdentityAndGivesItBack( string $account ) :void
    {
        $created = $this->controller()->post( $this->request( self::LEA ) , new Response() , $this->route( $account , self::SELLER_PAUL ) ) ;

        $this->assertInstanceOf( ResponseInterface::class , $created ) ;
        $this->assertSame( HttpStatusCode::CREATED , $created->getStatusCode() ) ;

        $removed = $this->controller()->delete( $this->request( self::LEA ) , new Response() , $this->route( $account , self::SELLER_PAUL ) ) ;

        $this->assertInstanceOf( ResponseInterface::class , $removed ) ;
        $this->assertSame( HttpStatusCode::OK , $removed->getStatusCode() ) ;
        $this->assertSame( [] , $this->links ) ;
    }

    /**
     * An account that cannot be read is not an account below the caller : nothing is written.
     */
    #[TestWith( [ 'post'   ] )]
    #[TestWith( [ 'delete' ] )]
    public function testAnAccountThatCannotBeReadChangesNothing( string $write ) :void
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $users->method( 'get' )->willThrowException( new ArangoException( 'The base is away' , httpStatus: 503 ) ) ;

        $this->links = [ [ self::PAUL , self::SELLER_PAUL ] ] ;

        $response = $this->controller( users : $users )->$write( $this->request( self::LEA ) , new Response() , $this->route( self::PAUL , self::SELLER_PAUL ) ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::SERVICE_UNAVAILABLE , $response->getStatusCode() ) ;
        $this->assertSame( [ [ self::PAUL , self::SELLER_PAUL ] ] , $this->links ) ;
    }

    // =========================================================================
    // Two requests at the same moment
    // =========================================================================

    /**
     * Another request links a person of the same type between the check and the write : the link made here is taken back.
     */
    public function testALinkOfTheSameTypeMadeMeanwhileTakesThisOneBack() :void
    {
        $this->meanwhile = function() :void { $this->links[] = [ self::PAUL , self::SELLER_PAUL ] ; } ;

        $response = $this->attach( self::PAUL , self::SELLER_KARIM ) ;

        $this->assertRefusal( $response , HttpStatusCode::CONFLICT , ApiReason::IDENTITY_TYPE_ALREADY_HELD , [ ApiRefusalField::IDENTITY_TYPE => self::SELLER ] ) ;
        $this->assertSame( [ [ self::PAUL , self::SELLER_PAUL ] ] , $this->links ) ;
    }

    /**
     * Another account takes the person between the check and the write : the unique index refuses the link, and the answer
     * tells why instead of what the base wrote.
     */
    public function testAPersonTakenMeanwhileIsRefusedByTheIndex() :void
    {
        $this->meanwhile = function() :void { $this->links[] = [ self::LEA , self::SELLER_PAUL ] ; } ;

        $response = $this->attach( self::PAUL , self::SELLER_PAUL ) ;

        $this->assertRefusal( $response , HttpStatusCode::CONFLICT , ApiReason::IDENTITY_ALREADY_TAKEN ) ;
        $this->assertSame( [ [ self::LEA , self::SELLER_PAUL ] ] , $this->links ) ;
    }

    /**
     * The base refused the link, and what stood in the way is gone since : the answer of the parent stays.
     */
    public function testAConflictThatIsGoneKeepsTheAnswerOfTheParent() :void
    {
        $this->meanwhile = fn() => throw new Error409( 'Conflict' ) ;

        $response = $this->attach( self::PAUL , self::SELLER_PAUL ) ;
        $body     = json_decode( (string) $response->getBody() , true ) ;

        $this->assertSame( HttpStatusCode::CONFLICT , $response->getStatusCode() ) ;
        $this->assertIsArray( $body ) ;
        $this->assertArrayNotHasKey( Output::REASON , $body ) ;
        $this->assertSame( 'Edge already exists' , $body[ Output::DETAILS ] ?? null ) ;
    }

    // =========================================================================
    // What the parent answers
    // =========================================================================

    public function testAnUnknownPersonIsNotFound() :void
    {
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->attach( self::PAUL , '99' )->getStatusCode() ) ;
        $this->assertSame( [] , $this->links ) ;
    }

    public function testAnUnknownAccountIsNotFound() :void
    {
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->attach( '99' , self::SELLER_PAUL )->getStatusCode() ) ;
        $this->assertSame( [] , $this->links ) ;
    }

    /**
     * @param array<string, mixed> $args
     */
    #[TestWith( [ [] ] )]
    #[TestWith( [ [ Schema::ID => self::PAUL ] ] )]
    #[TestWith( [ [ EdgesController::TARGET_ID => self::SELLER_PAUL ] ] )]
    #[TestWith( [ [ Schema::ID => '' , EdgesController::TARGET_ID => self::SELLER_PAUL ] ] )]
    #[TestWith( [ [ Schema::ID => self::PAUL , EdgesController::TARGET_ID => '' ] ] )]
    public function testAnIncompleteRouteIsABadRequest( array $args ) :void
    {
        $response = $this->controller()->post( $this->request() , new Response() , $args ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
        $this->assertSame( [] , $this->links ) ;

        $response = $this->controller()->delete( $this->request() , new Response() , $args ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
    }

    public function testAFailureOfTheBaseIsAnswered() :void
    {
        $edges = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'existEdge' ])->getStub() ;

        $edges->method( 'existEdge' )->willThrowException( new ArangoException( 'The base is away' , httpStatus: 503 ) ) ;

        $response = $this->controller( $edges )->post( $this->request() , new Response() , $this->route( self::PAUL , self::SELLER_PAUL ) ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::SERVICE_UNAVAILABLE , $response->getStatusCode() ) ;
        $this->assertStringContainsString( 'The base is away' , (string) $response->getBody() ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Links a person to an account.
     */
    private function attach( string $account , string $person ) :ResponseInterface
    {
        $response = $this->controller()->post( $this->request() , new Response() , $this->route( $account , $person ) ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        return $response ;
    }

    /**
     * An account as the model of the users answers it, or null when nobody has the value. The identifier of an account is its key.
     */
    private function account( string $value ) :?object
    {
        return isset( $this->levels[ $value ] )
             ? (object) [ Schema::_KEY => $value , Schema::IDENTIFIER => $value , User::ROLES => [ (object) [ Role::LEVEL => $this->levels[ $value ] ] ] ]
             : null ;
    }

    /**
     * The controller, on the links and the accounts held in memory unless others are given.
     */
    private function controller( ?Edges $edges = null , ?Documents $users = null ) :UserIdentitiesController
    {
        $users ??= $this->users() ;
        $people  = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'exist' , 'get' ])->getStub() ;

        $people->method( 'exist' )->willReturnCallback( fn( array $init ) :bool => array_key_exists( $init[ Arango::VALUE ] , $this->types ) ) ;
        $people->method( 'get'   )->willReturnCallback( fn( array $init ) :?object => $this->person( $init[ Arango::VALUE ] ) ) ;

        $container = ControllerContainer::create([ 'edges' => $edges ?? $this->edges() , 'users' => $users , 'people' => $people ]) ;

        return new UserIdentitiesController( $container ,
        [
            EdgesController::EDGES => 'edges' ,
            EdgesController::FROM  => 'users' ,
            EdgesController::TO    => 'people' ,
        ]) ;
    }

    /**
     * The links held in memory, with the unique index on the person.
     */
    private function edges() :Edges
    {
        $edges = static::getStubBuilder( Edges::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'deleteEdge' , 'existEdge' , 'existEdgeTo' , 'getOutboundVertices' , 'insertEdge' ])
            ->getStub() ;

        $edges->method( 'existEdge'   )->willReturnCallback( fn( string $from , string $to ) :bool => in_array( [ $from , $to ] , $this->links , true ) ) ;
        $edges->method( 'existEdgeTo' )->willReturnCallback( fn( string $to ) :bool => in_array( $to , array_column( $this->links , 1 ) , true ) ) ;

        $edges->method( 'getOutboundVertices' )->willReturnCallback( function( string $from , array $init ) :array
        {
            $this->assertTrue( $init[ AQL::RAW ] ?? false ) ;

            return array_map( fn( array $link ) :?object => $this->person( $link[ 1 ] ) , array_values( array_filter( $this->links , fn( array $link ) :bool => $link[ 0 ] === $from ) ) ) ;
        }) ;

        $edges->method( 'insertEdge' )->willReturnCallback( function( string $from , string $to ) :object
        {
            $this->meanwhile?->__invoke() ;

            if( in_array( $to , array_column( $this->links , 1 ) , true ) )
            {
                throw new ArangoException( 'unique constraint violated' , ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED , HttpStatusCode::CONFLICT ) ;
            }

            $this->links[] = [ $from , $to ] ;

            return (object) [ Schema::_FROM => "users/$from" , Schema::_TO => "people/$to" ] ;
        }) ;

        $edges->method( 'deleteEdge' )->willReturnCallback( function( string $from , string $to ) :object
        {
            $this->links = array_values( array_filter( $this->links , fn( array $link ) :bool => $link !== [ $from , $to ] ) ) ;

            return (object) [ Schema::_FROM => "users/$from" , Schema::_TO => "people/$to" ] ;
        }) ;

        return $edges ;
    }

    /**
     * A person as the base holds them, or null when nobody has the key.
     */
    private function person( string $key ) :?object
    {
        return array_key_exists( $key , $this->types ) ? (object) [ Schema::_KEY => $key , Schema::ADDITIONAL_TYPE => $this->types[ $key ] ] : null ;
    }

    /**
     * A request to change the persons of an account, from a caller when there is one.
     */
    private function request( ?string $caller = null ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'POST' , '/' )->withAttribute( RequestAttribute::USER_ID , $caller ) ;
    }

    /**
     * The placeholders of the route.
     *
     * @return array<string, string>
     */
    private function route( string $account , string $person ) :array
    {
        return [ Schema::ID => $account , EdgesController::TARGET_ID => $person ] ;
    }

    /**
     * The accounts held in memory.
     */
    private function users() :Documents
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'exist' , 'get' ])->getStub() ;

        $users->method( 'exist' )->willReturnCallback( fn( array $init ) :bool    => $this->account( $init[ Arango::VALUE ] ) !== null ) ;
        $users->method( 'get'   )->willReturnCallback( fn( array $init ) :?object => $this->account( $init[ Arango::VALUE ] ) ) ;

        return $users ;
    }
}
