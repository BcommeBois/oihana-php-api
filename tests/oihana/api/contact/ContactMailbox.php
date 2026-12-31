<?php

namespace tests\oihana\api\contact ;

use Closure ;

use oihana\api\mail\EmailTemplateRenderer ;
use oihana\api\mail\MailerService ;

use Symfony\Component\Mailer\Envelope ;
use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Email ;
use Symfony\Component\Mime\RawMessage ;

use Twig\Environment ;
use Twig\Loader\ArrayLoader ;

/**
 * A mail server in memory : it keeps the mails it takes.
 *
 * @package tests\oihana\api\contact
 * @author  Marc Alcaraz
 */
final class ContactMailbox implements MailerInterface
{
    /**
     * The template of the tests : it reads every variable, as a strict environment asks.
     */
    public const string TEMPLATE = <<<'TWIG'
    {{ companyName }}|{{ subject }}|{{ kind }}|{{ lang }}|{{ senderName }}|{{ senderEmail }}|{{ message|nl2br }}|
    {% for name , value in context %}{{ name }}={{ value }};{% endfor %}|{{ openUrl }}|{{ accountUrl }}|{{ picture ? 'image' : 'none' }}
    TWIG ;

    /**
     * What happens when a mail arrives, if anything.
     */
    public ?Closure $onSend = null ;

    /**
     * The mails taken, the first one first.
     *
     * @var list<Email>
     */
    public array $mails = [] ;

    public function send( RawMessage $message , ?Envelope $envelope = null ) :void
    {
        if( $this->onSend !== null )
        {
            ( $this->onSend )() ;
        }

        if( $message instanceof Email )
        {
            $message->toString() ; // a mail that cannot be written does not leave

            $this->mails[] = $message ;
        }
    }

    /**
     * Returns the service that writes to this server.
     */
    public function service() :MailerService
    {
        $twig = new Environment( new ArrayLoader( [ 'contact.html' => self::TEMPLATE ] ) , [ 'autoescape' => 'html' , 'strict_variables' => true ] ) ;

        return new MailerService( $this , new EmailTemplateRenderer( $twig ) , 'noreply@example.org' , 'Acme' , brand : 'Acme' ) ;
    }
}
