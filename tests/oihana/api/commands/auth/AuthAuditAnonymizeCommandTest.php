<?php

namespace tests\oihana\api\commands\auth ;

use DI\Container;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use Symfony\Component\Console\Tester\CommandTester;

use oihana\api\commands\auth\AuthAuditAnonymizeCommand;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;

use org\schema\constants\Schema;

use xyz\oihana\schema\constants\Oihana;

/**
 * What `auth:audit:anonymize` takes, and what is left of an audit log it anonymized.
 *
 * The store is a double : it answers the rows old enough that do not carry the date of the anonymization, and applies the
 * patches it receives. The filter it cannot run is read in the query.
 *
 * @package tests\oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( AuthAuditAnonymizeCommand::class )]
final class AuthAuditAnonymizeCommandTest extends TestCase
{
    /**
     * The age of the audit logs, in days, by key. One that is not here is older than any threshold.
     *
     * @var array<string, int>
     */
    private array $ages = [] ;

    /**
     * The audit logs of the store, by key.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $logs = [] ;

    /**
     * Every query the store received.
     *
     * @var list<array{ query: string , binds: array<string, mixed> }>
     */
    private array $queries = [] ;

    /**
     * The conditions of the count, and its binds.
     *
     * @var array<string, mixed>
     */
    private array $count = [] ;

    // =========================================================================
    // Which audit logs are taken
    // =========================================================================

    public function testAnAuditLogIsTakenByItsAgeAndByTheDateItLacksAlone() :void
    {
        $this->logs = [ 'a' => [ Schema::AGENT => '1' ] ] ;

        $this->launch() ;

        $read = $this->queries[ 0 ][ 'query' ] ;

        $this->assertStringContainsString( 'doc.anonymized == null' , $read ) ;
        $this->assertMatchesRegularExpression( '/DATE_DIFF\(doc\.created,DATE_NOW\(\),"d"[^)]*\) >= @days/' , $read ) ;
        $this->assertStringNotContainsString( 'doc.agent' , $read , 'an audit log without an agent would be left out' ) ;

        $this->assertSame( 1095 , $this->queries[ 0 ][ 'binds' ][ 'days' ] ) ;
        $this->assertCount( 2 , $this->count[ Arango::CONDITIONS ] , 'the count and the read take the same rows' ) ;
    }

    public function testTheNumberOfDaysComesFromTheOptionThenFromTheConfiguration() :void
    {
        $this->logs = [ 'a' => [] ] ;

        $this->launch( init : [ AuthAuditAnonymizeCommand::ANONYMIZE_AFTER => 400 ] ) ;

        $this->assertSame( 400 , $this->count[ Arango::BINDS ][ 'days' ] ) ;

        $this->launch( [ '--days' => '30' ] , [ AuthAuditAnonymizeCommand::ANONYMIZE_AFTER => 400 ] ) ;

        $this->assertSame( 30 , $this->count[ Arango::BINDS ][ 'days' ] ) ;
    }

    // =========================================================================
    // What is left of them
    // =========================================================================

    public function testTheTraceOfARequestKeepsWhatWasDoneAndLosesWhoDidIt() :void
    {
        $this->logs[ 'a' ] =
        [
            Schema::ADDITIONAL_TYPE => 'UpdateAction' ,
            Schema::AGENT           => '1' ,
            Schema::CREATED         => '2001-01-01T00:00:00Z' ,
            Schema::IDENTIFIER      => 'sub-1' ,
            Schema::MODIFIED        => '2001-01-01T00:00:00Z' ,
            Schema::OBJECT          => (object) [ Schema::EMAIL => 'lea@example.com' ] ,
            Oihana::IP              => '203.0.113.42' ,
            Oihana::METHOD          => 'PATCH' ,
            Oihana::PATH            => '/users/7' ,
            Oihana::RESOURCE        => 'users' ,
            Oihana::RESOURCE_ID     => '7' ,
            Oihana::STATUS_CODE     => 200 ,
        ] ;

        $tester = $this->launch() ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( '1 audit log(s) anonymized.' , $tester->getDisplay() ) ;

        $log  = $this->logs[ 'a' ] ;
        $date = $log[ AuthAuditAnonymizeCommand::ANONYMIZED ] ;

        $this->assertNotEmpty( $date ) ;
        $this->assertNotSame( '2001-01-01T00:00:00Z' , $date ) ;

        $this->assertSame
        (
            [
                Schema::ADDITIONAL_TYPE               => 'UpdateAction' ,
                Schema::AGENT                         => null ,
                Schema::CREATED                       => '2001-01-01T00:00:00Z' ,
                Schema::IDENTIFIER                    => null ,
                Schema::MODIFIED                      => $date ,
                Schema::OBJECT                        => null ,
                Oihana::IP                            => '203.0.113.0' ,
                Oihana::METHOD                        => 'PATCH' ,
                Oihana::PATH                          => '/users/*' ,
                Oihana::RESOURCE                      => 'users' ,
                Oihana::RESOURCE_ID                   => null ,
                Oihana::STATUS_CODE                   => 200 ,
                AuthAuditAnonymizeCommand::ANONYMIZED => $date ,
            ] ,
            $log
        ) ;
    }

    /**
     * A role was given to an account : what is left says which role, no longer to which account.
     *
     * @return void
     */
    public function testTheKeyOfAnAccountLeavesThePathWhereverItIs() :void
    {
        $this->logs =
        [
            'a' => [ Oihana::PATH => '/users/42/roles/7'      , Oihana::RESOURCE => 'users' , Oihana::RESOURCE_ID => '42'        ] ,
            'b' => [ Oihana::PATH => '/me/favorites/users/42' , Oihana::RESOURCE => 'me'    , Oihana::RESOURCE_ID => 'favorites' ] ,
        ] ;

        $this->launch() ;

        $this->assertSame( '/users/*/roles/7'      , $this->logs[ 'a' ][ Oihana::PATH        ] ) ;
        $this->assertNull(                           $this->logs[ 'a' ][ Oihana::RESOURCE_ID ] ) ;
        $this->assertSame( '/me/favorites/users/*' , $this->logs[ 'b' ][ Oihana::PATH        ] ) ;
        $this->assertSame( 'favorites'             , $this->logs[ 'b' ][ Oihana::RESOURCE_ID ] ) ;
    }

    /**
     * What was done to an order stays readable : only an account is a person.
     *
     * @return void
     */
    public function testTheKeyOfAnotherResourceStays() :void
    {
        $this->logs[ 'a' ] = [ Oihana::PATH => '/orders/12/lines/3' , Oihana::RESOURCE => 'orders' , Oihana::RESOURCE_ID => '12' ] ;

        $this->launch() ;

        $this->assertSame( '/orders/12/lines/3' , $this->logs[ 'a' ][ Oihana::PATH        ] ) ;
        $this->assertSame( '12'                 , $this->logs[ 'a' ][ Oihana::RESOURCE_ID ] ) ;
    }

    public function testTheTryOfAPasswordHasNoAgentAndIsAnonymized() :void
    {
        $this->logs[ 'a' ] =
        [
            Schema::IDENTIFIER => 'sub-1' ,
            Oihana::EVENT      => 'password.changed' ,
            Oihana::IP         => '2001:db8:cafe::1' ,
            Oihana::OUTCOME    => 'failure' ,
        ] ;

        $this->launch() ;

        $this->assertNull(                      $this->logs[ 'a' ][ Schema::IDENTIFIER ] ) ;
        $this->assertSame( '2001:db8:cafe::'  , $this->logs[ 'a' ][ Oihana::IP         ] ) ;
        $this->assertSame( 'password.changed' , $this->logs[ 'a' ][ Oihana::EVENT      ] ) ;
        $this->assertSame( 'failure'          , $this->logs[ 'a' ][ Oihana::OUTCOME    ] ) ;
    }

    public function testTheTraceOfACommandLosesThePeopleAndTheFreeTexts() :void
    {
        $this->logs[ 'a' ] =
        [
            Schema::ACTOR    => (object) [ Schema::EMAIL => 'marie@example.com' ] ,
            Schema::RESULT   => (object) [ Schema::EMAIL => 'marie@example.com' ] ,
            Schema::TARGET   => (object) [ Schema::EMAIL => 'lea@example.com'   ] ,
            Oihana::EVENT    => 'superadmin.deleted_via_cli' ,
            Oihana::OUTCOME  => 'failure' ,
            Oihana::REASON   => 'Lea left' ,
            'errorMessage'   => 'lea@example.com was not found' ,
            'zitadelMessage' => 'lea@example.com : password too short' ,
        ] ;

        $this->launch() ;

        foreach( [ Schema::ACTOR , Schema::RESULT , Schema::TARGET , Oihana::REASON , 'errorMessage' , 'zitadelMessage' ] as $field )
        {
            $this->assertArrayHasKey( $field , $this->logs[ 'a' ] ) ;
            $this->assertNull( $this->logs[ 'a' ][ $field ] , $field ) ;
        }

        $this->assertStringNotContainsStringIgnoringCase( 'lea'   , (string) json_encode( $this->logs[ 'a' ] ) ) ;
        $this->assertStringNotContainsStringIgnoringCase( 'marie' , (string) json_encode( $this->logs[ 'a' ] ) ) ;

        $this->assertSame( 'superadmin.deleted_via_cli' , $this->logs[ 'a' ][ Oihana::EVENT   ] ) ;
        $this->assertSame( 'failure'                    , $this->logs[ 'a' ][ Oihana::OUTCOME ] ) ;
    }

    public function testAnAttributeATraceDoesNotHaveIsNotGivenToIt() :void
    {
        $this->logs[ 'a' ] = [ Schema::IDENTIFIER => null ] ;

        $this->launch() ;

        foreach( [ Schema::ACTOR , Schema::OBJECT , Schema::RESULT , Schema::TARGET , Oihana::PATH , Oihana::REASON , Oihana::RESOURCE_ID , 'errorMessage' , 'zitadelMessage' ] as $field )
        {
            $this->assertArrayNotHasKey( $field , $this->logs[ 'a' ] , $field ) ;
        }
    }

    // =========================================================================
    // What was sent
    // =========================================================================

    /**
     * At 90 days an audit log loses what was sent and nothing else ; at 1095 it is anonymized ; before, it does not change.
     *
     * @return void
     */
    public function testWhatWasSentGoesBeforeTheRest() :void
    {
        $log =
        [
            Schema::AGENT      => '1' ,
            Schema::IDENTIFIER => 'sub-1' ,
            Schema::MODIFIED   => '2001-01-01T00:00:00Z' ,
            Schema::OBJECT     => (object) [ Schema::EMAIL => 'lea@example.com' ] ,
            Oihana::IP         => '203.0.113.42' ,
            Oihana::PATH       => '/users/7' ,
        ] ;

        $this->ages = [ 'recent' => 89 , 'middle' => 90 , 'old' => 1095 ] ;
        $this->logs = [ 'recent' => $log , 'middle' => $log , 'old' => $log ] ;

        $tester = $this->launch( init : [ AuthAuditAnonymizeCommand::OBJECT_AFTER => 90 ] ) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( '1 audit log(s) anonymized.'               , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'The body of 1 audit log(s) was cleared.'  , $tester->getDisplay() ) ;

        $this->assertSame( $log                                 , $this->logs[ 'recent' ] ) ;
        $this->assertSame( [ ...$log , Schema::OBJECT => null ] , $this->logs[ 'middle' ] , 'the body alone goes, the date of modification stays' ) ;
        $this->assertNull( $this->logs[ 'old' ][ Schema::AGENT  ] ) ;
        $this->assertNull( $this->logs[ 'old' ][ Schema::OBJECT ] ) ;
    }

    /**
     * The trace of a command, told by its `event`, keeps its `object`.
     *
     * @return void
     */
    public function testTheTraceOfACommandKeepsWhatItTells() :void
    {
        $this->ages = [ 'a' => 500 ] ;
        $this->logs = $before = [ 'a' => [ Oihana::EVENT => 'roles.permissions.grant' , Schema::OBJECT => (object) [ Schema::NAME => 'admin' ] ] ] ;

        $tester = $this->launch( init : [ AuthAuditAnonymizeCommand::OBJECT_AFTER => 90 ] ) ;

        $this->assertStringContainsString( 'No audit log holds an old body.' , $tester->getDisplay() ) ;
        $this->assertSame( $before , $this->logs ) ;
    }

    /**
     * The filter the store cannot run is read in the query : never anonymized, not a command, with a body, old enough.
     *
     * @return void
     */
    public function testWhatWasSentIsTakenByItsOwnConditions() :void
    {
        $this->ages = [ 'a' => 500 ] ;
        $this->logs = [ 'a' => [ Schema::OBJECT => (object) [] ] ] ;

        $this->launch( init : [ AuthAuditAnonymizeCommand::OBJECT_AFTER => 90 ] ) ;

        $read = $this->queries[ 0 ][ 'query' ] ;

        $this->assertStringContainsString( 'doc.anonymized == null' , $read ) ;
        $this->assertStringContainsString( 'doc.event == null'      , $read ) ;
        $this->assertStringContainsString( 'doc.object != null'     , $read ) ;
        $this->assertMatchesRegularExpression( '/DATE_DIFF\(doc\.created,DATE_NOW\(\),"d"[^)]*\) >= @days/' , $read ) ;
        $this->assertSame( 90 , $this->queries[ 0 ][ 'binds' ][ 'days' ] ) ;
    }

    /**
     * Nothing is cleared without a number of days, nor with 0 ; the option takes over the configuration.
     *
     * @return void
     */
    public function testTheDaysOfWhatWasSentComeFromTheOptionThenFromTheConfiguration() :void
    {
        $this->ages = [ 'a' => 500 ] ;
        $this->logs = $before = [ 'a' => [ Schema::OBJECT => (object) [] ] ] ;

        $this->assertStringNotContainsString( 'body' , $this->launch()->getDisplay() , 'without a number of days, what was sent stays' ) ;
        $this->assertSame( $before , $this->logs ) ;

        $this->launch( [ '--object-days' => '0' ] , [ AuthAuditAnonymizeCommand::OBJECT_AFTER => 90 ] ) ;

        $this->assertSame( $before , $this->logs ) ;

        $this->launch( [ '--object-days' => '501' ] , [ AuthAuditAnonymizeCommand::OBJECT_AFTER => 90 ] ) ;

        $this->assertSame( $before , $this->logs ) ;

        $this->launch( [ '--object-days' => '500' ] ) ;

        $this->assertNull( $this->logs[ 'a' ][ Schema::OBJECT ] ) ;
    }

    /**
     * A dry run counts, and sends no query that writes.
     *
     * @return void
     */
    public function testADryRunTellsHowManyWouldLoseWhatWasSent() :void
    {
        $this->ages = [ 'a' => 500 ] ;
        $this->logs = $before = [ 'a' => [ Schema::OBJECT => (object) [] ] ] ;

        $tester = $this->launch( [ '--dry-run' => true ] , [ AuthAuditAnonymizeCommand::OBJECT_AFTER => 90 ] ) ;

        $this->assertStringContainsString( 'The body of 1 audit log(s) would be cleared.' , $tester->getDisplay() ) ;
        $this->assertSame( $before , $this->logs    ) ;
        $this->assertSame( []      , $this->queries ) ;
    }

    // =========================================================================
    // The run
    // =========================================================================

    public function testASecondRunChangesNothing() :void
    {
        $this->logs = [ 'a' => [ Schema::IDENTIFIER => 'sub-1' ] , 'b' => [ Oihana::IP => '203.0.113.42' ] ] ;

        $this->launch() ;

        $first  = $this->logs ;
        $tester = $this->launch() ;

        $this->assertStringContainsString( 'No audit log was anonymized.' , $tester->getDisplay() ) ;
        $this->assertSame( $first , $this->logs , 'the date of the anonymization would move' ) ;
    }

    public function testADryRunCountsAndWritesNothing() :void
    {
        $this->logs = $before = [ 'a' => [ Schema::AGENT => '1' ] , 'b' => [ Oihana::IP => '203.0.113.42' ] ] ;

        $tester = $this->launch([ '--dry-run' => true ]) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->getStatusCode() ) ;
        $this->assertStringContainsString( '2 audit log(s) would be anonymized.' , $tester->getDisplay() ) ;
        $this->assertSame( $before , $this->logs    ) ;
        $this->assertSame( []      , $this->queries ) ;

        $this->logs = [] ;

        $this->assertStringContainsString( 'No audit logs to anonymize.' , $this->launch([ '--dry-run' => true ])->getDisplay() ) ;
    }

    public function testWithoutAModelNothingIsDoneAndTheCommandSaysSo() :void
    {
        $tester = new CommandTester( new AuthAuditAnonymizeCommand( 'audit:anonymize' , new Container() ) ) ;

        $this->assertSame( ExitCode::SUCCESS , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'No audit logs model configured' , $tester->getDisplay() ) ;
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

        $command = new AuthAuditAnonymizeCommand( 'audit:anonymize' , new Container() ,
        [
            AuthAuditAnonymizeCommand::AUDIT_LOGS_MODEL => $model ?? $this->store() ,
            ...$init ,
        ]) ;

        $tester = new CommandTester( $command ) ;

        $tester->execute( $input ) ;

        return $tester ;
    }

    /**
     * The audit logs old enough that do not carry the date of the anonymization, as the store answers them.
     *
     * @param string $filter What the filter reads : the pass that clears what was sent reads `doc.object`.
     * @param int    $days   The age an audit log is taken from.
     *
     * @return list<object>
     */
    private function pending( string $filter , int $days ) :array
    {
        $rows = [] ;

        foreach( $this->logs as $key => $log )
        {
            $body = !str_contains( $filter , 'doc.object' ) || ( isset( $log[ Schema::OBJECT ] ) && !isset( $log[ Oihana::EVENT ] ) ) ;

            if( !isset( $log[ 'anonymized' ] ) && $body && ( $this->ages[ $key ] ?? PHP_INT_MAX ) >= $days )
            {
                $rows[] = (object) [ Schema::_KEY => $key , ...$log ] ;
            }
        }

        return $rows ;
    }

    /**
     * A model over {@see self::$logs}.
     *
     * @return Documents
     */
    private function store() :Documents
    {
        $model = $this->createStub( Documents::class ) ;

        $model->collection = 'audit_logs' ;

        $model->method( 'count' )->willReturnCallback( function( array $init ) :int
        {
            $this->count = $init ;

            return count( $this->pending( implode( ' ' , $init[ Arango::CONDITIONS ] ) , $init[ Arango::BINDS ][ 'days' ] ) ) ;
        }) ;

        $model->method( 'getDocuments' )->willReturnCallback( function( string $query , array $binds = [] ) :array
        {
            $this->queries[] = [ 'query' => $query , 'binds' => $binds ] ;

            if( !str_contains( $query , 'UPDATE' ) )
            {
                return $this->pending( $query , $binds[ 'days' ] ) ;
            }

            $written = [] ;

            foreach( $binds[ Arango::DOCUMENTS ] as $patch )
            {
                $key = $patch[ Schema::_KEY ] ;

                unset( $patch[ Schema::_KEY ] ) ;

                $this->logs[ $key ] = [ ...$this->logs[ $key ] , ...$patch ] ;

                $written[] = $key ;
            }

            return $written ;
        }) ;

        return $model ;
    }
}
