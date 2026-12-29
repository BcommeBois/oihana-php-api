<?php

namespace tests\oihana\api\mail ;

use oihana\api\enums\Config ;
use oihana\api\mail\SecurityAlertMailer ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LogLevel ;

use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Address ;

use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * The email of a security alert : who receives it, what it says, and what happens when it cannot leave.
 */
#[CoversClass( SecurityAlertMailer::class )]
final class SecurityAlertMailerTest extends TestCase
{
    /**
     * The alerts of the scheduled jobs, as the configuration gives them.
     */
    private const array ALERTS =
    [
        Config::ENABLED     => true ,
        Config::ENVIRONMENT => ' staging ' ,
        Config::MACHINE     => 'api-vm' ,
        Config::EMAILS      => [ 'ops@example.com' ] ,
    ] ;

    /**
     * The sender, as the configuration gives it.
     */
    private const array SENDER = [ Config::FROM => ' noreply@example.com ' , Config::FROM_NAME => 'Acme' ] ;

    /**
     * What the mailer logged.
     */
    private RecordingLogger $logger ;

    /**
     * The mailer behind the alerts.
     */
    private RecordingMailer $mailer ;

    protected function setUp() :void
    {
        $this->logger = new RecordingLogger() ;
        $this->mailer = new RecordingMailer() ;
    }

    public function testTheEmailSaysWhereItComesFromThenWhatHappened() :void
    {
        $this->assertTrue( $this->alerts()->send( 'une chose est arrivée' , [ 'Une chose est arrivée.' , 'Une autre.' ] ) ) ;

        $this->assertCount( 1 , $this->mailer->emails ) ;

        $email = $this->mailer->emails[ 0 ] ;
        $lines = explode( "\n" , (string) $email->getTextBody() ) ;

        $this->assertSame( '[STAGING] Sécurité : une chose est arrivée' , $email->getSubject() ) ;
        $this->assertSame( [ '"Acme" <noreply@example.com>' ] , $this->addresses( $email->getFrom() ) ) ;
        $this->assertStringStartsWith( 'STAGING — api-vm' , $lines[ 0 ] ) ;
        $this->assertStringEndsWith( '/srv/api' , $lines[ 0 ] ) ;
        $this->assertSame( [ '' , 'Une chose est arrivée.' , 'Une autre.' ] , array_slice( $lines , 1 ) ) ;
        $this->assertSame( [] , $this->logger->lines ) ;
    }

    /**
     * @return array<string, array{0: mixed, 1: list<string>}>
     */
    public static function recipients() :array
    {
        return
        [
            'those of the security'          => [ [ ' lea@example.com ' , 'marie@example.com' ] , [ 'lea@example.com' , 'marie@example.com' ] ] ,
            'what is not a text is left out' => [ [ 42 , '' , '  ' , null , 'lea@example.com' ] , [ 'lea@example.com' ] ] ,
            'none : those of the alerts'     => [ []                                            , [ 'ops@example.com' ] ] ,
            'only blanks : the same'         => [ [ ' ' ]                                       , [ 'ops@example.com' ] ] ,
        ] ;
    }

    /**
     * @param array<mixed> $emails   The recipients of the security.
     * @param list<string> $expected Who receives the email.
     */
    #[DataProvider( 'recipients' )]
    public function testTheRecipientsOfTheSecurityComeFirst( array $emails , array $expected ) :void
    {
        $this->assertTrue( $this->alerts( emails : $emails )->send( 'x' , [] ) ) ;
        $this->assertSame( $expected , $this->addresses( $this->mailer->emails[ 0 ]->getTo() ) ) ;
    }

    public function testNothingLeavesWhenTheAlertsAreOff() :void
    {
        $this->assertFalse( $this->alerts( alerts : [ Config::ENABLED => false ] + self::ALERTS )->send( 'x' , [] ) ) ;
        $this->assertFalse( $this->alerts( alerts : [ Config::EMAILS => [ 'ops@example.com' ] ] )->send( 'x' , [] ) ) ;

        $this->assertSame( [] , $this->mailer->emails ) ;
        $this->assertSame( [] , $this->logger->lines , 'Turned off on purpose : nothing to say.' ) ;
    }

    public function testAnAlertThatHasNobodyToGoToIsLogged() :void
    {
        $this->assertFalse( $this->alerts( alerts : [ Config::EMAILS => null ] + self::ALERTS )->send( 'x' , [] ) ) ;
        $this->assertWarned() ;
    }

    public function testAnAlertWithoutASenderIsLogged() :void
    {
        $this->assertFalse( $this->alerts( sender : [ Config::FROM => ' ' ] )->send( 'x' , [] ) ) ;
        $this->assertWarned() ;
    }

    public function testAnAlertWithoutAMailerIsLogged() :void
    {
        $this->assertFalse( new SecurityAlertMailer( null , self::ALERTS , [] , self::SENDER , '/srv/api' , $this->logger )->send( 'x' , [] ) ) ;
        $this->assertWarned() ;
    }

    public function testWithoutAnEnvironmentTheSubjectSaysSo() :void
    {
        $this->alerts( alerts : [ Config::ENVIRONMENT => ' ' ] + self::ALERTS )->send( 'x' , [] ) ;

        $this->assertSame( '[ENVIRONNEMENT INCONNU] Sécurité : x' , $this->mailer->emails[ 0 ]->getSubject() ) ;
    }

    public function testAnEmailThatCannotLeaveIsLoggedWithoutTheAddress() :void
    {
        $alerts = $this->alerts( mailer : new RecordingMailer( 'refused for <marie@example.com>' ) ) ;

        $this->assertFalse( $alerts->send( 'x' , [] ) ) ;
        $this->assertCount( 1 , $this->logger->lines ) ;
        $this->assertSame( LogLevel::ERROR , $this->logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertStringContainsString( 'refused for' , $this->logger->lines[ 0 ][ 'message' ] ) ;
        $this->assertStringNotContainsString( 'marie@example.com' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testAnAddressThatIsNotOneDoesNotThrow() :void
    {
        $this->assertFalse( $this->alerts( emails : [ 'not an address' ] )->send( 'x' , [] ) ) ;
        $this->assertSame( LogLevel::ERROR , $this->logger->lines[ 0 ][ 'level' ] ) ;
    }

    /**
     * The addresses of an email, as they are written.
     *
     * @param list<Address> $addresses The addresses.
     *
     * @return list<string> The same, as texts.
     */
    private function addresses( array $addresses ) :array
    {
        return array_map( static fn( Address $address ) :string => $address->toString() , $addresses ) ;
    }

    /**
     * The mailer of the alerts under test.
     *
     * @param array<mixed>         $alerts The alerts of the scheduled jobs.
     * @param array<mixed>         $emails The recipients of the security.
     * @param array<mixed>         $sender The sender.
     * @param MailerInterface|null $mailer The mailer ; `null` : the one that keeps the emails.
     *
     * @return SecurityAlertMailer
     */
    private function alerts( array $alerts = self::ALERTS , array $emails = [] , array $sender = self::SENDER , ?MailerInterface $mailer = null ) :SecurityAlertMailer
    {
        return new SecurityAlertMailer( $mailer ?? $this->mailer , $alerts , $emails , $sender , '/srv/api' , $this->logger ) ;
    }

    /**
     * Checks that one warning was logged, and that no email left.
     *
     * @return void
     */
    private function assertWarned() :void
    {
        $this->assertSame( [] , $this->mailer->emails ) ;
        $this->assertCount( 1 , $this->logger->lines ) ;
        $this->assertSame( LogLevel::WARNING , $this->logger->lines[ 0 ][ 'level' ] ) ;
    }
}
