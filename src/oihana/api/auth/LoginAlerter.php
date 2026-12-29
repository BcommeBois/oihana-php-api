<?php

namespace oihana\api\auth ;

use DateTimeImmutable ;
use Memcached ;
use Throwable ;

use oihana\api\auth\enums\LoginAlertOutcome ;
use oihana\api\auth\traits\AccountAlertTrait ;
use oihana\api\enums\AuditResource ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;
use oihana\api\middlewares\traits\AuditRetentionTrait ;
use oihana\api\webhooks\ZitadelEvent ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\enumerations\AuditActionType ;

/**
 * Tells the team, by email, that someone tries passwords on an account, or that an account was locked. Each alert leaves a
 * line in the audit logs too.
 *
 * **Wrong passwords** — an alert is given from the `threshold`-th wrong password of the `window`, then nothing for `silence`
 * seconds on that account. One line each time would let a stranger fill the audit logs. They are counted minute by minute in
 * Memcached : emptying it forgets the count.
 *
 * **Locked account** — an alert each time, except when the API set the lock itself ({@see ExpectedAccountLocks}).
 *
 * What the alert cannot say : where the attempts come from. Zitadel gives neither the address nor the browser, and tells
 * nothing about a name that does not exist. The audit logs then name the account (`resourceId`), and nobody as the author.
 *
 * An account Zitadel knows and the API does not is told too : it may administrate Zitadel itself.
 *
 * Nothing here stops an alert because another part fails : an account that cannot be read is told by its identifier, and an
 * audit line that cannot be written is logged.
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class LoginAlerter
{
    use AccountAlertTrait ,
        AuditRetentionTrait ;

    /**
     * Creates the alerter.
     *
     * @param Documents                 $users         The model of the accounts.
     * @param SecurityAlertMailer       $mailer        What sends the email.
     * @param Memcached                 $memcached     What counts the wrong passwords.
     * @param Documents|null            $auditLogs     The model of the audit logs ; `null` : no line is written.
     * @param ExpectedAccountLocks|null $expectedLocks The locks the API sets itself.
     * @param int                       $threshold     The wrong passwords that make an alert ; 0 : none does.
     * @param int                       $window        The seconds they are counted over.
     * @param int                       $silence       The seconds without another alert on the same account.
     * @param int                       $purgeAfter    The days an audit line is kept ; 0 keeps it.
     * @param string                    $accountUrl    The address of the page of an account, with `{userId}` ; empty : no link.
     * @param AfterResponse|null        $afterResponse What keeps a task for after the response ; `null` to run it at once.
     * @param LoggerInterface|null      $logger        Where the alerts and the failures are told.
     * @param callable():DateTimeImmutable|null $clock Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        protected readonly Documents             $users ,
        protected readonly SecurityAlertMailer   $mailer ,
        protected readonly Memcached             $memcached ,
        protected readonly ?Documents            $auditLogs     = null ,
        protected readonly ?ExpectedAccountLocks $expectedLocks = null ,
        protected readonly int                   $threshold     = self::THRESHOLD ,
        protected readonly int                   $window        = self::WINDOW ,
        protected readonly int                   $silence       = self::SILENCE ,
        int                                      $purgeAfter    = 0 ,
        protected readonly string                $accountUrl    = '' ,
        protected readonly ?AfterResponse        $afterResponse = null ,
        protected readonly ?LoggerInterface      $logger        = null ,
        ?callable                                $clock         = null
    )
    {
        $this->clock      = $clock ;
        $this->purgeAfter = $purgeAfter ;
    }

    /**
     * The `event` of the audit line of a locked account.
     */
    public const string EVENT_LOCKED = 'account.locked' ;

    /**
     * The `event` of the audit line of the wrong passwords.
     */
    public const string EVENT_PASSWORD_FAILED = 'login.password_failed' ;

    /**
     * The `outcome` of the audit line of the wrong passwords.
     */
    public const string OUTCOME_FAILURE = 'failure' ;

    /**
     * The `outcome` of the audit line of a locked account.
     */
    public const string OUTCOME_SUCCESS = 'success' ;

    /**
     * The seconds without another alert on the same account, by default : one hour.
     */
    public const int SILENCE = 3600 ;

    /**
     * The wrong passwords that make an alert, by default.
     */
    public const int THRESHOLD = 5 ;

    /**
     * The seconds the wrong passwords are counted over, by default : fifteen minutes.
     */
    public const int WINDOW = 900 ;

    /**
     * What the key of an alert already given begins with.
     */
    private const string ALERTED_PREFIX = 'login:alerted:' ;

    /**
     * What the key of the wrong passwords of a minute begins with.
     */
    private const string FAILED_PREFIX = 'login:failed:' ;

    /**
     * The seconds of a minute.
     */
    private const int MINUTE = 60 ;

    /**
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock ;

    /**
     * Called when an account is locked.
     *
     * @param ZitadelEvent $event The event of Zitadel.
     *
     * @return string What was done : one of the {@see LoginAlertOutcome} values.
     */
    public function onAccountLocked( ZitadelEvent $event ) :string
    {
        if( $this->expectedLocks?->take( $event->aggregateId ) === true )
        {
            return LoginAlertOutcome::EXPECTED ;
        }

        $account = $this->account( $event->aggregateId ) ;
        $label   = $this->label( $account ) ;

        $this->logger?->warning( sprintf( 'The account %s was locked in Zitadel.' , $event->aggregateId ) ) ;
        $this->trace( $account , self::EVENT_LOCKED , AuditActionType::UPDATE , self::OUTCOME_SUCCESS ) ;

        $this->send
        (
            $label . ' verrouillé' ,
            [
                ( $account === null ? 'Un ' : 'Le ' ) . $label . ' est verrouillé : plus personne ne peut s\'y connecter.' ,
                '' ,
                ...$this->facts( $account , $event->aggregateId , $this->dateOf( $event ) ) ,
                '' ,
                'La cause la plus courante : trop de mots de passe ou de codes ratés. Un compte peut aussi être verrouillé à la main dans Zitadel.' ,
                '' ,
                'À faire :' ,
                '  - demander à la personne si c\'est elle qui se trompait ;' ,
                '  - une fois la cause connue, déverrouiller le compte dans la console de Zitadel.' ,
            ]
        ) ;

        return LoginAlertOutcome::ALERTED ;
    }

    /**
     * Called when a wrong password is given for an account.
     *
     * @param ZitadelEvent $event The event of Zitadel.
     *
     * @return string What was done : one of the {@see LoginAlertOutcome} values.
     */
    public function onPasswordFailed( ZitadelEvent $event ) :string
    {
        if( $this->threshold <= 0 || $this->window <= 0 )
        {
            return LoginAlertOutcome::DISABLED ;
        }

        $date = $this->dateOf( $event ) ;

        if( $this->count( $event->aggregateId , $date ) < $this->threshold )
        {
            return LoginAlertOutcome::COUNTED ;
        }

        if( $this->silence > 0 && !$this->memcached->add( self::ALERTED_PREFIX . $event->aggregateId , 1 , $this->silence ) )
        {
            return LoginAlertOutcome::SILENCED ;
        }

        $account = $this->account( $event->aggregateId ) ;
        $label   = $this->label( $account ) ;
        $minutes = $this->minutes( $this->window ) ;

        $this->logger?->warning( sprintf( 'At least %d wrong passwords in %d minutes on the account %s.' , $this->threshold , $minutes , $event->aggregateId ) ) ;
        $this->trace( $account , self::EVENT_PASSWORD_FAILED , AuditActionType::LOGIN , self::OUTCOME_FAILURE ) ;

        $this->send
        (
            'mots de passe ratés, ' . $label ,
            [
                sprintf( 'Au moins %d mots de passe ratés en %d minutes sur %s %s.' , $this->threshold , $minutes , $account === null ? 'un' : 'le' , $label ) ,
                '' ,
                ...$this->facts( $account , $event->aggregateId , $date ) ,
                '' ,
                'Zitadel ne dit pas d\'où viennent ces essais.' ,
                '' ,
                'À faire :' ,
                '  - demander à la personne si c\'est elle qui se trompait ;' ,
                '  - si ce n\'est pas elle, regarder ses sessions et lui faire changer son mot de passe.' ,
                ...( $this->silence > 0 ? [ '' , sprintf( 'Les prochains essais ratés sur ce compte n\'enverront pas de courriel pendant %d minutes.' , $this->minutes( $this->silence ) ) ] : [] ) ,
            ]
        ) ;

        return LoginAlertOutcome::ALERTED ;
    }

    /**
     * Reads the account an event is about.
     *
     * @param string $identifier The identifier of the account in Zitadel.
     *
     * @return object|null The account, or `null` when the API does not know it or cannot read it.
     */
    private function account( string $identifier ) :?object
    {
        return $this->read( $this->users , Schema::IDENTIFIER , $identifier , [ Schema::_KEY , Schema::GIVEN_NAME , Schema::FAMILY_NAME , Schema::EMAIL ] ) ;
    }

    /**
     * Counts a wrong password, and tells how many there were over the window. Two that come together are both counted.
     *
     * @param string            $identifier The identifier of the account in Zitadel.
     * @param DateTimeImmutable $date       When the wrong password was given.
     *
     * @return int The wrong passwords of the window, or 0 when Memcached does not answer.
     */
    private function count( string $identifier , DateTimeImmutable $date ) :int
    {
        $minute = intdiv( $date->getTimestamp() , self::MINUTE ) ;
        $prefix = self::FAILED_PREFIX . $identifier . ':' ;
        $key    = $prefix . $minute ;

        $counted = $this->memcached->increment( $key ) !== false
                || $this->memcached->add( $key , 1 , $this->window + self::MINUTE )
                || $this->memcached->increment( $key ) !== false ;

        if( !$counted )
        {
            $this->logger?->error( 'A wrong password cannot be counted : Memcached does not answer.' ) ;
            return 0 ;
        }

        $first = $minute - $this->minutes( $this->window ) + 1 ;
        $keys  = array_map( static fn( int $each ) :string => $prefix . $each , range( $first , $minute ) ) ;
        $found = $this->memcached->getMulti( $keys ) ;

        return array_sum( array_map( intval( ... ) , is_array( $found ) ? $found : [] ) ) ;
    }

    /**
     * When an event happened : a date to come, or none, reads as now.
     *
     * @param ZitadelEvent $event The event.
     *
     * @return DateTimeImmutable The date.
     */
    private function dateOf( ZitadelEvent $event ) :DateTimeImmutable
    {
        $now  = $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;
        $date = $event->date() ;

        return $date === null || $date > $now ? $now : $date ;
    }

    /**
     * The lines of an email that say which account, when, and where its page is.
     *
     * @param object|null       $account    The account, if the API knows it.
     * @param string            $identifier The identifier of the account in Zitadel.
     * @param DateTimeImmutable $date       When the event happened.
     *
     * @return list<string> The lines.
     */
    private function facts( ?object $account , string $identifier , DateTimeImmutable $date ) :array
    {
        $key   = $this->text( $account , Schema::_KEY  ) ;
        $email = $this->text( $account , Schema::EMAIL ) ;
        $name  = $this->name( $account ) ;
        $who   = $name !== '' ? $name : ( $key !== '' ? $key : 'identifiant ' . $this->line( $identifier ) . ' dans Zitadel' ) ;

        return
        [
            '  Compte : ' . $who . ( $email === '' ? '' : ' (' . $email . ')' ) ,
            '  Le     : ' . $date->format( self::DATE_FORMAT ) ,
            ...( $key === '' || $this->accountUrl === '' ? [] : [ '  Fiche  : ' . $this->accountPage( $key ) ] ) ,
        ] ;
    }

    /**
     * Names an account in a sentence.
     *
     * @param object|null $account The account, if the API knows it.
     *
     * @return string `compte « Paul Morel »`, `compte 7` without a name, or `compte inconnu de l'API`.
     */
    private function label( ?object $account ) :string
    {
        $name = $this->name( $account ) ;

        return match( true )
        {
            $account === null => 'compte inconnu de l\'API' ,
            $name !== ''      => 'compte « ' . $name . ' »' ,
            default           => 'compte ' . $this->text( $account , Schema::_KEY ) ,
        } ;
    }

    /**
     * Turns seconds into minutes, at least one.
     *
     * @param int $seconds The seconds.
     *
     * @return int The minutes, rounded up.
     */
    private function minutes( int $seconds ) :int
    {
        return max( 1 , (int) ceil( $seconds / self::MINUTE ) ) ;
    }

    /**
     * Sends the email, once the response is sent.
     *
     * @param string       $subject What happened.
     * @param list<string> $lines   The lines of the body.
     *
     * @return void
     */
    private function send( string $subject , array $lines ) :void
    {
        $task = fn() => $this->mailer->send( $subject , $lines ) ;

        if( $this->afterResponse === null )
        {
            $task() ;
        }
        else
        {
            $this->afterResponse->defer( $task ) ;
        }
    }

    /**
     * Writes the line of the audit logs. It names the account, and nobody as the author.
     *
     * @param object|null $account The account, if the API knows it.
     * @param string      $event   The event : {@see self::EVENT_LOCKED} or {@see self::EVENT_PASSWORD_FAILED}.
     * @param string      $type    The type of the action : one of the {@see AuditActionType} values.
     * @param string      $outcome How it ended.
     *
     * @return void
     */
    private function trace( ?object $account , string $event , string $type , string $outcome ) :void
    {
        if( $this->auditLogs === null )
        {
            return ;
        }

        $key = $this->text( $account , Schema::_KEY ) ;

        try
        {
            $this->auditLogs->insert
            ([
                Arango::DOC => $this->withPurgeAt
                ([
                    Schema::ADDITIONAL_TYPE => $type ,
                    Schema::AGENT           => null ,
                    Schema::IDENTIFIER      => null ,
                    Oihana::EVENT           => $event ,
                    Oihana::IP              => null ,
                    Oihana::OUTCOME         => $outcome ,
                    Oihana::RESOURCE        => AuditResource::USERS ,
                    Oihana::RESOURCE_ID     => $key === '' ? null : $key ,
                ]) ,
            ]) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->error( 'The audit line of a security alert cannot be written : ' . $exception->getMessage() ) ;
        }
    }
}
