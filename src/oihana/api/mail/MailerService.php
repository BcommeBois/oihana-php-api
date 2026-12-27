<?php

namespace oihana\api\mail;

use oihana\api\medias\interfaces\MediaMailer;

use Psr\Log\LoggerInterface;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

use Throwable;

use function oihana\masking\maskEmailPartially;
use function oihana\masking\maskEmailsIn;

/**
 * High-level service for sending templated transactional emails.
 *
 * Combines the Twig-based {@see EmailTemplateRenderer} with a Symfony
 * {@see MailerInterface} transport to send emails in a single call.
 *
 * Failures are not swallowed: callers receive {@see TransportExceptionInterface}
 * (SMTP failures) and other exceptions untouched. This lets the invitation
 * workflow persist state with `sentCount = 0` and allow admin retries, per
 * the Phase 5 design (see project memory).
 *
 * @package oihana\api\mail
 * @author  Marc Alcaraz
 */
class MailerService implements MediaMailer
{
    /**
     * Creates a new MailerService instance.
     *
     * @param MailerInterface        $mailer          The Symfony Mailer transport.
     * @param EmailTemplateRenderer  $renderer        The Twig-based template renderer.
     * @param string                 $defaultFrom     Default sender email address.
     * @param string|null            $defaultFromName Default sender display name.
     * @param LoggerInterface|null   $logger          Optional PSR-3 logger.
     * @param string|null            $brand           Brand named at the head of every subject (`[emails].companyName`).
     * @param string|null            $environment     Instance named in brackets before it (`[emails].environment`,
     *                                                "STAGING" on the staging, empty in production).
     */
    public function __construct
    (
        protected MailerInterface        $mailer          ,
        protected EmailTemplateRenderer  $renderer        ,
        protected string                 $defaultFrom     ,
        protected ?string                $defaultFromName = null ,
        protected ?LoggerInterface       $logger          = null ,
        protected ?string                $brand           = null ,
        protected ?string                $environment     = null
    ) {}

    /**
     * The separator between the brand and the subject.
     */
    public const string SUBJECT_SEPARATOR = ' — ' ;

    /**
     * The keys of the context logged with each e-mail sent or refused.
     */
    private const string LOG_FIELD_ERROR    = 'error'    ;
    private const string LOG_FIELD_TEMPLATE = 'template' ;
    private const string LOG_FIELD_TO       = 'to'       ;

    /**
     * Returns the subject as it is sent : `[STAGING] Acme — Réinitialisation de mot de passe`.
     *
     * A subject that does not say where it comes from reads like phishing, and the staging and the
     * production send to the same people : the brand says who sends, the environment which instance.
     * Each part is left out when it is empty — the production names no environment.
     *
     * @param string $subject The subject written by the sender.
     *
     * @return string
     */
    public function formatSubject( string $subject ) :string
    {
        $brand       = trim( $this->brand       ?? '' ) ;
        $environment = trim( $this->environment ?? '' ) ;

        if( $brand !== '' )
        {
            $subject = $brand . self::SUBJECT_SEPARATOR . $subject ;
        }

        if( $environment !== '' )
        {
            $subject = '[' . $environment . '] ' . $subject ;
        }

        return $subject ;
    }

    /**
     * Returns the template renderer for callers needing direct access.
     *
     * @return EmailTemplateRenderer
     */
    public function getRenderer() :EmailTemplateRenderer
    {
        return $this->renderer ;
    }

    /**
     * Sends a pre-built Symfony Email object.
     *
     * Escape hatch for advanced use cases (attachments, custom headers, etc.)
     * that do not fit the templated workflow.
     *
     * @param Email $email The Email to send.
     *
     * @return void
     *
     * @throws TransportExceptionInterface On SMTP transport failure.
     */
    public function send( Email $email ) :void
    {
        $this->mailer->send( $email ) ;
    }

    /**
     * Renders a template and sends the resulting HTML email.
     *
     * The subject gets the brand and the environment at its head ({@see formatSubject()}).
     *
     * The log tells that a mail left, or not, with its template and the address of its recipient partly hidden. It never
     * holds the subject, which may name a person or a folder.
     *
     * @param string               $to        Recipient email address.
     * @param string               $subject   Email subject (already interpolated), without the brand.
     * @param string               $template  Template base name (e.g. "invitation").
     * @param array<string, mixed> $variables Variables injected into the template.
     * @param string|null          $toName    Optional recipient display name.
     *
     * @return void
     *
     * @throws TransportExceptionInterface On SMTP transport failure.
     * @throws Throwable                   On template rendering failure.
     */
    public function sendTemplate
    (
        string  $to         ,
        string  $subject    ,
        string  $template   ,
        array   $variables  = [] ,
        ?string $toName     = null
    ) :void
    {
        $html    = $this->renderer->render( $template , $variables ) ;
        $subject = $this->formatSubject( $subject ) ;

        $email = new Email()
            ->from    ( new Address( $this->defaultFrom , $this->defaultFromName ?? '' ) )
            ->to      ( new Address( $to , $toName ?? '' ) )
            ->subject ( $subject )
            ->html    ( $html    ) ;

        try
        {
            $this->mailer->send( $email ) ;

            $this->logger?->info
            (
                'MailerService: email sent' ,
                [ self::LOG_FIELD_TO => maskEmailPartially( $to ) , self::LOG_FIELD_TEMPLATE => $template ]
            ) ;
        }
        catch( TransportExceptionInterface $e )
        {
            $this->logger?->error
            (
                'MailerService: transport failure' ,
                [
                    self::LOG_FIELD_TO       => maskEmailPartially( $to ) ,
                    self::LOG_FIELD_TEMPLATE => $template ,
                    self::LOG_FIELD_ERROR    => maskEmailsIn( $e->getMessage() ) ,
                ]
            ) ;
            throw $e ;
        }
    }
}
