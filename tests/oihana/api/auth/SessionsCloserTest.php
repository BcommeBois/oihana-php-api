<?php

namespace tests\oihana\api\auth ;

use RuntimeException ;
use stdClass ;

use oihana\api\auth\ClosedSessions ;
use oihana\api\auth\SessionsCloser ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use oihana\enums\http\HttpStatusCode ;

use oihana\zitadel\enums\ZitadelOutput ;
use oihana\zitadel\ZitadelClient ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LogLevel ;

use tests\oihana\api\middlewares\RecordingLogger ;

use xyz\oihana\schema\auth\Session ;
use xyz\oihana\schema\constants\SessionRevocationReason ;

/**
 * The sessions of everyone are closed in the base at once, then in Zitadel one by one.
 *
 * @package tests\oihana\api\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( ClosedSessions::class )]
#[CoversClass( SessionsCloser::class )]
final class SessionsCloserTest extends TestCase
{
    /**
     * What Zitadel was asked : the session, and the seconds it has to answer.
     *
     * @var list<array{0: string, 1: int|null}>
     */
    private array $asked = [] ;

    /**
     * The variables of the query that writes.
     *
     * @var array<string, mixed>
     */
    private array $binds = [] ;

    /**
     * What was logged.
     */
    private RecordingLogger $logger ;

    /**
     * The query that writes.
     */
    private string $query = '' ;

    /**
     * How the session to keep was looked for.
     *
     * @var list<array<string, mixed>>
     */
    private array $read = [] ;

    protected function setUp() :void
    {
        $this->logger = new RecordingLogger() ;
    }

    public function testEveryoneIsConcernedByDefault() :void
    {
        $before = time() ;
        $closed = $this->closer()->close() ;

        $this->assertSame( [] , $this->read , 'No session is kept : none is looked for.' ) ;
        $this->assertSame( 'sessions' , $this->binds[ '@sessions' ] ) ;
        $this->assertSame( 'users'    , $this->binds[ '@users'    ] ) ;
        $this->assertSame( []         , $this->binds[ 'spared'    ] ) ;
        $this->assertNull( $this->binds[ 'keptSession' ] ) ;
        $this->assertNull( $this->binds[ 'keptAccount' ] ) ;
        $this->assertGreaterThanOrEqual( $before , $this->binds[ 'cutoff' ] ) ;
        $this->assertSame( SessionRevocationReason::EMERGENCY_REVOKE , $this->binds[ 'reason' ] ) ;
        $this->assertNull( $closed->keptAccount ) ;
    }

    public function testTheAccountsToSpareAreLeftOutOfBothWritings() :void
    {
        $this->closer()->close( [ '7' , '8' ] ) ;

        $this->assertSame( [ '7' , '8' ] , $this->binds[ 'spared' ] ) ;
        $this->assertStringContainsString( 's.userId NOT IN @spared' , $this->query ) ;
        $this->assertStringContainsString( 'u._key NOT IN @spared'   , $this->query ) ;
    }

    /**
     * A closed session must stay in the base : its date of expiration, at which the base removes it, is emptied.
     */
    public function testAClosedSessionStaysInTheBase() :void
    {
        $this->closer()->close() ;

        $this->assertStringContainsString( 'expiresAt : null' , $this->query ) ;
    }

    public function testTheSessionInUseIsKeptWithItsAccountAndItsSignIn() :void
    {
        $closed = $this->closer( kept : [ Schema::_KEY => 's1' , Schema::ID => 'sid-1' , Session::USER_ID => '7' ] )->close( keptSession : 's1' , keptTokenIssuedAt : 1000 ) ;

        $this->assertSame( 's1'    , $this->read[ 0 ][ Arango::VALUE ] ) ;
        $this->assertSame( 's1'    , $this->binds[ 'keptSession' ] ) ;
        $this->assertSame( 'sid-1' , $this->binds[ 'keptSid'     ] ) ;
        $this->assertSame( '7'     , $this->binds[ 'keptAccount' ] ) ;
        $this->assertSame( 1000    , $this->binds[ 'keptCutoff'  ] ) ;
        $this->assertSame( '7'     , $closed->keptAccount ) ;
    }

    public function testASessionWithoutASignInIsKeptAlone() :void
    {
        $this->closer( kept : [ Schema::_KEY => 's1' , Schema::ID => null , Session::USER_ID => '7' ] )->close( keptSession : 's1' ) ;

        $this->assertSame( 's1' , $this->binds[ 'keptSession' ] ) ;
        $this->assertNull( $this->binds[ 'keptSid'    ] ) ;
        $this->assertNull( $this->binds[ 'keptCutoff' ] ) ;
    }

    public function testAnUnknownSessionKeepsNothing() :void
    {
        $closed = $this->closer()->close( keptSession : 'gone' , keptTokenIssuedAt : 1000 ) ;

        $this->assertCount( 1 , $this->read ) ;
        $this->assertNull( $this->binds[ 'keptSession' ] ) ;
        $this->assertNull( $this->binds[ 'keptAccount' ] ) ;
        $this->assertNull( $closed->keptAccount ) ;
    }

    public function testTheResultCountsWhatWasWrittenAndNamesEachSignInOnce() :void
    {
        $closed = $this->closer( (object) [ 'sessions' => 5 , 'accounts' => 3 , 'sids' => [ 'sid-1' , null , 'sid-2' , '' , 'sid-1' ] ] )->close() ;

        $this->assertSame( 5 , $closed->sessions ) ;
        $this->assertSame( 3 , $closed->accounts ) ;
        $this->assertSame( [ 'sid-1' , 'sid-2' ] , $closed->sids ) ;
    }

    public function testAnAnswerWithoutARowClosesNothing() :void
    {
        $closed = $this->closer( null )->close() ;

        $this->assertSame( [ 0 , 0 , [] ] , [ $closed->sessions , $closed->accounts , $closed->sids ] ) ;
    }

    public function testAFailureOfTheBaseIsTold() :void
    {
        $this->expectException( RuntimeException::class ) ;

        $this->closer( new RuntimeException( 'base down' ) )->close() ;
    }

    public function testEachSessionIsClosedInZitadelWithALimitedTime() :void
    {
        $steps  = 0 ;
        $closed = $this->closer( timeout : 3 )->tellZitadel( [ 'sid-1' , 'sid-2' ] , onEach : function() use ( &$steps ) :void { $steps++ ; } ) ;

        $this->assertSame( 2 , $closed ) ;
        $this->assertSame( 2 , $steps ) ;
        $this->assertSame( [ [ 'sid-1' , 3 ] , [ 'sid-2' , 3 ] ] , $this->asked ) ;
        $this->assertSame( [] , $this->logger->lines ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>|RuntimeException, 1: int, 2: int}>
     */
    public static function answers() :array
    {
        return
        [
            'closed'            => [ [ ZitadelOutput::SUCCESS => true ] , 1 , 0 ] ,
            'already gone'      => [ [ ZitadelOutput::SUCCESS => false , ZitadelOutput::STATUS => HttpStatusCode::NOT_FOUND ] , 1 , 0 ] ,
            'refused'           => [ [ ZitadelOutput::SUCCESS => false , ZitadelOutput::STATUS => HttpStatusCode::FORBIDDEN ] , 0 , 1 ] ,
            'without an answer' => [ new RuntimeException( 'timeout' ) , 0 , 1 ] ,
        ] ;
    }

    /**
     * @param array<string, mixed>|RuntimeException $answer What Zitadel answers.
     * @param int                                   $closed The sessions counted as closed there.
     * @param int                                   $logged The lines logged.
     */
    #[DataProvider( 'answers' )]
    public function testASessionZitadelDoesNotCloseIsLogged( array|RuntimeException $answer , int $closed , int $logged ) :void
    {
        $this->assertSame( $closed , $this->closer( answer : $answer )->tellZitadel( [ 'sid-1' ] ) ) ;
        $this->assertCount( $logged , $this->logger->lines ) ;
    }

    public function testAFailureDoesNotStopTheNextOnes() :void
    {
        $this->assertSame( 0 , $this->closer( answer : new RuntimeException( 'timeout' ) )->tellZitadel( [ 'sid-1' , 'sid-2' ] ) ) ;
        $this->assertCount( 2 , $this->asked ) ;
    }

    /**
     * Each reading of the clock adds four seconds : the third session would start after the ten seconds given.
     */
    public function testZitadelIsLeftOnceTheTimeIsSpent() :void
    {
        $time   = 0.0 ;
        $closer = $this->closer( clock : function() use ( &$time ) :float { return $time += 4 ; } ) ;

        $this->assertSame( 2 , $closer->tellZitadel( [ 'sid-1' , 'sid-2' , 'sid-3' , 'sid-4' ] , 10 ) ) ;
        $this->assertCount( 2 , $this->asked ) ;
        $this->assertSame( [ LogLevel::WARNING ] , array_column( $this->logger->lines , 'level' ) ) ;
        $this->assertStringContainsString( '2 sessions' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testWithoutZitadelNoSessionIsClosedThere() :void
    {
        $closer = new SessionsCloser( $this->sessions( null , null ) , $this->users() ) ;

        $this->assertSame( 0 , $closer->tellZitadel( [ 'sid-1' ] ) ) ;
    }

    /**
     * The closer under test.
     *
     * @param object|null                           $row     What the base answers to the query that writes ; an exception is thrown.
     * @param array<string, mixed>|null             $kept    The session to keep, as the base holds it ; `null` : it is unknown.
     * @param array<string, mixed>|RuntimeException $answer  What Zitadel answers.
     * @param int                                   $timeout The seconds Zitadel has for one session.
     * @param callable():float|null                 $clock   The clock.
     *
     * @return SessionsCloser
     */
    private function closer
    (
        ?object                $row     = new stdClass() ,
        ?array                 $kept    = null ,
        array|RuntimeException $answer  = [ ZitadelOutput::SUCCESS => true ] ,
        int                    $timeout = SessionsCloser::DEFAULT_TIMEOUT ,
        ?callable              $clock   = null
    )
    :SessionsCloser
    {
        $zitadel = $this->createStub( ZitadelClient::class ) ;

        $zitadel->method( 'revokeSession' )->willReturnCallback( function( string $sid , ?int $seconds ) use ( $answer ) :array
        {
            $this->asked[] = [ $sid , $seconds ] ;

            return $answer instanceof RuntimeException ? throw $answer : $answer ;
        }) ;

        return new SessionsCloser( $this->sessions( $row , $kept ) , $this->users() , $zitadel , $timeout , $this->logger , $clock ) ;
    }

    /**
     * The model of the sessions.
     *
     * @param object|null               $row  What the base answers to the query that writes ; an exception is thrown.
     * @param array<string, mixed>|null $kept The session to keep ; `null` : it is unknown.
     *
     * @return Documents
     */
    private function sessions( ?object $row , ?array $kept ) :Documents
    {
        $model = $this->createStub( Documents::class ) ;

        $model->collection = 'sessions' ;

        $model->method( 'get' )->willReturnCallback( function( array $init ) use ( $kept ) :?object
        {
            $this->read[] = $init ;

            return $kept === null ? null : new Session( $kept ) ;
        }) ;

        $model->method( 'getDocuments' )->willReturnCallback( function( string $query , array $binds ) use ( $row ) :array
        {
            $this->query = $query ;
            $this->binds = $binds ;

            return match( true )
            {
                $row instanceof RuntimeException => throw $row ,
                $row === null                    => [] ,
                default                          => [ $row ] ,
            } ;
        }) ;

        return $model ;
    }

    /**
     * The model of the accounts.
     *
     * @return Documents
     */
    private function users() :Documents
    {
        $model = $this->createStub( Documents::class ) ;

        $model->collection = 'users' ;

        return $model ;
    }
}
