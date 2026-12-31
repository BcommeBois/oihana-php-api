<?php

namespace tests\oihana\api\contact ;

use DateTimeImmutable ;
use RuntimeException ;

use oihana\api\contact\ContactMailer ;
use oihana\api\contact\ContactMessage ;
use oihana\api\exceptions\ContactRefusedException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Mailer\Exception\TransportException ;
use Symfony\Component\Mime\Address ;

use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * Who receives a message, what the mail says, and what keeps it from leaving.
 *
 * @package tests\oihana\api\contact
 * @author  Marc Alcaraz
 */
#[CoversClass( ContactMailer::class )]
final class ContactMailerTest extends TestCase
{
    protected function setUp() :void
    {
        $this->box    = new ContactMailbox() ;
        $this->logger = new RecordingLogger() ;
    }

    private ContactMailbox $box ;

    private RecordingLogger $logger ;

    public function testEachKindHasItsSubject() :void
    {
        foreach( [ 'access' => 'Accès demandé par Alice Durand' , 'data' => 'Erreur signalée par Alice Durand' , 'problem' => 'Problème signalé par Alice Durand' , 'question' => 'Question posée par Alice Durand' ] as $kind => $subject )
        {
            $this->mailer()->send( new ContactMessage( $kind , 'Bonjour' ) , self::account() ) ;

            $this->assertSame( 'Acme — ' . $subject , $this->box->mails[ count( $this->box->mails ) - 1 ]->getSubject() ) ;
        }
    }

    public function testTheMailTellsEverything() :void
    {
        $context = [ 'page' => '/customers/1234?tab=2' , 'search' => 'ristourne' ] ;

        $this->mailer()->send( new ContactMessage( 'question' , "Bonjour\nMerci" , $context , 'en' ) , self::account() ) ;

        $mail = $this->box->mails[ 0 ] ;
        $html = (string) $mail->getHtmlBody() ;

        $this->assertStringContainsString( "Acme|Question posée par Alice Durand|question|en|Alice Durand|alice@example.com|Bonjour<br />\nMerci|" , $html ) ;
        $this->assertStringContainsString( 'browser=;commit=;device=;page=/customers/1234?tab=2;reference=;search=ristourne;version=;' , $html ) ;
        $this->assertStringContainsString( '|https://app.example.org/customers/1234?tab=2||none' , $html ) ;

        $this->assertSame( [ 'noreply@example.org' ] , self::addresses( $mail->getFrom() ) , 'the sender does not change' ) ;
        $this->assertEquals( [ new Address( 'alice@example.com' , 'Alice Durand' ) ] , $mail->getReplyTo() ) ;
        $this->assertSame( [] , $mail->getAttachments() ) ;
    }

    public function testWhatAPersonWritesIsNeverHtml() :void
    {
        $this->mailer()->send( new ContactMessage( 'problem' , '<img src=x onerror=alert(1)>' , [ 'search' => '"><b>' ] ) , self::account( name : '<i>Alice' ) ) ;

        $html = (string) $this->box->mails[ 0 ]->getHtmlBody() ;

        $this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;' , $html ) ;
        $this->assertDoesNotMatchRegularExpression( '/<(img|b|i)\b/' , $html ) ;
    }

    /**
     * The account opens for who asks for an access, and for nobody else.
     */
    public function testOnlyAnAccessLinksToTheAccount() :void
    {
        $links = [ 'access' => 'https://app.example.org/admin/users/42%2F42' , 'data' => '' , 'problem' => '' , 'question' => '' ] ;

        foreach( $links as $kind => $link )
        {
            $this->mailer()->send( new ContactMessage( $kind , 'Bonjour' ) , self::account( key : '42/42' ) ) ;

            $this->assertStringEndsWith( ';||' . $link . '|none' , (string) $this->box->mails[ count( $this->box->mails ) - 1 ]->getHtmlBody() ) ;
        }
    }

    public function testWithoutTheAddressOfTheApplicationNothingIsLinked() :void
    {
        $message = new ContactMessage( 'access' , 'Bonjour' , [ 'page' => '/help' ] ) ;

        $this->mailer( [ 'accountUrl' => '' , 'appUrl' => '' ] )->send( $message , self::account() ) ;

        $this->assertStringEndsWith( ';|||none' , (string) $this->box->mails[ 0 ]->getHtmlBody() ) ;
    }

    public function testEveryRecipientReceivesTheSameMail() :void
    {
        $this->mailer( [ 'recipients' => [ 'marie@example.org' , ' lea@example.org ' , 'marie@example.org' ] ] )->send( new ContactMessage( 'problem' , 'Bonjour' ) , self::account() ) ;

        $this->assertCount( 1 , $this->box->mails ) ;
        $this->assertSame( [ 'marie@example.org' , 'lea@example.org' ] , self::addresses( $this->box->mails[ 0 ]->getTo() ) ) ;
    }

    public function testAKindMayHaveItsOwnRecipients() :void
    {
        $mailer = $this->mailer( [ 'byKind' => [ 'data' => [ 'erp@example.org' ] , 'access' => [] , 'problem' => [ 'nobody' ] ] ] ) ;

        $this->assertSame( [ 'erp@example.org'  ] , $mailer->recipientsOf( 'data'     ) ) ;
        $this->assertSame( [ 'help@example.org' ] , $mailer->recipientsOf( 'access'   ) ) ;
        $this->assertSame( [ 'help@example.org' ] , $mailer->recipientsOf( 'question' ) ) ;
        $this->assertSame( [] , $this->logger->lines ) ;

        $this->assertSame( [ 'help@example.org' ] , $mailer->recipientsOf( 'problem' ) ) ;
        $this->assertSame( [ 'warning' ] , array_column( $this->logger->lines , 'level' ) ) ;
        $this->assertStringNotContainsString( 'nobody' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testNobodyOrNothingToSendWith() :void
    {
        $refusals =
        [
            'contact_unavailable'   => $this->mailer( [ 'recipients' => [ '' , 12 , 'nobody' ] ] ) ,
            'mailer_not_configured' => new ContactMailer( null , [ 'help@example.org' ] ) ,
        ] ;

        foreach( $refusals as $reason => $mailer )
        {
            try
            {
                $mailer->send( new ContactMessage( 'problem' , 'Bonjour' ) , self::account() ) ;
                $this->fail( $reason ) ;
            }
            catch( ContactRefusedException $exception )
            {
                $this->assertSame( [ $reason , 503 ] , [ $exception->reason , $exception->status ] ) ;
            }
        }
    }

    /**
     * An account may lack an address or a name : the message leaves all the same.
     */
    public function testAnAccountWithoutAnAddressOrANameStillWrites() :void
    {
        $send = function( object $account ) :array
        {
            $this->mailer()->send( new ContactMessage( 'problem' , 'Bonjour' ) , $account ) ;

            $mail = $this->box->mails[ count( $this->box->mails ) - 1 ] ;

            return [ $mail->getSubject() , self::addresses( $mail->getReplyTo() ) ] ;
        } ;

        $this->assertSame( [ 'Acme — Problème signalé par Alice Durand' , [] ] , $send( (object) [ '_key' => '42' , 'givenName' => 'Alice' , 'familyName' => 'Durand' ] ) ) ;
        $this->assertSame( [ 'Acme — Problème signalé par Alice Durand' , [] ] , $send( self::account( email : 'not an address' ) ) ) ;
        $this->assertSame( [ 'Acme — Problème signalé par adurand' , [ 'alice@example.com' ] ] , $send( (object) [ '_key' => '42' , 'name' => 'adurand' , 'email' => 'alice@example.com' ] ) ) ;
        $this->assertSame( [ 'Acme — Problème signalé par alice@example.com' , [ 'alice@example.com' ] ] , $send( (object) [ '_key' => '42' , 'email' => 'alice@example.com' ] ) ) ;
        $this->assertSame( [ 'Acme — Problème signalé par une personne sans nom' , [] ] , $send( (object) [ '_key' => '42' ] ) ) ;
    }

    public function testANameAddsNoLineToTheHeaders() :void
    {
        $this->mailer()->send( new ContactMessage( 'problem' , 'Bonjour' ) , self::account( name : "Alice\r\nBcc: paul@example.com\r\n" ) ) ;

        $mail = $this->box->mails[ 0 ] ;

        $this->assertSame( 'Acme — Problème signalé par Alice Bcc: paul@example.com Durand' , $mail->getSubject() ) ;
        $this->assertDoesNotMatchRegularExpression( '/^Bcc:/mi' , $mail->toString() ) ;
        $this->assertSame( [] , $mail->getBcc() ) ;
    }

    public function testTheImageTellsWhenAndWhere() :void
    {
        $names =
        [
            '/customers/1234'                 => '2026-05-12-22-12-customers-1234.jpg' ,
            '/customers?search=Alice+Durand'  => '2026-05-12-22-12-customers.jpg' ,
            '/help#devis'                     => '2026-05-12-22-12-help.jpg' ,
            '/'                               => '2026-05-12-22-12-capture.jpg' ,
            ''                                => '2026-05-12-22-12-capture.jpg' ,
            '/é à/../Ç<>:"|*'                 => '2026-05-12-22-12-e-a-c.jpg' ,
            '/' . str_repeat( 'abcdefghi/' , 20 ) => '2026-05-12-22-12-abcdefghi-abcdefghi-abcdefghi-abcdefghi-abcdefghi-abcdefghi.jpg' ,
        ] ;

        foreach( $names as $page => $name )
        {
            $this->mailer()->send( new ContactMessage( 'data' , 'Bonjour' , $page === '' ? [] : [ 'page' => $page ] ) , self::account() , 'JPEG' ) ;

            $mail = $this->box->mails[ count( $this->box->mails ) - 1 ] ;

            $this->assertCount( 1 , $mail->getAttachments() ) ;
            $this->assertSame( [ $name , 'image/jpeg' , 'JPEG' ] , [ $mail->getAttachments()[ 0 ]->getFilename() , $mail->getAttachments()[ 0 ]->getContentType() , $mail->getAttachments()[ 0 ]->getBody() ] ) ;
            $this->assertStringEndsWith( '|image' , (string) $mail->getHtmlBody() ) ;
        }
    }

    public function testAMailRefusedByTheServerIsTold() :void
    {
        $this->box->onSend = static fn() => throw new TransportException( '550 no such user' ) ;

        try
        {
            $this->mailer()->send( new ContactMessage( 'problem' , 'Bonjour' ) , self::account() ) ;
            $this->fail( 'the server refuses it' ) ;
        }
        catch( ContactRefusedException $exception )
        {
            $this->assertSame( [ 'email_not_sent' , 502 , 'The mail did not leave' ] , [ $exception->reason , $exception->status , $exception->getMessage() ] ) ;
            $this->assertInstanceOf( TransportException::class , $exception->getPrevious() ) ;
        }
    }

    public function testAnotherFailureIsNotARefusal() :void
    {
        $this->box->onSend = static fn() => throw new RuntimeException( 'disk full' ) ;

        $this->expectExceptionMessage( 'disk full' ) ;

        $this->mailer()->send( new ContactMessage( 'problem' , 'Bonjour' ) , self::account() ) ;
    }

    public function testAnApplicationWritesItsOwnSubjects() :void
    {
        $mailer = $this->mailer( [ 'subjects' => [ 'problem' => 'Problem told by %s' ] ] ) ;

        $mailer->send( new ContactMessage( 'problem'  , 'Hello' ) , self::account() ) ;
        $mailer->send( new ContactMessage( 'question' , 'Hello' ) , self::account() ) ;

        $this->assertSame( 'Acme — Problem told by Alice Durand'  , $this->box->mails[ 0 ]->getSubject() ) ;
        $this->assertSame( 'Acme — Question posée par Alice Durand' , $this->box->mails[ 1 ]->getSubject() , 'a kind left out keeps the default one' ) ;
    }

    private static function account( string $key = '42' , string $name = 'Alice' , string $email = 'alice@example.com' ) :object
    {
        return (object) [ '_key' => $key , 'email' => $email , 'givenName' => $name , 'familyName' => 'Durand' ] ;
    }

    /**
     * @param array<Address> $addresses
     *
     * @return list<string>
     */
    private static function addresses( array $addresses ) :array
    {
        return array_values( array_map( static fn( Address $address ) :string => $address->getAddress() , $addresses ) ) ;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function mailer( array $options = [] ) :ContactMailer
    {
        return new ContactMailer( ...
        [
            'mailer'     => $this->box->service() ,
            'recipients' => [ 'help@example.org' ] ,
            'appUrl'     => 'https://app.example.org/' ,
            'accountUrl' => 'https://app.example.org/admin/users/{userId}' ,
            'timezone'   => 'Europe/Paris' ,
            'variables'  => [ 'companyName' => 'Acme' ] ,
            'logger'     => $this->logger ,
            'clock'      => static fn() :DateTimeImmutable => new DateTimeImmutable( '2026-05-12T20:12:41Z' ) ,
            ...$options ,
        ]) ;
    }
}
