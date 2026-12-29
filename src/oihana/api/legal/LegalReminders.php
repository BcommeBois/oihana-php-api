<?php

namespace oihana\api\legal ;

use Throwable ;

use oihana\api\enums\ApiReason ;
use oihana\api\enums\LegalSkipReason ;
use oihana\api\exceptions\LegalRefusedException ;
use oihana\api\init\AfterResponse ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\exceptions\http\Error404 ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\auth\User ;
use xyz\oihana\schema\constants\LegalReminderStatus ;
use xyz\oihana\schema\constants\UserStatus ;
use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalRecipient ;

use function oihana\masking\maskEmailsIn ;

/**
 * Reminds the persons a text waits for, by mail. Somebody chooses them : nothing is sent by itself.
 *
 * One asks for a text, and the mail names every text that waits for the person : they receive one in a few days at most
 * ({@see LegalReminderLog}), and a second text would otherwise wait for days before it is told.
 *
 * Who is not to be reminded is left out, with the reason, and the others receive their mail. The mails leave after the response :
 * the answer tells which ones are about to, and {@see LegalRecipients::list()} tells later what became of them.
 *
 * It does not look at who asks : the routes do.
 *
 * ```php
 * $reminding = $reminders->remind( 'personal-data' , [ '4242' , '4243' ] , '42' ) ;
 *
 * $reminding->sending ; // [ '4242' ]
 * $reminding->skipped ; // [ [ '_key' => '4243' , 'reason' => 'not_waiting' ] ]
 * ```
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
class LegalReminders
{
    /**
     * Creates the service.
     *
     * @param Documents            $users         The model of the accounts : {@see User}.
     * @param LegalReader          $reader        Reads the texts.
     * @param LegalRecipients      $recipients    Tells who a text waits for.
     * @param LegalAgreements      $agreements    Tells which texts wait for a person.
     * @param LegalReminderLog     $log           Keeps the last reminder of each person.
     * @param LegalReminderMailer  $mailer        Writes and sends the mail.
     * @param string               $language      The language the texts are named in.
     * @param AfterResponse|null   $afterResponse What keeps a task for after the response ; `null` to run it at once.
     * @param LoggerInterface|null $logger        Where a mail that does not leave is told, without its address.
     */
    public function __construct
    (
        protected readonly Documents           $users ,
        protected readonly LegalReader         $reader ,
        protected readonly LegalRecipients     $recipients ,
        protected readonly LegalAgreements     $agreements ,
        protected readonly LegalReminderLog    $log ,
        protected readonly LegalReminderMailer $mailer ,
        protected readonly string              $language ,
        protected readonly ?AfterResponse      $afterResponse = null ,
        protected readonly ?LoggerInterface    $logger        = null
    )
    {
    }

    /**
     * What is read of an account to write to it.
     */
    private const array PERSON_FIELDS =
    [
        Schema::EMAIL       => Filter::DEFAULT ,
        Schema::FAMILY_NAME => Filter::DEFAULT ,
        Schema::GIVEN_NAME  => Filter::DEFAULT ,
        User::STATUS        => Filter::DEFAULT ,
    ] ;

    /**
     * Reminds some of the persons a text waits for.
     *
     * @param string       $name    The short name of the text.
     * @param list<string> $persons The keys of their accounts. One that is given twice counts once.
     * @param string       $agent   The key of the account of who asks for it.
     *
     * @return LegalReminding Who a mail is about to leave for, and who is left out.
     *
     * @throws Error404              When there is no such text.
     * @throws LegalRefusedException When the text is retired : it waits for nobody.
     * @throws Throwable             When the base cannot be read or written.
     */
    public function remind( string $name , array $persons , string $agent ) :LegalReminding
    {
        $audience = $this->reader->audience( $name ) ;

        if( $audience->retired )
        {
            throw new LegalRefusedException( ApiReason::LEGAL_DOCUMENT_RETIRED ) ;
        }

        $persons    = array_values( array_unique( $persons ) ) ;
        $recipients = $this->recipients->among( $audience , $persons ) ;
        $sending    = [] ;
        $skipped    = [] ;

        foreach( $persons as $userKey )
        {
            $reason = self::reasonOf( $recipients[ $userKey ] ?? null ) ;
            $claim  = $reason === null ? $this->log->claim( $userKey , $agent ) : null ;

            if( $claim === null )
            {
                $skipped[] =
                [
                    Schema::_KEY           => $userKey ,
                    LegalReminding::REASON => $reason ?? LegalSkipReason::REMINDED_RECENTLY ,
                ] ;

                continue ;
            }

            $sending[] = $userKey ;

            $this->later( fn() => $this->deliver( $userKey , $claim ) ) ;
        }

        return new LegalReminding( $sending , $skipped ) ;
    }

    /**
     * Sends the mail of a reminder that was claimed, and keeps what became of it.
     *
     * The texts are read now : what the person answered since the request is not asked again. When nothing waits any more, no mail
     * leaves, and there was no reminder.
     *
     * @param string $userKey The key of the account of the person.
     * @param string $claim   What {@see LegalReminderLog::claim()} gave.
     *
     * @return void
     *
     * @throws Throwable When what became of the mail cannot be written.
     */
    private function deliver( string $userKey , string $claim ) :void
    {
        $object = [] ;

        try
        {
            $person    = $this->users->get( [ Arango::VALUE => $userKey , Arango::QUERY_FIELDS => self::PERSON_FIELDS ] ) ;
            $documents = ( $person?->{ User::STATUS } ?? null ) === UserStatus::ACTIVE
                       ? $this->agreements->pending( $userKey , fn() => $this->recipients->rolesOf( $userKey ) , $this->language )
                       : [] ;

            if( $documents === [] )
            {
                $this->log->forget( $userKey ) ;

                return ;
            }

            foreach( $documents as $document )
            {
                $object[] = $document->{ LegalDocument::CURRENT_VERSION }->{ Schema::_KEY } ;
            }

            $this->mailer->send( $person , $documents ) ;
        }
        catch( Throwable $error )
        {
            $message = 'The reminder of the user %s did not leave : %s' ;

            $this->logger?->warning( sprintf( $message , $userKey , maskEmailsIn( $error->getMessage() ) ) ) ;

            $this->log->mark( $userKey , $claim , LegalReminderStatus::FAILED , $object ) ;

            return ;
        }

        $this->log->mark( $userKey , $claim , LegalReminderStatus::SENT , $object ) ;
    }

    /**
     * Runs a task after the response, or at once when nothing keeps it.
     *
     * @param callable():void $task The task.
     *
     * @return void
     */
    private function later( callable $task ) :void
    {
        if( $this->afterResponse === null )
        {
            $task() ;

            return ;
        }

        $this->afterResponse->defer( $task( ... ) ) ;
    }

    /**
     * Tells why a person is not reminded.
     *
     * @param LegalRecipient|null $recipient The person ; `null` when the text is not for them.
     *
     * @return string|null One of {@see LegalSkipReason} ; `null` when they are.
     */
    private static function reasonOf( ?LegalRecipient $recipient ) :?string
    {
        return match( true )
        {
            $recipient?->pending !== true => LegalSkipReason::NOT_WAITING ,
            !$recipient->activated        => LegalSkipReason::NOT_ACTIVATED ,
            !$recipient->remindable       => LegalSkipReason::REMINDED_RECENTLY ,
            default                       => null ,
        } ;
    }
}
