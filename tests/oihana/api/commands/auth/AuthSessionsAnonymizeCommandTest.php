<?php

namespace tests\oihana\api\commands\auth ;

use DI\Container;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use Symfony\Component\Console\Tester\CommandTester;

use oihana\api\commands\auth\AuthSessionsAnonymizeCommand;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\Session;

/**
 * Which closed sessions `auth:sessions:anonymize` takes, and what is left of them.
 *
 * The store is a double : it answers the sessions that still have something of {@see self::PERSONAL}, and applies the patches
 * it receives. The filter it cannot run is read in the query.
 *
 * @package tests\oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( AuthSessionsAnonymizeCommand::class )]
final class AuthSessionsAnonymizeCommandTest extends TestCase
{
    /**
     * What tells whose session it was.
     *
     * @var list<string>
     */
    private const array PERSONAL = [ Schema::IDENTIFIER , Session::TOKEN_HASH , Session::USER_AGENT , Session::USER_ID ] ;

    /**
     * The conditions of the count, and its binds.
     *
     * @var array<string, mixed>
     */
    private array $count = [] ;

    /**
     * Every query the store received.
     *
     * @var list<array{ query: string , binds: array<string, mixed> }>
     */
    private array $queries = [] ;

    /**
     * The sessions of the store, by key.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $sessions = [] ;

    // =========================================================================
    // Which sessions are taken
    // =========================================================================

    /**
     * 🚨 The "or" is put between parentheses : without them, a session still open would be taken for its user agent alone.
     */
    public function testASessionIsTakenWhenItIsClosedOldAndNotAnonymizedYet() :void
    {
        $this->sessions = [ 'a' => $this->session() ] ;

        $this->launch() ;

        $read = $this->queries[ 0 ][ 'query' ] ;

        $this->assertStringContainsString( 'doc.active == false && doc.revokedAt != null && ' , $read ) ;
        $this->assertStringContainsString( ' && (doc.identifier != null || doc.tokenHash != null || doc.userAgent != null || doc.userId != null)' , $read ) ;
        $this->assertMatchesRegularExpression( '/DATE_DIFF\(doc\.revokedAt,DATE_NOW\(\),"d"[^)]*\) >= @days/' , $read ) ;

        $this->assertSame( 30 , $this->queries[ 0 ][ 'binds' ][ 'days' ] ) ;
        $this->assertCount( 4 , $this->count[ Arango::CONDITIONS ] , 'the count and the read take the same rows' ) ;
    }

    public function testTheNumberOfDaysComesFromTheOptionThenFromTheConfiguration() :void
    {
        $this->sessions = [ 'a' => $this->session() ] ;

        $this->launch( init : [ AuthSessionsAnonymizeCommand::ANONYMIZE_AFTER => 40 ] ) ;

        $this->assertSame( 40 , $this->count[ Arango::BINDS ][ 'days' ] ) ;

        $this->launch( [ '--days' => '10' ] , [ AuthSessionsAnonymizeCommand::ANONYMIZE_AFTER => 40 ] ) ;

        $this->assertSame( 10 , $this->count[ Arango::BINDS ][ 'days' ] ) ;
    }

    // =========================================================================
    // What is left of them
    // =========================================================================

    public function testASessionLosesTheAddressTheBrowserTheTokenAndTheIdentifier() :void
    {
        $this->sessions = [ 'a' => $this->session() ] ;

        $tester = $this->launch() ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;

        $this->assertAnonymized( $this->sessions[ 'a' ] ) ;
        $this->assertSame( 'the-application' , $this->sessions[ 'a' ][ Session::CLIENT_ID ] ) ;
    }

    /**
     * A client may send no user agent : the session kept its whole IP address, taken for a session already anonymized.
     */
    public function testASessionOpenedWithoutAUserAgentIsAnonymizedToo() :void
    {
        $this->sessions = [ 'a' => [ ...$this->session() , Session::USER_AGENT => null ] ] ;

        $this->launch() ;

        $this->assertAnonymized( $this->sessions[ 'a' ] ) ;
    }

    /**
     * A session anonymized the former way still has the key of the account beside the hash : it is taken again, once.
     *
     * @return void
     */
    public function testASessionAnonymizedTheFormerWayLosesTheKeyOfTheAccount() :void
    {
        $this->sessions[ 'a' ] =
        [
            ...$this->session() ,
            Schema::IDENTIFIER  => md5( 'anonymized:sub-1' ) ,
            Session::TOKEN_HASH => null ,
            Session::USER_AGENT => null ,
        ] ;

        $this->launch() ;

        $this->assertAnonymized( $this->sessions[ 'a' ] ) ;
        $this->assertStringContainsString( 'No session was anonymized.' , $this->launch()->getDisplay() ) ;
    }

    // =========================================================================
    // The run
    // =========================================================================

    public function testASecondRunChangesNothing() :void
    {
        $this->sessions = [ 'a' => $this->session() , 'b' => [ ...$this->session() , Session::USER_AGENT => null ] ] ;

        $this->launch() ;

        $first  = $this->sessions ;
        $tester = $this->launch() ;

        $this->assertStringContainsString( 'No session was anonymized.' , $tester->getDisplay() ) ;
        $this->assertSame( $first , $this->sessions , 'the date of the change would move' ) ;
    }

    public function testADryRunCountsAndWritesNothing() :void
    {
        $this->sessions = $before = [ 'a' => $this->session() , 'b' => $this->session() ] ;

        $tester = $this->launch([ '--dry-run' => true ]) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( '2 session(s) would be anonymized.' , $tester->getDisplay() ) ;
        $this->assertSame( $before , $this->sessions ) ;
        $this->assertSame( []      , $this->queries  ) ;

        $this->sessions = [] ;

        $this->assertStringContainsString( 'No sessions to anonymize.' , $this->launch([ '--dry-run' => true ])->getDisplay() ) ;
    }

    public function testWithoutAModelNothingIsDoneAndTheCommandSaysSo() :void
    {
        $tester = new CommandTester( new AuthSessionsAnonymizeCommand( 'sessions:anonymize' , new Container() ) ) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'No sessions model configured' , $tester->getDisplay() ) ;
    }

    public function testAFailureOfTheStoreIsAFailureOfTheCommand() :void
    {
        $model = $this->createStub( Documents::class ) ;

        $model->method( 'count' )->willThrowException( new RuntimeException( 'the store is down' ) ) ;

        $tester = $this->launch( model : $model ) ;

        $this->assertSame( ExitCode::FAILURE , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( 'the store is down' , $tester->getDisplay() ) ;
    }

    // =========================================================================
    // Harness
    // =========================================================================

    /**
     * Asserts that nothing in a session tells whose it was.
     *
     * @param array<string, mixed> $session The session, once the command has run.
     *
     * @return void
     */
    private function assertAnonymized( array $session ) :void
    {
        foreach( self::PERSONAL as $field )
        {
            $this->assertArrayHasKey( $field , $session ) ;
            $this->assertNull( $session[ $field ] , $field ) ;
        }

        $this->assertSame( '203.0.113.0' , $session[ Session::IP ] ) ;
        $this->assertEquals( (object) [] , $session[ Session::METADATA ] ) ;
    }

    /**
     * Runs the command on the store, or on the model given.
     *
     * @param array<string, mixed> $input The options of the run.
     * @param array<string, mixed> $init  The settings of the command, on top of the model.
     * @param Documents|null       $model The model, in place of {@see self::store()}.
     *
     * @return CommandTester
     */
    private function launch( array $input = [] , array $init = [] , ?Documents $model = null ) :CommandTester
    {
        $this->queries = [] ;

        $command = new AuthSessionsAnonymizeCommand( 'sessions:anonymize' , new Container() ,
        [
            AuthSessionsAnonymizeCommand::SESSIONS_MODEL => $model ?? $this->store() ,
            ...$init ,
        ]) ;

        $tester = new CommandTester( $command ) ;

        $tester->execute( $input ) ;

        return $tester ;
    }

    /**
     * The sessions that still have something of {@see self::PERSONAL}, as the store answers them.
     *
     * @return list<object>
     */
    private function pending() :array
    {
        $rows = [] ;

        foreach( $this->sessions as $key => $session )
        {
            if( array_any( self::PERSONAL , static fn( string $field ) :bool => isset( $session[ $field ] ) ) )
            {
                $rows[] = (object) [ Schema::_KEY => $key , ...$session ] ;
            }
        }

        return $rows ;
    }

    /**
     * A session closed long ago.
     *
     * @return array<string, mixed>
     */
    private function session() :array
    {
        return
        [
            Schema::ACTIVE      => false ,
            Schema::IDENTIFIER  => 'sub-1' ,
            Session::CLIENT_ID  => 'the-application' ,
            Session::IP         => '203.0.113.42' ,
            Session::METADATA   => (object) [ 'device' => 'phone' ] ,
            Session::REVOKED_AT => '2001-01-01T00:00:00Z' ,
            Session::TOKEN_HASH => 'the-hash-of-a-token' ,
            Session::USER_AGENT => 'Mozilla/5.0' ,
            Session::USER_ID    => '42' ,
        ] ;
    }

    /**
     * A model over {@see self::$sessions}.
     *
     * @return Documents
     */
    private function store() :Documents
    {
        $model = $this->createStub( Documents::class ) ;

        $model->collection = 'sessions' ;

        $model->method( 'count' )->willReturnCallback( function( array $init ) :int
        {
            $this->count = $init ;

            return count( $this->pending() ) ;
        }) ;

        $model->method( 'getDocuments' )->willReturnCallback( function( string $query , array $binds = [] ) :array
        {
            $this->queries[] = [ 'query' => $query , 'binds' => $binds ] ;

            if( !str_contains( $query , 'UPDATE' ) )
            {
                return $this->pending() ;
            }

            $written = [] ;

            foreach( $binds[ Arango::DOCUMENTS ] as $patch )
            {
                $key = $patch[ Schema::_KEY ] ;

                unset( $patch[ Schema::_KEY ] ) ;

                $this->sessions[ $key ] = [ ...$this->sessions[ $key ] , ...$patch ] ;

                $written[] = $key ;
            }

            return $written ;
        }) ;

        return $model ;
    }
}
