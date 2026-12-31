<?php

namespace oihana\api\contact ;

use DateTimeImmutable ;
use DateTimeZone ;
use Throwable ;

use oihana\api\auth\traits\AccountAlertTrait ;
use oihana\api\enums\ApiReason ;
use oihana\api\enums\ContactContext ;
use oihana\api\enums\ContactKind ;
use oihana\api\exceptions\ContactRefusedException ;
use oihana\api\mail\enums\MailVariable ;
use oihana\api\mail\MailerService ;
use oihana\enums\Char ;
use oihana\files\enums\FileExtension ;
use oihana\files\enums\ImageMimeType ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface ;
use Symfony\Component\Mime\Part\DataPart ;

use function oihana\core\strings\slugify ;

/**
 * Sends a message to the administrators, by mail. Nothing of it is kept.
 *
 * - **Who receives it** is told by the configuration, never by the request : the recipients of its kind, or else those of every
 *   message. They receive one mail together, and each one sees who else did.
 * - **Who writes** is told by the account : its name, and its address, which an answer goes to. The sender stays the one of every
 *   mail. An account without an address still writes : the mail then shows none, and an answer goes to the sender.
 *
 * ```php
 * $mailer = new ContactMailer
 * (
 *     mailer     : $mailerService ,
 *     recipients : [ 'help@example.org' ] ,
 *     byKind     : [ ContactKind::DATA => [ 'erp@example.org' ] ] ,
 *     appUrl     : 'https://app.example.org' ,
 *     accountUrl : 'https://app.example.org/admin/users/{userId}' ,
 *     variables  : [ 'companyName' => 'Acme' ]
 * ) ;
 *
 * $mailer->send( $message , $account , $jpeg ) ;
 * ```
 *
 * The template ({@see self::TEMPLATE} by default) reads the constants of {@see MailVariable} : `subject`, `kind`, `message`,
 * `lang`, `senderName`, `senderEmail`, `context`, `picture`, `openUrl` — the page the person was on —, `accountUrl` — for a
 * person who asks for an access —, and the variables given to every mail.
 *
 * @package oihana\api\contact
 * @author  Marc Alcaraz
 */
class ContactMailer
{
    /**
     * Creates the mailer.
     *
     * @param MailerService|null                    $mailer     Renders the template and sends it ; null : no mail can leave.
     * @param array<array-key, mixed>               $recipients Who receives the messages, when their kind names nobody.
     * @param array<string, mixed>                  $byKind     Who receives those of a kind, by the names of {@see ContactKind}.
     * @param string                                $appUrl     The address of the application ; empty : no link to a page.
     * @param string                                $accountUrl The address of the page of an account, with `{userId}` ; empty :
     *                                                          no link.
     * @param array<string, string>                 $subjects   The subjects, by kind : `%s` is the name of the person.
     * @param string                                $template   The name of the template.
     * @param string|null                           $timezone   The timezone of the name of the image ; that of PHP when null.
     * @param array<string, string>                 $variables  The variables of every mail : `logoUrl`, `companyName`,
     *                                                          `supportEmail`.
     * @param LoggerInterface|null                  $logger     Where a recipient that is not an address is told.
     * @param (callable():DateTimeImmutable)|null   $clock      Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        private readonly ?MailerService     $mailer ,
        private readonly array              $recipients = [] ,
        private readonly array              $byKind     = [] ,
        private readonly string             $appUrl     = Char::EMPTY ,
        protected readonly string           $accountUrl = Char::EMPTY ,
        private readonly array              $subjects   = self::SUBJECTS ,
        private readonly string             $template   = self::TEMPLATE ,
        private readonly ?string            $timezone   = null ,
        private readonly array              $variables  = [] ,
        protected readonly ?LoggerInterface $logger     = null ,
        ?callable                           $clock      = null
    )
    {
        $this->clock = $clock ;
    }

    use AccountAlertTrait ;

    /**
     * The date at the head of the name of the image. A colon would tell the hour, but Windows forbids it in the name of a file.
     */
    public const string IMAGE_DATE = 'Y-m-d-H-i' ;

    /**
     * The name of the image, without its date, when no page is told.
     */
    public const string IMAGE_NAME = 'capture' ;

    /**
     * The most characters the page takes in the name of the image.
     */
    public const int MAX_IMAGE_NAME = 60 ;

    /**
     * The subjects, by default.
     *
     * @var array<string, string>
     */
    public const array SUBJECTS =
    [
        ContactKind::ACCESS   => 'Accès demandé par %s'    ,
        ContactKind::DATA     => 'Erreur signalée par %s'  ,
        ContactKind::PROBLEM  => 'Problème signalé par %s' ,
        ContactKind::QUESTION => 'Question posée par %s'   ,
    ] ;

    /**
     * The name of the template, by default.
     */
    public const string TEMPLATE = 'contact' ;

    /**
     * What stands for the name of an account that has none, nor an address.
     */
    public const string UNKNOWN_NAME = 'une personne sans nom' ;

    /**
     * Returns the current date.
     *
     * @var (callable():DateTimeImmutable)|null
     */
    private $clock ;

    /**
     * Tells who receives the messages of a kind. An address that is not one is left out, and the log says so.
     *
     * @param string $kind The kind, one of {@see ContactKind}.
     *
     * @return non-empty-list<string> The addresses, each one once.
     *
     * @throws ContactRefusedException When no mail can leave, or when nobody receives these messages.
     */
    public function recipientsOf( string $kind ) :array
    {
        if( $this->mailer === null )
        {
            throw new ContactRefusedException( ApiReason::MAILER_NOT_CONFIGURED ) ;
        }

        $recipients = $this->addresses( $this->byKind[ $kind ] ?? null ) ;
        $recipients = $recipients === [] ? $this->addresses( $this->recipients ) : $recipients ;

        return $recipients === [] ? throw new ContactRefusedException( ApiReason::CONTACT_UNAVAILABLE ) : $recipients ;
    }

    /**
     * Sends a message. It returns once the mail server took it.
     *
     * @param ContactMessage $message The message.
     * @param object         $account The account of the person who writes : its key, its address and its names.
     * @param string|null    $image   The JPEG joined, as {@see ContactImage} writes it.
     *
     * @return void
     *
     * @throws ContactRefusedException When nobody receives it, or when it does not leave.
     * @throws Throwable               When the template cannot be rendered.
     */
    public function send( ContactMessage $message , object $account , ?string $image = null ) :void
    {
        $recipients = $this->recipientsOf( $message->kind ) ;

        $context = [ ...array_fill_keys( ContactContext::getAll() , Char::EMPTY ) , ...$message->context ] ;
        $page    = $context[ ContactContext::PAGE ] ;
        $email   = $this->addresses( [ $account->{ Schema::EMAIL } ?? null ] )[ 0 ] ?? null ;
        $name    = $this->name( $account ) ?: $this->text( $account , Schema::NAME ) ;
        $name    = $name ?: $email ?? self::UNKNOWN_NAME ;
        $subject = sprintf( $this->subjects[ $message->kind ] ?? self::SUBJECTS[ $message->kind ] , $name ) ;

        try
        {
            $this->mailer?->sendTemplate
            (
                to          : $recipients ,
                subject     : $subject ,
                template    : $this->template ,
                variables   :
                [
                    ...$this->variables ,
                    MailVariable::ACCOUNT_URL  => $this->accountLink( $message->kind , $account ) ,
                    MailVariable::CONTEXT      => $context ,
                    MailVariable::KIND         => $message->kind ,
                    MailVariable::LANG         => $message->lang ?? Char::EMPTY ,
                    MailVariable::MESSAGE      => $message->message ,
                    MailVariable::OPEN_URL     => $this->pageLink( $page ) ,
                    MailVariable::PICTURE      => $image !== null ,
                    MailVariable::SENDER_EMAIL => $email ?? Char::EMPTY ,
                    MailVariable::SENDER_NAME  => $name ,
                    MailVariable::SUBJECT      => $subject ,
                ] ,
                replyTo     : $email ,
                replyToName : $email === null ? null : $name ,
                attachments : $image === null ? [] : [ new DataPart( $image , $this->imageName( $page ) , ImageMimeType::JPEG ) ]
            ) ;
        }
        catch( TransportExceptionInterface $exception )
        {
            throw new ContactRefusedException( ApiReason::EMAIL_NOT_SENT , $exception ) ;
        }
    }

    /**
     * Returns the link to the account of who asks for an access : that is where it is given.
     *
     * @param string $kind    The kind of the message.
     * @param object $account The account.
     *
     * @return string Empty for another kind, or when no address is set.
     */
    private function accountLink( string $kind , object $account ) :string
    {
        $key    = $account->{ Schema::_KEY } ?? null ;
        $linked = $kind === ContactKind::ACCESS && $this->accountUrl !== Char::EMPTY && is_string( $key ) ;

        return $linked ? $this->accountPage( $key ) : Char::EMPTY ;
    }

    /**
     * Keeps the addresses of a list.
     *
     * @param mixed $emails The list, as the configuration gives it.
     *
     * @return list<string> The addresses, trimmed, each one once.
     */
    private function addresses( mixed $emails ) :array
    {
        $addresses = [] ;

        foreach( is_array( $emails ) ? $emails : [] as $email )
        {
            $email = is_string( $email ) ? trim( $email ) : Char::EMPTY ;

            if( filter_var( $email , FILTER_VALIDATE_EMAIL ) !== false )
            {
                $addresses[ $email ] = $email ;
            }
            else if( $email !== Char::EMPTY )
            {
                $this->logger?->warning( 'A message to the administrators leaves out an address that is not one.' ) ;
            }
        }

        return array_values( $addresses ) ;
    }

    /**
     * Names the image : when it was sent, and the page it shows — `2026-05-12-22-12-customers-1234.jpg`.
     *
     * What follows the path is left out : a search may name a person.
     *
     * @param string $page The page ; empty when it is not told.
     *
     * @return string
     */
    private function imageName( string $page ) :string
    {
        $now  = $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;
        $zone = new DateTimeZone( $this->timezone ?? date_default_timezone_get() ) ;
        $path = (string) preg_replace( '/[?#].*\z/s' , Char::EMPTY , $page ) ;
        $name = rtrim( substr( slugify( $path ) , 0 , self::MAX_IMAGE_NAME ) , Char::HYPHEN ) ?: self::IMAGE_NAME ;

        return $now->setTimezone( $zone )->format( self::IMAGE_DATE ) . Char::HYPHEN . $name . FileExtension::JPG ;
    }

    /**
     * Returns the link to the page the person was on.
     *
     * @param string $page The page ; empty when it is not told.
     *
     * @return string Empty without a page, or when the address of the application is not set.
     */
    private function pageLink( string $page ) :string
    {
        $linked = $page !== Char::EMPTY && $this->appUrl !== Char::EMPTY ;

        return $linked ? rtrim( $this->appUrl , Char::SLASH ) . $page : Char::EMPTY ;
    }
}
