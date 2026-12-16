<?php

namespace oihana\api\controllers\auth\traits;

use DI\Container;

use Throwable;

use oihana\api\controllers\auth\UsersInviteController;

use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use function oihana\core\container\resolveDependency;

/**
 * Auto-invitation after creation for {@see \oihana\api\controllers\auth\UsersController}.
 *
 * Keeps the optional "send an invitation right after POST /users" step out of
 * the controller body. The behaviour is opt-out : a successful creation chains
 * an invitation unless the caller sent {@see self::SEND_INVITATION_KEY} as a
 * JSON boolean `false` (or the matched Zitadel account is already active).
 *
 * Relies on the host class exposing `$this->logger`.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait UsersInvitationTrait
{
    /**
     * Body key for the optional auto-invitation flag at user creation.
     * When omitted or set to true, POST /users chains an invitation send.
     * When set to false, the user is created in a "dormant" state and an
     * admin must invite them later via POST /users/{id}/invite.
     */
    public const string SEND_INVITATION_KEY = 'sendInvitation' ;

    /**
     * Initialization key for the UsersInviteController dependency.
     * Optional ; when provided, the controller can chain an automatic
     * invitation right after a successful POST /users (see {@see SEND_INVITATION_KEY}).
     */
    public const string USERS_INVITE_CONTROLLER = 'usersInviteController' ;

    /**
     * The chained UsersInviteController (auto-invitation after POST /users).
     */
    protected ?UsersInviteController $usersInviteController = null ;

    /**
     * Resolves the chained invite controller from the init array.
     *
     * @param array $init The controller init properties.
     * @param Container $container The DI container reference.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeUsersInvite( array $init , Container $container ) :static
    {
        $this->usersInviteController = resolveDependency( $init[ self::USERS_INVITE_CONTROLLER ] ?? null , $container ) ;

        return $this ;
    }

    /**
     * Triggers an invitation for a user freshly created via POST /users.
     *
     * Failures (Zitadel down, mailer down, missing dependency) are logged
     * but never propagated: the user creation itself has already succeeded
     * and the admin can retry manually via POST /users/{id}/invite.
     *
     * @param Request|null  $request  The incoming admin request (carries the JWT context).
     * @param Response|null $response A fresh response usable as the invitation response carrier.
     * @param string        $userKey  The ArangoDB _key of the freshly created user.
     */
    private function dispatchAutoInvitation( ?Request $request , ?Response $response , string $userKey ) :void
    {
        if( !$this->usersInviteController )
        {
            return ;
        }

        try
        {
            // The invite controller reads only `redirectUrl` from the body
            // and resolves everything else from the user doc itself, so a
            // pristine empty body is enough.
            $inviteRequest = $request?->withParsedBody( [] ) ;

            $inviteResponse = $this->usersInviteController->post
            (
                $inviteRequest ,
                $response ,
                [ Arango::ID => $userKey ]
            ) ;

            if( $inviteResponse instanceof Response )
            {
                $code = $inviteResponse->getStatusCode() ;

                if( $code < HttpStatusCode::OK || $code >= HttpStatusCode::MULTIPLE_CHOICES )
                {
                    $this->logger?->warning( "Auto-invitation failed for user $userKey (HTTP $code)" ) ;
                }
            }
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Auto-invitation threw for user $userKey: " . $e->getMessage() ) ;
        }
    }
}
