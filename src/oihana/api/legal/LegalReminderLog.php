<?php

namespace oihana\api\legal ;

use DateInterval ;
use DateMalformedStringException ;
use DateTimeImmutable ;
use DateTimeZone ;
use Throwable ;

use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\options\InsertOptions ;
use oihana\arango\db\options\UpdateOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\core\date\Timezone ;
use oihana\signals\notices\Payload ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\constants\LegalReminderStatus ;
use xyz\oihana\schema\legal\LegalReminder ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * The last reminder of each person : one line for each account, whose key is the one of the account.
 *
 * It keeps the rules that hold whoever asks for a reminder :
 *
 * - a person receives one mail in a few days at most, whatever the text it is about ;
 * - a mail that did not leave does not count. Neither does one that is still about to leave after an hour : the server stopped ;
 * - two requests at the same moment send one mail : a reminder is claimed before it is sent, and the base gives it to one of them ;
 * - a new reminder takes the place of the last one, and the line goes with the account.
 *
 * No address is kept.
 *
 * ```php
 * $log   = new LegalReminderLog( $model )->register( $users ) ;
 * $claim = $log->claim( '4242' , '42' ) ;                                             // null : reminded a short time ago
 *
 * $log->mark( '4242' , $claim , LegalReminderStatus::SENT , [ 'personal-data-2' ] ) ; // the mail left
 * ```
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
class LegalReminderLog
{
    /**
     * Creates the log.
     *
     * @param Documents                         $reminders The model of the reminders : {@see LegalReminder}.
     * @param int                               $days      How many days separate two mails to the same person.
     * @param LoggerInterface|null              $logger    Where a failure to remove the reminder of an account is told.
     * @param callable():DateTimeImmutable|null $clock     Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        protected readonly Documents        $reminders ,
        protected readonly int              $days   = self::DAYS ,
        protected readonly ?LoggerInterface $logger = null ,
        ?callable                           $clock  = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * How many days separate two mails to the same person, when nothing says otherwise.
     */
    public const int DAYS = 7 ;

    /**
     * What is read of a reminder.
     */
    public const array FIELDS =
    [
        Schema::_KEY          => Filter::DEFAULT ,
        Schema::ACTION_STATUS => Filter::DEFAULT ,
        Schema::START_TIME    => Filter::DEFAULT ,
    ] ;

    /**
     * How many hours a mail may be about to leave. After that, it never will.
     */
    public const int HOURS = 1 ;

    /**
     * The bind variable of the date of a reminder.
     */
    private const string BIND_DATE = 'legalDate' ;

    /**
     * The bind variable of the keys of the accounts.
     */
    private const string BIND_PERSONS = 'legalPersons' ;

    /**
     * The bind variable of what became of a reminder.
     */
    private const string BIND_STATUS = 'legalStatus' ;

    /**
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock ;

    /**
     * Takes the right to remind a person, before the mail leaves. The one who receives it sends the mail, then calls
     * {@see self::mark()}.
     *
     * @param string $userKey The key of the account of the person.
     * @param string $agent   The key of the account of who asks for it.
     *
     * @return string|null The date of the reminder, to be given back to {@see self::mark()} ; `null` when the person was reminded a
     *                     short time ago, or when somebody else takes it at the same moment.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function claim( string $userKey , string $agent ) :?string
    {
        $last = $this->reminders->get( [ Arango::VALUE => $userKey , Arango::QUERY_FIELDS => self::FIELDS ] ) ;

        if( $this->isRecent( $last ) )
        {
            return null ;
        }

        $date  = $this->written( $this->now() ) ;
        $claim =
        [
            LegalReminder::OBJECT => null , // the texts are known once the mail is written
            Schema::ACTION_STATUS => LegalReminderStatus::PENDING ,
            Schema::AGENT         => $agent ,
            Schema::START_TIME    => $date ,
        ] ;

        $claimed = $last === null
                 ? $this->insert( [ Schema::_KEY => $userKey , ...$claim ] )
                 : $this->write( $userKey , $last->{ Schema::START_TIME } , $last->{ Schema::ACTION_STATUS } , $claim ) ;

        return $claimed ? $date : null ;
    }

    /**
     * Removes the reminder of an account.
     *
     * @param string $userKey The key of the account.
     *
     * @return void
     *
     * @throws Throwable When it cannot be removed.
     */
    public function forget( string $userKey ) :void
    {
        $this->reminders->delete( [ Arango::VALUE => $userKey ] ) ;
    }

    /**
     * Tells whether a reminder keeps another one from being sent.
     *
     * @param object|null $reminder The last reminder of a person, as it is stored ; `null` when there is none.
     *
     * @return bool
     *
     * @throws DateMalformedStringException When its date cannot be read.
     */
    public function isRecent( ?object $reminder ) :bool
    {
        $delay = match( $reminder?->{ Schema::ACTION_STATUS } )
        {
            LegalReminderStatus::PENDING => sprintf( 'PT%dH' , self::HOURS ) ,
            LegalReminderStatus::SENT    => sprintf( 'P%dD'  , $this->days ) ,
            default                      => null ,
        } ;

        return $delay !== null
            && new DateTimeImmutable( $reminder->{ Schema::START_TIME } )->add( new DateInterval( $delay ) ) > $this->now() ;
    }

    /**
     * Keeps what became of the mail of a reminder. Nothing is written when another reminder took its place meanwhile.
     *
     * @param string       $userKey The key of the account of the person.
     * @param string       $date    What {@see self::claim()} gave.
     * @param string       $status  One of {@see LegalReminderStatus}.
     * @param list<string> $object  The keys of the versions the mail names.
     *
     * @return void
     *
     * @throws Throwable When the base cannot be written.
     */
    public function mark( string $userKey , string $date , string $status , array $object = [] ) :void
    {
        $this->write( $userKey , $date , LegalReminderStatus::PENDING ,
        [
            LegalReminder::OBJECT => $object ,
            Schema::ACTION_STATUS => $status ,
        ]) ;
    }

    /**
     * Reads the last reminder of some persons. One that never left says it failed.
     *
     * @param list<string> $persons The keys of their accounts.
     *
     * @return array<array-key, object> The reminders, by the key of the account. Who was never reminded is not there.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function of( array $persons ) :array
    {
        if( $persons === [] )
        {
            return [] ;
        }

        $binds     = [] ;
        $reminders = [] ;

        $found = $this->reminders->list
        ([
            Arango::CONDITIONS   => [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $persons , $binds , self::BIND_PERSONS ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        foreach( $found as $reminder )
        {
            if( $reminder->{ Schema::ACTION_STATUS } === LegalReminderStatus::PENDING && !$this->isRecent( $reminder ) )
            {
                $reminder->{ Schema::ACTION_STATUS } = LegalReminderStatus::FAILED ;
            }

            $reminders[ $reminder->{ Schema::_KEY } ] = $reminder ;
        }

        return $reminders ;
    }

    /**
     * Called when accounts are removed : removes their reminder. A failure is logged, and the account is removed in any case.
     *
     * @param Payload $payload The notice of the model ; its `data` is the account removed, or the list of the accounts removed.
     *
     * @return void
     */
    public function onUserDeleted( Payload $payload ) :void
    {
        $data = $payload->data ;

        foreach( is_array( $data ) ? $data : [ $data ] as $user )
        {
            $userKey = is_object( $user ) ? ( $user->{ Schema::_KEY } ?? null ) : null ;

            if( !is_string( $userKey ) || $userKey === '' )
            {
                continue ;
            }

            try
            {
                $this->forget( $userKey ) ;
            }
            catch( Throwable $e )
            {
                $message = 'The last reminder of the user %s, who was removed, cannot be removed : %s' ;

                $this->logger?->error( sprintf( $message , $userKey , $e->getMessage() ) ) ;
            }
        }
    }

    /**
     * Removes the reminder of each account a model removes.
     *
     * @param Documents $users The model of the accounts.
     *
     * @return static Returns the current instance for method chaining.
     */
    public function register( Documents $users ) :static
    {
        $users->afterDelete?->connect( fn( Payload $payload ) => $this->onUserDeleted( $payload ) ) ;

        return $this ;
    }

    /**
     * Inserts the first reminder of a person.
     *
     * @param array<string, mixed> $reminder The reminder.
     *
     * @return bool False when somebody else wrote it first.
     *
     * @throws Throwable When the base cannot be written.
     */
    private function insert( array $reminder ) :bool
    {
        $options = new InsertOptions() ;

        $options->exclusive = true ; // two requests at once wait for one another

        try
        {
            $this->reminders->insert( [ Arango::DOC => $reminder , Arango::OPTIONS => $options ] ) ;

            return true ;
        }
        catch( ArangoException $exception )
        {
            if( $exception->errorNum === ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED )
            {
                return false ;
            }

            throw $exception ;
        }
    }

    /**
     * Returns the current date.
     *
     * @return DateTimeImmutable
     */
    private function now() :DateTimeImmutable
    {
        return $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;
    }

    /**
     * Changes a reminder, when it is still the one that was read.
     *
     * @param string               $userKey The key of the account of the person.
     * @param string               $date    The date it was read with.
     * @param string               $status  What had become of it.
     * @param array<string, mixed> $patch   What changes.
     *
     * @return bool False when it changed meanwhile, or when it is no longer there.
     *
     * @throws Throwable When the base cannot be written.
     */
    private function write( string $userKey , string $date , string $status , array $patch ) :bool
    {
        $binds   = [] ;
        $options = new UpdateOptions() ;

        $options->exclusive = true ; // two requests at once wait for one another

        return $this->reminders->update
        ([
            Arango::VALUE      => $userKey ,
            Arango::CONDITIONS =>
            [
                equal( key( Schema::START_TIME    , AQL::DOC ) , aqlBind( $date   , $binds , self::BIND_DATE   ) ) ,
                equal( key( Schema::ACTION_STATUS , AQL::DOC ) , aqlBind( $status , $binds , self::BIND_STATUS ) ) ,
            ] ,
            Arango::BINDS      => $binds ,
            Arango::DOC        => $patch ,
            Arango::OPTIONS    => $options ,
        ])
        !== null ;
    }

    /**
     * Writes a date as it is stored.
     *
     * @param DateTimeImmutable $date The date.
     *
     * @return string
     */
    private function written( DateTimeImmutable $date ) :string
    {
        return $date->setTimezone( new DateTimeZone( Timezone::UTC ) )->format( Iso8601Format::DATE_TIME_ZULU ) ;
    }
}
