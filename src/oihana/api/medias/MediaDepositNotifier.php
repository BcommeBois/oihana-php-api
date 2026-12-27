<?php

namespace oihana\api\medias ;

use Throwable ;

use oihana\api\medias\enums\MediaDepositField ;
use oihana\api\medias\enums\MediaDepositReason ;
use oihana\api\medias\enums\MediaDepositStatus ;
use oihana\api\medias\enums\MediaMailVariable ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\interfaces\MediaMailer ;
use oihana\api\medias\traits\MediaMailTrait ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\constants\UserStatus ;

use function oihana\masking\maskEmailsIn ;

/**
 * Tells who made a share link, by mail, of the files it received : how many came, and what became of them.
 *
 * **One mail for all of them** : it leaves once no file came by the link for {@see self::QUIET_MINUTES} minutes, and all of them
 * were examined. What becomes of a file later — a held one let in, one that waited for some room — sends no other mail : the list
 * of the folder tells it.
 *
 * ```php
 * $notifier->run() ; // by a scheduled task, after the examinations
 * // « jane.doe@example.org a déposé 12 fichiers dans le dossier « Plans ». »
 * // « 11 sont dans le dossier. 1 contient un virus : il est refusé. »
 * ```
 *
 * Nothing leaves when the account is gone or disabled, or has no address — the last is logged. A mail that does not leave is
 * logged, and tried again at the next run, for {@see self::GIVE_UP_MINUTES} minutes.
 *
 * The folder is not named once it is gone, nor when it lies in a closed folder who made the link no longer manages
 * ({@see MediaShareLinks::manages()}).
 *
 * The template is that of {@see MediaClosedNotifier} by default. It reads the variables of {@see MailVariable} : `subject`,
 * `change` (what came), `access` (what became of it), `reason` (why they are told), `actorName` (the address of who sent the
 * files), `objectName` (the folder, empty when it is left out), `openUrl` (empty with it, or without `$openUrl`), `firstName`,
 * `lastName`, `email`, and `logoUrl`, `companyName`, `supportEmail`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaDepositNotifier
{
    /**
     * Creates the notifier.
     *
     * @param MediaMailer                                $mailer    The mailer.
     * @param MediaDeposits                              $deposits  The waiting room.
     * @param MediaShareLinks                            $links     The links, which say who manages a closed folder.
     * @param MediaShares                                $shares    The shares, which read an account and a folder.
     * @param string                                     $openUrl   The address of a folder in the application ; `{catalogue}`
     *                                                              is the key of its catalogue, `{folder}` its own. Empty :
     *                                                              the mail has no button.
     * @param string                                     $template  The name of the template.
     * @param array<string, array{0: string, 1: string}> $subjects  The subjects, for one file and for several, by
     *                                                              {@see self::NAMED} or {@see self::NAMELESS} : `%1$d` how
     *                                                              many, `%2$s` the folder.
     * @param array<string, array{0: string, 1: string}> $sentences What came, by the same keys : `%1$s` who sent the files,
     *                                                              `%2$d` how many, `%3$s` the folder.
     * @param array<string, array{0: string, 1: string}> $outcomes  What became of the files, in the order it is told, for one
     *                                                              and for several : `%d` how many. The keys are those of
     *                                                              {@see self::OUTCOMES}.
     * @param string                                     $reason    Why they are told.
     * @param array<string, string>                      $variables The variables of every mail : `logoUrl`, `companyName`,
     *                                                              `supportEmail`.
     * @param LoggerInterface|null                       $logger    The logger of a mail that does not leave.
     */
    public function __construct
    (
        private MediaMailer      $mailer ,
        private MediaDeposits    $deposits ,
        private MediaShareLinks  $links ,
        private MediaShares      $shares ,
        private string           $openUrl   = Char::EMPTY ,
        private string           $template  = MediaClosedNotifier::TEMPLATE ,
        private array            $subjects  = self::SUBJECTS ,
        private array            $sentences = self::SENTENCES ,
        private array            $outcomes  = self::OUTCOMES ,
        private string           $reason    = self::REASON ,
        private array            $variables = [] ,
        private ?LoggerInterface $logger    = null
    )
    {
    }

    use MediaMailTrait ;

    /**
     * The minutes after the last file during which a mail that does not leave is tried again.
     */
    public const int GIVE_UP_MINUTES = 1440 ;

    /**
     * The key of the texts of files whose folder is left out.
     */
    public const string NAMELESS = 'nameless' ;

    /**
     * The key of the texts of files whose folder is named.
     */
    public const string NAMED = 'named' ;

    /**
     * What became of the files, by default : those in the folder, those held, those that wait for some room, those the examiner
     * found something in, the others refused.
     */
    public const array OUTCOMES =
    [
        MediaDepositStatus::ADMITTED => [ '%d est dans le dossier.' , '%d sont dans le dossier.' ] ,
        MediaDepositStatus::HELD     => [ '%d est bloqué, car il n’a pas pu être examiné : un responsable du dossier doit l’accepter ou le supprimer.' , '%d sont bloqués, car ils n’ont pas pu être examinés : un responsable du dossier doit les accepter ou les supprimer.' ] ,
        MediaDepositStatus::PENDING  => [ '%d attend de pouvoir entrer dans le dossier.' , '%d attendent de pouvoir entrer dans le dossier.' ] ,
        MediaDepositReason::INFECTED => [ '%d contient un virus : il est refusé.' , '%d contiennent un virus : ils sont refusés.' ] ,
        MediaDepositStatus::REFUSED  => [ '%d est refusé.' , '%d sont refusés.' ] ,
    ] ;

    /**
     * What the address of the application writes the key of the folder over.
     */
    public const string PLACEHOLDER = '{folder}' ;

    /**
     * What the address of the application writes the key of the catalogue over.
     */
    public const string PLACEHOLDER_CATALOGUE = '{catalogue}' ;

    /**
     * The minutes without a file after which the mail leaves.
     */
    public const int QUIET_MINUTES = 10 ;

    /**
     * Why they are told, by default.
     */
    public const string REASON = 'Vous recevez ce courriel car vous avez créé le lien qui a reçu ces fichiers.' ;

    /**
     * What came, by default.
     */
    public const array SENTENCES =
    [
        self::NAMED    => [ '%1$s a déposé %2$d fichier dans le dossier « %3$s ».' , '%1$s a déposé %2$d fichiers dans le dossier « %3$s ».' ] ,
        self::NAMELESS => [ '%1$s a déposé %2$d fichier par un de vos liens de partage.' , '%1$s a déposé %2$d fichiers par un de vos liens de partage.' ] ,
    ] ;

    /**
     * The subjects, by default.
     */
    public const array SUBJECTS =
    [
        self::NAMED    => [ '%1$d fichier déposé dans « %2$s »' , '%1$d fichiers déposés dans « %2$s »' ] ,
        self::NAMELESS => [ '%1$d fichier déposé par un de vos liens' , '%1$d fichiers déposés par un de vos liens' ] ,
    ] ;

    /**
     * Sends the mails that can leave : one by link.
     *
     * @return int How many left.
     *
     * @throws Throwable When the waiting room cannot be read.
     */
    public function run() :int
    {
        $received = [] ;
        $sent     = 0 ;

        foreach ( $this->deposits->untold() as $deposit )
        {
            $received[ self::string( $deposit->{ MediaDepositField::LINK } ?? null ) ][] = $deposit ;
        }

        foreach ( $received as $link => $deposits )
        {
            if ( !array_all( $deposits , fn( object $deposit ) :bool => self::isSettled( $deposit ) && $this->deposits->isOlder( $deposit , self::QUIET_MINUTES ) ) )
            {
                continue ;
            }

            try
            {
                if ( $this->tell( $deposits ) )
                {
                    $sent++ ;
                }

                $told = true ;
            }
            catch ( Throwable $error )
            {
                $told = array_all( $deposits , fn( object $deposit ) :bool => $this->deposits->isOlder( $deposit , self::GIVE_UP_MINUTES ) ) ;

                $this->logger?->warning( sprintf
                (
                    'The mail that tells who made the share link "%s" of the files it received did not leave%s : %s' ,
                    $link ,
                    $told ? ', and is given up' : Char::EMPTY ,
                    maskEmailsIn( $error->getMessage() )
                ) ) ;
            }

            if ( $told )
            {
                $this->deposits->markNotified( ...$deposits ) ;
            }
        }

        return $sent ;
    }

    /**
     * Returns the address of the folder of a file in the application.
     *
     * @param object $deposit The file.
     *
     * @return string Empty without an address.
     */
    private function addressOf( object $deposit ) :string
    {
        return strtr( $this->openUrl ,
        [
            self::PLACEHOLDER           => rawurlencode( self::string( $deposit->{ Schema::IS_PART_OF           } ?? null ) ) ,
            self::PLACEHOLDER_CATALOGUE => rawurlencode( self::string( $deposit->{ MediaDepositField::CATALOGUE } ?? null ) ) ,
        ]) ;
    }

    /**
     * Whether a file was examined : it may still wait, but for its folder or for some room.
     *
     * @param object $deposit The deposit.
     *
     * @return bool
     */
    private static function isSettled( object $deposit ) :bool
    {
        return ( $deposit->{ MediaDepositField::STATUS } ?? null ) !== MediaDepositStatus::PENDING
            || !in_array( $deposit->{ MediaDepositField::REASON } ?? null , [ null , MediaDepositReason::EXAMINING , MediaDepositReason::EXAMINATION_FAILED ] , true ) ;
    }

    /**
     * Names the folder of the files, for who made the link.
     *
     * @param object $deposit One of the files.
     * @param string $user    The `_key` of who made the link.
     *
     * @return string Empty when it is left out.
     */
    private function folderOf( object $deposit , string $user ) :string
    {
        $folder = $this->shares->object( MediaShareObject::FOLDER , self::string( $deposit->{ Schema::IS_PART_OF } ?? null ) ) ;

        if ( $folder === null )
        {
            return Char::EMPTY ;
        }

        $open = MediaShareRights::keyOf( $folder->{ MediaProp::CLOSED_IN } ?? null ) === Char::EMPTY ;

        return $open || $this->links->manages( $user , $folder ) ? self::string( $folder->{ Schema::NAME } ?? null ) : Char::EMPTY ;
    }

    /**
     * Says what became of the files, a sentence for each kind.
     *
     * @param non-empty-list<object> $deposits The files.
     *
     * @return string
     */
    private function outcomeOf( array $deposits ) :string
    {
        $counts = [] ;
        $told   = [] ;

        foreach ( $deposits as $deposit )
        {
            $reason = $deposit->{ MediaDepositField::REASON } ?? null ;
            $kind   = $reason === MediaDepositReason::INFECTED ? $reason : self::string( $deposit->{ MediaDepositField::STATUS } ?? null ) ;

            $counts[ $kind ] = ( $counts[ $kind ] ?? 0 ) + 1 ;
        }

        foreach ( $this->outcomes as $kind => $texts )
        {
            $count = $counts[ $kind ] ?? 0 ;

            if ( $count > 0 )
            {
                $told[] = sprintf( self::textOf( $texts , $count ) , $count ) ;
            }
        }

        return implode( Char::SPACE , $told ) ;
    }

    /**
     * Sends the mail of the files of a link.
     *
     * @param non-empty-list<object> $deposits The files.
     *
     * @return bool False when there is nobody to tell.
     *
     * @throws Throwable When the mail does not leave.
     */
    private function tell( array $deposits ) :bool
    {
        $first = $deposits[ 0 ] ;
        $key   = self::string( $first->{ Schema::OWNER } ?? null ) ;
        $user  = $key === Char::EMPTY ? null : $this->shares->user( $key ) ;

        if ( $user === null || ( $user->{ Schema::STATUS } ?? null ) === UserStatus::DISABLED )
        {
            return false ;
        }

        $email = self::string( $user->{ Schema::EMAIL } ?? null ) ;

        if ( $email === Char::EMPTY )
        {
            $this->logger?->warning( sprintf( 'Who made the share link "%s" has no address : they are not told of the files it received.' , self::string( $first->{ MediaDepositField::LINK } ?? null ) ) ) ;

            return false ;
        }

        $count   = count( $deposits ) ;
        $folder  = $this->folderOf( $first , $key ) ;
        $by      = $folder === Char::EMPTY ? self::NAMELESS : self::NAMED ;
        $sender  = self::string( $first->{ MediaDepositField::DEPOSITED_BY } ?? null ) ;
        $given   = self::string( $user->{ Schema::GIVEN_NAME  } ?? null ) ;
        $family  = self::string( $user->{ Schema::FAMILY_NAME } ?? null ) ;
        $subject = sprintf( self::textOf( $this->subjects[ $by ] ?? [] , $count ) , $count , $folder ) ;
        $openUrl = $by === self::NAMED ? $this->addressOf( $first ) : Char::EMPTY ;

        $this->mailer->sendTemplate
        (
            to        : $email ,
            subject   : $subject ,
            template  : $this->template ,
            variables :
            [
                ...$this->variables ,
                MediaMailVariable::ACCESS      => $this->outcomeOf( $deposits ) ,
                MediaMailVariable::ACTOR_NAME  => $sender ,
                MediaMailVariable::CHANGE      => sprintf( self::textOf( $this->sentences[ $by ] ?? [] , $count ) , $sender , $count , $folder ) ,
                MediaMailVariable::EMAIL       => $email ,
                MediaMailVariable::FIRST_NAME  => $given ,
                MediaMailVariable::LAST_NAME   => $family ,
                MediaMailVariable::OBJECT_NAME => $folder ,
                MediaMailVariable::OPEN_URL    => $openUrl ,
                MediaMailVariable::REASON      => $this->reason ,
                MediaMailVariable::SUBJECT     => $subject ,
            ] ,
            toName    : trim( $given . Char::SPACE . $family ) ?: null
        ) ;

        return true ;
    }

    /**
     * Chooses the text of one file, or that of several.
     *
     * @param array<int, string> $texts The two texts.
     * @param int                $count How many files.
     *
     * @return string Empty when it is missing.
     */
    private static function textOf( array $texts , int $count ) :string
    {
        return $texts[ $count > 1 ? 1 : 0 ] ?? Char::EMPTY ;
    }
}
