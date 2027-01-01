<?php

namespace oihana\api\auth ;

use DateTimeImmutable ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\auth\traits\CallerNameTrait ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;

use oihana\arango\models\Documents ;

use Psr\Log\LoggerInterface ;

/**
 * Tells the team, by email, that someone closed the sessions of everyone.
 *
 * The gesture is rare, and a stolen account could use it to hinder everybody : the email says who did it, when, and what to do
 * when it was not expected. The sessions are closed in any case : the email leaves after the response, and **nothing here
 * throws**. The closing is logged too, whether the alerts are enabled or not.
 *
 * ```php
 * $alerter = new SessionsClosedAlerter
 * (
 *     users      : $container->get( 'model:users' ) ,
 *     mailer     : $container->get( SecurityAlertMailer::class ) ,
 *     caller     : $container->get( CurrentCaller::class ) ,
 *     accountUrl : 'https://app.example.com/admin/users/{userId}' ,
 * ) ;
 *
 * $alerter->onAllClosed( $closer->close( keptSession : '9001' ) ) ;
 * ```
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class SessionsClosedAlerter
{
    use CallerNameTrait ;

    /**
     * Creates the alerter.
     *
     * @param Documents            $users         The model of the accounts, for the names.
     * @param SecurityAlertMailer  $mailer        What sends the email.
     * @param CurrentCaller|null   $caller        Who is connected.
     * @param ServiceCall|null     $serviceCall   The service account that calls, if any.
     * @param string               $accountUrl    The address of the page of an account, with `{userId}` ; empty : no link.
     * @param AfterResponse|null   $afterResponse What keeps a task for after the response ; `null` to run it at once.
     * @param LoggerInterface|null $logger        Where the closing and the failures are told.
     * @param bool                 $console       Whether the code runs in a command of the server.
     * @param callable():DateTimeImmutable|null $clock Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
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
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock ;

    /**
     * Called when the sessions of everyone were just closed : logs it, and alerts once the response is sent.
     *
     * @param ClosedSessions $closed What was closed.
     *
     * @return void
     */
    public function onAllClosed( ClosedSessions $closed ) :void
    {
        $date = $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;
        $task = fn() => $this->alert( $closed , $date ) ;

        $this->logger?->warning( sprintf
        (
            'The sessions of everyone were closed by %s : %d sessions.' ,
            $this->line( $this->caller?->identifier ) ?: 'an unknown caller' ,
            $closed->sessions
        ) ) ;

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
     * Sends the email.
     *
     * @param ClosedSessions    $closed What was closed.
     * @param DateTimeImmutable $date   When the sessions were closed.
     *
     * @return void
     */
    private function alert( ClosedSessions $closed , DateTimeImmutable $date ) :void
    {
        $account = $closed->keptAccount ;

        $this->mailer->send
        (
            'toutes les sessions ont été fermées' ,
            [
                'Toutes les sessions ont été fermées : chaque personne doit se reconnecter.' ,
                'Rien n\'est supprimé, et aucun mot de passe n\'a changé.' ,
                '' ,
                '  Fermées : ' . $closed->sessions ,
                '  Par     : ' . $this->callerName() ,
                '  Le      : ' . $date->format( self::DATE_FORMAT ) ,
                ...( $account === null || $this->accountUrl === '' ? [] : [ '  Fiche   : ' . $this->accountPage( $account ) ] ) ,
                '' ,
                'Si ce n\'était pas prévu :' ,
                ...( $account === null
                    ? [ '  - chercher qui a utilisé cet accès, et le désactiver s\'il est volé.' ]
                    : [
                        '  - demander à cette personne, qui garde la session qu\'elle utilisait ;' ,
                        '  - si ce n\'est pas elle, son compte est peut-être volé : changer son mot de passe, puis fermer ses sessions.' ,
                    ] ) ,
            ]
        ) ;
    }
}
