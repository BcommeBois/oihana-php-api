<?php

namespace oihana\api\controllers\auth;

use ReflectionException;
use Throwable;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\EmailChangeTrait;
use oihana\api\enums\EmailChangeResult;
use oihana\api\enums\SensitiveBodyField;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

/**
 * Self-service email-change endpoints for the currently authenticated
 * user, plus the public confirmation route hit from the verification
 * link.
 *
 * Routes handled:
 *
 * - **POST /me/email** — JWT, permission `me.email:update`.
 *   Requests a change for the calling user. Calls Zitadel to issue a
 *   verification code (`returnCode` discriminator), persists
 *   `pendingEmail*` columns on the Arango user, dispatches the
 *   request mail to the new address.
 * - **POST /me/email/confirm** — **public** (listed in
 *   `[auth].passthrough`). Validates the code provided in the body
 *   (along with the `userId` extracted from the link), commits the
 *   swap on Arango, aligns the username on Zitadel, dispatches the
 *   audit mail to the OLD address.
 * - **DELETE /me/email/pending** — JWT, permission `me.email:update`.
 *   Cancels an in-flight change for the calling user. Rolls back the
 *   Zitadel email and clears the `pendingEmail*` columns.
 *
 * The whole orchestration lives in {@see EmailChangeTrait} so
 * {@see UsersEmailController} (admin variant) can reuse it untouched.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MeEmailController extends Controller
{
    use CurrentUserTrait ,
        EmailChangeTrait ;

    /**
     * Creates a new MeEmailController.
     *
     * @param Container $container
     * @param array     $init     Accepts:
     *                            - {@see self::USERS_MODEL}
     *                            - {@see EmailChangeTrait::INVITATIONS_MODEL}
     *                            - {@see EmailChangeTrait::ZITADEL_CLIENT}
     *                            - {@see EmailChangeTrait::MAILER}
     *                            - {@see EmailChangeTrait::EMAIL_CONFIG}
     *                            - {@see EmailChangeTrait::EMAIL_CHANGE_CONFIG}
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

        $this->initializeUsersModel ( $init , $container ) ;
        $this->initializeEmailChange( $init , $container ) ;
    }

    /**
     * Handles DELETE /me/email/pending — cancel a pending change.
     */
    public function delete( ?Request $request = null , ?Response $response = null ) :mixed
    {
        $identifier = $this->getCurrentUserId( $request ) ;

        if( !$identifier )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        try
        {
            $userKey = $this->resolveUserKey( $identifier ) ;

            if( !$userKey )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
            }

            $result = $this->cancelEmailChange( $userKey ) ;

            if( !( $result[ EmailChangeResult::OK ] ?? false ) )
            {
                return $this->emailChangeFail( $request , $response , $result ) ;
            }

            return $this->success( $request , $response , $this->summariseUserForResponse( $result[ EmailChangeResult::USER ] ?? null ) ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( 'DELETE /me/email/pending failed: ' . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Email cancellation failed' ) ;
        }
    }

    /**
     * Handles POST /me/email — request a change of email.
     */
    public function post( ?Request $request = null , ?Response $response = null ) :mixed
    {
        $identifier = $this->getCurrentUserId( $request ) ;

        if( !$identifier )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        try
        {
            $body  = $request?->getParsedBody() ;
            $email = is_array( $body ) ? (string) ( $body[ Schema::EMAIL ] ?? '' ) : '' ;

            if( $email === '' )
            {
                return $this->fail
                (
                    $request ,
                    $response ,
                    HttpStatusCode::UNPROCESSABLE_ENTITY ,
                    'The email field is required.' ,
                    [ Output::ERRORS => [ Schema::EMAIL => [ 'The email field is required.' ] ] ]
                ) ;
            }

            $userKey = $this->resolveUserKey( $identifier ) ;

            if( !$userKey )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
            }

            $result = $this->applyEmailChange( $userKey , $email ) ;

            if( !( $result[ EmailChangeResult::OK ] ?? false ) )
            {
                return $this->emailChangeFail( $request , $response , $result ) ;
            }

            return $this->success( $request , $response , $this->summariseUserForResponse( $result[ EmailChangeResult::USER ] ?? null ) ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( 'POST /me/email failed: ' . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Email change request failed' ) ;
        }
    }

    /**
     * Handles POST /me/email/confirm — public confirm endpoint.
     */
    public function postConfirm( ?Request $request = null , ?Response $response = null ) :mixed
    {
        try
        {
            $body   = $request?->getParsedBody() ;
            $userId = is_array( $body ) ? (string) ( $body[ Oihana::USER_ID ] ?? '' ) : '' ;
            $code   = is_array( $body ) ? (string) ( $body[ SensitiveBodyField::CODE ] ?? '' ) : '' ;

            $result = $this->confirmEmailChange( $userId , $code ) ;

            if( !( $result[ EmailChangeResult::OK ] ?? false ) )
            {
                return $this->emailChangeFail( $request , $response , $result ) ;
            }

            $user = $result[ EmailChangeResult::USER ] ?? null ;

            // Minimal body — the route is public, do not leak profile.
            return $this->success
            (
                $request ,
                $response ,
                [ Schema::EMAIL => (string) ( $user->email ?? '' ) ]
            ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( 'POST /me/email/confirm failed: ' . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Email confirmation failed' ) ;
        }
    }
}
