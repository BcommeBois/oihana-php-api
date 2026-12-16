<?php

namespace tests\oihana\api\middlewares;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;

use oihana\api\enums\ApiHeader;
use oihana\api\enums\ApiReason;
use oihana\api\exceptions\AuthenticationUnavailableException;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\auth\exceptions\IdTokenUnverifiableException;
use oihana\auth\exceptions\IdTokenValidationException;
use oihana\auth\jwt\IdTokenValidator;
use oihana\auth\jwt\JwksKeyFetcher;
use oihana\enums\http\HttpHeader;
use oihana\enums\Output;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use ReflectionClass;
use RuntimeException;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * What the middleware answers of a token, told apart on one line : a token it
 * **checked and turned down**, and a token it **could not check**.
 *
 * The first is a refusal — `null` from the decoding, `401` to the caller. The
 * second says nothing of the token : the public keys of the identity provider
 * are out of reach, or its token endpoint is. It used to be answered `401
 * session_expired` too, which signs every account out of an outage their tokens
 * survive ; it is answered `503 authentication_unavailable`.
 *
 * The tokens are real ones, signed here with a key pair generated for the run :
 * what is exercised is the decoding itself, not a stand-in for it.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass( CheckJwtAuthentication::class )]
#[CoversClass( AuthenticationUnavailableException::class )]
final class CheckJwtAuthenticationDecodeTest extends TestCase
{
    private const string ALGORITHM = 'RS256' ;
    private const string ISSUER    = 'https://auth.example.test' ;
    private const string KEY_ID    = 'key-1' ;

    /**
     * Two key pairs : the provider's, and one it never published.
     *
     * @var array<string,array{private:string,public:string}>
     */
    private static array $pairs = [] ;

    public static function setUpBeforeClass() :void
    {
        foreach( [ 'provider' , 'stranger' ] as $name )
        {
            $resource = openssl_pkey_new([ 'private_key_bits' => 2048 , 'private_key_type' => OPENSSL_KEYTYPE_RSA ]) ;

            self::assertNotFalse( $resource , 'openssl could not generate a key pair' ) ;

            openssl_pkey_export( $resource , $private ) ;

            $details = openssl_pkey_get_details( $resource ) ;

            self::assertIsArray( $details ) ;

            self::$pairs[ $name ] = [ 'private' => (string) $private , 'public' => (string) $details[ 'key' ] ] ;
        }
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * The key set the provider publishes, as the fetcher parses it.
     *
     * @return array<array-key,Key>
     */
    private function keys( string $pair = 'provider' , string|int $id = self::KEY_ID ) :array
    {
        return [ $id => new Key( self::$pairs[ $pair ][ 'public' ] , self::ALGORITHM ) ] ;
    }

    /**
     * A token signed by one of the two pairs.
     *
     * @param array<string,mixed> $claims Claims added to, or replacing, the default ones.
     */
    private function token( string $pair = 'provider' , array $claims = [] , string $id = self::KEY_ID ) :string
    {
        return JWT::encode
        (
            [ 'iss' => self::ISSUER , 'sub' => 'account-1' , 'iat' => time() , 'exp' => time() + 600 , ...$claims ] ,
            self::$pairs[ $pair ][ 'private' ] ,
            self::ALGORITHM ,
            $id
        ) ;
    }

    /**
     * A fetcher answering — or raising — what the test says.
     *
     * @param array<array-key,Key>|RuntimeException      $cached    What `getKeys()` answers.
     * @param array<array-key,Key>|RuntimeException|null $refreshed What `refreshKeys()` answers ; the cached keys when null.
     *
     * @return JwksKeyFetcher&MockObject
     */
    private function fetcher( array|RuntimeException $cached , array|RuntimeException|null $refreshed = null ) :JwksKeyFetcher
    {
        $fetcher = $this->getMockBuilder( JwksKeyFetcher::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'getKeys' , 'refreshKeys' ])
            ->getMock() ;

        $refreshed ??= $cached ;

        $cached instanceof RuntimeException
            ? $fetcher->method( 'getKeys' )->willThrowException( $cached )
            : $fetcher->method( 'getKeys' )->willReturn( $cached ) ;

        $refreshed instanceof RuntimeException
            ? $fetcher->method( 'refreshKeys' )->willThrowException( $refreshed )
            : $fetcher->method( 'refreshKeys' )->willReturn( $refreshed ) ;

        return $fetcher ;
    }

    /**
     * The middleware, built without its constructor, holding the fetcher and — for
     * a renewal — the client its token endpoint is called with.
     *
     * @param array<int,mixed> $tokenEndpoint What the token endpoint answers, in order : responses, or exceptions.
     */
    private function middleware( JwksKeyFetcher $fetcher , array $tokenEndpoint = [] ) :CheckJwtAuthentication
    {
        $ref        = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'fetcher'        )->setValue( $middleware , $fetcher ) ;
        $ref->getProperty( 'expectedIssuer' )->setValue( $middleware , self::ISSUER ) ;
        $ref->getProperty( 'clientId'       )->setValue( $middleware , 'client-1' ) ;
        $ref->getProperty( 'authEnabled'    )->setValue( $middleware , true ) ;

        if( $tokenEndpoint !== [] )
        {
            $client = new Client([ 'handler' => HandlerStack::create( new MockHandler( $tokenEndpoint ) ) ]) ;

            $ref->getProperty( 'tokenClient' )->setValue( $middleware , $client ) ;
        }

        return $middleware ;
    }

    private function decode( CheckJwtAuthentication $middleware , string $token ) :?object
    {
        return new ReflectionClass( CheckJwtAuthentication::class )->getMethod( 'decodeToken' )->invoke( $middleware , $token ) ;
    }

    private function refresh( CheckJwtAuthentication $middleware ) :?object
    {
        return new ReflectionClass( CheckJwtAuthentication::class )->getMethod( 'refreshAndDecode' )->invoke( $middleware , 'refresh-token' ) ;
    }

    // ------------------------------------------------------------------
    // decodeToken() — a token that is checked
    // ------------------------------------------------------------------

    public function testATokenSignedByThePublishedKeyIsDecoded() :void
    {
        $claims = $this->decode( $this->middleware( $this->fetcher( $this->keys() ) ) , $this->token() ) ;

        $this->assertSame( 'account-1' , $claims?->sub ) ;
    }

    /**
     * 🚨 PHP turns a key id made of digits into an integer array key, and the ids
     * of the provider are made of digits. The key set is still read by its id.
     */
    public function testAKeyIdMadeOfDigitsStillFindsItsKey() :void
    {
        $middleware = $this->middleware( $this->fetcher( $this->keys( id : 374955336773402626 ) ) ) ;

        $claims = $this->decode( $middleware , $this->token( id : '374955336773402626' ) ) ;

        $this->assertSame( 'account-1' , $claims?->sub ) ;
    }

    public function testAnExpiredTokenIsTurnedDown() :void
    {
        $middleware = $this->middleware( $this->fetcher( $this->keys() ) ) ;

        $this->assertNull( $this->decode( $middleware , $this->token( claims : [ 'exp' => time() - 60 ] ) ) ) ;
    }

    public function testATokenThatIsNotATokenIsTurnedDown() :void
    {
        $this->assertNull( $this->decode( $this->middleware( $this->fetcher( $this->keys() ) ) , 'not.a.token' ) ) ;
    }

    /**
     * A signature nobody published : the keys are fetched again once — that is what
     * a rotation looks like — and, the fresh ones saying the same, the token is
     * turned down. The keys are there : this is a refusal.
     */
    public function testATokenSignedByAStrangerIsTurnedDownAfterOneRefresh() :void
    {
        $fetcher = $this->fetcher( $this->keys() ) ;

        $fetcher->expects( $this->once() )->method( 'refreshKeys' ) ;

        $this->assertNull( $this->decode( $this->middleware( $fetcher ) , $this->token( 'stranger' ) ) ) ;
    }

    /**
     * A rotation : the cached keys are yesterday's, the fresh ones verify the token.
     */
    public function testARotationOfTheKeysIsFollowed() :void
    {
        $fetcher = $this->fetcher( cached : $this->keys( 'stranger' ) , refreshed : $this->keys() ) ;

        $claims = $this->decode( $this->middleware( $fetcher ) , $this->token() ) ;

        $this->assertSame( 'account-1' , $claims?->sub ) ;
    }

    // ------------------------------------------------------------------
    // decodeToken() — a token that cannot be checked
    // ------------------------------------------------------------------

    /**
     * 🚨 The fetcher answers an empty set when the keys are neither cached nor
     * reachable. Nothing is known of the token : it is not turned down.
     */
    public function testWithoutAnyKeyTheTokenIsNotTurnedDown() :void
    {
        $this->expectException( AuthenticationUnavailableException::class ) ;

        $this->decode( $this->middleware( $this->fetcher( [] ) ) , $this->token() ) ;
    }

    public function testKeysThatCannotBeReadAreNotARefusalEither() :void
    {
        $failure = new RuntimeException( 'the cache is down' ) ;

        try
        {
            $this->decode( $this->middleware( $this->fetcher( $failure ) ) , $this->token() ) ;

            $this->fail( 'The token was judged without a key' ) ;
        }
        catch( AuthenticationUnavailableException $exception )
        {
            // What stopped the check is kept for the logs, and the sentence stays the fixed one.
            $this->assertSame( $failure , $exception->getPrevious() ) ;
            $this->assertSame( AuthenticationUnavailableException::DETAILS , $exception->getMessage() ) ;
            $this->assertSame( 503 , $exception->getCode() ) ;
        }
    }

    /**
     * 🚨 The retry of a rotation drops the cached keys before fetching them again.
     * The provider not answering at that moment leaves no key at all : the token
     * the cached keys did not verify may be signed by the new ones.
     */
    public function testARotationThatCannotFetchTheNewKeysIsNotARefusal() :void
    {
        $fetcher = $this->fetcher( cached : $this->keys( 'stranger' ) , refreshed : [] ) ;

        $this->expectException( AuthenticationUnavailableException::class ) ;

        $this->decode( $this->middleware( $fetcher ) , $this->token() ) ;
    }

    // ------------------------------------------------------------------
    // refreshAndDecode() — the renewal of a token held in a cookie
    // ------------------------------------------------------------------

    public function testARenewalTheProviderGrantsIsDecoded() :void
    {
        $granted = new GuzzleResponse( 200 , [] , (string) json_encode([ 'access_token' => $this->token() , 'refresh_token' => 'next' , 'expires_in' => 600 ]) ) ;

        $claims = $this->refresh( $this->middleware( $this->fetcher( $this->keys() ) , [ $granted ] ) ) ;

        $this->assertSame( 'account-1' , $claims?->sub ) ;
    }

    /**
     * The provider answered, and its answer is no : the refresh token is revoked,
     * expired, unknown. The session is over.
     */
    public function testARenewalTheProviderRefusesEndsTheSession() :void
    {
        $refused = new GuzzleResponse( 400 , [] , '{"error":"invalid_grant"}' ) ;

        $this->assertNull( $this->refresh( $this->middleware( $this->fetcher( $this->keys() ) , [ $refused ] ) ) ) ;
    }

    /**
     * @return array<string,array{0:callable():mixed}>
     */
    public static function providerOutages() :array
    {
        return
        [
            'no connection' => [ static fn() :mixed => new ConnectException( 'Connection refused' , new GuzzleRequest( 'POST' , '/oauth/v2/token' ) ) ] ,
            'a 502'         => [ static fn() :mixed => new GuzzleResponse( 502 ) ] ,
            'a 503'         => [ static fn() :mixed => new GuzzleResponse( 503 ) ] ,
        ] ;
    }

    /**
     * 🚨 A provider that does not answer says nothing of the refresh token : the
     * session is not over.
     *
     * @param callable():mixed $outage What the token endpoint does.
     */
    #[DataProvider( 'providerOutages' )]
    public function testARenewalTheProviderDoesNotAnswerIsNotARefusal( callable $outage ) :void
    {
        $middleware = $this->middleware( $this->fetcher( $this->keys() ) , [ $outage() ] ) ;

        $this->expectException( AuthenticationUnavailableException::class ) ;

        $this->refresh( $middleware ) ;
    }

    /**
     * The renewal was granted, and it is the new token that cannot be checked.
     */
    public function testARenewedTokenThatCannotBeCheckedIsNotARefusal() :void
    {
        $granted = new GuzzleResponse( 200 , [] , (string) json_encode([ 'access_token' => $this->token() , 'refresh_token' => 'next' ]) ) ;

        $this->expectException( AuthenticationUnavailableException::class ) ;

        $this->refresh( $this->middleware( $this->fetcher( [] ) , [ $granted ] ) ) ;
    }

    // ------------------------------------------------------------------
    // process() — what the caller receives
    // ------------------------------------------------------------------

    private function request( string $token ) :ServerRequestInterface
    {
        return new ServerRequestFactory()
            ->createServerRequest( 'GET' , '/products' )
            ->withHeader( 'Authorization' , 'Bearer ' . $token ) ;
    }

    /**
     * A handler that must never be reached : the request is answered by the middleware.
     */
    private function unreachable() :RequestHandlerInterface
    {
        $handler = $this->createMock( RequestHandlerInterface::class ) ;

        $handler->expects( $this->never() )->method( 'handle' ) ;

        return $handler ;
    }

    /**
     * @return array<string,mixed>
     */
    private function bodyOf( ResponseInterface $response ) :array
    {
        $body = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $body ) ? $body : [] ;
    }

    /**
     * 🚨 The whole point : `503`, its own reason, and a delay — never the `401
     * session_expired` that has a client drop its session.
     */
    public function testAnOutageOfTheProviderAnswers503AndKeepsTheSession() :void
    {
        $middleware = $this->middleware( $this->fetcher( [] ) ) ;

        new ReflectionClass( CheckJwtAuthentication::class )->getProperty( 'unavailableRetryAfter' )->setValue( $middleware , 12 ) ;

        $response = $middleware->process( $this->request( $this->token() ) , $this->unreachable() ) ;

        $this->assertSame( 503 , $response->getStatusCode() ) ;
        $this->assertSame( '12' , $response->getHeaderLine( HttpHeader::RETRY_AFTER ) ) ;

        $body = $this->bodyOf( $response ) ;

        $this->assertSame( ApiReason::AUTHENTICATION_UNAVAILABLE , $body[ Output::REASON ] ?? null ) ;
        $this->assertSame( AuthenticationUnavailableException::DETAILS , $body[ 'details' ] ?? null ) ;
    }

    /**
     * What does not change : a token that is checked and turned down is still a
     * `401`, and still a session that is over.
     */
    public function testATokenTurnedDownStillAnswers401() :void
    {
        $middleware = $this->middleware( $this->fetcher( $this->keys() ) ) ;

        $response = $middleware->process( $this->request( $this->token( claims : [ 'exp' => time() - 60 ] ) ) , $this->unreachable() ) ;

        $this->assertSame( 401 , $response->getStatusCode() ) ;
        $this->assertSame( ApiReason::SESSION_EXPIRED , $this->bodyOf( $response )[ Output::REASON ] ?? null ) ;
        $this->assertSame( '' , $response->getHeaderLine( HttpHeader::RETRY_AFTER ) ) ;
    }

    // ------------------------------------------------------------------
    // process() — the id_token carried by the `X-Id-Token` header
    // ------------------------------------------------------------------

    /**
     * The middleware, its access token verified, with a validator of the id_token
     * raising what the test says.
     */
    private function middlewareWithIdToken( IdTokenValidationException $raised ) :CheckJwtAuthentication
    {
        $middleware = $this->middleware( $this->fetcher( $this->keys() ) ) ;

        $validator = $this->getMockBuilder( IdTokenValidator::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'validate' ])
            ->getMock() ;

        $validator->method( 'validate' )->willThrowException( $raised ) ;

        $ref = new ReflectionClass( CheckJwtAuthentication::class ) ;

        $ref->getProperty( 'idTokenValidator' )->setValue( $middleware , $validator ) ;
        $ref->getProperty( 'expectedAudience' )->setValue( $middleware , '' ) ;

        return $middleware ;
    }

    /**
     * 🚨 The access token was verified, and it is the id_token that could not be :
     * its keys are out of reach. That is the same outage, answered the same way —
     * not an id_token that was tampered with.
     */
    public function testAnIdTokenThatCouldNotBeCheckedAnswers503() :void
    {
        $middleware = $this->middlewareWithIdToken( new IdTokenUnverifiableException() ) ;

        $response = $middleware->process
        (
            $this->request( $this->token() )->withHeader( ApiHeader::X_ID_TOKEN , 'an.id.token' ) ,
            $this->unreachable()
        ) ;

        $this->assertSame( 503 , $response->getStatusCode() ) ;
        $this->assertNotSame( '' , $response->getHeaderLine( HttpHeader::RETRY_AFTER ) ) ;

        $body = $this->bodyOf( $response ) ;

        $this->assertSame( ApiReason::AUTHENTICATION_UNAVAILABLE , $body[ Output::REASON ] ?? null ) ;
        $this->assertSame( AuthenticationUnavailableException::DETAILS , $body[ 'details' ] ?? null ) ;
    }

    /**
     * What does not change : an id_token that was checked and turned down is
     * still a `401 id_token_invalid`.
     */
    public function testAnIdTokenTurnedDownStillAnswers401() :void
    {
        $middleware = $this->middlewareWithIdToken( new IdTokenValidationException( 'id_token signature or format invalid' ) ) ;

        $response = $middleware->process
        (
            $this->request( $this->token() )->withHeader( ApiHeader::X_ID_TOKEN , 'an.id.token' ) ,
            $this->unreachable()
        ) ;

        $this->assertSame( 401 , $response->getStatusCode() ) ;
        $this->assertSame( ApiReason::ID_TOKEN_INVALID , $this->bodyOf( $response )[ Output::REASON ] ?? null ) ;
    }

    // ------------------------------------------------------------------
    // The delay a client is told to wait
    // ------------------------------------------------------------------

    /**
     * @return array<string,array{0:mixed,1:int}>
     */
    public static function retryDelays() :array
    {
        return
        [
            'a positive integer is kept'  => [ 30    , 30 ] ,
            'nothing leaves the default'  => [ null  , CheckJwtAuthentication::DEFAULT_UNAVAILABLE_RETRY_AFTER ] ,
            'zero leaves the default'     => [ 0     , CheckJwtAuthentication::DEFAULT_UNAVAILABLE_RETRY_AFTER ] ,
            'a negative one does too'     => [ -5    , CheckJwtAuthentication::DEFAULT_UNAVAILABLE_RETRY_AFTER ] ,
            'and what is not an integer'  => [ '30'  , CheckJwtAuthentication::DEFAULT_UNAVAILABLE_RETRY_AFTER ] ,
        ] ;
    }

    #[DataProvider( 'retryDelays' )]
    public function testTheDelayComesFromTheDefinition( mixed $configured , int $expected ) :void
    {
        $ref        = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getMethod( 'initializeUnavailableRetryAfter' )->invoke( $middleware , [ CheckJwtAuthentication::UNAVAILABLE_RETRY_AFTER => $configured ] ) ;

        $delay = $ref->getProperty( 'unavailableRetryAfter' )->getValue( $middleware ) ;

        $this->assertSame( $expected , $delay ) ;
    }
}
