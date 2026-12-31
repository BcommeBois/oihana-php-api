<?php

namespace tests\oihana\api\mail;

use oihana\api\mail\EmailTemplateRenderer;
use oihana\api\mail\MailerService;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Log\LogLevel;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\RawMessage;

use Throwable;

use tests\oihana\api\middlewares\RecordingLogger;

use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[CoversClass( MailerService::class )]
class MailerServiceTest extends TestCase
{
    /**
     * The messages the fake transport was given.
     *
     * @var list<RawMessage>
     */
    private array $sent = [] ;

    private function makeService( ?string $brand = null , ?string $environment = null ) :MailerService
    {
        $this->sent = [] ;

        $mailer = new class( $this->sent ) implements MailerInterface
        {
            /**
             * @param list<RawMessage> $sent
             */
            public function __construct( private array &$sent ) {}

            public function send( RawMessage $message , ?Envelope $envelope = null ) :void
            {
                $this->sent[] = $message ;
            }
        } ;

        $renderer = new EmailTemplateRenderer( new Environment( new ArrayLoader( [ 'reset.html' => '<p>{{ firstName }}</p>' ] ) ) ) ;

        return new MailerService
        (
            mailer          : $mailer ,
            renderer        : $renderer ,
            defaultFrom     : 'noreply@example.com' ,
            defaultFromName : 'Applicatif' ,
            brand           : $brand ,
            environment     : $environment
        ) ;
    }

    public function testSubjectNamesTheBrand() :void
    {
        $this->assertSame
        (
            'Acme — Réinitialisation de mot de passe' ,
            $this->makeService( 'Acme' )->formatSubject( 'Réinitialisation de mot de passe' )
        ) ;
    }

    public function testSubjectNamesTheEnvironmentBeforeTheBrand() :void
    {
        $this->assertSame
        (
            '[STAGING] Acme — Réinitialisation de mot de passe' ,
            $this->makeService( 'Acme' , 'STAGING' )->formatSubject( 'Réinitialisation de mot de passe' )
        ) ;
    }

    public function testEmptyPartsAreLeftOut() :void
    {
        $this->assertSame( 'Votre invitation' , $this->makeService()->formatSubject( 'Votre invitation' ) ) ;
        $this->assertSame( 'Votre invitation' , $this->makeService( '  ' , '' )->formatSubject( 'Votre invitation' ) ) ;
        $this->assertSame( '[STAGING] Votre invitation' , $this->makeService( '' , ' STAGING ' )->formatSubject( 'Votre invitation' ) ) ;
    }

    /**
     * @throws Throwable
     */
    public function testSendTemplateSendsTheFormattedSubject() :void
    {
        $service = $this->makeService( 'Acme' , 'STAGING' ) ;

        $service->sendTemplate( to : 'marc@example.com' , subject : 'Réinitialisation de mot de passe' , template : 'reset' , variables : [ 'firstName' => 'Marc' ] ) ;

        $this->assertCount( 1 , $this->sent ) ;
        $email = $this->sent[ 0 ] ;
        $this->assertInstanceOf( Email::class , $email ) ;
        $this->assertSame( '[STAGING] Acme — Réinitialisation de mot de passe' , $email->getSubject() ) ;
        $this->assertSame( '<p>Marc</p>' , $email->getHtmlBody() ) ;
    }

    /**
     * What the mails that existed before did not ask for, they do not get.
     *
     * @throws Throwable
     */
    public function testAMailAsksForNothingMore() :void
    {
        $this->makeService()->sendTemplate( 'marc@example.com' , 'Bonjour' , 'reset' , [ 'firstName' => 'Marc' ] , 'Marc' ) ;

        $email = $this->sent[ 0 ] ;

        $this->assertInstanceOf( Email::class , $email ) ;
        $this->assertEquals( [ new Address( 'marc@example.com' , 'Marc' ) ] , $email->getTo() ) ;
        $this->assertSame( [ [] , [] , [] , [] ] , [ $email->getReplyTo() , $email->getAttachments() , $email->getCc() , $email->getBcc() ] ) ;
    }

    /**
     * @throws Throwable
     */
    public function testOneMailReachesSeveralPeople() :void
    {
        $this->makeService()->sendTemplate( [ 'marie@example.com' , 'lea@example.com' ] , 'Bonjour' , 'reset' , [ 'firstName' => 'Marc' ] , 'Marc' ) ;

        $this->assertCount( 1 , $this->sent ) ;

        $email = $this->sent[ 0 ] ;

        $this->assertInstanceOf( Email::class , $email ) ;
        $this->assertEquals( [ new Address( 'marie@example.com' ) , new Address( 'lea@example.com' ) ] , $email->getTo() , 'one name does not suit two people' ) ;
    }

    /**
     * @throws Throwable
     */
    public function testAnAnswerMayGoToSomebodyElseWithAFileJoined() :void
    {
        $this->makeService()->sendTemplate
        (
            to          : 'help@example.com' ,
            subject     : 'Bonjour' ,
            template    : 'reset' ,
            variables   : [ 'firstName' => 'Marc' ] ,
            replyTo     : 'alice@example.com' ,
            replyToName : 'Alice Durand' ,
            attachments : [ new DataPart( 'JPEG' , 'capture.jpg' , 'image/jpeg' ) ]
        ) ;

        $email = $this->sent[ 0 ] ;

        $this->assertInstanceOf( Email::class , $email ) ;
        $this->assertEquals( [ new Address( 'alice@example.com' , 'Alice Durand' ) ] , $email->getReplyTo() ) ;
        $this->assertSame( 'noreply@example.com' , $email->getFrom()[ 0 ]->getAddress() ) ;
        $this->assertSame( [ 'capture.jpg' ] , array_map( static fn( DataPart $part ) :?string => $part->getFilename() , $email->getAttachments() ) ) ;
    }

    public function testTheRendererGivenIsTheOneReturned() :void
    {
        $renderer = new EmailTemplateRenderer( new Environment( new ArrayLoader() ) ) ;
        $service  = new MailerService( $this->createStub( MailerInterface::class ) , $renderer , 'noreply@example.com' ) ;

        $this->assertSame( $renderer , $service->getRenderer() ) ;
    }

    /**
     * @throws TransportExceptionInterface
     */
    public function testAPreBuiltEmailIsSentAsItIs() :void
    {
        $email = new Email()->to( 'alice@example.com' )->subject( 'Raw' )->text( 'Hello' ) ;

        $this->makeService( 'Acme' )->send( $email ) ;

        $this->assertSame( [ $email ] , $this->sent ) ;
        $this->assertSame( 'Raw' , $email->getSubject() , 'a pre-built email keeps its own subject' ) ;
    }

    /**
     * @throws Throwable
     */
    public function testATransportFailureIsLoggedThenThrownAgain() :void
    {
        $mailer = $this->createStub( MailerInterface::class ) ;
        $mailer->method( 'send' )->willThrowException( new TransportException( '550 <alice@example.com> unknown' ) ) ;

        $logger   = new RecordingLogger() ;
        $renderer = new EmailTemplateRenderer( new Environment( new ArrayLoader( [ 'reset.html' => '<p>{{ firstName }}</p>' ] ) ) ) ;
        $service  = new MailerService( $mailer , $renderer , 'noreply@example.com' , logger : $logger ) ;

        try
        {
            $service->sendTemplate( to : 'alice@example.com' , subject : 'Reset' , template : 'reset' , variables : [ 'firstName' => 'Alice' ] ) ;
            $this->fail( 'the transport failure is thrown again' ) ;
        }
        catch( TransportException $exception )
        {
            $this->assertSame( '550 <alice@example.com> unknown' , $exception->getMessage() , 'the caller gets the error as it is' ) ;
        }

        $this->assertCount( 1 , $logger->lines ) ;
        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'MailerService: transport failure' , $logger->lines[ 0 ][ 'message' ] ) ;
        $this->assertSame( [ 'to' => 'a•••@example.com' , 'template' => 'reset' , 'error' => '550 <a•••@example.com> unknown' ] , $logger->lines[ 0 ][ 'context' ] ) ;
    }

    /**
     * @throws Throwable
     */
    public function testASentEmailIsLogged() :void
    {
        $logger   = new RecordingLogger() ;
        $renderer = new EmailTemplateRenderer( new Environment( new ArrayLoader( [ 'reset.html' => '<p>{{ firstName }}</p>' ] ) ) ) ;
        $service  = new MailerService( $this->createStub( MailerInterface::class ) , $renderer , 'noreply@example.com' , logger : $logger ) ;

        $service->sendTemplate( to : 'alice@example.com' , subject : 'Reset' , template : 'reset' , variables : [ 'firstName' => 'Alice' ] ) ;

        $this->assertSame( LogLevel::INFO , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( [ 'to' => 'a•••@example.com' , 'template' => 'reset' ] , $logger->lines[ 0 ][ 'context' ] , 'neither the whole address nor the subject' ) ;

        $service->sendTemplate( to : [ 'marie@example.com' , 'lea@example.com' ] , subject : 'Bonjour' , template : 'reset' , replyTo : 'paul@example.com' ) ;

        $this->assertSame( [ 'to' => 'm•••@example.com, l•••@example.com' , 'template' => 'reset' ] , $logger->lines[ 1 ][ 'context' ] , 'nor who an answer goes to' ) ;
    }
}
