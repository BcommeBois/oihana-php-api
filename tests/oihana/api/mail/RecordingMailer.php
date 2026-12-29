<?php

namespace tests\oihana\api\mail ;

use Symfony\Component\Mailer\Envelope ;
use Symfony\Component\Mailer\Exception\TransportException ;
use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Email ;
use Symfony\Component\Mime\RawMessage ;

/**
 * A mailer that keeps the emails it is given, or fails when asked to. Nothing leaves.
 */
final class RecordingMailer implements MailerInterface
{
    /**
     * Creates the mailer.
     *
     * @param string|null $failure The message of the failure ; `null` : every email is kept.
     */
    public function __construct( private readonly ?string $failure = null ) {}

    /**
     * The emails received, in their order.
     *
     * @var list<Email>
     */
    public array $emails = [] ;

    /**
     * Keeps an email, or fails.
     *
     * @param RawMessage    $message  The email.
     * @param Envelope|null $envelope The envelope, ignored.
     *
     * @return void
     *
     * @throws TransportException When the mailer fails.
     */
    public function send( RawMessage $message , ?Envelope $envelope = null ) :void
    {
        if( $this->failure !== null )
        {
            throw new TransportException( $this->failure ) ;
        }

        if( $message instanceof Email )
        {
            $this->emails[] = $message ;
        }
    }
}
