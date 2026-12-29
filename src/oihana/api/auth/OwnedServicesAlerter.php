<?php

namespace oihana\api\auth ;

use DateTimeImmutable ;
use DateTimeZone ;
use Throwable ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\auth\traits\CallerNameTrait ;
use oihana\api\controllers\auth\ServicesController ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;

use oihana\core\date\Timezone ;

use oihana\enums\Boolean ;

use oihana\signals\notices\Payload ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\auth\Service ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\strings\key ;

/**
 * Tells the team, by email, that the service accounts of a person stopped with the account of that person.
 *
 * `CheckJwtAuthentication` refuses a service whose owner is disabled or gone : the program of a partner stops at once, and
 * nobody learnt it. The email names the services, says who stopped the account, and what can still be done :
 *
 * - **the account is disabled** — {@see self::onAccountDisabled()} : the services work again once the account is enabled. They
 *   are not changed.
 * - **the account is removed** — {@see self::register()} listens to the model of the accounts : the services are stopped for good,
 *   since a service never changes owner. They are written inactive at once, so that a list no longer shows them as active, the
 *   protected ones too : they are refused like the others.
 *
 * No email leaves when no service was working. The account is disabled or removed in any case : the email leaves after the
 * response, and **nothing here throws**. A failure is logged.
 *
 * ```php
 * $alerter = new OwnedServicesAlerter
 * (
 *     services   : $container->get( 'model:services' ) ,
 *     users      : $container->get( 'model:users' ) ,
 *     mailer     : $container->get( SecurityAlertMailer::class ) ,
 *     caller     : $container->get( CurrentCaller::class ) ,
 *     accountUrl : 'https://app.example.com/admin/users/{userId}' ,
 * ) ;
 *
 * $alerter->register() ;                 // the accounts removed
 * $alerter->onAccountDisabled( '42' ) ;  // an account just disabled
 * ```
 *
 * ⚠️ An account removed without its model — a query written by hand — alerts nobody.
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class OwnedServicesAlerter
{
    use CallerNameTrait ;

    /**
     * Creates the alerter ; {@see register()} makes it listen to the accounts removed.
     *
     * @param Documents            $services      The model of the services.
     * @param Documents            $users         The model of the accounts.
     * @param SecurityAlertMailer  $mailer        What sends the email.
     * @param CurrentCaller|null   $caller        Who is connected.
     * @param ServiceCall|null     $serviceCall   The service account that calls, if any.
     * @param string               $accountUrl    The address of the page of an account, with `{userId}` ; empty : no link.
     * @param AfterResponse|null   $afterResponse What keeps a task for after the response ; `null` to run it at once.
     * @param LoggerInterface|null $logger        Where the failures are told.
     * @param bool                 $console       Whether the code runs in a command of the server.
     * @param callable():DateTimeImmutable|null $clock Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        protected readonly Documents           $services ,
        protected readonly Documents           $users ,
        protected readonly SecurityAlertMailer $mailer ,
        protected readonly ?CurrentCaller      $caller        = null ,
        protected readonly ?ServiceCall        $serviceCall   = null ,
        protected readonly string              $accountUrl    = '' ,
        protected readonly ?AfterResponse      $afterResponse = null ,
        protected readonly ?LoggerInterface    $logger        = null ,
        protected readonly bool                $console       = PHP_SAPI === 'cli' ,
        ?callable                              $clock         = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * The bind variable of the key of the owner.
     */
    private const string BIND_OWNER = 'ownedServicesOwner' ;

    /**
     * The alerter is called before the other listeners : one of them that fails must not leave the services active.
     */
    private const int PRIORITY = 100 ;

    /**
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock ;

    /**
     * Whether {@see register()} was called.
     */
    private bool $registered = false ;

    /**
     * Called when accounts are removed : writes their services inactive, then alerts.
     *
     * @param Payload $payload The notice of the model ; its `data` is the account removed, or the list of the accounts removed.
     *
     * @return void
     */
    public function onAccountDeleted( Payload $payload ) :void
    {
        $data = $payload->data ;

        foreach( is_array( $data ) ? $data : [ $data ] as $account )
        {
            $userKey = is_object( $account ) ? $this->text( $account , Schema::_KEY ) : '' ;

            if( $userKey === '' )
            {
                continue ;
            }

            $date     = $this->now() ;
            $services = $this->activeServices( $userKey ) ;

            foreach( $services as $service )
            {
                $this->disable( $service , $date ) ;
            }

            $this->later( fn() => $this->alert( $userKey , $account , $services , $date , deleted : true ) ) ;
        }
    }

    /**
     * Called when an account was just disabled : alerts, and changes nothing.
     *
     * @param string $userKey The key of the account.
     *
     * @return void
     */
    public function onAccountDisabled( string $userKey ) :void
    {
        $date = $this->now() ;

        $this->later( function() use ( $userKey , $date ) :void
        {
            $services = $this->activeServices( $userKey ) ;

            if( $services !== [] )
            {
                $account = $this->read( $this->users , Schema::_KEY , $userKey , [ Schema::GIVEN_NAME , Schema::FAMILY_NAME ] ) ;

                $this->alert( $userKey , $account , $services , $date , deleted : false ) ;
            }
        }) ;
    }

    /**
     * Listens to the accounts removed. A second call changes nothing.
     *
     * @return static Returns the current instance for method chaining.
     */
    public function register() :static
    {
        if( !$this->registered )
        {
            $this->registered = true ;
            $this->users->afterDelete?->connect( fn( Payload $payload ) => $this->onAccountDeleted( $payload ) , self::PRIORITY ) ;
        }

        return $this ;
    }

    /**
     * Reads the active services of an account ; a failure is logged, and reads as none.
     *
     * @param string $userKey The key of the owner.
     *
     * @return list<object> The services, with their key, name, expiration date and protection.
     */
    private function activeServices( string $userKey ) :array
    {
        $binds = [] ;

        try
        {
            return array_values( $this->services->list
            ([
                Arango::CONDITIONS =>
                [
                    equal( key( Schema::ACTIVE , AQL::DOC ) , Boolean::TRUE                                    ) ,
                    equal( key( Schema::OWNER  , AQL::DOC ) , aqlBind( $userKey , $binds , self::BIND_OWNER ) ) ,
                ] ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS =>
                [
                    Schema::_KEY        => Filter::DEFAULT ,
                    Schema::NAME        => Filter::DEFAULT ,
                    Service::EXPIRES_AT => Filter::DEFAULT ,
                    Service::PROTECTED  => Filter::DEFAULT ,
                ] ,
            ]) ) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->error
            (
                sprintf( 'The services of the account %s cannot be read, and nobody is alerted : %s' , $userKey , $exception->getMessage() )
            ) ;

            return [] ;
        }
    }

    /**
     * Sends the email, when one of the services was working : those already expired are left out.
     *
     * @param string            $userKey  The key of the account.
     * @param object|null       $account  The account, if it was read.
     * @param list<object>      $services The services that were active.
     * @param DateTimeImmutable $date     When the account was disabled or removed.
     * @param bool              $deleted  Whether the account is removed, or only disabled.
     *
     * @return void
     */
    private function alert( string $userKey , ?object $account , array $services , DateTimeImmutable $date , bool $deleted ) :void
    {
        $services = array_filter( $services , fn( object $service ) :bool => !$this->isExpired( $service , $date ) ) ;
        $count    = count( $services ) ;

        if( $count === 0 )
        {
            return ;
        }

        $plural = $count > 1 ;
        $name   = $this->name( $account ) ;
        $whose  = $name === '' ? 'le compte ' . $userKey : 'le compte de ' . $name ;

        $this->mailer->send
        (
            sprintf( $plural ? '%d accès de machine arrêtés avec %s' : '%d accès de machine arrêté avec %s' , $count , $whose ) ,
            [
                sprintf( '%s a été %s.' , ucfirst( $whose ) , $deleted ? 'supprimé' : 'désactivé' ) ,
                $plural ? 'Ces accès de machine ne fonctionnent plus :' : 'Cet accès de machine ne fonctionne plus :' ,
                ...array_values( array_map( $this->describe( ... ) , $services ) ) ,
                '' ,
                '  Par    : ' . $this->callerName() ,
                '  Le     : ' . $date->format( self::DATE_FORMAT ) ,
                ...( $deleted || $this->accountUrl === '' ? [] : [ '  Fiche  : ' . $this->accountPage( $userKey ) ] ) ,
                '' ,
                ...$this->whatNext( $plural , $deleted ) ,
            ]
        ) ;
    }

    /**
     * The line of a service in the email.
     *
     * @param object $service The service.
     *
     * @return string Its name, or its key without one, and whether it is protected.
     */
    private function describe( object $service ) :string
    {
        $name      = $this->text( $service , Schema::NAME ) ;
        $protected = ( $service->{ Service::PROTECTED } ?? false ) === true ;

        return '  - ' . ( $name === '' ? 'accès ' . $this->text( $service , Schema::_KEY ) : $name ) . ( $protected ? ' (protégé)' : '' ) ;
    }

    /**
     * Writes a service inactive, because its owner is gone ; a failure is logged, and the next one is written.
     *
     * @param object            $service The service.
     * @param DateTimeImmutable $date    When its owner was removed.
     *
     * @return void
     */
    private function disable( object $service , DateTimeImmutable $date ) :void
    {
        $serviceKey = $this->text( $service , Schema::_KEY ) ;
        $disabledAt = $date->setTimezone( new DateTimeZone( Timezone::UTC ) )->format( Iso8601Format::DATE_TIME_ZULU ) ;

        try
        {
            $this->services->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $serviceKey ,
                Arango::DOC   =>
                [
                    Schema::ACTIVE           => false ,
                    Service::DISABLED_AT     => $disabledAt ,
                    Service::DISABLED_BY     => $this->caller?->identifier ,
                    Service::DISABLED_REASON => ServicesController::DISABLED_REASON_OWNER_DELETED ,
                ] ,
            ]) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->error
            (
                sprintf( 'The service %s, whose owner was removed, cannot be written inactive : %s' , $serviceKey , $exception->getMessage() )
            ) ;
        }
    }

    /**
     * Tells whether a service had already stopped by itself. A date that cannot be read is expired, as in the authentication.
     *
     * @param object            $service The service.
     * @param DateTimeImmutable $date    When its owner was disabled or removed.
     *
     * @return bool
     */
    private function isExpired( object $service , DateTimeImmutable $date ) :bool
    {
        $expiresAt = $this->text( $service , Service::EXPIRES_AT ) ;

        return $expiresAt !== '' && (int) strtotime( $expiresAt ) < $date->getTimestamp() ;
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
        }
        else
        {
            $this->afterResponse->defer( $task ) ;
        }
    }

    /**
     * The current date.
     *
     * @return DateTimeImmutable
     */
    private function now() :DateTimeImmutable
    {
        return $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;
    }

    /**
     * What becomes of the services, and what can still be done.
     *
     * @param bool $plural  Whether several services stopped.
     * @param bool $deleted Whether the account is removed, or only disabled.
     *
     * @return list<string> The last lines of the email.
     */
    private function whatNext( bool $plural , bool $deleted ) :array
    {
        if( !$deleted )
        {
            return [ ( $plural ? 'Ils fonctionneront' : 'Il fonctionnera' ) . ' de nouveau si le compte est réactivé.' ] ;
        }

        return
        [
            ( $plural ? 'Ils sont arrêtés' : 'Il est arrêté' ) . ' pour de bon : un accès de machine ne change pas de propriétaire.' ,
            'Si un programme s\'en sert encore, créer un nouvel accès au nom d\'une autre personne.' ,
        ] ;
    }
}
