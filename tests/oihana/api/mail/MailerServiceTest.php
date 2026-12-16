<?php

namespace tests\oihana\api\mail;

use oihana\api\mail\EmailTemplateRenderer;
use oihana\api\mail\MailerService;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

use Throwable;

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
}
