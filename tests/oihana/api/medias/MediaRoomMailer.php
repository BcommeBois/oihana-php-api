<?php

namespace tests\oihana\api\medias ;

use RuntimeException ;

use Symfony\Component\Mailer\Envelope ;
use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Email ;
use Symfony\Component\Mime\RawMessage ;

/**
 * A mailer that keeps the subjects of the emails it is given, or fails.
 */
final class MediaRoomMailer implements MailerInterface
{
    /**
     * Creates the mailer.
     *
     * @param bool $failing Whether every email fails.
     */
    public function __construct( private readonly bool $failing = false )
    {
    }

    /**
     * The subjects of the emails sent.
     *
     * @var list<string>
     */
    public array $subjects = [] ;

    public function send( RawMessage $message , ?Envelope $envelope = null ) :void
    {
        if ( $this->failing )
        {
            throw new RuntimeException( 'SMTP is down.' ) ;
        }

        if ( $message instanceof Email )
        {
            $this->subjects[] = (string) $message->getSubject() ;
        }
    }
}
