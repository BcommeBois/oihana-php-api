<?php

namespace tests\oihana\api\medias ;

use RuntimeException ;
use Stringable ;

use oihana\api\init\AfterResponse ;
use oihana\api\mail\EmailTemplateRenderer ;
use oihana\api\mail\MailerService ;
use oihana\api\medias\MediaClosedNotifier ;
use oihana\api\medias\MediaDepositNotifier ;
use oihana\api\medias\MediaDeposits ;
use oihana\api\medias\MediaShareLinkNotifier ;
use oihana\api\medias\MediaShareLinkRemovedNotifier ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShares ;

use Psr\Log\AbstractLogger ;

use Symfony\Component\Mailer\Envelope ;
use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Email ;
use Symfony\Component\Mime\RawMessage ;

use Twig\Environment ;
use Twig\Loader\ArrayLoader ;

/**
 * The mails to the recipients of the personal links, kept instead of sent. A template prints each variable on a line.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
trait MediaShareLinkMailsTrait
{
    /**
     * The lines logged.
     *
     * @var list<string>
     */
    protected array $logged = [] ;

    /**
     * Whether the mails leave.
     */
    protected bool $mailDown = false ;

    /**
     * The mails sent.
     *
     * @var list<Email>
     */
    protected array $sent = [] ;

    /**
     * Returns the notifier of some links.
     */
    protected function linkNotifier( MediaShareLinks $links ) :MediaShareLinkNotifier
    {
        [ $mailer , $logger ] = $this->mailTools() ;

        $templates =
        [
            'media-share-link.html' => "sharer={{ sharerName }}\nobject={{ objectLabel }} {{ objectName }}\naccess={{ access }}\ndeposit={{ deposit ? 'yes' : 'no' }}\nexpires={{ expiresOn }}\nmessage={{ message }}\nopen={{ openUrl }}\nto={{ email }}\ncompany={{ companyName }}\n" ,
            'media-share-code.html' => "code={{ code }}\nminutes={{ expirationMinutes }}\nto={{ email }}\nobject={{ objectName }}\nsharer={{ sharerName }}\ncompany={{ companyName }}\n" ,
        ] ;

        return new MediaShareLinkNotifier
        (
            mailer    : new MailerService( $mailer , new EmailTemplateRenderer( new Environment( new ArrayLoader( $templates ) , [ 'autoescape' => 'html' ] ) ) , 'noreply@example.org' ) ,
            links     : $links ,
            timezone  : 'Europe/Paris' ,
            variables : [ 'companyName' => 'Acme' ] ,
            logger    : $logger
        ) ;
    }

    /**
     * Returns the notifier of who made a link that received files.
     */
    protected function depositNotifier( MediaDeposits $deposits , MediaShareLinks $links , MediaShares $shares ) :MediaDepositNotifier
    {
        [ $mailer , $logger ] = $this->mailTools() ;

        $template = '{{ firstName }} {{ lastName }}|{{ actorName }}|{{ objectName }}|{{ change|raw }}|{{ access|raw }}|{{ reason|raw }}|{{ openUrl }}|{{ companyName }}' ;

        return new MediaDepositNotifier
        (
            mailer    : new MailerService( $mailer , new EmailTemplateRenderer( new Environment( new ArrayLoader( [ 'media-closed.html' => $template ] ) ) ) , 'noreply@example.org' ) ,
            deposits  : $deposits ,
            links     : $links ,
            shares    : $shares ,
            openUrl   : 'https://app.example.org/{catalogue}?folder={folder}' ,
            variables : [ 'companyName' => 'Acme' ] ,
            logger    : $logger
        ) ;
    }

    /**
     * Returns the notifier of those who manage the closed folders.
     */
    protected function folderNotifier( MediaShares $shares ) :MediaClosedNotifier
    {
        [ $mailer , $logger ] = $this->mailTools() ;

        return new MediaClosedNotifier
        (
            mailer   : new MailerService( $mailer , new EmailTemplateRenderer( new Environment( new ArrayLoader( [ 'media-closed.html' => '{{ change|raw }}|{{ access|raw }}|{{ reason|raw }}|{{ openUrl }}' ] ) ) ) , 'noreply@example.org' ) ,
            shares   : $shares ,
            openUrl  : 'https://app.example.org/shared/{share}' ,
            logger   : $logger ,
            timezone : 'Europe/Paris'
        ) ;
    }

    /**
     * Returns the notifier of who made a link someone else removes.
     */
    protected function linkRemovedNotifier( MediaShareLinks $links , MediaShares $shares , ?AfterResponse $afterResponse = null ) :MediaShareLinkRemovedNotifier
    {
        [ $mailer , $logger ] = $this->mailTools() ;

        $template = '{{ firstName }} {{ lastName }}|{{ actorName }}|{{ objectName }}|{{ change|raw }}|{{ access|raw }}|{{ reason|raw }}|{{ openUrl }}|{{ subject|raw }}|{{ companyName }}' ;

        return new MediaShareLinkRemovedNotifier
        (
            mailer        : new MailerService( $mailer , new EmailTemplateRenderer( new Environment( new ArrayLoader( [ 'media-closed.html' => $template ] ) ) ) , 'noreply@example.org' ) ,
            links         : $links ,
            shares        : $shares ,
            variables     : [ 'companyName' => 'Acme' ] ,
            logger        : $logger ,
            afterResponse : $afterResponse
        ) ;
    }

    /**
     * Returns a mailer that keeps what it sends, and a logger that keeps its lines.
     *
     * @return array{MailerInterface, AbstractLogger}
     */
    private function mailTools() :array
    {
        $mailer = $this->createStub( MailerInterface::class ) ;

        $mailer->method( 'send' )->willReturnCallback( function( RawMessage $message , ?Envelope $envelope = null ) :void
        {
            if ( $this->mailDown )
            {
                throw new RuntimeException( 'SMTP is down for <m.durand@example.org>.' ) ;
            }

            if ( $message instanceof Email )
            {
                $this->sent[] = $message ;
            }
        }) ;

        $logged = &$this->logged ;

        $logger = new class( $logged ) extends AbstractLogger
        {
            /**
             * @param list<string> $logged
             */
            public function __construct( private array &$logged )
            {
            }

            /**
             * @param array<mixed> $context
             */
            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->logged[] = $level . ' ' . $message ;
            }
        } ;

        return [ $mailer , $logger ] ;
    }

    /**
     * The code of the last mail sent.
     */
    protected function lastCode() :string
    {
        $mail = $this->sent[ count( $this->sent ) - 1 ] ?? null ;

        return $mail !== null && preg_match( '/code=(\d{6})\n/' , (string) $mail->getHtmlBody() , $found ) === 1 ? $found[ 1 ] : '' ;
    }
}
