<?php

namespace oihana\api\auth ;

use DateTimeImmutable ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\auth\traits\CallerNameTrait ;
use oihana\api\auth\traits\DeferredAlertTrait ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;

use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\auth\Permission ;
use xyz\oihana\schema\auth\Service ;

/**
 * Tells the team, by email, that a service account was created, that its key was renewed, or that it can do more than before.
 *
 * The key of a service opens the API without a password and without anybody at the keyboard. Who creates one from a computer left
 * open can come back later, from elsewhere. Three cases :
 *
 * - **created** — {@see self::onCreated()}, once the service works : a creation that the identity provider refused tells nothing ;
 * - **key renewed** — {@see self::onKeyRenewed()}, which says whether the earlier key still works ;
 * - **widened** — {@see self::onPolicyGiven()} and {@see self::onPermissionGiven()} for a right, {@see self::onChanged()} for an
 *   address added, a later end or a service active again. What narrows a service, or only renames it, tells nothing.
 *
 * With an {@see AlertSilence}, several widenings of the same service by the same person send one email. A creation and a renewal
 * always send theirs.
 *
 * The gesture is done in any case : the email leaves after the response, and **nothing here throws**. Each gesture is logged,
 * whether an email leaves or not. The key itself is never read, nor written in an email.
 *
 * ```php
 * $alerter = new ServiceAlerter
 * (
 *     services    : $container->get( 'model:services'    ) ,
 *     users       : $container->get( 'model:users'       ) ,
 *     policies    : $container->get( 'model:policies'    ) ,
 *     permissions : $container->get( 'model:permissions' ) ,
 *     mailer      : $container->get( SecurityAlertMailer::class ) ,
 *     caller      : $container->get( CurrentCaller::class ) ,
 *     silence     : $container->get( AlertSilence::class ) ,
 *     serviceUrl  : 'https://app.example.com/admin/services/{serviceId}' ,
 * ) ;
 *
 * $alerter->onCreated( '41' ) ;
 *
 * $before = $alerter->snapshot( '41' ) ; // before the service is written
 * $alerter->onChanged( '41' , $before ) ; // after
 * ```
 *
 * ⚠️ Only what goes through the controllers is told : a service changed by a command of the server alerts nobody.
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class ServiceAlerter
{
    use CallerNameTrait    ,
        DeferredAlertTrait ;

    /**
     * Creates the alerter.
     *
     * @param Documents            $services      The model of the services.
     * @param Documents            $users         The model of the accounts, for the names.
     * @param Documents            $policies      The model of the policies, for the names.
     * @param Documents            $permissions   The model of the permissions, for the subjects.
     * @param SecurityAlertMailer  $mailer        What sends the email.
     * @param CurrentCaller|null   $caller        Who is connected.
     * @param ServiceCall|null     $serviceCall   The service account that calls, if any.
     * @param AlertSilence|null    $silence       What keeps the widenings from sending an email each ; `null` : one each.
     * @param string               $serviceUrl    The address of the page of a service, with `{serviceId}` ; empty : no link.
     * @param AfterResponse|null   $afterResponse What keeps a task for after the response ; `null` to run it at once.
     * @param LoggerInterface|null $logger        Where the gestures and the failures are told.
     * @param bool                 $console       Whether the code runs in a command of the server.
     * @param callable():DateTimeImmutable|null $clock Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        protected readonly Documents           $services ,
        protected readonly Documents           $users ,
        protected readonly Documents           $policies ,
        protected readonly Documents           $permissions ,
        protected readonly SecurityAlertMailer $mailer ,
        protected readonly ?CurrentCaller      $caller        = null ,
        protected readonly ?ServiceCall        $serviceCall   = null ,
        protected readonly ?AlertSilence       $silence       = null ,
        protected readonly string              $serviceUrl    = '' ,
        protected readonly ?AfterResponse      $afterResponse = null ,
        protected readonly ?LoggerInterface    $logger        = null ,
        protected readonly bool                $console       = PHP_SAPI === 'cli' ,
        ?callable                              $clock         = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * What stands for the key of the service in the address of its page.
     */
    public const string SERVICE_ID_PLACEHOLDER = '{serviceId}' ;

    /**
     * What the silence calls a service.
     */
    private const string ABOUT = 'service:' ;

    /**
     * The fields an email, or a comparison, asks of a service. None of them is a secret.
     */
    private const array FIELDS =
    [
        Schema::NAME         ,
        Schema::OWNER        ,
        Schema::ACTIVE       ,
        Service::ALLOWED_IPS ,
        Service::EXPIRES_AT  ,
    ] ;

    /**
     * The width of the labels : that of the longest, `Propriétaire`.
     */
    private const int LABEL_WIDTH = 12 ;

    /**
     * Called when a service was just changed : alerts when it can do more than before.
     *
     * The service is read again at once, not after the response : a change taken back right away must not hide itself.
     *
     * @param string      $serviceKey The key of the service.
     * @param object|null $before     What {@see self::snapshot()} gave before the change ; `null` : nothing can be compared.
     *
     * @return void
     */
    public function onChanged( string $serviceKey , ?object $before ) :void
    {
        $after = $before === null ? null : $this->snapshot( $serviceKey ) ;

        if( $before === null || $after === null )
        {
            return ;
        }

        $changes = $this->widenings( $before , $after ) ;

        if( $changes !== [] )
        {
            $this->widened( $serviceKey , static fn() :array => $changes ) ;
        }
    }

    /**
     * Called when a service was just created, and works.
     *
     * @param string $serviceKey The key of the service.
     *
     * @return void
     */
    public function onCreated( string $serviceKey ) :void
    {
        $date = $this->now() ;

        $this->log( 'The service %s was created by %s.' , $serviceKey ) ;

        $this->later( function() use ( $serviceKey , $date ) :void
        {
            $service = $this->snapshot( $serviceKey ) ;
            $name    = $this->serviceName( $service , $serviceKey ) ;
            $expires = $this->text( $service , Service::EXPIRES_AT ) ;
            $allowed = $service === null ? [] : $this->addresses( $service ) ;

            $this->mailer->send
            (
                'accès de machine créé, ' . $name ,
                [
                    'L\'accès de machine ' . $name . ' a été créé. Son fichier de clé permet à un programme de se connecter sans mot de passe.' ,
                    '' ,
                    ...$this->facts( $serviceKey , $service , $date ,
                    [
                        $this->fact( 'Expire'   , $expires === '' ? 'jamais' : $this->dateText( $expires ) ) ,
                        $this->fact( 'Adresses' , $allowed === null ? 'toutes' : implode( ', ' , $allowed ) ) ,
                    ]) ,
                    '' ,
                    'Si ce n\'était pas prévu :' ,
                    '  - demander à la personne qui l\'a créé ;' ,
                    '  - si ce n\'est pas elle, désactiver l\'accès depuis sa fiche, puis fermer les sessions de cette personne.' ,
                ]
            ) ;
        }) ;
    }

    /**
     * Called when the key of a service was just renewed.
     *
     * @param string $serviceKey      The key of the service.
     * @param bool   $previousRevoked Whether every earlier key was deleted.
     *
     * @return void
     */
    public function onKeyRenewed( string $serviceKey , bool $previousRevoked ) :void
    {
        $date = $this->now() ;

        $this->log( 'The key of the service %s was renewed by %s.' , $serviceKey ) ;

        $this->later( function() use ( $serviceKey , $previousRevoked , $date ) :void
        {
            $service = $this->snapshot( $serviceKey ) ;
            $name    = $this->serviceName( $service , $serviceKey ) ;

            $this->mailer->send
            (
                'clé renouvelée, accès de machine ' . $name ,
                [
                    'La clé de l\'accès de machine ' . $name . ' a été renouvelée. Un nouveau fichier de clé a été remis à la personne qui l\'a demandé.' ,
                    '' ,
                    ...$this->facts( $serviceKey , $service , $date ,
                    [
                        $this->fact( 'Ancienne clé' , $previousRevoked ? 'supprimée' : 'peut-être encore valable, renouveler de nouveau' ) ,
                    ]) ,
                    '' ,
                    'Si ce n\'était pas prévu :' ,
                    '  - demander à la personne qui l\'a renouvelée ;' ,
                    '  - si ce n\'est pas elle, désactiver l\'accès depuis sa fiche.' ,
                ]
            ) ;
        }) ;
    }

    /**
     * Called when a service just received a permission.
     *
     * @param string $serviceKey    The key of the service.
     * @param string $permissionKey The key of the permission.
     *
     * @return void
     */
    public function onPermissionGiven( string $serviceKey , string $permissionKey ) :void
    {
        $this->widened( $serviceKey , function() use ( $permissionKey ) :array
        {
            $subject = $this->text( $this->read( $this->permissions , Schema::_KEY , $permissionKey , [ Permission::SUBJECT ] ) , Permission::SUBJECT ) ;

            return [ sprintf( 'le droit « %s » a été ajouté' , $subject === '' ? $permissionKey : $subject ) ] ;
        }) ;
    }

    /**
     * Called when a service just received a policy.
     *
     * @param string $serviceKey The key of the service.
     * @param string $policyKey  The key of the policy.
     *
     * @return void
     */
    public function onPolicyGiven( string $serviceKey , string $policyKey ) :void
    {
        $this->widened( $serviceKey , function() use ( $policyKey ) :array
        {
            $name = $this->text( $this->read( $this->policies , Schema::_KEY , $policyKey , [ Schema::NAME ] ) , Schema::NAME ) ;

            return [ sprintf( 'la politique « %s » a été ajoutée' , $name === '' ? $policyKey : $name ) ] ;
        }) ;
    }

    /**
     * What a service allows now, to compare it once it is changed ({@see self::onChanged()}).
     *
     * @param string $serviceKey The key of the service.
     *
     * @return object|null The service ; `null` when there is none, or when it cannot be read.
     */
    public function snapshot( string $serviceKey ) :?object
    {
        return $this->read( $this->services , Schema::_KEY , $serviceKey , self::FIELDS ) ;
    }

    /**
     * The addresses a service may call from.
     *
     * @param object $service The service.
     *
     * @return list<string>|null The addresses ; `null` when every address is accepted. What is not a list accepts none, as in
     *                           the authentication.
     */
    private function addresses( object $service ) :?array
    {
        $addresses = $service->{ Service::ALLOWED_IPS } ?? null ;

        return empty( $addresses )
             ? null
             : array_values( array_filter( array_map( $this->line( ... ) , is_array( $addresses ) ? $addresses : [] ) , static fn( string $address ) :bool => $address !== '' ) ) ;
    }

    /**
     * The lines that say which service, whose, by whom and when.
     *
     * @param string            $serviceKey The key of the service.
     * @param object|null       $service    The service, if it was read.
     * @param DateTimeImmutable $date       When the gesture was done.
     * @param list<string>      $more       The lines proper to the gesture, before the address of the page.
     *
     * @return list<string>
     */
    private function facts( string $serviceKey , ?object $service , DateTimeImmutable $date , array $more = [] ) :array
    {
        $owner = $this->text( $service , Schema::OWNER ) ;
        $name  = $owner === '' ? '' : $this->name( $this->read( $this->users , Schema::_KEY , $owner , [ Schema::GIVEN_NAME , Schema::FAMILY_NAME ] ) ) ;

        return
        [
            $this->fact( 'Accès'        , $this->text( $service , Schema::NAME ) ?: $serviceKey ) ,
            $this->fact( 'Propriétaire' , $name ?: ( $owner ?: 'inconnu' ) ) ,
            $this->fact( 'Par'          , $this->callerName() ) ,
            $this->fact( 'Le'           , $date->format( self::DATE_FORMAT ) ) ,
            ...$more ,
            ...( $this->serviceUrl === '' ? [] : [ $this->fact( 'Fiche' , str_replace( self::SERVICE_ID_PLACEHOLDER , rawurlencode( $serviceKey ) , $this->serviceUrl ) ) ] ) ,
        ] ;
    }

    /**
     * Says that a service ends later than before.
     *
     * @param object $before The service before the change.
     * @param object $after  The service after it.
     *
     * @return string|null The sentence ; `null` when it ends as before, or sooner.
     */
    private function laterEnd( object $before , object $after ) :?string
    {
        $from = $this->text( $before , Service::EXPIRES_AT ) ;
        $to   = $this->text( $after  , Service::EXPIRES_AT ) ;

        if( $from === '' )
        {
            return null ;
        }

        if( $to === '' )
        {
            return 'la date de fin a été retirée' ;
        }

        return (int) strtotime( $to ) > (int) strtotime( $from )
             ? sprintf( 'la date de fin passe du %s au %s' , $this->dateText( $from ) , $this->dateText( $to ) )
             : null ;
    }

    /**
     * Logs a gesture, whether an email leaves or not.
     *
     * @param string $message    The sentence, for the key of the service then for who did it.
     * @param string $serviceKey The key of the service.
     *
     * @return void
     */
    private function log( string $message , string $serviceKey ) :void
    {
        $this->logger?->warning( sprintf( $message , $this->line( $serviceKey ) , $this->line( $this->caller?->identifier ) ?: 'an unknown caller' ) ) ;
    }

    /**
     * Sends the email of a widening.
     *
     * @param string            $serviceKey The key of the service.
     * @param list<string>      $changes    What it can do now.
     * @param DateTimeImmutable $date       When it was changed.
     *
     * @return bool Whether the email left.
     */
    private function sendWidened( string $serviceKey , array $changes , DateTimeImmutable $date ) :bool
    {
        $service = $this->snapshot( $serviceKey ) ;
        $name    = $this->serviceName( $service , $serviceKey ) ;
        $minutes = $this->silence?->minutes() ?? 0 ;

        return $this->mailer->send
        (
            'accès de machine ' . $name . ' élargi' ,
            [
                'L\'accès de machine ' . $name . ' peut faire plus qu\'avant.' ,
                '' ,
                ...array_map( fn( string $change ) :string => $this->fact( 'Changement' , $change ) , $changes ) ,
                ...$this->facts( $serviceKey , $service , $date ) ,
                ...( $minutes === 0 ? [] :
                [
                    '' ,
                    sprintf( 'Les autres changements de cette personne sur cet accès n\'enverront pas de courriel pendant %d minutes : regarder la fiche.' , $minutes ) ,
                ]) ,
                '' ,
                'Si ce n\'était pas prévu :' ,
                '  - demander à la personne qui l\'a changé ;' ,
                '  - si ce n\'est pas elle, désactiver l\'accès depuis sa fiche.' ,
            ]
        ) ;
    }

    /**
     * Names a service in a sentence.
     *
     * @param object|null $service    The service, if it was read.
     * @param string      $serviceKey Its key, when it has no name.
     *
     * @return string The name between quotation marks.
     */
    private function serviceName( ?object $service , string $serviceKey ) :string
    {
        return '« ' . ( $this->text( $service , Schema::NAME ) ?: $serviceKey ) . ' »' ;
    }

    /**
     * Logs a widening, then sends its email unless the same person widened the same service a moment ago.
     *
     * @param string                   $serviceKey The key of the service.
     * @param callable():list<string>  $changes    Says what the service can do now ; called only when an email leaves.
     *
     * @return void
     */
    private function widened( string $serviceKey , callable $changes ) :void
    {
        $date = $this->now() ;

        $this->log( 'The service %s was given more by %s.' , $serviceKey ) ;

        $this->later( function() use ( $serviceKey , $changes , $date ) :void
        {
            $send = fn() :bool => $this->sendWidened( $serviceKey , $changes() , $date ) ;

            if( $this->silence === null )
            {
                $send() ;
            }
            else
            {
                $this->silence->unlessSilent( $this->caller?->identifier ?? '' , self::ABOUT . $serviceKey , $send ) ;
            }
        }) ;
    }

    /**
     * What a service can do now, and could not before.
     *
     * @param object $before The service before the change.
     * @param object $after  The service after it.
     *
     * @return list<string> A sentence for each ; empty when it can do no more than before.
     */
    private function widenings( object $before , object $after ) :array
    {
        return array_values( array_filter
        ([
            $this->widerAddresses( $before , $after ) ,
            $this->laterEnd      ( $before , $after ) ,
            empty( $before->{ Schema::ACTIVE } ) && !empty( $after->{ Schema::ACTIVE } ) ? 'l\'accès a été réactivé' : null ,
        ])) ;
    }

    /**
     * Says that a service may call from more addresses than before.
     *
     * @param object $before The service before the change.
     * @param object $after  The service after it.
     *
     * @return string|null The sentence ; `null` when no address is added.
     */
    private function widerAddresses( object $before , object $after ) :?string
    {
        $from = $this->addresses( $before ) ;
        $to   = $this->addresses( $after  ) ;

        if( $from === null )
        {
            return null ;
        }

        if( $to === null )
        {
            return 'toutes les adresses sont maintenant acceptées' ;
        }

        $added = array_values( array_diff( $to , $from ) ) ;

        return match( count( $added ) )
        {
            0       => null ,
            1       => sprintf( 'l\'adresse %s a été ajoutée'       , $added[ 0 ] ) ,
            default => sprintf( 'les adresses %s ont été ajoutées' , implode( ', ' , $added ) ) ,
        } ;
    }
}
