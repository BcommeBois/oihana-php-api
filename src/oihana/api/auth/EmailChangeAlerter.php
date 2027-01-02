<?php

namespace oihana\api\auth ;

use DateTimeImmutable ;
use Throwable ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\auth\traits\CallerNameTrait ;
use oihana\api\auth\traits\DeferredAlertTrait ;
use oihana\api\enums\RoleName ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

/**
 * Tells the team, by email, that the address of an administrator is about to change, or has changed.
 *
 * The link « forgotten password » goes to that address : who changes it takes the account. Two cases :
 *
 * - **requested** — {@see self::onRequested()} : the new address waits for its confirmation, and the request can be cancelled ;
 * - **changed** — {@see self::onChanged()} : the account was never activated, and the new address serves at once.
 *
 * Only an account that holds a watched role is told : the others already receive an email at their former address. An account
 * whose roles cannot be read is told too : one email too many is better than one that nobody received.
 *
 * The change goes on in any case : the email leaves after the response, and **nothing here throws**. The gesture is logged for a
 * watched account, without its addresses.
 *
 * ```php
 * $alerter = new EmailChangeAlerter
 * (
 *     userHasRoles : $container->get( 'edges:userHasRoles' ) ,
 *     users        : $container->get( 'model:users' ) ,
 *     mailer       : $container->get( SecurityAlertMailer::class ) ,
 *     caller       : $container->get( CurrentCaller::class ) ,
 *     watched      : [ 'superadmin' , 'admin' ] ,
 *     accountUrl   : 'https://app.example.com/admin/users/{userId}' ,
 * ) ;
 *
 * $alerter->onRequested( $account , 'paul.morel@example.net' , '2027-01-15T11:50:00Z' ) ;
 * ```
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class EmailChangeAlerter
{
    use CallerNameTrait    ,
        DeferredAlertTrait ;

    /**
     * Creates the alerter.
     *
     * @param Edges                $userHasRoles  The edges between the accounts and the roles.
     * @param Documents            $users         The model of the accounts, for the names.
     * @param SecurityAlertMailer  $mailer        What sends the email.
     * @param CurrentCaller|null   $caller        Who is connected.
     * @param ServiceCall|null     $serviceCall   The service account that calls, if any.
     * @param array<mixed>         $watched       The names of the roles whose accounts are told ; empty : none is.
     * @param string               $accountUrl    The address of the page of an account, with `{userId}` ; empty : no link.
     * @param AfterResponse|null   $afterResponse What keeps a task for after the response ; `null` to run it at once.
     * @param LoggerInterface|null $logger        Where the gestures and the failures are told.
     * @param bool                 $console       Whether the code runs in a command of the server.
     * @param callable():DateTimeImmutable|null $clock Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        protected readonly Edges               $userHasRoles ,
        protected readonly Documents           $users ,
        protected readonly SecurityAlertMailer $mailer ,
        protected readonly ?CurrentCaller      $caller        = null ,
        protected readonly ?ServiceCall        $serviceCall   = null ,
        protected readonly array               $watched       = [ RoleName::SUPERADMIN ] ,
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
     * The width of the labels : that of the longest, `Nouvelle adresse`.
     */
    private const int LABEL_WIDTH = 16 ;

    /**
     * Called when the address of an account that was never activated just changed : it serves at once.
     *
     * @param object $account  The account, as it was before the change.
     * @param string $newEmail The new address.
     *
     * @return void
     */
    public function onChanged( object $account , string $newEmail ) :void
    {
        $this->alert
        (
            $account ,
            $newEmail ,
            'The address of the account %s was changed by %s.' ,
            'adresse changée, %s' ,
            [
                'L\'adresse du compte de %s a été changée. Elle sert tout de suite, car ce compte n\'a jamais été activé.' ,
                'Une invitation déjà envoyée ne fonctionne plus.' ,
            ] ,
            '  - si ce n\'est pas cette personne, remettre la bonne adresse depuis sa fiche, puis l\'inviter de nouveau.'
        ) ;
    }

    /**
     * Called when a new address was just asked for : it waits for its confirmation.
     *
     * @param object $account   The account.
     * @param string $newEmail  The new address.
     * @param string $expiresAt Until when it can be confirmed.
     *
     * @return void
     */
    public function onRequested( object $account , string $newEmail , string $expiresAt ) :void
    {
        $this->alert
        (
            $account ,
            $newEmail ,
            'A new address was asked for the account %s by %s.' ,
            'changement d\'adresse demandé, %s' ,
            [ 'Une nouvelle adresse a été demandée pour le compte de %s. Elle ne sert pas encore : il faut la confirmer avant le ' . $this->dateText( $expiresAt ) . '.' ] ,
            '  - si ce n\'est pas cette personne, annuler la demande depuis sa fiche.'
        ) ;
    }

    /**
     * Sends the email, once the response is sent, when the account holds a watched role.
     *
     * @param object       $account  The account.
     * @param string       $newEmail The new address.
     * @param string       $log      The line of the log, for the key of the account then for who did it.
     * @param string       $subject  The subject, for the name of the account.
     * @param list<string> $intro    The first lines ; the first one is for the name of the account.
     * @param string       $undo     What to do when it is not the person.
     *
     * @return void
     */
    private function alert( object $account , string $newEmail , string $log , string $subject , array $intro , string $undo ) :void
    {
        $date = $this->now() ;

        $this->later( function() use ( $account , $newEmail , $log , $subject , $intro , $undo , $date ) :void
        {
            $userKey = $this->text( $account , Schema::_KEY ) ;

            if( !$this->isWatched( $userKey ) )
            {
                return ;
            }

            $this->logger?->warning( sprintf( $log , $userKey , $this->line( $this->caller?->identifier ) ?: 'an unknown caller' ) ) ;

            $email = $this->text( $account , Schema::EMAIL ) ;
            $name  = $this->name( $account ) ?: $userKey ;

            $this->mailer->send
            (
                sprintf( $subject , $name ) ,
                [
                    sprintf( $intro[ 0 ] , $name ) ,
                    ...array_slice( $intro , 1 ) ,
                    '' ,
                    $this->fact( 'Compte'           , $name . ( $email === '' ? '' : ' (' . $email . ')' ) ) ,
                    $this->fact( 'Nouvelle adresse' , $this->line( $newEmail ) ) ,
                    $this->fact( 'Par'              , $this->callerName() ) ,
                    $this->fact( 'Le'               , $date->format( self::DATE_FORMAT ) ) ,
                    ...( $this->accountUrl === '' ? [] : [ $this->fact( 'Fiche' , $this->accountPage( $userKey ) ) ] ) ,
                    '' ,
                    'Si ce n\'était pas prévu :' ,
                    '  - demander à ' . $name . ', sans utiliser la nouvelle adresse ;' ,
                    $undo ,
                ]
            ) ;
        }) ;
    }

    /**
     * Whether an account holds a watched role.
     *
     * @param string $userKey The key of the account.
     *
     * @return bool `true` too when its roles cannot be read.
     */
    private function isWatched( string $userKey ) :bool
    {
        if( $this->watched === [] )
        {
            return false ;
        }

        try
        {
            $roles = $this->userHasRoles->getOutboundVertices( $userKey , [ AQL::RAW => true ] ) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->error( sprintf( 'The roles of the account %s cannot be read, and the change of its address is told : %s' , $userKey , $exception->getMessage() ) ) ;
            return true ;
        }

        return array_any( is_array( $roles ) ? $roles : [] , fn( mixed $role ) :bool => in_array( ( (array) $role )[ Schema::NAME ] ?? null , $this->watched , true ) ) ;
    }
}
