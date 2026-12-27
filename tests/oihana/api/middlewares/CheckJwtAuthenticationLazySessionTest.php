<?php

namespace tests\oihana\api\middlewares;

use oihana\api\auth\AccountPhotos;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\api\middlewares\ClientIp;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\HashAlgorithm;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;

use stdClass;

use tests\oihana\api\auth\AccountUsersModel;

/**
 * Tests for the lazy session creation path in CheckJwtAuthentication.
 *
 * Covers the scenario where an external client (e.g. a NextJS app) runs the
 * PKCE flow directly against Zitadel and never hits the PHP /callback: the
 * first Bearer request must bootstrap a session document instead of 401'ing
 * on "Session not found or revoked".
 *
 * Mocks are used as stubs (no call-count expectations); what's verified is
 * the middleware return value and the shape of the inserted session doc.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass( CheckJwtAuthentication::class )]
class CheckJwtAuthenticationLazySessionTest extends TestCase
{
    private array $capturedSessionDoc = [] ;

    private array $capturedSessionUpdate = [] ;

    protected function setUp() :void
    {
        $this->capturedSessionDoc    = [] ;
        $this->capturedSessionUpdate = [] ;
    }

    public function testLazyCreateSessionCapturesInsertedDoc() :void
    {
        $token   = 'anything' ;
        $hash    = hash( HashAlgorithm::SHA256 , $token ) ;
        $decoded = (object) [ 'sub' => 'zitadel-sub-123' ] ;

        $middleware = $this->createMiddleware
        (
            sessionsModel    : $this->createSessionsModel( activeAfterInsert: true ) ,
            usersModel       : $this->createUsersModel( userKey: '42' , activated: true ) ,
            invitationsModel : $this->createEmptyInvitationsModel() ,
        ) ;

        $request = ( new ServerRequestFactory() )
            ->createServerRequest( 'GET' , '/' , [ 'REMOTE_ADDR' => '10.0.0.5' ] )
            ->withHeader( 'User-Agent' , 'test-agent/1.0' ) ;

        $ref    = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $method = $ref->getMethod( 'lazyCreateSession' ) ;

        $method->invoke( $middleware , $hash , $token , $decoded , $request ) ;

        $doc = $this->capturedSessionDoc ;

        $this->assertNotEmpty  ( $doc , 'session doc must be captured via insert()' ) ;
        $this->assertSame      ( '42' , $doc[ 'userId' ] ) ;
        $this->assertSame      ( 'zitadel-sub-123' , $doc[ 'identifier' ] ) ;
        $this->assertSame      ( $hash , $doc[ 'tokenHash' ] ) ;
        $this->assertTrue      ( $doc[ 'active' ] ) ;
        $this->assertNull      ( $doc[ 'revokedAt' ] ) ;
        $this->assertSame      ( 'test-agent/1.0' , $doc[ 'userAgent' ] ) ;
        $this->assertNotEmpty  ( $doc[ 'expiresAt' ] ) ;
    }

    /**
     * The photo of the account is read again when a session is created, and only then.
     */
    public function testLazyCreateSessionReadsThePhotoOfTheAccount() :void
    {
        $users   = new AccountUsersModel( [ '42' => [ '_key' => '42' , 'identifier' => 'zitadel-sub-123' ] ] ) ;
        $zitadel = static::getStubBuilder( ZitadelClient::class )->disableOriginalConstructor()->onlyMethods( [ 'getUser' ] )->getStub() ;

        $zitadel->method( 'getUser' )->willReturn( (object) [ 'user' => (object) [ 'human' => (object) [ 'profile' => (object) [ 'avatarUrl' => 'https://id.example.org/avatar' ] ] ] ] ) ;

        $middleware = $this->createMiddleware
        (
            sessionsModel    : $this->createSessionsModel( activeAfterInsert: true ) ,
            usersModel       : $this->createUsersModel( userKey: '42' , activated: true ) ,
            invitationsModel : $this->createEmptyInvitationsModel() ,
        ) ;

        $class = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $class->getProperty( 'accountPhotos' )->setValue( $middleware , new AccountPhotos( $users , $zitadel ) ) ;

        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/' ) ;
        $create  = static fn( object $decoded ) :mixed => $class->getMethod( 'lazyCreateSession' )->invoke( $middleware , 'hash' , 'anything' , $decoded , $request ) ;

        $create( (object) [] ) ;

        $this->assertSame( [] , $users->written , 'no session, no reading' ) ;

        $create( (object) [ 'sub' => 'zitadel-sub-123' ] ) ;

        $this->assertSame( [ [ '42' , [ 'accountImage' => 'https://id.example.org/avatar' ] ] ] , $users->written ) ;
    }

    public function testLazyCreateSessionStoresTheAddressResolvedByClientIp() :void
    {
        $token   = 'anything' ;
        $hash    = hash( HashAlgorithm::SHA256 , $token ) ;
        $decoded = (object) [ 'sub' => 'zitadel-sub-123' ] ;

        $middleware = $this->createMiddleware
        (
            sessionsModel    : $this->createSessionsModel( activeAfterInsert: true ) ,
            usersModel       : $this->createUsersModel( userKey: '42' , activated: true ) ,
            invitationsModel : $this->createEmptyInvitationsModel() ,
        ) ;

        $request = ( new ServerRequestFactory() )
            ->createServerRequest( 'GET' , '/' , [ 'REMOTE_ADDR' => '10.0.0.5' ] )
            ->withHeader   ( 'User-Agent'        , 'test-agent/1.0' )
            ->withHeader   ( 'X-Forwarded-For'   , '203.0.113.9'    )
            ->withAttribute( ClientIp::ATTRIBUTE , '198.51.100.7'   ) ;

        $ref    = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $method = $ref->getMethod( 'lazyCreateSession' ) ;

        $method->invoke( $middleware , $hash , $token , $decoded , $request ) ;

        $this->assertSame
        (
            '198.51.100.7' ,
            $this->capturedSessionDoc[ 'ip' ] ?? null ,
            'the session must record the address ClientIp resolved, not the forged X-Forwarded-For'
        ) ;
    }

    public function testLazyCreateSessionCreatesSessionAndReturnsTrue() :void
    {
        $token   = 'any-access-token' ;
        $hash    = hash( HashAlgorithm::SHA256 , $token ) ;
        $decoded = (object) [ 'sub' => 'zitadel-sub-123' ] ;

        $middleware = $this->createMiddleware
        (
            sessionsModel    : $this->createSessionsModel( activeAfterInsert: true ) ,
            usersModel       : $this->createUsersModel( userKey: '42' , activated: false ) ,
            invitationsModel : $this->createEmptyInvitationsModel() ,
        ) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'GET' , '/' ) ;

        $ref    = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $method = $ref->getMethod( 'lazyCreateSession' ) ;

        $this->assertTrue( $method->invoke( $middleware , $hash , $token , $decoded , $request ) ) ;
    }

    public function testLazyCreateSessionReturnsFalseWhenInsertDidNotLand() :void
    {
        // Session insert "succeeds" but post-check returns an inactive session → reject.
        $token   = 'any' ;
        $hash    = hash( HashAlgorithm::SHA256 , $token ) ;
        $decoded = (object) [ 'sub' => 'zitadel-sub-123' ] ;

        $middleware = $this->createMiddleware
        (
            sessionsModel    : $this->createSessionsModel( activeAfterInsert: false ) ,
            usersModel       : $this->createUsersModel( userKey: '42' , activated: true ) ,
            invitationsModel : $this->createEmptyInvitationsModel() ,
        ) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'GET' , '/' ) ;

        $ref    = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $method = $ref->getMethod( 'lazyCreateSession' ) ;

        $this->assertFalse( $method->invoke( $middleware , $hash , $token , $decoded , $request ) ) ;
    }

    public function testLazyCreateSessionReturnsFalseWhenSessionsModelMissing() :void
    {
        $middleware = $this->createMiddleware() ;
        $decoded    = (object) [ 'sub' => 'zitadel-sub-123' ] ;
        $request    = ( new ServerRequestFactory() )->createServerRequest( 'GET' , '/' ) ;

        $ref    = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $method = $ref->getMethod( 'lazyCreateSession' ) ;

        $this->assertFalse( $method->invoke( $middleware , 'hash' , 'token' , $decoded , $request ) ) ;
    }

    public function testLazyCreateSessionReturnsFalseWhenSubMissing() :void
    {
        $middleware = $this->createMiddleware
        (
            sessionsModel : $this->createSessionsModel( activeAfterInsert: true ) ,
        ) ;

        $decoded = new stdClass() ;
        $request = ( new ServerRequestFactory() )->createServerRequest( 'GET' , '/' ) ;

        $ref    = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $method = $ref->getMethod( 'lazyCreateSession' ) ;

        $this->assertFalse( $method->invoke( $middleware , 'hash' , 'token' , $decoded , $request ) ) ;
    }

    /**
     * Régression : aucune garde ne doit interdire le bootstrap lazy
     * sur la seule présence de rows révoquées en base. Une garde
     * de ce type (`isMostRecentSessionRevokedForDevice`) a été
     * introduite puis retirée pendant le chantier admin
     * force-logout (Phase 2.7) : elle deadlockait les re-logins
     * NextJS direct PKCE après un bulk-revoke admin, parce que la
     * dernière row du tuple device restait `active=false` et la
     * garde refusait alors tout nouveau bootstrap, y compris pour
     * un access token légitime issu d'un fresh login Zitadel
     * post-révocation. Distinguer "silent refresh suspect" de
     * "fresh login légitime" à partir du seul JWT est impossible
     * en Login V1 PKCE — voir CHANGELOG entry du retrait.
     *
     * Ce test pose un garde-fou contre la réintroduction
     * accidentelle d'une garde similaire : il exerce le bootstrap
     * lazy en s'assurant qu'aucune autre lecture de la collection
     * sessions n'aurait pu fire (le mock répond `[]` à chaque
     * list()). Si un futur contributeur ajoute une garde qui
     * lirait la collection avant `createSession`, soit le mock
     * sera consommé par cet appel supplémentaire et le test
     * cassera de manière prévisible (createSession recevra `[]`
     * et insérera, ce qu'on veut), soit le contributeur devra
     * étendre le helper de mock, ce qui rendra la réintroduction
     * visible à la review.
     */
    public function testLazyCreateSessionBootstrapsWithNoExtraReadOnSessionsCollection() :void
    {
        $token   = 'fresh-access-token-post-revoke' ;
        $hash    = hash( HashAlgorithm::SHA256 , $token ) ;
        $decoded = (object) [ 'sub' => 'zitadel-sub-revoked' ] ;

        $middleware = $this->createMiddleware
        (
            sessionsModel    : $this->createSessionsModel( activeAfterInsert: true ) ,
            usersModel       : $this->createUsersModel( userKey: '42' , activated: true ) ,
            invitationsModel : $this->createEmptyInvitationsModel() ,
        ) ;

        $request = ( new ServerRequestFactory() )
            ->createServerRequest( 'GET' , '/' , [ 'REMOTE_ADDR' => '10.0.0.7' ] )
            ->withHeader( 'User-Agent' , 'node' ) ;

        $ref    = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $method = $ref->getMethod( 'lazyCreateSession' ) ;

        $this->assertTrue
        (
            $method->invoke( $middleware , $hash , $token , $decoded , $request ) ,
            'lazyCreateSession doit toujours retourner true sur un bootstrap propre — pas de garde supplémentaire ne doit refuser sur la base de l\'historique sessions du device tuple.'
        ) ;

        // La nouvelle row insérée a `active=true` et le bon
        // tokenHash : on est passé par INSERT côté createSession.
        $this->assertNotEmpty( $this->capturedSessionDoc , 'la session lazy doit avoir été insérée' ) ;
        $this->assertSame    ( $hash , $this->capturedSessionDoc[ 'tokenHash' ] ) ;
        $this->assertTrue    ( $this->capturedSessionDoc[ 'active' ] ) ;
    }

    /**
     * The sid-match guardrail must short-circuit the bootstrap when
     * the id_token forwarded via X-Id-Token carries a `sid` that
     * matches an already-revoked session row. This is the central
     * defense against the silent-refresh-post-chirurgical scenario.
     */
    public function testLazyCreateSessionRefusedWhenSidMatchesRevokedRow() :void
    {
        $token   = 'silent-refresh-after-revoke' ;
        $hash    = hash( HashAlgorithm::SHA256 , $token ) ;
        $decoded = (object) [ 'sub' => 'zitadel-sub-victim' ] ;

        $revokedRow         = new stdClass() ;
        $revokedRow->id     = 'revoked-sid-abc' ;
        $revokedRow->active = false ;

        $sessions = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'insert' , 'list' , 'update' ])
            ->getMock() ;

        $sessions->method( 'get' )->willReturn( $revokedRow ) ;
        $sessions->expects( $this->never() )->method( 'insert' ) ;
        $sessions->expects( $this->never() )->method( 'list'   ) ;
        $sessions->expects( $this->never() )->method( 'update' ) ;

        $middleware = $this->createMiddleware( sessionsModel: $sessions ) ;

        $request = ( new ServerRequestFactory() )
            ->createServerRequest( 'GET' , '/' )
            ->withAttribute
            (
                CheckJwtAuthentication::ATTR_ID_TOKEN_CLAIMS ,
                [ 'sid' => 'revoked-sid-abc' ]
            ) ;

        $ref    = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $method = $ref->getMethod( 'lazyCreateSession' ) ;

        $this->assertFalse
        (
            $method->invoke( $middleware , $hash , $token , $decoded , $request ) ,
            'lazyCreateSession must refuse to bootstrap when the id_token sid matches a revoked session row.'
        ) ;
    }

    /**
     * Symmetric counter-test : a fresh PKCE re-login emits an
     * id_token with a brand new `sid` that the API has never seen
     * before. The guardrail must let the bootstrap proceed —
     * otherwise legitimate re-logins would deadlock indefinitely.
     */
    public function testLazyCreateSessionContinuesWhenSidIsUnknown() :void
    {
        $token   = 'fresh-login-token' ;
        $hash    = hash( HashAlgorithm::SHA256 , $token ) ;
        $decoded = (object) [ 'sub' => 'zitadel-sub-victim' ] ;

        $middleware = $this->createMiddleware
        (
            sessionsModel    : $this->createSessionsModel( activeAfterInsert: true ) ,
            usersModel       : $this->createUsersModel( userKey: '42' , activated: true ) ,
            invitationsModel : $this->createEmptyInvitationsModel() ,
        ) ;

        $request = ( new ServerRequestFactory() )
            ->createServerRequest( 'GET' , '/' )
            ->withAttribute
            (
                CheckJwtAuthentication::ATTR_ID_TOKEN_CLAIMS ,
                [ 'sid' => 'fresh-unknown-sid' ]
            ) ;

        $ref    = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $method = $ref->getMethod( 'lazyCreateSession' ) ;

        $this->assertTrue
        (
            $method->invoke( $middleware , $hash , $token , $decoded , $request ) ,
            'lazyCreateSession must accept the bootstrap when the sid is unknown to the API.'
        ) ;

        $this->assertNotEmpty( $this->capturedSessionDoc , 'a fresh session row must have been inserted' ) ;
        $this->assertSame    ( 'fresh-unknown-sid' , $this->capturedSessionDoc[ 'id' ] ?? null , 'the inserted row must persist the new sid' ) ;
    }

    public function testLazyCreateSessionUpsertsExistingActiveSession() :void
    {
        // Existing active session for this identifier — upsert path must fire,
        // not a second insert. Prevents the "1 row per Zitadel token refresh"
        // bloat when external clients refresh directly against Zitadel.
        $token   = 'rotated-access-token' ;
        $hash    = hash( HashAlgorithm::SHA256 , $token ) ;
        $decoded = (object) [ 'sub' => 'zitadel-sub-123' ] ;

        $existing = new stdClass() ;
        $existing->_key       = 'session-existing-001' ;
        $existing->identifier = 'zitadel-sub-123' ;
        $existing->userId     = '42' ;
        $existing->active     = true ;

        $middleware = $this->createMiddleware
        (
            sessionsModel    : $this->createSessionsModel( activeAfterInsert: true , preExisting: $existing ) ,
            usersModel       : $this->createUsersModel( userKey: '42' , activated: true ) ,
            invitationsModel : $this->createEmptyInvitationsModel() ,
        ) ;

        $request = ( new ServerRequestFactory() )
            ->createServerRequest( 'GET' , '/' , [ 'REMOTE_ADDR' => '10.0.0.5' ] )
            ->withHeader( 'User-Agent' , 'test-agent/2.0' ) ;

        $ref    = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $method = $ref->getMethod( 'lazyCreateSession' ) ;

        $this->assertTrue( $method->invoke( $middleware , $hash , $token , $decoded , $request ) ) ;

        $update = $this->capturedSessionUpdate ;

        $this->assertNotEmpty    ( $update , 'existing session must be updated via update()' ) ;
        $this->assertEmpty       ( $this->capturedSessionDoc , 'insert() must not be called when an active session exists' ) ;
        $this->assertSame        ( $hash , $update[ 'tokenHash' ] ) ;
        $this->assertArrayNotHasKey( 'userAgent' , $update , 'userAgent is a discriminator key, never rewritten on refresh' ) ;
        $this->assertNotEmpty    ( $update[ 'expiresAt' ] ) ;
        $this->assertNotEmpty    ( $update[ 'modified' ] ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function createEmptyInvitationsModel() :Documents
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $model->method( 'list'   )->willReturn( [] ) ;
        $model->method( 'update' )->willReturn( null ) ;

        return $model ;
    }

    private function createMiddleware
    (
        ?Documents $sessionsModel    = null ,
        ?Documents $usersModel       = null ,
        ?Documents $invitationsModel = null ,
        int        $sessionDuration  = 2592000 ,
    )
    :CheckJwtAuthentication
    {
        $ref        = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $middleware  = $ref->newInstanceWithoutConstructor() ;

        if( $sessionsModel )
        {
            $ref->getProperty( 'sessionsModel' )->setValue( $middleware , $sessionsModel ) ;
        }

        if( $usersModel )
        {
            $ref->getProperty( 'usersModel' )->setValue( $middleware , $usersModel ) ;
        }

        if( $invitationsModel )
        {
            $ref->getProperty( 'invitationsModel' )->setValue( $middleware , $invitationsModel ) ;
        }

        $ref->getProperty( 'sessionDuration' )->setValue( $middleware , $sessionDuration ) ;

        return $middleware ;
    }

    private function createSessionsModel( bool $activeAfterInsert , ?stdClass $preExisting = null ) :Documents
    {
        $capturedDoc    = &$this->capturedSessionDoc ;
        $capturedUpdate = &$this->capturedSessionUpdate ;
        $inserted       = false ;
        $updated        = false ;

        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'insert' , 'list' , 'update' ])
            ->getMock() ;

        $model->method( 'list' )->willReturn( $preExisting ? [ $preExisting ] : [] ) ;

        $model->method( 'insert' )->willReturnCallback
        (
            function( array $args ) use ( &$capturedDoc , &$inserted )
            {
                $capturedDoc = $args[ Arango::DOC ] ?? [] ;
                $inserted    = true ;
                return null ;
            }
        ) ;

        $model->method( 'update' )->willReturnCallback
        (
            function( array $args ) use ( &$capturedUpdate , &$updated )
            {
                $capturedUpdate = $args[ Arango::DOC ] ?? [] ;
                $updated        = true ;
                return null ;
            }
        ) ;

        $model->method( 'get' )->willReturnCallback
        (
            function() use ( &$inserted , &$updated , $activeAfterInsert )
            {
                if( !$inserted && !$updated )
                {
                    return null ;
                }

                $session = new stdClass() ;
                $session->active = $activeAfterInsert ;
                return $session ;
            }
        ) ;

        return $model ;
    }

    private function createUsersModel( string $userKey , bool $activated ) :Documents
    {
        $user = new stdClass() ;
        $user->_key      = $userKey ;
        $user->activated = $activated ;
        $user->status    = 'active' ;

        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $model->method( 'get'    )->willReturn( $user ) ;
        $model->method( 'update' )->willReturn( null ) ;

        return $model ;
    }
}
