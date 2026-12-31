<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\AuthResponse;
use oihana\api\controllers\auth\traits\AccountReservationTrait;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\AddressedTokenTrait;
use oihana\api\controllers\auth\traits\InvitationLifecycleTrait;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\api\enums\Config;
use oihana\api\mail\enums\MailVariable;
use oihana\api\mail\traits\MailerTrait;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\enums\HashAlgorithm;

use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\zitadel\traits\ZitadelClientTrait;

use org\schema\constants\Schema;
use org\iso\Iso8601Format;

use xyz\oihana\schema\auth\Invitation;
use xyz\oihana\schema\constants\InvitationStatus;
use xyz\oihana\schema\constants\Oihana;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use RuntimeException;
use Throwable;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\operators\equal;
use function oihana\core\strings\key;
use function oihana\masking\maskEmailsIn;

/**
 * Manages the invitation lifecycle attached to a specific user.
 *
 * Routes handled:
 *
 * - **GET /users/{id}/invite**    : returns the pending invitation (with a
 *   `canRetry` hint) or indicates that the user is already activated / has
 *   no invitation.
 * - **POST /users/{id}/invite**   : creates a new invitation, or resends an
 *   existing pending one. Delegates the verification-code generation to
 *   Zitadel (`requestPasswordResetCode`), stores the SHA-256 hash of the
 *   code in `invitation.token`, and dispatches a MJML-rendered email.
 *   Retry-friendly: if the SMTP dispatch fails, the invitation stays pending
 *   with `sentCount` unchanged ; the next POST asks Zitadel for a fresh code,
 *   which replaces the stored one.
 * - **DELETE /users/{id}/invite** : soft-cancels the pending invitation
 *   (silent, no email) and sets `actionStatus = cancelled`.
 *
 * Business rules enforced:
 *
 * - 409 Conflict if the user is already activated (password-reset flow
 *   should be used instead).
 * - 409 Conflict if another request is running on the account : two codes
 *   asked at the same moment leave two links, and none may work.
 * - 409 Conflict if the invitation left less than {@see self::RESEND_DELAY}
 *   seconds ago : a new code would make the link already received useless.
 * - 429 Too Many Requests if `sentCount` has reached `maxResend`.
 * - 502 Bad Gateway if Zitadel is unreachable or SMTP dispatch fails.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UsersInviteController extends DocumentsController
{
    use AccountReservationTrait  ,
        AddressedTokenTrait      ,
        CurrentUserTrait         ,
        InvitationLifecycleTrait ,
        MailerTrait              ,
        ZitadelClientTrait       ;

    /**
     * Creates a new UsersInviteController instance.
     *
     * @param Container $container
     * @param array     $init      Supports:
     *                             - {@see self::ACCOUNT_RESERVATIONS}
     *                             - {@see self::ZITADEL_CLIENT}
     *                             - {@see self::MAILER}
     *                             - {@see self::USERS_MODEL}
     *                             - {@see self::INVITATION_CONFIG} (array)
     *                             - {@see self::EMAIL_CONFIG}      (array)
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeAccountReservations( $init , $container ) ;
        $this->initializeMailer             ( $init , $container ) ;
        $this->initializeUsersModel         ( $init , $container ) ;
        $this->initializeZitadelClient      ( $init , $container ) ;

        $invitationConfig     = $init[ self::INVITATION_CONFIG ] ?? [] ;
        $this->expirationHours = (int)    ( $invitationConfig[ Config::EXPIRATION   ] ?? 72 ) ;
        $this->maxResend       = (int)    ( $invitationConfig[ Config::MAX_RESEND   ] ?? 5  ) ;
        $this->redirectUrl     = (string) ( $invitationConfig[ Config::REDIRECT_URL ] ?? '' ) ;
        $this->confirmUrl      = (string) ( $invitationConfig[ Config::CONFIRM_URL  ] ?? '' ) ;

        $emailConfig        = $init[ self::EMAIL_CONFIG ] ?? [] ;
        $this->logoUrl      = (string) ( $emailConfig[ Config::LOGO_URL      ] ?? '' ) ;
        $this->companyName  = (string) ( $emailConfig[ Config::COMPANY_NAME  ] ?? '' ) ;
        $this->supportEmail = (string) ( $emailConfig[ Config::SUPPORT_EMAIL ] ?? '' ) ;
    }

    /**
     * Initialization keys.
     */
    public const string INVITATION_CONFIG = 'invitationConfig' ;
    public const string EMAIL_CONFIG      = 'emailConfig'      ;

    /**
     * Default email subject (French) used by the invitation template. The brand is put at its head
     * by {@see MailerService::formatSubject()} : « Acme — Votre invitation ».
     */
    public const string EMAIL_SUBJECT   = 'Votre invitation' ;
    public const string EMAIL_TEMPLATE  = 'invitation' ;

    /**
     * The seconds to wait before an invitation that left can be sent again.
     */
    public const int RESEND_DELAY = 60 ;

    /**
     * The status `GET /users/{id}/invite` answers once the user has activated the account : no
     * invitation is left to read.
     */
    public const string STATUS_ACTIVATED = 'activated' ;

    // ------- Config

    /**
     * Next.js confirm URL template, read from `[invitations].confirmUrl`.
     *
     * Supports a single `{token}` placeholder substituted at dispatch
     * time with the clear verification code. Must be non-empty for the
     * controller to dispatch an invitation email — see
     * {@see self::buildActivationUrl()}.
     */
    protected string $confirmUrl      = '' ;

    protected int    $expirationHours = 72 ;
    protected int    $maxResend       = 5 ;
    protected string $redirectUrl     = '' ;
    protected string $logoUrl         = '' ;
    protected string $companyName     = '' ;
    protected string $supportEmail    = '' ;

    /**
     * Returns the current invitation status for a given user.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args     Expects the `id` route placeholder (user _key).
     * @param array         $init
     *
     * @return mixed
     */
    public function get
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        $userKey = $args[ Arango::ID ] ?? null ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
        }

        try
        {
            $user = $this->usersModel?->get([ Arango::VALUE => $userKey ]) ;

            if( !$user )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
            }

            if( ( $user->activated ?? false ) === true )
            {
                return $this->success
                (
                    $request ,
                    $response ,
                    [
                        Schema::STATUS         => self::STATUS_ACTIVATED ,
                        Oihana::FIRST_LOGIN_AT => $user->firstLoginAt ?? null ,
                    ]
                ) ;
            }

            $invitation = $this->findPendingInvitation( $userKey ) ;

            if( !$invitation )
            {
                return $this->success( $request , $response , [ Schema::STATUS => InvitationStatus::NONE ] ) ;
            }

            $expired  = $this->isExpired( $invitation ) ;
            $canRetry = !$expired && ( (int) ( $invitation->sentCount ?? 0 ) < $this->maxResend ) ;

            // Lazy-expire: the read-side observed an invitation past its
            // endTime — flip the row to expired and mirror onto the user so
            // the admin list reflects reality without a separate cron pass.
            if( $expired && ( $invitation->actionStatus ?? null ) === Invitation::ACTION_STATUS_PENDING )
            {
                $this->markExpired( $invitation->_key ) ;
                $this->setUserInvitationStatus( $userKey , InvitationStatus::EXPIRED ) ;
            }

            return $this->success
            (
                $request ,
                $response ,
                [
                    Schema::STATUS          => $expired ? Invitation::ACTION_STATUS_EXPIRED : Invitation::ACTION_STATUS_PENDING ,
                    AuthResponse::CAN_RETRY => $canRetry ,
                    Invitation::SENT_AT     => $invitation->sentAt    ?? null ,
                    Invitation::SENT_COUNT  => (int) ( $invitation->sentCount ?? 0 ) ,
                    Schema::START_TIME      => $invitation->startTime ?? null ,
                    Schema::END_TIME        => $invitation->endTime   ?? null ,
                    Schema::EMAIL           => $invitation->email     ?? null ,
                    Schema::_KEY            => $invitation->_key      ?? null ,
                ]
            ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to read invitation status: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to read invitation status' ) ;
        }
    }

    /**
     * Creates or resends an invitation for a given user.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args     Expects the `id` route placeholder (user _key).
     * @param array         $init
     *
     * @return mixed
     */
    public function post
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        $userKey = $args[ Arango::ID ] ?? null ;

        if( !is_string( $userKey ) || $userKey === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
        }

        if( !$this->zitadelClient )
        {
            return $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' , [ Output::REASON => ApiReason::ZITADEL_NOT_CONFIGURED ] ) ;
        }

        if( !$this->mailer )
        {
            return $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Mailer is not configured' , [ Output::REASON => ApiReason::MAILER_NOT_CONFIGURED ] ) ;
        }

        try
        {
            return $this->whileAccountReserved
            (
                $userKey ,
                fn() :mixed => $this->sendInvitation( $request , $response , $userKey ) ,
                fn() :mixed => $this->fail
                (
                    $request ,
                    $response ,
                    HttpStatusCode::CONFLICT ,
                    'Another request is running on this account.' ,
                    [ Output::REASON => ApiReason::ACCOUNT_BUSY ]
                )
            ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( "Invitation workflow failed: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Invitation workflow failed' ) ;
        }
    }

    /**
     * Silently cancels the pending invitation for a user (no email sent).
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args     Expects the `id` route placeholder (user _key).
     * @param array         $init
     *
     * @return mixed
     */
    public function delete
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    )
    :mixed
    {
        $userKey = $args[ Arango::ID ] ?? null ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
        }

        try
        {
            $invitation = $this->findPendingInvitation( $userKey ) ;

            if( !$invitation )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'No pending invitation for this user' ) ;
            }

            $this->cancelInvitation( $invitation->_key ) ;
            $this->setUserInvitationStatus( $userKey , InvitationStatus::CANCELLED ) ;

            return $this->success( $request , $response , [ AuthResponse::CANCELLED => $invitation->_key ] ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to cancel invitation: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to cancel invitation' ) ;
        }
    }

    // =========================================================================
    // Protected helpers
    // =========================================================================

    /**
     * Finds the pending invitation for a given user, if any.
     *
     * @param string $userKey
     * @return object|null
     *
     * @throws Throwable
     */
    protected function findPendingInvitation( string $userKey ) :?object
    {
        $binds   = [] ;
        $results = $this->model?->list
        ([
            AQL::CONDITIONS =>
            [
                equal( key( Schema::OBJECT        , AQL::DOC ) , aqlBind( $userKey                                , $binds , 'invitationUserKey' ) ) ,
                equal( key( Schema::ACTION_STATUS , AQL::DOC ) , aqlBind( Invitation::ACTION_STATUS_PENDING , $binds , 'invitationStatus'  ) ) ,
            ] ,
            AQL::BINDS => $binds ,
            AQL::LIMIT => 1 ,
        ]) ?? [] ;

        return $results[ 0 ] ?? null ;
    }

    /**
     * Creates a new pending invitation document for the given user.
     *
     * @param string       $userKey     The `_key` of the invited user.
     * @param string       $email       The address the invitation is sent to.
     * @param string|null  $redirectUrl Where the activation lands, if any.
     * @param Request|null $request     The request, to find the inviter.
     *
     * @return object|null The stored invitation, or null when the collection stored nothing.
     *
     * @throws Throwable
     */
    protected function createPendingInvitation
    (
        string  $userKey ,
        string  $email ,
        ?string $redirectUrl ,
        ?Request $request
    ) :?object
    {
        $now     = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
        $endTime = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + ( $this->expirationHours * 3600 ) ) ;

        $doc =
        [
            Schema::AGENT         => $this->resolveInviterKey( $request ) ,
            Schema::OBJECT        => $userKey ,
            Schema::ACTION_STATUS => Invitation::ACTION_STATUS_PENDING ,
            Schema::START_TIME    => $now ,
            Schema::END_TIME      => $endTime ,
            Schema::EMAIL         => $email ,
            Invitation::REDIRECT_URL => $redirectUrl ,
            Invitation::SENT_AT      => null ,
            Invitation::SENT_COUNT   => 0 ,
            Invitation::TOKEN        => null ,
            Schema::CREATED          => $now ,
            Schema::MODIFIED         => $now ,
        ] ;

        return $this->model->insert([ Arango::DOC => $doc ]) ;
    }

    /**
     * Replaces the stored token hash with the hash of a new verification code.
     *
     * @return object|null The updated invitation doc.
     */
    protected function persistToken( string $key , string $clearCode ) :?object
    {
        return $this->model?->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $key ,
            Arango::DOC   =>
            [
                Invitation::TOKEN => hash( HashAlgorithm::SHA256 , $clearCode ) ,
                Schema::MODIFIED  => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
            ] ,
        ]) ;
    }

    /**
     * Marks the invitation email as successfully sent.
     *
     * @return object|null The updated invitation doc.
     */
    protected function markSent( string $key , int $sentCount ) :?object
    {
        $now = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;

        return $this->model?->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $key ,
            Arango::DOC   =>
            [
                Invitation::SENT_AT    => $now ,
                Invitation::SENT_COUNT => $sentCount ,
                Schema::MODIFIED       => $now ,
            ] ,
        ]) ;
    }

    /**
     * Writes that this invitation has run out, and never throws.
     *
     * 🔑 Two surfaces call this and do not want the same thing from a refused write : reading
     * a status ignores the answer, so a row merely late to be stamped does not turn the read
     * into a `500` ; creating the next invitation reads it and refuses, because an expiry
     * that did not land would leave the old one `pending` beside the new one.
     *
     * @param string $key The Arango key of the invitation.
     *
     * @return bool `true` when the write landed.
     *
     * @throws ReflectionException
     */
    protected function markExpired( string $key ) :bool
    {
        return $this->markTokenExpired( $this->model , $key , Invitation::ACTION_STATUS_EXPIRED , Invitation::class ) ;
    }

    /**
     * Soft-cancels an invitation (admin-triggered cancellation via DELETE).
     */
    protected function cancelInvitation( string $key ) :void
    {
        $this->model?->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $key ,
            Arango::DOC   =>
            [
                Schema::ACTION_STATUS => Invitation::ACTION_STATUS_CANCELLED ,
                Schema::MODIFIED      => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
            ] ,
        ]) ;
    }

    /**
     * Removes an invitation document. Used only for rollback when the
     * invitation was just created and the Zitadel call immediately failed.
     */
    protected function hardDelete( string $key ) :void
    {
        try
        {
            $this->model?->delete([ Arango::VALUE => $key ]) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Invitation rollback delete failed: " . $e->getMessage() ) ;
        }
    }

    /**
     * Builds a 429 response for an over-sent invitation, including a
     * `Retry-After` header pointing at the invitation expiration date.
     * @param Request|null $request
     * @param Response|null $response
     * @param object $invitation
     * @return mixed
     */
    protected function tooManyResends( ?Request $request , ?Response $response , object $invitation ) :mixed
    {
        $retryAfter = 0 ;

        if( !empty( $invitation->endTime ) )
        {
            $retryAfter = max( 0 , strtotime( $invitation->endTime ) - time() ) ;
        }

        $failed = $this->fail
        (
            $request ,
            $response ,
            HttpStatusCode::TOO_MANY_REQUESTS ,
            sprintf( 'Invitation resend limit reached (%d). Cancel and re-invite, or wait for expiration.' , $this->maxResend ) ,
            [ Output::REASON => ApiReason::INVITATION_LIMIT_REACHED , ApiRefusalField::LIMIT => $this->maxResend ]
        ) ;

        if( $failed instanceof Response && $retryAfter > 0 )
        {
            return $failed->withHeader( HttpHeader::RETRY_AFTER , (string) $retryAfter ) ;
        }

        return $failed ;
    }


    /**
     * Builds the public activation URL embedded in the invitation email.
     *
     * Substitutes the `{token}` placeholder of `[invitations].confirmUrl`
     * with the URL-encoded clear verification code. The result points
     * straight at the Next.js confirm page.
     *
     * @throws RuntimeException When `[invitations].confirmUrl` is empty —
     *                          a misconfigured environment must fail loud
     *                          here, not silently dispatch a broken link.
     */
    protected function buildActivationUrl( string $clearCode ) :string
    {
        if( $this->confirmUrl === '' )
        {
            throw new RuntimeException( "Cannot build the invitation URL: '[invitations].confirmUrl' is not configured." ) ;
        }

        return strtr( $this->confirmUrl , [ '{token}' => rawurlencode( $clearCode ) ] ) ;
    }

    /**
     * Resolves the ArangoDB _key of the authenticated admin issuing the
     * invitation, falling back to null when the JWT attribute is missing
     * or the user cannot be located.
     *
     * @throws Throwable
     */
    protected function resolveInviterKey( ?Request $request ) :?string
    {
        $identifier = $this->getCurrentUserId( $request ) ;

        if( !$identifier )
        {
            return null ;
        }

        return $this->resolveUserKey( $identifier ) ;
    }

    /**
     * Resolves a human-readable display name for the inviter, used in the
     * email body. Falls back to the company name when the inviter cannot
     * be resolved.
     *
     * @throws Throwable
     */
    protected function resolveInviterName( ?Request $request ) :string
    {
        $identifier = $this->getCurrentUserId( $request ) ;

        if( $identifier && $this->usersModel )
        {
            $admin = $this->usersModel->get
            ([
                Arango::KEY   => Schema::IDENTIFIER ,
                Arango::VALUE => $identifier ,
            ]) ;

            if( $admin )
            {
                $name = trim( ( $admin->givenName ?? '' ) . ' ' . ( $admin->familyName ?? '' ) ) ;

                if( $name !== '' )
                {
                    return $name ;
                }
            }
        }

        return $this->companyName !== '' ? $this->companyName : 'L\'équipe' ;
    }

    /**
     * Sends the invitation of an account, new or again. Runs while the account is reserved.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param string        $userKey  The `_key` of the invited user.
     *
     * @return mixed
     *
     * @throws Throwable
     */
    protected function sendInvitation( ?Request $request , ?Response $response , string $userKey ) :mixed
    {
        $user = $this->usersModel?->get([ Arango::VALUE => $userKey ]) ;

        if( !$user )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
        }

        if( ( $user->activated ?? false ) === true )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::CONFLICT ,
                'User is already activated. Use the password-reset flow instead.' ,
                [ Output::REASON => ApiReason::USER_ALREADY_ACTIVATED ]
            ) ;
        }

        $identifier = $user->identifier ?? null ;

        if( !is_string( $identifier ) || $identifier === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'User has no Zitadel identifier' , [ Output::REASON => ApiReason::USER_WITHOUT_ACCOUNT ] ) ;
        }

        $email = $user->email ?? null ;

        if( !is_string( $email ) || $email === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , 'User has no email address' , [ Output::REASON => ApiReason::USER_WITHOUT_EMAIL ] ) ;
        }

        // ---- Resolve or create the invitation doc
        $body             = $request?->getParsedBody() ?? [] ;
        $customRedirect   = is_array( $body ) ? ( $body[ Invitation::REDIRECT_URL ] ?? null ) : null ;
        $invitation       = $this->findPendingInvitation( $userKey ) ;
        $invitationIsNew  = false ;

        if( $invitation && $this->isExpired( $invitation ) )
        {
            // The expiry is a precondition here, not housekeeping : the next
            // block creates a new invitation, and a write that did not land
            // would leave this one `pending` beside it.
            if( !$this->markExpired( $invitation->_key ) )
            {
                return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to expire the previous invitation' ) ;
            }

            $invitation = null ;
        }

        if( $invitation )
        {
            if( (int) ( $invitation->sentCount ?? 0 ) >= $this->maxResend )
            {
                return $this->tooManyResends( $request , $response , $invitation ) ;
            }

            if( $this->wasJustSent( $invitation ) )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    HttpStatusCode::CONFLICT ,
                    'The invitation has just been sent. Wait a minute before sending it again.' ,
                    [ Output::REASON => ApiReason::INVITATION_JUST_SENT ]
                ) ;
            }
        }
        else
        {
            $invitation = $this->createPendingInvitation
            (
                $userKey ,
                $email ,
                $customRedirect ?: ( $this->redirectUrl ?: null ) ,
                $request
            ) ;

            if( $invitation === null )
            {
                $this->logger?->error( 'UsersInviteController: the invitation of the user ' . $userKey . ' could not be stored.' ) ;

                return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to create the invitation' ) ;
            }

            $invitationIsNew = true ;
        }

        // ---- Request a fresh verification code from Zitadel
        $code = $this->zitadelClient->requestPasswordResetCode( $identifier ) ;

        if( !$code )
        {
            if( $invitationIsNew && isset( $invitation->_key ) )
            {
                $this->hardDelete( $invitation->_key ) ;
            }

            return $this->fail( $request , $response , HttpStatusCode::BAD_GATEWAY , 'Failed to obtain verification code from Zitadel' , [ Output::REASON => ApiReason::ZITADEL_REFUSED ] ) ;
        }

        // ---- Persist the code hash before attempting to email it
        $invitation = $this->persistToken( $invitation->_key , $code ) ?? $invitation ;

        // ---- Dispatch the email
        $confirmUrl  = $this->buildActivationUrl( $code ) ;
        $inviterName = $this->resolveInviterName( $request ) ;

        try
        {
            $this->mailer->sendTemplate
            (
                to        : $email ,
                subject   : self::EMAIL_SUBJECT ,
                template  : self::EMAIL_TEMPLATE ,
                variables :
                [
                    MailVariable::FIRST_NAME       => $user->givenName  ?? '' ,
                    MailVariable::LAST_NAME        => $user->familyName ?? '' ,
                    MailVariable::EMAIL            => $email ,
                    MailVariable::INVITER_NAME     => $inviterName ,
                    MailVariable::CONFIRM_URL      => $confirmUrl ,
                    MailVariable::EXPIRATION_HOURS => $this->expirationHours ,
                    MailVariable::LOGO_URL         => $this->logoUrl ,
                    MailVariable::COMPANY_NAME     => $this->companyName ,
                    MailVariable::SUPPORT_EMAIL    => $this->supportEmail ,
                ] ,
                toName : trim( ( $user->givenName ?? '' ) . ' ' . ( $user->familyName ?? '' ) ) ?: null
            ) ;
        }
        catch( TransportExceptionInterface $e )
        {
            $this->logger?->warning( "Invitation email dispatch failed: " . maskEmailsIn( $e->getMessage() ) ) ;

            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::BAD_GATEWAY ,
                'Email dispatch failed, invitation saved for retry.' ,
                [ Output::REASON => ApiReason::EMAIL_NOT_SENT ]
            ) ;
        }

        // ---- Mark the email as successfully sent
        $invitation = $this->markSent( $invitation->_key , (int) ( $invitation->sentCount ?? 0 ) + 1 ) ?? $invitation ;

        // ---- Mirror the pending state on the user document
        $this->setUserInvitationStatus( $userKey , InvitationStatus::PENDING ) ;

        return $this->success
        (
            $request ,
            $response ,
            [
                Schema::_KEY           => $invitation->_key ?? null ,
                Schema::STATUS         => Invitation::ACTION_STATUS_PENDING ,
                Invitation::SENT_AT    => $invitation->sentAt    ?? null ,
                Invitation::SENT_COUNT => (int) ( $invitation->sentCount ?? 0 ) ,
                Schema::START_TIME     => $invitation->startTime ?? null ,
                Schema::END_TIME       => $invitation->endTime   ?? null ,
                Schema::EMAIL          => $email ,
            ] ,
            init : [ Output::STATUS => $invitationIsNew ? HttpStatusCode::CREATED : HttpStatusCode::OK ]
        ) ;
    }

    /**
     * Tells whether the invitation left less than {@see self::RESEND_DELAY} seconds ago.
     *
     * @param object $invitation
     *
     * @return bool
     */
    protected function wasJustSent( object $invitation ) :bool
    {
        $sentAt = strtotime( (string) ( $invitation->sentAt ?? '' ) ) ;

        return $sentAt !== false && time() - $sentAt < self::RESEND_DELAY ;
    }
}
