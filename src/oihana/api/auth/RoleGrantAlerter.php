<?php

namespace oihana\api\auth ;

use DateTimeImmutable ;
use Throwable ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\enums\RoleName ;
use oihana\api\init\AfterResponse ;
use oihana\api\mail\SecurityAlertMailer ;

use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;

use oihana\signals\notices\Payload ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use function oihana\arango\helpers\edgeEndKey ;
use function oihana\core\env\processUserName ;

/**
 * Tells the team, by email, that an account received a role that gives a lot of power — `superadmin` by default.
 *
 * It listens to the edges user → role : a role given on the page of an account, at its creation or by a command of the server
 * goes through them. The email says to whom, by whom and when.
 *
 * The role is given in any case : the email leaves after the response, and **nothing here throws**. An email that cannot leave,
 * or a role that cannot be read, is logged. Each watched role given is logged too, whether the alerts are enabled or not.
 *
 * ```php
 * $alerter = new RoleGrantAlerter
 * (
 *     userHasRoles : $container->get( 'edges:user:has:role' ) ,
 *     users        : $container->get( 'model:users' ) ,
 *     roles        : $container->get( 'model:roles' ) ,
 *     mailer       : $container->get( SecurityAlertMailer::class ) ,
 *     caller       : $container->get( CurrentCaller::class ) ,
 *     accountUrl   : 'https://app.example.com/admin/users/{userId}' ,
 * ) ;
 *
 * $alerter->register() ;
 * ```
 *
 * ⚠️ A write that does not go through the model of the edges — a query written by hand, a restored backup — alerts nobody.
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class RoleGrantAlerter
{
    /**
     * Creates the alerter ; {@see register()} makes it listen.
     *
     * @param Edges                $userHasRoles  The edges user → role.
     * @param Documents            $users         The model of the accounts, for the names.
     * @param Documents            $roles         The model of the roles.
     * @param SecurityAlertMailer  $mailer        What sends the email.
     * @param CurrentCaller|null   $caller        Who is connected.
     * @param ServiceCall|null     $serviceCall   The service account that calls, if any.
     * @param array<mixed>         $watched       The names of the roles to watch ; empty : nothing is watched.
     * @param string               $accountUrl    The address of the page of an account, with `{userId}` ; empty : no link.
     * @param AfterResponse|null   $afterResponse What keeps a task for after the response ; `null` to run it at once.
     * @param LoggerInterface|null $logger        Where the roles given and the failures are told.
     * @param bool                 $console       Whether the code runs in a command of the server.
     * @param callable():DateTimeImmutable|null $clock Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        protected readonly Edges               $userHasRoles ,
        protected readonly Documents           $users ,
        protected readonly Documents           $roles ,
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
     * The format of the date in the email.
     */
    public const string DATE_FORMAT = 'd/m/Y H:i' ;

    /**
     * What stands for the key of the account in the address of its page.
     */
    public const string USER_ID_PLACEHOLDER = '{userId}' ;

    /**
     * The alerter is called before the listeners that copy the rights : one of them that fails must not silence the alert.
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
     * Called when a role is given : alerts if it is a watched one.
     *
     * Who gives it and when are read at once ; the rest waits for the response to be sent.
     *
     * @param Payload $payload The notice of the model ; its `data` is the edge just written.
     *
     * @return void
     */
    public function onRoleGiven( Payload $payload ) :void
    {
        $userKey = edgeEndKey( $payload->data , Schema::_FROM ) ;
        $roleKey = edgeEndKey( $payload->data , Schema::_TO   ) ;

        if( $userKey === null || $roleKey === null || $this->watched === [] )
        {
            return ;
        }

        $date = $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;
        $task = fn() => $this->alert( $userKey , $roleKey , $date ) ;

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
     * Listens to the roles given. A second call changes nothing.
     *
     * @return static Returns the current instance for method chaining.
     */
    public function register() :static
    {
        if( !$this->registered )
        {
            $this->registered = true ;
            $this->userHasRoles->afterInsert?->connect( fn( Payload $payload ) => $this->onRoleGiven( $payload ) , self::PRIORITY ) ;
        }

        return $this ;
    }

    /**
     * Reads the role, and sends the email when it is a watched one.
     *
     * @param string            $userKey The key of the account.
     * @param string            $roleKey The key of the role.
     * @param DateTimeImmutable $date    When the role was given.
     *
     * @return void
     */
    private function alert( string $userKey , string $roleKey , DateTimeImmutable $date ) :void
    {
        $role = $this->text( $this->read( $this->roles , Schema::_KEY , $roleKey , [ Schema::NAME ] ) , Schema::NAME ) ;

        if( $role === '' )
        {
            $this->logger?->error( sprintf( 'The role %s was given to the account %s, and cannot be read : nobody is alerted.' , $roleKey , $userKey ) ) ;
            return ;
        }

        if( !in_array( $role , $this->watched , true ) )
        {
            return ;
        }

        $this->logger?->warning( sprintf( 'The role "%s" was given to the account %s.' , $role , $userKey ) ) ;

        $account = $this->read( $this->users , Schema::_KEY , $userKey , [ Schema::GIVEN_NAME , Schema::FAMILY_NAME , Schema::EMAIL ] ) ;
        $email   = $this->text( $account , Schema::EMAIL ) ;
        $name    = $this->name( $account ) ;
        $whom    = $name === '' ? 'au compte ' . $userKey : 'à ' . $name ;

        $this->mailer->send
        (
            sprintf( 'rôle %s donné %s' , $role , $whom ) ,
            [
                sprintf( 'Le rôle « %s » a été donné %s.' , $role , $whom ) ,
                '' ,
                '  Compte : ' . ( $name === '' ? $userKey : $name ) . ( $email === '' ? '' : ' (' . $email . ')' ) ,
                '  Par    : ' . $this->giver() ,
                '  Le     : ' . $date->format( self::DATE_FORMAT ) ,
                ...( $this->accountUrl === '' ? [] : [ '  Fiche  : ' . str_replace( self::USER_ID_PLACEHOLDER , rawurlencode( $userKey ) , $this->accountUrl ) ] ) ,
                '' ,
                'Si ce n\'était pas prévu :' ,
                '  - demander à la personne qui a donné le rôle ;' ,
                $role === RoleName::SUPERADMIN
                    ? '  - ce rôle ne se retire pas depuis l\'application : sur le serveur, command:auth:superadmin:delete supprime le compte.'
                    : '  - retirer le rôle depuis la fiche du compte.' ,
            ]
        ) ;
    }

    /**
     * Says who gave the role : a person, a service account, or a command of the server.
     *
     * @return string A name, or what is known of the author.
     */
    private function giver() :string
    {
        $identifier = $this->caller?->identifier ;

        if( $identifier !== null )
        {
            $service = $this->serviceCall?->verifiedKey() === null ? '' : $this->line( $this->serviceCall->name ?? $this->serviceCall->key ) ;

            if( $service !== '' )
            {
                return 'le compte de service ' . $service ;
            }

            $name = $this->name( $this->read( $this->users , Schema::IDENTIFIER , $identifier , [ Schema::GIVEN_NAME , Schema::FAMILY_NAME ] ) ) ;

            return $name !== '' ? $name : 'un compte sans nom (identifiant ' . $this->line( $identifier ) . ')' ;
        }

        return $this->console
            ? 'une commande du serveur, lancée par ' . ( processUserName() ?? 'un compte inconnu' )
            : 'personne de connecté' ;
    }

    /**
     * Puts a text on one line : a name typed by someone must not add lines to the email.
     *
     * @param mixed $value The text ; anything else gives an empty one.
     *
     * @return string The text on one line, trimmed.
     */
    private function line( mixed $value ) :string
    {
        return is_string( $value ) ? trim( (string) preg_replace( '/[\p{C}\p{Z}]+/u' , ' ' , $value ) ) : '' ;
    }

    /**
     * The first name and the name of an account.
     *
     * @param object|null $account The account, if it was read.
     *
     * @return string The full name, empty when nothing is known.
     */
    private function name( ?object $account ) :string
    {
        return trim( $this->text( $account , Schema::GIVEN_NAME ) . ' ' . $this->text( $account , Schema::FAMILY_NAME ) ) ;
    }

    /**
     * Reads a few fields of a document ; a failure is logged, and reads as nothing.
     *
     * @param Documents    $model  The model.
     * @param string       $key    The field the document is looked for by.
     * @param string       $value  Its value.
     * @param list<string> $fields The fields to read.
     *
     * @return object|null The document, or `null`.
     */
    private function read( Documents $model , string $key , string $value , array $fields ) :?object
    {
        try
        {
            $document = $model->get
            ([
                Arango::KEY          => $key ,
                Arango::QUERY_FIELDS => array_fill_keys( $fields , Filter::DEFAULT ) ,
                Arango::VALUE        => $value ,
            ]) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->error( 'The alert about a role cannot read a document : ' . $exception->getMessage() ) ;
            return null ;
        }

        return is_object( $document ) ? $document : null ;
    }

    /**
     * A text field of a document, on one line.
     *
     * @param object|null $document The document.
     * @param string      $field    The name of the field.
     *
     * @return string The text, empty when there is none.
     */
    private function text( ?object $document , string $field ) :string
    {
        return $this->line( $document->{ $field } ?? null ) ;
    }
}
