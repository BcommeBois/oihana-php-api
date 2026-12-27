<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\PasswordResetSummary;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\LevelHierarchyGuardTrait;
use oihana\api\controllers\auth\traits\PasswordResetTrait;
use oihana\api\enums\ApiReason;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

/**
 * Admin-triggered password-reset endpoint used to force-reset a user's
 * credentials.
 *
 * Route handled:
 *
 * - **POST /users/{id}/password-reset** — permission
 *   `users.password-reset:create`, restricted to admin / superadmin.
 *
 * Flow delegated to {@see PasswordResetTrait::performPasswordReset()}
 * with `revokeSessions: false`: Zitadel `requestPasswordResetCode`
 * (one-time code returned to the API, no Zitadel email) → SHA-256
 * persisted in `password_resets` → custom MJML email containing a
 * link to the NextJS confirm page. Active sessions are NOT revoked
 * inline — revocation happens at the actual SET step
 * ({@see PasswordResetConfirmController}) once the target user
 * clicks the link and picks a new password. For an immediate
 * force-kick of a compromised account, admins should use
 * `DELETE /users/{id}/sessions` instead. Same semantics as
 * {@see MePasswordResetController}, but the target user is resolved
 * from the path parameter rather than the JWT.
 *
 * ## Who may ask for it
 *
 * The permission is not enough : the caller needs a strictly higher level than
 * the target ({@see LevelHierarchyGuardTrait}), as to change the account itself.
 * A caller always resets their own password. Nobody lifts the rule : no bypass
 * is read here.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UsersPasswordResetController extends Controller
{
    use CurrentUserTrait         ,
        LevelHierarchyGuardTrait ,
        PasswordResetTrait       ;

    /**
     * Creates a new UsersPasswordResetController.
     *
     * @param Container $container
     * @param array     $init     Accepts:
     *                            - {@see self::USERS_MODEL}
     *                            - {@see PasswordResetTrait::ZITADEL_CLIENT}
     *                            - {@see PasswordResetTrait::MAILER}
     *                            - {@see PasswordResetTrait::SESSIONS_MODEL}
     *                            - {@see PasswordResetTrait::EMAIL_CONFIG}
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

        $this->initializeUsersModel    ( $init , $container ) ;
        $this->initializePasswordReset( $init , $container ) ;
    }

    /**
     * Handles POST /users/{id}/password-reset.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args   Expects the `id` placeholder (target user _key).
     *
     * @return mixed 204 on success, 400/404 on validation errors, 403 for
     *               another user of an equal or higher level, 502 when
     *               Zitadel refuses the reset request.
     */
    public function post
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []
    )
    :mixed
    {
        $userKey = $args[ Arango::ID ] ?? null ;

        if( !is_string( $userKey ) || $userKey === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
        }

        try
        {
            $user = $this->resolveLevelHierarchyTarget( $userKey ) ;

            if( !$user )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
            }

            $caller = $this->getCurrentUserId( $request ) ;
            $isSelf = $caller !== null && ( $user->identifier ?? null ) === $caller ;

            if( !$isSelf && ( $denied = $this->ensureLevelHierarchy( $request , $response , $user ) ) !== null )
            {
                return $denied ;
            }

            $summary = $this->performPasswordReset( $user , revokeSessions: false ) ;

            if( !$summary[ PasswordResetSummary::ZITADEL ] )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    HttpStatusCode::BAD_GATEWAY ,
                    'Password-reset request refused by the identity provider.' ,
                    [ Output::REASON => ApiReason::ZITADEL_REFUSED ]
                ) ;
            }

            return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( "Admin password-reset failed for user $userKey: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Password-reset flow failed' ) ;
        }
    }
}
