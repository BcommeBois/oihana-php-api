<?php

namespace oihana\api\medias ;

use Throwable ;

use oihana\api\medias\enums\MediaMailVariable ;
use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareMailStatus ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\api\medias\interfaces\MediaMailer ;
use oihana\api\medias\traits\MediaMailTrait ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use function oihana\masking\maskEmailsIn ;

/**
 * Tells a user, by mail, that a folder or a media is shared with him : who shares, what, with which role, until when,
 * the words of the sender, and a link that opens the share in the application.
 *
 * A mail goes to a user only — never to the members of a role. The share is kept whether the mail leaves or not : a
 * mail that does not leave is logged, and {@see notify()} answers false. The share keeps what became of its mail, and the
 * date it left ({@see MediaShares::markMail()}).
 *
 * ```php
 * $notifier = new MediaShareNotifier
 * (
 *     mailer  : $mailer ,
 *     shares  : $shares ,
 *     openUrl : 'https://app.example.org/medias/shared/{share}' ,
 * ) ;
 *
 * $notifier->notify( $share , 'The photos of the site' ) ; // true when the mail left
 * ```
 *
 * The template ({@see self::TEMPLATE} by default) reads the variables of {@see MailVariable} : `sharerName`,
 * `objectLabel`, `objectName`, `access` (what he may do, {@see MediaSharePhrases}), `roleLabel`, `expiresOn` (empty
 * without an end), `message` (empty without one), `openUrl`, `firstName`, `lastName`, `email`, and `logoUrl`,
 * `companyName`, `supportEmail`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaShareNotifier
{
    /**
     * Creates the notifier.
     *
     * @param MediaMailer           $mailer       The mailer.
     * @param MediaShares           $shares       The shares.
     * @param string                $openUrl      The link of a share in the application ; `{share}` is its key.
     * @param string                $template     The name of the template.
     * @param string                $subject      The subject : `%1$s` the name of who shares, `%2$s` the name of what.
     * @param array<string, string> $objects      What is shared, named for the reader, by type of object.
     * @param array<string, string> $roles        The roles, named for the reader.
     * @param string                $locale       The locale the end of a share is written in.
     * @param string|null           $timezone     The timezone the end of a share is written in ; that of PHP when null.
     * @param array<string, string> $variables    The variables of every mail : `logoUrl`, `companyName`, `supportEmail`.
     * @param LoggerInterface|null  $logger       The logger of a mail that does not leave.
     * @param MediaSharePhrases     $phrases      What a share lets its recipient do, in full sentences.
     */
    public function __construct
    (
        private MediaMailer       $mailer ,
        private MediaShares       $shares ,
        private string            $openUrl ,
        private string            $template  = self::TEMPLATE ,
        private string            $subject   = self::SUBJECT ,
        private array             $objects   = self::OBJECTS ,
        private array             $roles     = self::ROLES ,
        private string            $locale    = self::LOCALE ,
        private ?string           $timezone  = null ,
        private array             $variables = [] ,
        private ?LoggerInterface  $logger    = null ,
        private MediaSharePhrases $phrases   = new MediaSharePhrases()
    )
    {
    }

    use MediaMailTrait ;

    /**
     * The locale the end of a share is written in, by default.
     */
    public const string LOCALE = 'fr_FR' ;

    /**
     * The most characters the words of the sender hold.
     */
    public const int MESSAGE_MAX_LENGTH = 500 ;

    /**
     * What is shared, named for the reader, by default.
     */
    public const array OBJECTS =
    [
        MediaShareObject::FOLDER => 'le dossier' ,
        MediaShareObject::MEDIA  => 'le fichier' ,
    ] ;

    /**
     * The placeholder of the key of the share in the link.
     */
    public const string PLACEHOLDER = '{share}' ;

    /**
     * The roles, named for the reader, by default.
     */
    public const array ROLES =
    [
        MediaShareRole::VIEW       => 'Voir' ,
        MediaShareRole::CONTRIBUTE => 'Contribuer' ,
        MediaShareRole::MANAGE     => 'Gérer' ,
    ] ;

    /**
     * The subject, by default : the name of who shares, then the name of what.
     */
    public const string SUBJECT = '%1$s a partagé « %2$s » avec vous' ;

    /**
     * The name of the template, by default.
     */
    public const string TEMPLATE = 'media-share' ;

    /**
     * Returns the link that opens a share in the application.
     *
     * @param string $key The key of the share.
     *
     * @return string
     */
    public function linkOf( string $key ) :string
    {
        return str_replace( self::PLACEHOLDER , rawurlencode( $key ) , $this->openUrl ) ;
    }

    /**
     * Sends the mail of a share to its recipient, and keeps what became of it.
     *
     * Nothing leaves for a share to a role, or to a user without an address : false. A mail that fails — the transport,
     * the template — is logged : false.
     *
     * @param object      $share   The share, as {@see MediaShares::get()} reads it.
     * @param string|null $message The words of the sender ; none when null or empty.
     *
     * @return bool Whether the mail left.
     */
    public function notify( object $share , ?string $message = null ) :bool
    {
        $email  = $this->shares->emailOf( $share ) ;
        $served = $this->shares->present( [ $share ] )[ 0 ] ?? [] ;
        $key    = $served[ Schema::_KEY ] ?? null ;

        if ( !is_string( $key ) )
        {
            return false ;
        }

        if ( $email === null )
        {
            $this->shares->markMail( $key , MediaShareMailStatus::FAILED ) ;
            return false ;
        }

        $object    = self::map( $served[ MediaShareField::OBJECT    ] ?? null ) ;
        $recipient = self::map( $served[ MediaShareField::RECIPIENT ] ?? null ) ;
        $sharer    = self::nameOf( $share->{ Schema::AUTHOR } ?? null ) ;
        $what      = self::string( $object[ Schema::NAME ] ?? null ) ;
        $type      = self::string( $object[ Schema::ADDITIONAL_TYPE ] ?? null ) ;
        $role      = self::string( $served[ MediaShareField::ROLE ] ?? null ) ;
        $access    = $this->phrases->own
        (
            $type ,
            $role ,
            ( $served[ MediaShareField::ALL_FILES ] ?? false ) === true ,
            ( $served[ MediaShareField::CAN_SHARE ] ?? false ) === true
        ) ;
        $first     = self::string( $recipient[ Schema::GIVEN_NAME  ] ?? null ) ;
        $last      = self::string( $recipient[ Schema::FAMILY_NAME ] ?? null ) ;

        try
        {
            $this->mailer->sendTemplate
            (
                to        : $email ,
                subject   : sprintf( $this->subject , $sharer , $what ) ,
                template  : $this->template ,
                variables :
                [
                    ...$this->variables ,
                    MediaMailVariable::ACCESS       => $access ,
                    MediaMailVariable::EMAIL        => $email ,
                    MediaMailVariable::EXPIRES_ON   => self::dayOf( self::string( $served[ MediaShareField::EXPIRES ] ?? null ) , $this->locale , $this->timezone ) ,
                    MediaMailVariable::FIRST_NAME   => $first ,
                    MediaMailVariable::LAST_NAME    => $last ,
                    MediaMailVariable::MESSAGE      => trim( $message ?? Char::EMPTY ) ,
                    MediaMailVariable::OBJECT_LABEL => $this->objects[ $type ] ?? $type ,
                    MediaMailVariable::OBJECT_NAME  => $what ,
                    MediaMailVariable::OPEN_URL     => $this->linkOf( $key ) ,
                    MediaMailVariable::ROLE_LABEL   => $this->roles[ $role ] ?? $role ,
                    MediaMailVariable::SHARER_NAME  => $sharer ,
                ] ,
                toName    : trim( $first . Char::SPACE . $last ) ?: null
            ) ;
        }
        catch ( Throwable $error )
        {
            $this->logger?->warning( sprintf( 'The mail of the share "%s" did not leave : %s' , $key , maskEmailsIn( $error->getMessage() ) ) ) ;
            $this->shares->markMail( $key , MediaShareMailStatus::FAILED ) ;
            return false ;
        }

        $this->shares->markMail( $key , MediaShareMailStatus::SENT ) ;

        return true ;
    }
}
