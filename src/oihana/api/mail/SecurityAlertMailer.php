<?php

namespace oihana\api\mail ;

use Throwable ;

use oihana\api\enums\Config ;

use Psr\Log\LoggerInterface ;

use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Address ;
use Symfony\Component\Mime\Email ;

use function oihana\commands\helpers\alertOrigin ;
use function oihana\masking\maskEmailsIn ;

/**
 * Sends the security alerts to the team — in French, in plain text, like the alerts of the scheduled jobs.
 *
 * The recipients are those of the security when it names some, else those of the alerts of the scheduled jobs ; `enabled`, the
 * environment and the machine are always those of the alerts. The body begins with where the alert comes from.
 *
 * **It never throws** : what an alert tells has already happened, and the caller goes on. An email that cannot leave is logged.
 *
 * @package oihana\api\mail
 * @author  Marc Alcaraz
 */
class SecurityAlertMailer
{
    /**
     * Creates the mailer of the security alerts.
     *
     * @param MailerInterface|null $mailer   The mailer ; `null` : no email can leave.
     * @param array<mixed>         $alerts   The alerts of the scheduled jobs : `enabled`, `emails`, `environment`, `machine`.
     * @param array<mixed>         $emails   The recipients of the security ; empty : those of `$alerts`.
     * @param array<mixed>         $sender   The sender : `from`, `fromName`.
     * @param string               $instance The directory of the instance, printed in the email.
     * @param LoggerInterface|null $logger   Where a failure is told.
     */
    public function __construct
    (
        protected readonly ?MailerInterface $mailer   = null ,
        protected readonly array            $alerts   = [] ,
        protected readonly array            $emails   = [] ,
        protected readonly array            $sender   = [] ,
        protected readonly string           $instance = '' ,
        protected readonly ?LoggerInterface $logger   = null
    )
    {}

    /**
     * The head of the subject when the alerts name no environment.
     */
    public const string UNKNOWN_ENVIRONMENT = 'ENVIRONNEMENT INCONNU' ;

    /**
     * Sends an alert to every recipient, in one email.
     *
     * Nothing leaves when the alerts are disabled. Without a recipient, a sender or a mailer, the log says so.
     *
     * @param string       $subject What happened, without the environment : `Rôle superadmin donné à Paul Morel`.
     * @param list<string> $lines   The lines of the body, after the one that says where the alert comes from.
     *
     * @return bool Whether the email left.
     */
    public function send( string $subject , array $lines ) :bool
    {
        if( !boolval( $this->alerts[ Config::ENABLED ] ?? false ) )
        {
            return false ;
        }

        $recipients = $this->recipients() ;
        $from       = $this->sender[ Config::FROM ] ?? null ;
        $fromName   = $this->sender[ Config::FROM_NAME ] ?? null ;

        if( $this->mailer === null || $recipients === [] || !is_string( $from ) || trim( $from ) === '' )
        {
            $this->logger?->warning( 'A security alert cannot leave : no mailer, no recipient or no sender.' ) ;
            return false ;
        }

        $environment = $this->environment() ;

        try
        {
            $this->mailer->send
            (
                new Email()
                    ->from    ( new Address( trim( $from ) , is_string( $fromName ) ? $fromName : '' ) )
                    ->to      ( ...array_map( static fn( string $email ) :Address => new Address( $email ) , $recipients ) )
                    ->subject ( '[' . $environment . '] Sécurité : ' . $subject )
                    ->text    ( implode( "\n" , [ alertOrigin( $environment , $this->alerts[ Config::MACHINE ] ?? null , $this->instance ) , '' , ...$lines ] ) )
            ) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->error( 'A security alert cannot leave : ' . maskEmailsIn( $exception->getMessage() ) ) ;
            return false ;
        }

        return true ;
    }

    /**
     * The addresses of a list, trimmed ; what is not a text is left out.
     *
     * @param mixed $emails The list, as the configuration gives it.
     *
     * @return list<string> The addresses.
     */
    private function addresses( mixed $emails ) :array
    {
        $texts = array_filter( is_array( $emails ) ? $emails : [] , is_string( ... ) ) ;

        return array_values( array_filter( array_map( trim( ... ) , $texts ) , static fn( string $email ) :bool => $email !== '' ) ) ;
    }

    /**
     * The environment named at the head of the subject, in capitals.
     *
     * @return string The environment, or {@see self::UNKNOWN_ENVIRONMENT}.
     */
    private function environment() :string
    {
        $environment = $this->alerts[ Config::ENVIRONMENT ] ?? null ;
        $environment = is_string( $environment ) ? strtoupper( trim( $environment ) ) : '' ;

        return $environment === '' ? self::UNKNOWN_ENVIRONMENT : $environment ;
    }

    /**
     * Who receives an alert : the recipients of the security, else those of the alerts of the scheduled jobs.
     *
     * @return list<string> The addresses, empty when nobody is named.
     */
    private function recipients() :array
    {
        $recipients = $this->addresses( $this->emails ) ;

        return $recipients === [] ? $this->addresses( $this->alerts[ Config::EMAILS ] ?? null ) : $recipients ;
    }
}
