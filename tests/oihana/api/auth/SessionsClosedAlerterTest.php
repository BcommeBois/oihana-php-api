<?php

namespace tests\oihana\api\auth ;

use DateTimeImmutable ;
use DateTimeZone ;

use oihana\api\auth\ClosedSessions ;
use oihana\api\auth\CurrentCaller ;
use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\auth\SessionsClosedAlerter ;
use oihana\api\enums\Config ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LogLevel ;

use tests\oihana\api\mail\RecordingMailer ;
use tests\oihana\api\middlewares\RecordingLogger ;

use xyz\oihana\schema\auth\User ;

/**
 * The email that leaves when someone closes the sessions of everyone : who did it, when, and what to do when it was not expected.
 *
 * @package tests\oihana\api\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( SessionsClosedAlerter::class )]
final class SessionsClosedAlerterTest extends TestCase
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
     * The number of accounts read.
     */
    private int $read = 0 ;

    protected function setUp() :void
    {
        $this->logger = new RecordingLogger() ;
        $this->mailer = new RecordingMailer() ;
        $this->read   = 0 ;
    }

    public function testTheEmailSaysWhoAndWhenAndWhatToDo() :void
    {
        $this->alerter()->onAllClosed( new ClosedSessions( sessions : 42 , keptAccount : '7' ) ) ;

        $this->assertCount( 1 , $this->mailer->emails ) ;
        $this->assertSame( '[STAGING] Sécurité : toutes les sessions ont été fermées' , $this->mailer->emails[ 0 ]->getSubject() ) ;
        $this->assertSame
        (
            [
                'Toutes les sessions ont été fermées : chaque personne doit se reconnecter.' ,
                'Rien n\'est supprimé, et aucun mot de passe n\'a changé.' ,
                '' ,
                '  Fermées : 42' ,
                '  Par     : Léa Martin' ,
                '  Le      : 29/12/2026 14:05' ,
                '  Fiche   : https://app.example.com/admin/users/7' ,
                '' ,
                'Si ce n\'était pas prévu :' ,
                '  - demander à cette personne, qui garde la session qu\'elle utilisait ;' ,
                '  - si ce n\'est pas elle, son compte est peut-être volé : changer son mot de passe, puis fermer ses sessions.' ,
            ] ,
            $this->body()
        ) ;
    }

    public function testAServiceKeepsNoSessionAndHasNoPage() :void
    {
        $this->alerter( caller : new CurrentCaller()->identify( 'service:42' ) , service : new ServiceCall()->identify( '42' , 'partner' ) )
             ->onAllClosed( new ClosedSessions( sessions : 3 ) ) ;

        $body = $this->body() ;

        $this->assertContains( '  Par     : le compte de service partner' , $body ) ;
        $this->assertContains( '  - chercher qui a utilisé cet accès, et le désactiver s\'il est volé.' , $body ) ;
        $this->assertStringNotContainsString( 'Fiche' , implode( "\n" , $body ) ) ;
    }

    public function testWithoutAnAddressThePageOfTheAccountIsLeftOut() :void
    {
        $this->alerter( accountUrl : '' )->onAllClosed( new ClosedSessions( keptAccount : '7' ) ) ;

        $this->assertStringNotContainsString( 'Fiche' , implode( "\n" , $this->body() ) ) ;
    }

    public function testTheEmailWaitsForTheResponseAndKeepsTheTimeOfTheClosing() :void
    {
        $minute = 5 ;
        $after  = new AfterResponse( $this->logger , static function() :void {} ) ;

        $this->alerter( after : $after , clock : function() use ( &$minute ) :DateTimeImmutable { return $this->date( $minute ) ; } )
             ->onAllClosed( new ClosedSessions( keptAccount : '7' ) ) ;

        $this->assertSame( 0  , $this->read , 'Nothing is read before the response.' ) ;
        $this->assertSame( [] , $this->mailer->emails ) ;

        $minute = 59 ;
        $after->run() ;

        $this->assertContains( '  Le      : 29/12/2026 14:05' , $this->body() ) ;
    }

    public function testTheClosingIsLoggedEvenWhenTheEmailCannotLeave() :void
    {
        $this->alerter( mailer : new RecordingMailer( 'no route' ) )->onAllClosed( new ClosedSessions( sessions : 42 ) ) ;

        $this->assertSame( [ LogLevel::WARNING , LogLevel::ERROR ] , array_column( $this->logger->lines , 'level' ) ) ;
        $this->assertSame( 'The sessions of everyone were closed by account-1 : 42 sessions.' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testACallerNobodyKnowsIsLoggedAsSuch() :void
    {
        $this->alerter( caller : new CurrentCaller() )->onAllClosed( new ClosedSessions() ) ;

        $this->assertStringContainsString( 'an unknown caller' , $this->logger->lines[ 0 ][ 'message' ] ) ;
        $this->assertContains( '  Par     : personne de connecté' , $this->body() ) ;
    }

    /**
     * The alerter under test. By default, Léa Martin is connected.
     *
     * @param CurrentCaller|null                $caller     Who is connected.
     * @param ServiceCall|null                  $service    The service account that calls.
     * @param string                            $accountUrl The address of the page of an account.
     * @param RecordingMailer|null              $mailer     The mailer ; `null` : the one that keeps the emails.
     * @param AfterResponse|null                $after      What waits for the response.
     * @param callable():DateTimeImmutable|null $clock      The clock ; `null` : 29/12/2026 14:05.
     *
     * @return SessionsClosedAlerter
     */
    private function alerter
    (
        ?CurrentCaller   $caller     = null ,
        ?ServiceCall     $service    = null ,
        string           $accountUrl = 'https://app.example.com/admin/users/{userId}' ,
        ?RecordingMailer $mailer     = null ,
        ?AfterResponse   $after      = null ,
        ?callable        $clock      = null
    )
    :SessionsClosedAlerter
    {
        $users = $this->createStub( Documents::class ) ;

        $users->method( 'get' )->willReturnCallback( function( array $init ) :?object
        {
            $this->read++ ;

            return $init[ Arango::VALUE ] === 'account-1' ? new User( [ Schema::GIVEN_NAME => 'Léa' , Schema::FAMILY_NAME => 'Martin' ] ) : null ;
        }) ;

        return new SessionsClosedAlerter
        (
            users         : $users ,
            mailer        : new SecurityAlertMailer
            (
                mailer : $mailer ?? $this->mailer ,
                alerts : [ Config::ENABLED => true , Config::ENVIRONMENT => 'staging' , Config::EMAILS => [ 'ops@example.com' ] ] ,
                sender : [ Config::FROM => 'noreply@example.com' ] ,
                logger : $this->logger ,
            ) ,
            caller        : $caller ?? new CurrentCaller()->identify( 'account-1' ) ,
            serviceCall   : $service ,
            accountUrl    : $accountUrl ,
            afterResponse : $after ,
            logger        : $this->logger ,
            console       : false ,
            clock         : $clock ?? fn() :DateTimeImmutable => $this->date( 5 ) ,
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

    /**
     * The 29/12/2026 at 14 h, and some minutes.
     *
     * @param int $minute The minutes.
     *
     * @return DateTimeImmutable
     */
    private function date( int $minute ) :DateTimeImmutable
    {
        return new DateTimeImmutable( '2026-12-29 14:00' , new DateTimeZone( 'Europe/Paris' ) )->setTime( 14 , $minute ) ;
    }
}
