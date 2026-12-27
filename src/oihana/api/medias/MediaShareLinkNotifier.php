<?php

namespace oihana\api\medias ;

use Throwable ;

use oihana\api\medias\enums\MediaMailVariable ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareMailStatus ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\interfaces\MediaMailer ;
use oihana\api\medias\traits\MediaMailTrait ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use function oihana\masking\maskEmailsIn ;

/**
 * Writes to the recipient of a personal share link ({@see MediaShareLinks}), who has no account :
 *
 * - {@see invite()} sends him the link : who shares, what, what he may do, until when, and the words of the sender ;
 * - {@see sendCode()} sends him the code that opens it.
 *
 * ```php
 * $notifier = new MediaShareLinkNotifier( $mailer , $links ) ;
 *
 * $notifier->invite( $link , 'The plans of the terrace' ) ; // true when the mail left
 * $notifier->sendCode( $link , '482913' , 900 ) ;           // true when the mail left
 * ```
 *
 * A mail that does not leave is logged, and the method answers false. The link keeps what became of its invitation
 * ({@see MediaShareLinks::markMail()}). The code is never logged.
 *
 * The invitation ({@see self::TEMPLATE} by default) reads the variables of {@see MailVariable} : `sharerName`,
 * `objectLabel`, `objectName`, `access`, `deposit` (true when the link takes files and shows none), `expiresOn`, `message`
 * (empty without one), `openUrl` and `email`. The mail of the code ({@see self::CODE_TEMPLATE}) reads `code`, `expirationMinutes` and `email` only : it names neither the folder nor
 * the file, for who would read it without having asked for it. Both read `logoUrl`, `companyName` and `supportEmail`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaShareLinkNotifier
{
    /**
     * Creates the notifier.
     *
     * @param MediaMailer                          $mailer         The mailer.
     * @param MediaShareLinks                      $links          The links.
     * @param string                               $template       The name of the template of the invitation.
     * @param string                               $codeTemplate   The name of the template of the code.
     * @param string                               $subject        The subject of the invitation : `%1$s` the name of who
     *                                                             shares, `%2$s` the name of what.
     * @param string                               $codeSubject    The subject of the mail of the code. It never holds the
     *                                                             code : a mailbox shows it on a locked screen.
     * @param array<string, string>                $objects        What is shared, named for the reader, by type of object.
     * @param array<string, array<string, string>> $access         What the link lets do, by type of object, then by
     *                                                             {@see self::DEPOSIT}, {@see self::DOWNLOAD} or
     *                                                             {@see self::VIEW}.
     * @param string                               $limit          What follows it when the downloads are capped : `%d` those
     *                                                             left.
     * @param string                               $locale         The locale the end of a link is written in.
     * @param string|null                          $timezone       The timezone it is written in ; that of PHP when null.
     * @param array<string, string>                $variables      The variables of every mail : `logoUrl`, `companyName`,
     *                                                             `supportEmail`.
     * @param LoggerInterface|null                 $logger         The logger of a mail that does not leave.
     * @param string                               $depositSubject The subject of the invitation to send files : `%1$s` the
     *                                                             sharer, `%2$s` the name of the folder.
     */
    public function __construct
    (
        private MediaMailer      $mailer ,
        private MediaShareLinks  $links ,
        private string           $template       = self::TEMPLATE ,
        private string           $codeTemplate   = self::CODE_TEMPLATE ,
        private string           $subject        = MediaShareNotifier::SUBJECT ,
        private string           $codeSubject    = self::CODE_SUBJECT ,
        private array            $objects        = MediaShareNotifier::OBJECTS ,
        private array            $access         = self::ACCESS ,
        private string           $limit          = self::LIMIT ,
        private string           $locale         = MediaShareNotifier::LOCALE ,
        private ?string          $timezone       = null ,
        private array            $variables      = [] ,
        private ?LoggerInterface $logger         = null ,
        private string           $depositSubject = self::DEPOSIT_SUBJECT
    )
    {
    }

    use MediaMailTrait ;

    /**
     * What a link lets do, by default.
     */
    public const array ACCESS =
    [
        MediaShareObject::FOLDER =>
        [
            self::DEPOSIT  => 'Vous pouvez y déposer des fichiers. Vous ne verrez pas ceux qu’il contient.' ,
            self::DOWNLOAD => 'Vous pouvez ouvrir et télécharger ses fichiers.' ,
            self::VIEW     => 'Vous pouvez ouvrir ses fichiers, sans les télécharger.' ,
        ] ,
        MediaShareObject::MEDIA =>
        [
            self::DOWNLOAD => 'Vous pouvez l’ouvrir et le télécharger.' ,
            self::VIEW     => 'Vous pouvez l’ouvrir, sans le télécharger.' ,
        ] ,
    ] ;

    /**
     * The subject of the mail of the code, by default.
     */
    public const string CODE_SUBJECT = 'Votre code d’accès' ;

    /**
     * The name of the template of the code, by default.
     */
    public const string CODE_TEMPLATE = 'media-share-code' ;

    /**
     * The key of what a link that takes files says.
     */
    public const string DEPOSIT = 'deposit' ;

    /**
     * The subject of the invitation to send files, by default.
     */
    public const string DEPOSIT_SUBJECT = '%1$s vous invite à déposer des fichiers dans « %2$s »' ;

    /**
     * The key of what a link that lets download says.
     */
    public const string DOWNLOAD = 'download' ;

    /**
     * What follows it when the downloads are capped, by default.
     */
    public const string LIMIT = 'Nombre de téléchargements possibles : %d.' ;

    /**
     * The name of the template of the invitation, by default.
     */
    public const string TEMPLATE = 'media-share-link' ;

    /**
     * The key of what a link that lets see only says.
     */
    public const string VIEW = 'view' ;

    /**
     * The seconds of a minute.
     */
    private const int MINUTE = 60 ;

    /**
     * Sends a personal link to its recipient, and keeps what became of the mail.
     *
     * Nothing leaves for a link without a recipient, nor without its address or its object : false.
     *
     * @param object      $link    The link, as {@see MediaShareLinks::get()} reads it.
     * @param string|null $message The words of the sender ; none when null or empty.
     *
     * @return bool Whether the mail left.
     */
    public function invite( object $link , ?string $message = null ) :bool
    {
        $email = MediaShareLinks::recipientOf( $link ) ;

        if ( $email === null )
        {
            return false ;
        }

        $object = $this->links->objectOf( $link ) ;
        $url    = $this->links->addressOf( $link ) ;
        $sent   = false ;

        if ( $object !== null && $url !== null )
        {
            $sharer = self::nameOf( $link->{ Schema::AUTHOR } ?? null ) ;
            $type   = self::string( $link->{ Schema::ADDITIONAL_TYPE } ?? null ) ;
            $what   = self::string( $object->{ Schema::NAME } ?? null ) ;

            $sent = $this->send
            (
                $link ,
                $email ,
                sprintf( MediaShareLinks::isDeposit( $link ) ? $this->depositSubject : $this->subject , $sharer , $what ) ,
                $this->template ,
                [
                    MediaMailVariable::ACCESS       => $this->accessOf( $link , $type ) ,
                    MediaMailVariable::DEPOSIT      => MediaShareLinks::isDeposit( $link ) ,
                    MediaMailVariable::EXPIRES_ON   => self::dayOf( self::string( $link->{ MediaShareLinkField::EXPIRES } ?? null ) , $this->locale , $this->timezone ) ,
                    MediaMailVariable::MESSAGE      => trim( $message ?? Char::EMPTY ) ,
                    MediaMailVariable::OBJECT_LABEL => $this->objects[ $type ] ?? $type ,
                    MediaMailVariable::OBJECT_NAME  => $what ,
                    MediaMailVariable::OPEN_URL     => $url ,
                    MediaMailVariable::SHARER_NAME  => $sharer ,
                ]
            ) ;
        }

        $this->links->markMail( $link , $sent ? MediaShareMailStatus::SENT : MediaShareMailStatus::FAILED ) ;

        return $sent ;
    }

    /**
     * Sends the code that opens a personal link to its recipient.
     *
     * @param object $link The link.
     * @param string $code The code.
     * @param int    $ttl  How long it lives, in seconds.
     *
     * @return bool Whether the mail left ; false for a link without a recipient.
     */
    public function sendCode( object $link , string $code , int $ttl ) :bool
    {
        $email = MediaShareLinks::recipientOf( $link ) ;

        return $email !== null && $this->send
        (
            $link ,
            $email ,
            $this->codeSubject ,
            $this->codeTemplate ,
            [
                MediaMailVariable::CODE               => $code ,
                MediaMailVariable::EXPIRATION_MINUTES => max( 1 , intdiv( $ttl , self::MINUTE ) ) ,
            ]
        ) ;
    }

    /**
     * Says what a link lets its recipient do.
     *
     * @param object $link The link.
     * @param string $type The type of its object, one of {@see MediaShareObject}.
     *
     * @return string Empty for a type without a sentence.
     */
    private function accessOf( object $link , string $type ) :string
    {
        if ( MediaShareLinks::isDeposit( $link ) )
        {
            return $this->access[ $type ][ self::DEPOSIT ] ?? Char::EMPTY ;
        }

        $lets   = $this->links->canDownload( $link ) ;
        $access = $this->access[ $type ][ $lets ? self::DOWNLOAD : self::VIEW ] ?? Char::EMPTY ;
        $left   = $lets ? MediaShareLinks::downloadsLeft( $link ) : null ;

        return $left === null ? $access : trim( $access . Char::SPACE . sprintf( $this->limit , $left ) ) ;
    }

    /**
     * Sends a mail to the recipient of a link ; one that does not leave is logged, without what it says.
     *
     * @param object                         $link      The link.
     * @param string                         $email     The address of its recipient.
     * @param string                         $subject   The subject.
     * @param string                         $template  The name of the template.
     * @param array<string, bool|int|string> $variables Its variables.
     *
     * @return bool Whether the mail left.
     */
    private function send( object $link , string $email , string $subject , string $template , array $variables ) :bool
    {
        try
        {
            $this->mailer->sendTemplate( $email , $subject , $template , [ ...$this->variables , MediaMailVariable::EMAIL => $email , ...$variables ] ) ;
        }
        catch ( Throwable $error )
        {
            $this->logger?->warning( sprintf( 'The mail "%s" of the share link "%s" did not leave : %s' , $template , self::string( $link->{ Schema::_KEY } ?? null ) , maskEmailsIn( $error->getMessage() ) ) ) ;
            return false ;
        }

        return true ;
    }
}
