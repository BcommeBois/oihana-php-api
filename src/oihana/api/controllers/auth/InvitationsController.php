<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\AuthResponse;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\InvitationLifecycleTrait;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use xyz\oihana\schema\auth\Invitation;
use xyz\oihana\schema\constants\InvitationStatus;

use org\schema\constants\Schema;
use org\iso\Iso8601Format;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\operators\equal;
use function oihana\core\strings\key;

/**
 * Manages invitation records as an admin resource.
 *
 * Extends DocumentsController to expose read operations (list / get) on the
 * `invitations` collection and overrides the destructive routes to perform a
 * **soft-cancel** instead of a hard delete:
 *
 * - DELETE /invitations/{id} → sets `actionStatus` to `cancelled` on the doc
 *                              and mirrors `cancelled` onto the target user.
 * - DELETE /invitations      → sets `actionStatus` to `cancelled` on every
 *                              invitation still in the `pending` status, and
 *                              mirrors `cancelled` onto every concerned user.
 *
 * Invitation history is kept indefinitely for audit purposes, so records are
 * never physically removed by this controller.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class InvitationsController extends DocumentsController
{
    use CurrentUserTrait ,
        InvitationLifecycleTrait ;

    /**
     * Creates a new InvitationsController instance.
     *
     * @param Container $container
     * @param array     $init      Supports {@see self::USERS_MODEL}
     *                             so the controller can mirror the cancel
     *                             onto the target user document.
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

        $this->initializeUsersModel( $init , $container ) ;
    }

    /**
     * Soft-cancels a single invitation and mirrors the cancellation onto the
     * target user document.
     *
     * Overrides the parent hard-delete: the invitation row is kept but
     * transitions to `actionStatus = cancelled`, preserving audit history. The
     * user document referenced by `invitation.object` has its
     * `invitationStatus` field set to `cancelled` so the admin UI lifecycle
     * badge stays in sync without re-querying the invitations collection.
     *
     * Idempotent — already-cancelled invitations return 200 with the unchanged
     * doc (the user mirror is rewritten regardless, which is a cheap way to
     * heal any historical desynchronisation).
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args     Expects the `id` route placeholder.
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
        $id = $args[ Arango::ID ] ?? null ;

        if( !$id )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing invitation ID' ) ;
        }

        try
        {
            $invitation = $this->model?->get([ Arango::VALUE => $id ]) ;

            if( !$invitation )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Invitation not found' ) ;
            }

            $this->cancelInvitation( $invitation->_key ) ;

            $userKey = (string) ( $invitation->object ?? '' ) ;

            if( $userKey !== '' )
            {
                $this->setUserInvitationStatus( $userKey , InvitationStatus::CANCELLED ) ;
            }

            return $this->success( $request , $response , [ AuthResponse::CANCELLED => $invitation->_key ] ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to cancel invitation: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to cancel invitation' ) ;
        }
    }

    /**
     * Soft-cancels every pending invitation in the collection and mirrors the
     * cancellation onto every concerned user document.
     *
     * Only touches invitations whose `actionStatus` is `pending`: accepted,
     * expired and already-cancelled records are left intact. Intended for
     * superadmin "revoke everything outstanding" workflows.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args
     *
     * @return mixed
     */
    public function deleteAll
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []
    )
    :mixed
    {
        try
        {
            $binds   = [] ;
            $pending = $this->model?->list
            ([
                AQL::CONDITIONS =>
                [
                    equal( key( Schema::ACTION_STATUS , AQL::DOC ) , aqlBind( Invitation::ACTION_STATUS_PENDING , $binds , 'invitationsStatus' ) ) ,
                ] ,
                AQL::BINDS => $binds ,
            ]) ;

            $cancelled = 0 ;

            foreach( $pending ?? [] as $invitation )
            {
                $this->cancelInvitation( $invitation->_key ) ;

                $userKey = (string) ( $invitation->object ?? '' ) ;

                if( $userKey !== '' )
                {
                    $this->setUserInvitationStatus( $userKey , InvitationStatus::CANCELLED ) ;
                }

                $cancelled++ ;
            }

            return $this->success
            (
                $request ,
                $response ,
                [ Output::MESSAGE => 'All pending invitations cancelled' , AuthResponse::CANCELLED => $cancelled ]
            ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to cancel all invitations: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to cancel invitations' ) ;
        }
    }

    // =========================================================================
    // Protected
    // =========================================================================

    /**
     * Marks an invitation as cancelled and touches the `modified` timestamp.
     *
     * @param string $key The invitation _key.
     *
     * @return void
     */
    protected function cancelInvitation( string $key ) :void
    {
        $now = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;

        $this->model?->update
        ([
            Arango::KEY   => Schema::_KEY ,
            Arango::VALUE => $key ,
            Arango::DOC   =>
            [
                Schema::ACTION_STATUS => Invitation::ACTION_STATUS_CANCELLED ,
                Schema::MODIFIED      => $now ,
            ] ,
        ]) ;
    }
}
