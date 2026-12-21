<?php

namespace oihana\api\medias ;

use Throwable ;

use oihana\api\init\AfterResponse ;
use oihana\api\mail\enums\MailVariable ;
use oihana\api\mail\MailerService ;
use oihana\api\medias\enums\MediaClosedChange ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

/**
 * Tells those who manage a closed folder, by mail, what an administrator who does not read it did to it : someone added,
 * changed or removed, or the folder emptied. Nobody enters a closed folder without them knowing.
 *
 * The mails leave after the response when it can wait ({@see AfterResponse}), else at once. What was done stays, whether
 * they leave or not : one that does not leave is logged.
 *
 * ```php
 * $notifier->notify( MediaClosedChange::ADDED , 'Contracts' , $managers , '73005' , '4711' , 'manage' ) ;
 * // « Lea Dubois a donné accès au dossier à Paul Martin (Gérer). »
 * ```
 *
 * The template ({@see self::TEMPLATE} by default) reads the variables of {@see MailVariable} : `actorName`, `change` (the
 * sentence), `objectName` (the folder), `openUrl` (the folder in the application), `firstName`, `lastName`, `email`, and
 * `logoUrl`, `companyName`, `supportEmail`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaClosedNotifier
{
    /**
     * Creates the notifier.
     *
     * @param MailerService         $mailer        The mailer.
     * @param MediaShares           $shares        The shares.
     * @param string                $openUrl       The link of a share in the application ; `{share}` is its key.
     * @param string                $template      The name of the template.
     * @param string                $subject       The subject : `%s` the name of the folder.
     * @param array<string, string> $sentences     What was done, by {@see MediaClosedChange} : `%1$s` who did it, `%2$s`
     *                                             the user, `%3$s` his role, `%4$d` the number of files.
     * @param array<string, string> $roles         The roles, named for the reader.
     * @param array<string, string> $variables     The variables of every mail : `logoUrl`, `companyName`, `supportEmail`.
     * @param LoggerInterface|null  $logger        The logger of a mail that does not leave.
     * @param AfterResponse|null    $afterResponse The tasks left for after the response.
     */
    public function __construct
    (
        private MailerService    $mailer ,
        private MediaShares      $shares ,
        private string           $openUrl ,
        private string           $template      = self::TEMPLATE ,
        private string           $subject       = self::SUBJECT ,
        private array            $sentences     = self::SENTENCES ,
        private array            $roles         = MediaShareNotifier::ROLES ,
        private array            $variables     = [] ,
        private ?LoggerInterface $logger        = null ,
        private ?AfterResponse   $afterResponse = null
    )
    {
    }

    /**
     * What was done, by default.
     */
    public const array SENTENCES =
    [
        MediaClosedChange::ADDED   => '%1$s a donné accès au dossier à %2$s (%3$s).' ,
        MediaClosedChange::CHANGED => '%1$s a changé l’accès de %2$s au dossier (%3$s).' ,
        MediaClosedChange::EMPTIED => '%1$s a mis à la corbeille les fichiers du dossier (%4$d).' ,
        MediaClosedChange::REMOVED => '%1$s a retiré à %2$s l’accès au dossier.' ,
    ] ;

    /**
     * The subject, by default.
     */
    public const string SUBJECT = 'Un administrateur est intervenu sur le dossier fermé « %s »' ;

    /**
     * The name of the template, by default.
     */
    public const string TEMPLATE = 'media-closed' ;

    /**
     * Tells what was done to those who manage the folder — but to who did it.
     *
     * @param string       $change   What was done, one of {@see MediaClosedChange}.
     * @param string       $folder   The name of the folder.
     * @param list<object> $managers The shares of those who managed it before ({@see MediaShares::managers()}).
     * @param string       $actor    The key of the user who did it.
     * @param string|null  $user     The key of the user added, changed or removed.
     * @param string|null  $role     The role he has now.
     * @param int          $count    The number of files put in the trash.
     *
     * @return void
     */
    public function notify( string $change , string $folder , array $managers , string $actor , ?string $user = null , ?string $role = null , int $count = 0 ) :void
    {
        $told = [] ;

        foreach ( $managers as $share )
        {
            $key = $this->shares->recipientOf( $share )[ 1 ] ?? null ;

            if ( $key !== null && $key !== $actor )
            {
                $told[ $key ] = [ $share , $change === MediaClosedChange::REMOVED && $key === $user ] ;
            }
        }

        if ( $told === [] )
        {
            return ;
        }

        $name     = $this->nameOf( $actor ) ;
        $sentence = sprintf( $this->sentences[ $change ] ?? Char::EMPTY , $name , $user === null ? Char::EMPTY : $this->nameOf( $user ) , $this->roles[ $role ?? Char::EMPTY ] ?? (string) $role , $count ) ;

        $send = function() use ( $folder , $name , $sentence , $told ) :void
        {
            foreach ( $told as [ $share , $removed ] )
            {
                $this->send( $share , $folder , $name , $sentence , $removed ) ;
            }
        } ;

        if ( $this->afterResponse?->isAvailable() === true )
        {
            $this->afterResponse->defer( $send ) ;
            return ;
        }

        $send() ;
    }

    /**
     * Names a user : his given and his family names ; his key when he has none, or is gone.
     *
     * @param string $key The key of the user.
     *
     * @return string
     */
    private function nameOf( string $key ) :string
    {
        $user = $this->shares->user( $key ) ;
        $name = trim( self::text( $user , Schema::GIVEN_NAME ) . Char::SPACE . self::text( $user , Schema::FAMILY_NAME ) ) ;

        return $name === Char::EMPTY ? $key : $name ;
    }

    /**
     * Sends the mail to one who manages the folder.
     *
     * @param object $share    His share.
     * @param string $folder   The name of the folder.
     * @param string $actor    The name of who did it.
     * @param string $sentence What was done.
     * @param bool   $removed  Whether his own share was removed : the mail then has no link.
     *
     * @return void
     */
    private function send( object $share , string $folder , string $actor , string $sentence , bool $removed ) :void
    {
        $key   = self::text( $share , Schema::_KEY ) ;
        $email = $this->shares->emailOf( $share ) ;

        if ( $email === null )
        {
            $this->logger?->warning( sprintf( 'Who manages a closed folder through the share "%s" has no address : he is not told what an administrator did.' , $key ) ) ;
            return ;
        }

        $user  = $this->shares->user( $this->shares->recipientOf( $share )[ 1 ] ?? Char::EMPTY ) ;
        $first = self::text( $user , Schema::GIVEN_NAME  ) ;
        $last  = self::text( $user , Schema::FAMILY_NAME ) ;

        try
        {
            $this->mailer->sendTemplate
            (
                to        : $email ,
                subject   : sprintf( $this->subject , $folder ) ,
                template  : $this->template ,
                variables :
                [
                    ...$this->variables ,
                    MailVariable::ACTOR_NAME  => $actor ,
                    MailVariable::CHANGE      => $sentence ,
                    MailVariable::EMAIL       => $email ,
                    MailVariable::FIRST_NAME  => $first ,
                    MailVariable::LAST_NAME   => $last ,
                    MailVariable::OBJECT_NAME => $folder ,
                    MailVariable::OPEN_URL    => $removed ? Char::EMPTY : str_replace( MediaShareNotifier::PLACEHOLDER , rawurlencode( $key ) , $this->openUrl ) ,
                ] ,
                toName    : trim( $first . Char::SPACE . $last ) ?: null
            ) ;
        }
        catch ( Throwable $error )
        {
            $this->logger?->warning( sprintf( 'The mail that tells what an administrator did to a closed folder did not leave (share "%s") : %s' , $key , $error->getMessage() ) ) ;
        }
    }

    /**
     * Reads a text of an object.
     *
     * @param object|null $object   The object.
     * @param string      $property The name of the property.
     *
     * @return string Empty when there is none.
     */
    private static function text( ?object $object , string $property ) :string
    {
        $value = $object === null ? null : ( $object->{ $property } ?? null ) ;

        return is_string( $value ) ? $value : Char::EMPTY ;
    }
}
