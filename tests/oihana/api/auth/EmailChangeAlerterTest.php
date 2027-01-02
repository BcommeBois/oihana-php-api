<?php

namespace tests\oihana\api\auth ;

use DateTimeImmutable ;
use DateTimeZone ;
use RuntimeException ;

use oihana\api\auth\CurrentCaller ;
use oihana\api\auth\EmailChangeAlerter ;
use oihana\api\enums\Config ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LogLevel ;

use tests\oihana\api\mail\RecordingMailer ;
use tests\oihana\api\middlewares\RecordingLogger ;

use xyz\oihana\schema\auth\User ;

/**
 * The email that leaves when the address of an administrator is about to change, or has changed.
 *
 * @package tests\oihana\api\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( EmailChangeAlerter::class )]
final class EmailChangeAlerterTest extends TestCase
{
    /**
     * What was logged.
     */
    private RecordingLogger $logger ;

    /**
     * The mailer behind the alerts.
     */
    private RecordingMailer $mailer ;

    /**
     * The accounts whose roles were read.
     *
     * @var list<array{0:string, 1:array<mixed>}>
     */
    private array $read = [] ;

    /**
     * The timezone of PHP before the test.
     */
    private string $timezone = '' ;

    protected function setUp() :void
    {
        $this->timezone = date_default_timezone_get() ;

        date_default_timezone_set( 'Europe/Paris' ) ;

        $this->logger = new RecordingLogger() ;
        $this->mailer = new RecordingMailer() ;
        $this->read   = [] ;
    }

    protected function tearDown() :void
    {
        date_default_timezone_set( $this->timezone ) ;
    }

    public function testARequestSaysUntilWhenItCanBeCancelled() :void
    {
        $this->alerter()->onRequested( $this->account() , 'paul.morel@example.net' , '2027-01-15T11:50:00Z' ) ;

        $this->assertSame( '[STAGING] Sécurité : changement d\'adresse demandé, Paul Morel' , $this->mailer->emails[ 0 ]->getSubject() ) ;
        $this->assertSame
        (
            [
                'Une nouvelle adresse a été demandée pour le compte de Paul Morel. Elle ne sert pas encore : il faut la confirmer avant le 15/01/2027 12:50.' ,
                '' ,
                '  Compte           : Paul Morel (paul@example.com)' ,
                '  Nouvelle adresse : paul.morel@example.net' ,
                '  Par              : Léa Martin' ,
                '  Le               : 12/01/2027 12:50' ,
                '  Fiche            : https://app.example.com/admin/users/7' ,
                '' ,
                'Si ce n\'était pas prévu :' ,
                '  - demander à Paul Morel, sans utiliser la nouvelle adresse ;' ,
                '  - si ce n\'est pas cette personne, annuler la demande depuis sa fiche.' ,
            ] ,
            $this->body()
        ) ;
        $this->assertSame( [ [ '7' , [ AQL::RAW => true ] ] ] , $this->read ) ;
    }

    public function testADirectChangeSaysThatTheAddressServesAlready() :void
    {
        $this->alerter()->onChanged( $this->account() , 'paul.morel@example.net' ) ;

        $this->assertSame( '[STAGING] Sécurité : adresse changée, Paul Morel' , $this->mailer->emails[ 0 ]->getSubject() ) ;
        $this->assertSame
        (
            [
                'L\'adresse du compte de Paul Morel a été changée. Elle sert tout de suite, car ce compte n\'a jamais été activé.' ,
                'Une invitation déjà envoyée ne fonctionne plus.' ,
            ] ,
            array_slice( $this->body() , 0 , 2 )
        ) ;
        $this->assertSame( '  - si ce n\'est pas cette personne, remettre la bonne adresse depuis sa fiche, puis l\'inviter de nouveau.' , $this->body()[ 11 ] ?? null ) ;
    }

    public function testTheLogNamesTheAccountAndNoAddress() :void
    {
        $this->alerter()->onRequested( $this->account() , 'paul.morel@example.net' , '2027-01-15T11:50:00Z' ) ;
        $this->alerter()->onChanged  ( $this->account() , 'paul.morel@example.net' ) ;

        $this->assertSame
        (
            [ 'A new address was asked for the account 7 by account-1.' , 'The address of the account 7 was changed by account-1.' ] ,
            array_column( $this->logger->lines , 'message' )
        ) ;
    }

    public function testAnAccountWithoutAWatchedRoleIsNotTold() :void
    {
        $this->alerter( roles : [ 'reader' ] )->onRequested( $this->account() , 'paul.morel@example.net' , '2027-01-15T11:50:00Z' ) ;
        $this->alerter( roles : []           )->onChanged  ( $this->account() , 'paul.morel@example.net' ) ;

        $this->assertSame( [] , $this->mailer->emails ) ;
        $this->assertSame( [] , $this->logger->lines  ) ;
    }

    public function testEachWatchedRoleCounts() :void
    {
        $this->alerter( roles : [ 'reader' , 'admin' ] )->onChanged( $this->account() , 'paul.morel@example.net' ) ;

        $this->assertCount( 1 , $this->mailer->emails ) ;
    }

    public function testWithoutAWatchedRoleNothingIsRead() :void
    {
        $this->alerter( watched : [] )->onChanged( $this->account() , 'paul.morel@example.net' ) ;

        $this->assertSame( [] , $this->read ) ;
        $this->assertSame( [] , $this->mailer->emails ) ;
    }

    /**
     * 🚨 A base that does not answer must not hide the change of an administrator.
     */
    public function testAnAccountWhoseRolesCannotBeReadIsTold() :void
    {
        $this->alerter( roles : null )->onChanged( $this->account() , 'paul.morel@example.net' ) ;

        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertSame( [ LogLevel::ERROR , LogLevel::WARNING ] , array_column( $this->logger->lines , 'level' ) ) ;
    }

    public function testAnAccountWithoutNameNorAddressIsToldByItsKey() :void
    {
        $this->alerter()->onChanged( (object) [ Schema::_KEY => '7' ] , 'paul.morel@example.net' ) ;

        $this->assertContains( '  Compte           : 7' , $this->body() ) ;
    }

    public function testWithoutAnAddressThePageIsLeftOut() :void
    {
        $this->alerter( accountUrl : '' )->onChanged( $this->account() , 'paul.morel@example.net' ) ;

        $this->assertStringNotContainsString( '  Fiche' , implode( "\n" , $this->body() ) ) ;
    }

    public function testACallerNobodyKnowsIsLoggedAsSuch() :void
    {
        $this->alerter( caller : new CurrentCaller() )->onChanged( $this->account() , 'paul.morel@example.net' ) ;

        $this->assertSame( 'The address of the account 7 was changed by an unknown caller.' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testTheEmailWaitsForTheResponse() :void
    {
        $after = new AfterResponse( $this->logger , static function() :void {} ) ;

        $this->alerter( after : $after )->onChanged( $this->account() , 'paul.morel@example.net' ) ;

        $this->assertSame( [] , $this->read , 'Nothing is read before the response.' ) ;
        $this->assertSame( [] , $this->mailer->emails ) ;

        $after->run() ;

        $this->assertCount( 1 , $this->mailer->emails ) ;
    }

    /**
     * The account whose address changes.
     *
     * @return User
     */
    private function account() :User
    {
        return new User( [ Schema::_KEY => '7' , Schema::EMAIL => 'paul@example.com' , Schema::GIVEN_NAME => 'Paul' , Schema::FAMILY_NAME => 'Morel' ] ) ;
    }

    /**
     * The alerter under test. By default, Léa Martin is connected, and the account is a superadmin.
     *
     * @param list<string>|null  $roles      The roles of the account ; `null` : they cannot be read.
     * @param list<string>       $watched    The roles whose accounts are told.
     * @param CurrentCaller|null $caller     Who is connected.
     * @param string             $accountUrl The address of the page of an account.
     * @param AfterResponse|null $after      What waits for the response.
     *
     * @return EmailChangeAlerter
     */
    private function alerter
    (
        ?array         $roles      = [ 'superadmin' ] ,
        array          $watched    = [ 'superadmin' , 'admin' ] ,
        ?CurrentCaller $caller     = null ,
        string         $accountUrl = 'https://app.example.com/admin/users/{userId}' ,
        ?AfterResponse $after      = null
    )
    :EmailChangeAlerter
    {
        $edges = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'getOutboundVertices' ])->getStub() ;

        $edges->method( 'getOutboundVertices' )->willReturnCallback( function( string $from , array $init ) use ( $roles ) :array
        {
            $this->read[] = [ $from , $init ] ;

            return array_map
            (
                static fn( string $name ) :object => (object) [ Schema::NAME => $name ] ,
                $roles ?? throw new RuntimeException( 'the base is down' )
            ) ;
        }) ;

        $users = $this->createStub( Documents::class ) ;

        $users->method( 'get' )->willReturnCallback
        (
            static fn( array $init ) :?object => $init[ Arango::VALUE ] === 'account-1' ? new User( [ Schema::GIVEN_NAME => 'Léa' , Schema::FAMILY_NAME => 'Martin' ] ) : null
        ) ;

        return new EmailChangeAlerter
        (
            userHasRoles  : $edges ,
            users         : $users ,
            mailer        : new SecurityAlertMailer
            (
                mailer : $this->mailer ,
                alerts : [ Config::ENABLED => true , Config::ENVIRONMENT => 'staging' , Config::EMAILS => [ 'ops@example.com' ] ] ,
                sender : [ Config::FROM => 'noreply@example.com' ] ,
                logger : $this->logger ,
            ) ,
            caller        : $caller ?? new CurrentCaller()->identify( 'account-1' ) ,
            watched       : $watched ,
            accountUrl    : $accountUrl ,
            afterResponse : $after ,
            logger        : $this->logger ,
            console       : false ,
            clock         : static fn() :DateTimeImmutable => new DateTimeImmutable( '2027-01-12 12:50' , new DateTimeZone( 'Europe/Paris' ) ) ,
        ) ;
    }

    /**
     * The lines of the email, after the one that says where it comes from.
     *
     * @return list<string>
     */
    private function body() :array
    {
        $this->assertNotSame( [] , $this->mailer->emails , 'An email was expected.' ) ;

        return array_slice( explode( "\n" , (string) $this->mailer->emails[ 0 ]->getTextBody() ) , 2 ) ;
    }
}
