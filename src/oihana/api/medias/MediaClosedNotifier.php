<?php

namespace oihana\api\medias ;

use Throwable ;

use oihana\api\init\AfterResponse ;
use oihana\api\mail\enums\MailVariable ;
use oihana\api\mail\MailerService ;
use oihana\api\medias\enums\MediaClosedChange ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use function oihana\api\mail\helpers\maskEmailsIn ;

/**
 * Tells those who manage a closed folder, by mail, what an administrator who does not manage it did to it : someone added,
 * changed or removed, or the folder emptied. Nobody enters a closed folder without them knowing.
 *
 * The mails leave after the response when it can wait ({@see AfterResponse}), else at once. What was done stays, whether
 * they leave or not : one that does not leave is logged.
 *
 * ```php
 * $notifier->notify( MediaClosedChange::ADDED , 'Contracts' , $managers , '73005' , '4711' , 'view' ) ;
 * // « Lea Dubois a donné accès au dossier « Contracts » à Paul Martin. »
 * // « Cette personne peut ouvrir et télécharger ses fichiers. »
 * ```
 *
 * The one whose access is changed or removed is told in the second person ({@see self::OWN_SENTENCES}).
 *
 * The template ({@see self::TEMPLATE} by default) reads the variables of {@see MailVariable} : `subject`, `change` (the
 * sentence), `access` (what the user added or changed may do ; empty for the other changes), `reason` (why he is told ;
 * empty for who no longer manages the folder), `actorName`, `objectName` (the folder), `openUrl` (the folder in the
 * application ; empty for who is removed), `firstName`, `lastName`, `email`, and `logoUrl`, `companyName`, `supportEmail`.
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
     * @param array<string, string> $subjects      The subjects, by {@see MediaClosedChange} : `%1$s` the folder, `%2$s` the
     *                                             user.
     * @param array<string, string> $ownSubjects   Those of the mail to the user himself ; one missing is said as to the others.
     * @param array<string, string> $sentences     What was done, by {@see MediaClosedChange}, and {@see self::EMPTIED_ONE} :
     *                                             `%1$s` who did it, `%2$s` the user, `%3$s` the folder, `%4$d` the number
     *                                             of files.
     * @param array<string, string> $ownSentences  Those said to the user himself ; one missing is said as to the others.
     * @param string                $reason        Why who manages the folder is told.
     * @param string                $outside       What follows it when who did it does not read the folder : `%s` his name.
     * @param MediaSharePhrases     $phrases       What a share lets someone do, in full sentences.
     * @param array<string, string> $variables     The variables of every mail : `logoUrl`, `companyName`, `supportEmail`.
     * @param LoggerInterface|null  $logger        The logger of a mail that does not leave.
     * @param AfterResponse|null    $afterResponse The tasks left for after the response.
     */
    public function __construct
    (
        private MailerService     $mailer ,
        private MediaShares       $shares ,
        private string            $openUrl ,
        private string            $template      = self::TEMPLATE ,
        private array             $subjects      = self::SUBJECTS ,
        private array             $ownSubjects   = self::OWN_SUBJECTS ,
        private array             $sentences     = self::SENTENCES ,
        private array             $ownSentences  = self::OWN_SENTENCES ,
        private string            $reason        = self::REASON ,
        private string            $outside       = self::OUTSIDE ,
        private MediaSharePhrases $phrases       = new MediaSharePhrases() ,
        private array             $variables     = [] ,
        private ?LoggerInterface  $logger        = null ,
        private ?AfterResponse    $afterResponse = null
    )
    {
    }

    /**
     * The key of the sentence of a folder emptied of one file.
     */
    public const string EMPTIED_ONE = 'emptiedOne' ;

    /**
     * What follows the reason when who did it does not read the folder, by default.
     */
    public const string OUTSIDE = '%s l’administre, mais ne peut pas voir ses fichiers.' ;

    /**
     * What was done, said to the user himself, by default.
     */
    public const array OWN_SENTENCES =
    [
        MediaClosedChange::CHANGED => '%1$s a changé votre accès au dossier « %3$s ».' ,
        MediaClosedChange::REMOVED => '%1$s vous a retiré l’accès au dossier « %3$s ».' ,
    ] ;

    /**
     * The subjects of the mail to the user himself, by default.
     */
    public const array OWN_SUBJECTS =
    [
        MediaClosedChange::CHANGED => 'Votre accès à « %1$s » a changé' ,
        MediaClosedChange::REMOVED => 'Vous n’avez plus accès à « %1$s »' ,
    ] ;

    /**
     * Why who manages the folder is told, by default.
     */
    public const string REASON = 'Vous recevez ce courriel car vous êtes responsable de ce dossier.' ;

    /**
     * What was done, by default.
     */
    public const array SENTENCES =
    [
        MediaClosedChange::ADDED   => '%1$s a donné accès au dossier « %3$s » à %2$s.' ,
        MediaClosedChange::CHANGED => '%1$s a changé l’accès de %2$s au dossier « %3$s ».' ,
        MediaClosedChange::EMPTIED => '%1$s a vidé le dossier « %3$s » : %4$d fichiers sont à la corbeille. Vous pouvez encore les restaurer.' ,
        MediaClosedChange::REMOVED => '%1$s a retiré à %2$s l’accès au dossier « %3$s ».' ,
        self::EMPTIED_ONE          => '%1$s a vidé le dossier « %3$s » : 1 fichier est à la corbeille. Vous pouvez encore le restaurer.' ,
    ] ;

    /**
     * The subjects, by default.
     */
    public const array SUBJECTS =
    [
        MediaClosedChange::ADDED   => '%2$s a maintenant accès à « %1$s »' ,
        MediaClosedChange::CHANGED => 'L’accès de %2$s à « %1$s » a changé' ,
        MediaClosedChange::EMPTIED => 'Le dossier « %1$s » a été vidé' ,
        MediaClosedChange::REMOVED => '%2$s n’a plus accès à « %1$s »' ,
    ] ;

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
     * @param bool         $allFiles Whether he reaches the files of the others.
     * @param bool         $canShare Whether he may share in turn.
     *
     * @return void
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    public function notify
    (
        string  $change ,
        string  $folder ,
        array   $managers ,
        string  $actor ,
        ?string $user     = null ,
        ?string $role     = null ,
        int     $count    = 0 ,
        bool    $allFiles = false ,
        bool    $canShare = false
    )
    :void
    {
        $told = [] ;

        foreach ( $managers as $share )
        {
            $key = $this->shares->recipientOf( $share )[ 1 ] ?? null ;

            if ( $key !== null && $key !== $actor )
            {
                $told[ $key ] = $share ;
            }
        }

        if ( $told === [] )
        {
            return ;
        }

        $name     = $this->nameOf( $actor ) ;
        $who      = $user === null ? Char::EMPTY : $this->nameOf( $user ) ;
        $reason   = $this->reads( $actor , $managers ) ? $this->reason : $this->reason . Char::SPACE . sprintf( $this->outside , $name ) ;
        $sentence = $change === MediaClosedChange::EMPTIED && $count === 1 ? self::EMPTIED_ONE : $change ;
        $given    = in_array( $change , [ MediaClosedChange::ADDED , MediaClosedChange::CHANGED ] , true ) ? $role : null ;

        $send = function() use ( $allFiles , $canShare , $change , $count , $folder , $given , $name , $reason , $sentence , $told , $user , $who ) :void
        {
            foreach ( $told as $key => $share )
            {
                $own     = (string) $key === $user ;
                $manages = !$own || ( $change === MediaClosedChange::CHANGED && $given === MediaShareRole::MANAGE ) ;
                $subject = ( $own ? $this->ownSubjects[ $change ] ?? null : null ) ?? $this->subjects[ $change ] ?? Char::EMPTY ;
                $done    = ( $own ? $this->ownSentences[ $sentence ] ?? null : null ) ?? $this->sentences[ $sentence ] ?? Char::EMPTY ;
                $access  = match ( true )
                {
                    $given === null => Char::EMPTY ,
                    $own            => $this->phrases->own   ( MediaShareObject::FOLDER , $given , $allFiles , $canShare ) ,
                    default         => $this->phrases->theirs( MediaShareObject::FOLDER , $given , $allFiles , $canShare ) ,
                } ;

                $this->send
                (
                    $share ,
                    sprintf( $subject , $folder , $who ) ,
                    [
                        MailVariable::ACCESS      => $access ,
                        MailVariable::ACTOR_NAME  => $name ,
                        MailVariable::CHANGE      => sprintf( $done , $name , $who , $folder , $count ) ,
                        MailVariable::OBJECT_NAME => $folder ,
                        MailVariable::REASON      => $manages ? $reason : Char::EMPTY ,
                    ] ,
                    $own && $change === MediaClosedChange::REMOVED
                ) ;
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
     * Whether who did it reads the folder : through a share made on it, the only way into a closed folder.
     *
     * @param string       $actor    The key of the user who did it.
     * @param list<object> $managers The shares of those who manage the folder.
     *
     * @return bool
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    private function reads( string $actor , array $managers ) :bool
    {
        $object = isset( $managers[ 0 ] ) ? $this->shares->objectOf( $managers[ 0 ] ) : null ;

        return $object !== null && $this->shares->grants( $actor )->closed( $object[ 1 ] ) !== [] ;
    }

    /**
     * Sends the mail to one who managed the folder.
     *
     * @param object                $share     His share.
     * @param string                $subject   The subject.
     * @param array<string, string> $variables What the mail tells, by {@see MailVariable}.
     * @param bool                  $removed   Whether his own share was removed : the mail then has no link.
     *
     * @return void
     */
    private function send( object $share , string $subject , array $variables , bool $removed ) :void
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
                subject   : $subject ,
                template  : $this->template ,
                variables :
                [
                    ...$this->variables ,
                    ...$variables ,
                    MailVariable::EMAIL      => $email ,
                    MailVariable::FIRST_NAME => $first ,
                    MailVariable::LAST_NAME  => $last ,
                    MailVariable::OPEN_URL   => $removed ? Char::EMPTY : str_replace( MediaShareNotifier::PLACEHOLDER , rawurlencode( $key ) , $this->openUrl ) ,
                    MailVariable::SUBJECT    => $subject ,
                ] ,
                toName    : trim( $first . Char::SPACE . $last ) ?: null
            ) ;
        }
        catch ( Throwable $error )
        {
            $this->logger?->warning( sprintf( 'The mail that tells what an administrator did to a closed folder did not leave (share "%s") : %s' , $key , maskEmailsIn( $error->getMessage() ) ) ) ;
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
