<?php

namespace oihana\api\medias ;

use Throwable ;

use oihana\api\medias\enums\MediaMailVariable ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\interfaces\MediaDeferrer ;
use oihana\api\medias\interfaces\MediaMailer ;
use oihana\api\medias\traits\MediaMailTrait ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\constants\UserStatus ;

use function oihana\masking\maskEmailsIn ;

/**
 * Tells who made a share link, by mail, that someone else removed it : who did it, which link, and that its address opens
 * nothing any longer.
 *
 * Nothing leaves when he removed it himself, when his account is gone or disabled, or when he has no address — the last is
 * logged. The mail leaves after the response when it can wait ({@see MediaDeferrer}), else at once. The link stays removed
 * whether the mail leaves or not : one that does not leave is logged.
 *
 * ```php
 * $notifier->notify( $link , '73005' ) ;
 * // « Lea Dubois a supprimé le lien de partage « Oak Street », que vous aviez créé vers le dossier « Decks ». »
 * // « Son adresse ne fonctionne plus. »
 * ```
 *
 * The link is told by its name, else by who receives it, else by what it opens ({@see self::SENTENCES}). What it opens is
 * left out once it is gone, and when it lies in a closed folder its author no longer manages
 * ({@see MediaShareLinks::present()}).
 *
 * The template is that of {@see MediaClosedNotifier} by default. It reads the variables of {@see MailVariable} : `subject`,
 * `change` (the sentence), `access` (what it changes), `reason` (why he is told), `actorName`, `objectName` (what the link
 * opened, empty when it is left out), `openUrl` (always empty), `firstName`, `lastName`, `email`, and `logoUrl`,
 * `companyName`, `supportEmail`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaShareLinkRemovedNotifier
{
    /**
     * Creates the notifier.
     *
     * @param MediaMailer           $mailer        The mailer.
     * @param MediaShareLinks       $links         The links.
     * @param MediaShares           $shares        The shares, which read an account.
     * @param string                $template      The name of the template.
     * @param array<string, string> $subjects      The subjects, by what tells the link : `%s` its name, who receives it, or
     *                                             what it opens.
     * @param array<string, string> $sentences     What was done, by what tells the link : `%1$s` who did it, `%2$s` its name
     *                                             or who receives it, `%3$s` what it opens, one of `$objects` or nothing.
     * @param array<string, string> $objects       What a link opens, by {@see MediaShareObject} : `%s` its name.
     * @param string                $effect        What it changes.
     * @param string                $reason        Why he is told.
     * @param array<string, string> $variables     The variables of every mail : `logoUrl`, `companyName`, `supportEmail`.
     * @param LoggerInterface|null  $logger        The logger of a mail that does not leave.
     * @param MediaDeferrer|null    $afterResponse The tasks left for after the response.
     */
    public function __construct
    (
        private MediaMailer      $mailer ,
        private MediaShareLinks  $links ,
        private MediaShares      $shares ,
        private string           $template      = MediaClosedNotifier::TEMPLATE ,
        private array            $subjects      = self::SUBJECTS ,
        private array            $sentences     = self::SENTENCES ,
        private array            $objects       = self::OBJECTS ,
        private string           $effect        = self::EFFECT ,
        private string           $reason        = self::REASON ,
        private array            $variables     = [] ,
        private ?LoggerInterface $logger        = null ,
        private ?MediaDeferrer   $afterResponse = null
    )
    {
    }

    use MediaMailTrait ;

    /**
     * What it changes, by default.
     */
    public const string EFFECT = 'Son adresse ne fonctionne plus.' ;

    /**
     * The key of the texts of a link told by its name.
     */
    public const string NAMED = 'named' ;

    /**
     * The key of the texts of a link nothing tells : without a name nor a recipient, and what it opens is left out.
     */
    public const string NAMELESS = 'nameless' ;

    /**
     * What a link opens, by default.
     */
    public const array OBJECTS =
    [
        MediaShareObject::FOLDER => ' vers le dossier « %s »' ,
        MediaShareObject::MEDIA  => ' vers le fichier « %s »' ,
    ] ;

    /**
     * The key of the texts of a link told by what it opens.
     */
    public const string OPENING = 'opening' ;

    /**
     * The key of the texts of a link told by who receives it.
     */
    public const string PERSONAL = 'personal' ;

    /**
     * Why he is told, by default.
     */
    public const string REASON = 'Vous recevez ce courriel car vous avez créé ce lien.' ;

    /**
     * What was done, by default.
     */
    public const array SENTENCES =
    [
        self::NAMED    => '%1$s a supprimé le lien de partage « %2$s », que vous aviez créé%3$s.' ,
        self::NAMELESS => '%1$s a supprimé un lien de partage que vous aviez créé.' ,
        self::OPENING  => '%1$s a supprimé un lien de partage que vous aviez créé%3$s.' ,
        self::PERSONAL => '%1$s a supprimé le lien de partage que vous aviez créé pour %2$s%3$s.' ,
    ] ;

    /**
     * The subjects, by default.
     */
    public const array SUBJECTS =
    [
        self::NAMED    => 'Votre lien « %s » a été supprimé' ,
        self::NAMELESS => 'Un de vos liens de partage a été supprimé' ,
        self::OPENING  => 'Votre lien vers « %s » a été supprimé' ,
        self::PERSONAL => 'Votre lien pour %s a été supprimé' ,
    ] ;

    /**
     * Tells who made a link that it is removed — but when he did it.
     *
     * @param object $link  The link, as {@see MediaShareLinks::get()} read it before it was removed.
     * @param string $actor The key of the user who removed it.
     *
     * @return void
     */
    public function notify( object $link , string $actor ) :void
    {
        $author = MediaShareLinks::authorOf( $link ) ;

        if ( $author !== Char::EMPTY && $author !== $actor )
        {
            self::later( function() use ( $actor , $author , $link ) :void
            {
                $this->send( $link , $author , $actor ) ;
            } , $this->afterResponse ) ;
        }
    }

    /**
     * Sends the mail : all it says is read here, so that nothing it needs makes a removal fail.
     *
     * @param object $link   The link.
     * @param string $author The key of who made it.
     * @param string $actor  The key of who removed it.
     *
     * @return void
     */
    private function send( object $link , string $author , string $actor ) :void
    {
        $key = self::string( $link->{ Schema::_KEY } ?? null ) ;

        try
        {
            $user = $this->shares->user( $author ) ;

            if ( $user === null || ( $user->{ Schema::STATUS } ?? null ) === UserStatus::DISABLED )
            {
                return ;
            }

            $email = self::string( $user->{ Schema::EMAIL } ?? null ) ;

            if ( $email === Char::EMPTY )
            {
                $this->logger?->warning( sprintf( 'Who made the share link "%s" has no address : he is not told that it is removed.' , $key ) ) ;
                return ;
            }

            $object = self::map( $this->links->present( [ $link ] , $author , false )[ 0 ][ MediaShareLinkField::OBJECT ] ?? null ) ;
            $opened = self::string( $object[ Schema::NAME ] ?? null ) ;
            $type   = self::string( $object[ Schema::ADDITIONAL_TYPE ] ?? null ) ;
            $where  = $opened === Char::EMPTY ? Char::EMPTY : sprintf( $this->objects[ $type ] ?? Char::EMPTY , $opened ) ;

            [ $by , $told ] = self::toldBy( $link , $opened ) ;

            $name    = self::nameOf( $this->shares->user( $actor ) ) ;
            $name    = $name === Char::EMPTY ? $actor : $name ;
            $first   = self::string( $user->{ Schema::GIVEN_NAME  } ?? null ) ;
            $last    = self::string( $user->{ Schema::FAMILY_NAME } ?? null ) ;
            $subject = sprintf( $this->subjects[ $by ] ?? Char::EMPTY , $told ) ;

            $this->mailer->sendTemplate
            (
                to        : $email ,
                subject   : $subject ,
                template  : $this->template ,
                variables :
                [
                    ...$this->variables ,
                    MediaMailVariable::ACCESS      => $this->effect ,
                    MediaMailVariable::ACTOR_NAME  => $name ,
                    MediaMailVariable::CHANGE      => sprintf( $this->sentences[ $by ] ?? Char::EMPTY , $name , $told , $where ) ,
                    MediaMailVariable::EMAIL       => $email ,
                    MediaMailVariable::FIRST_NAME  => $first ,
                    MediaMailVariable::LAST_NAME   => $last ,
                    MediaMailVariable::OBJECT_NAME => $opened ,
                    MediaMailVariable::OPEN_URL    => Char::EMPTY ,
                    MediaMailVariable::REASON      => $this->reason ,
                    MediaMailVariable::SUBJECT     => $subject ,
                ] ,
                toName    : trim( $first . Char::SPACE . $last ) ?: null
            ) ;
        }
        catch ( Throwable $error )
        {
            $this->logger?->warning( sprintf( 'The mail that tells who made the share link "%s" that it is removed did not leave : %s' , $key , maskEmailsIn( $error->getMessage() ) ) ) ;
        }
    }

    /**
     * Says what tells a link to who made it : its name, else who receives it, else what it opens.
     *
     * @param object $link   The link.
     * @param string $opened The name of what it opens ; empty when it is left out.
     *
     * @return array{string, string} The key of its texts, and what they write.
     */
    private static function toldBy( object $link , string $opened ) :array
    {
        $name      = self::string( $link->{ Schema::NAME } ?? null ) ;
        $recipient = MediaShareLinks::recipientOf( $link ) ;

        return match ( true )
        {
            $name      !== Char::EMPTY => [ self::NAMED    , $name       ] ,
            $recipient !== null        => [ self::PERSONAL , $recipient  ] ,
            $opened    !== Char::EMPTY => [ self::OPENING  , $opened     ] ,
            default                    => [ self::NAMELESS , Char::EMPTY ] ,
        } ;
    }
}
