<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\enums\PasswordResetSummary;
use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\PasswordResetTrait;
use oihana\api\enums\ApiReason;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

/**
 * Self-service password-reset endpoint used by the authenticated user.
 *
 * Route handled:
 *
 * - **POST /me/password-reset** — permission `me.password-reset:create`,
 *   available to every authenticated role (including `guest`).
 *
 * Flow delegated to {@see PasswordResetTrait::performPasswordReset()}
 * with `revokeSessions: false`: Zitadel `requestPasswordResetCode`
 * (one-time code returned to the API, no Zitadel email) → SHA-256
 * persisted in `password_resets` → custom MJML email containing a
 * link to the NextJS confirm page. Active sessions are NOT revoked
 * inline — revocation happens at the actual SET step
 * ({@see PasswordResetConfirmController}) once the user clicks the
 * link and picks a new password. The caller therefore stays logged
 * in until either the link is consumed (sessions fall at SET time)
 * or the email is ignored (nothing changes). Always answers
 * **204 No Content** on success.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MePasswordResetController extends Controller
{
    use CurrentUserTrait ,
        PasswordResetTrait ;

    /**
     * Creates a new MePasswordResetController.
     *
     * @param Container $container
     * @param array     $init     Accepts the usual controller init plus:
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
     * Handles POST /me/password-reset.
     *
     * @param Request|null  $request
     * @param Response|null $response
     *
     * @return mixed 204 on success, 401 when no JWT, 404 when user not
     *               found, 502 when Zitadel refuses the reset request.
     */
    public function post
    (
        ?Request  $request  = null ,
        ?Response $response = null
    )
    :mixed
    {
        $identifier = $this->getCurrentUserId( $request ) ;

        if( !$identifier )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        try
        {
            $user = $this->usersModel?->get
            ([
                Arango::KEY   => Schema::IDENTIFIER ,
                Arango::VALUE => $identifier ,
            ]) ;

            if( !$user )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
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
            $this->logger?->error( 'Me password-reset failed: ' . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Password-reset flow failed' ) ;
        }
    }
}
