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
use oihana\api\controllers\auth\traits\LevelHierarchyGuardTrait;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use org\schema\constants\Schema;

/**
 * Admin email-change endpoints — variant of {@see MeEmailController}
 * targeting an arbitrary user identified by URL.
 *
 * Routes handled:
 *
 * - **POST /users/{id}/email** — JWT, permission `users.email:update`.
 *   Triggers a change of email for the target user. Same orchestration
 *   as `POST /me/email` (Zitadel `setEmail` with `returnCode`,
 *   `pendingEmail*` columns persisted, request mail dispatched) but
 *   the target is the URL `id` rather than the JWT `sub`.
 * - **DELETE /users/{id}/email/pending** — JWT, permission
 *   `users.email:update`. Cancels an in-flight change for the target.
 *
 * Anti-hijack guard: even with the permission, an admin cannot
 * validate the change directly — the verification mail is sent to
 * the new address provided by the admin, and only the legitimate
 * user (who reads that inbox) can click the link. The audit mail
 * sent on swap to the OLD address acts as the second signal.
 *
 * The level-hierarchy guard (peer-to-peer protection) is enforced on
 * both verbs: an admin cannot mutate a target whose maximum role
 * level is greater than or equal to their own, unless they hold the
 * `users:bypass.level.hierarchy` capability.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UsersEmailController extends Controller
{
    /**
     * Creates a new UsersEmailController.
     *
     * @param Container $container
     * @param array     $init     Accepts:
     *                            - {@see self::USERS_MODEL}
     *                            - {@see EmailChangeTrait::INVITATIONS_MODEL}
     *                            - {@see EmailChangeTrait::ZITADEL_CLIENT}
     *                            - {@see EmailChangeTrait::MAILER}
     *                            - {@see EmailChangeTrait::EMAIL_CONFIG}
     *                            - {@see EmailChangeTrait::EMAIL_CHANGE_CONFIG}
     *                            - {@see LevelHierarchyGuardTrait::LEVEL_HIERARCHY_BYPASS_SUBJECT}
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
        $this->initializeEmailChange   ( $init , $container ) ;
        $this->initializeLevelHierarchy( $init ) ;
    }

    use CurrentUserTrait ,
        EmailChangeTrait ,
        LevelHierarchyGuardTrait ;

    /**
     * Handles DELETE /users/{id}/email/pending — admin cancels an
     * in-flight change for the target.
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
        $userKey = (string) ( $args[ Arango::ID ] ?? '' ) ;

        if( $userKey === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user id' ) ;
        }

        try
        {
            $target = $this->resolveLevelHierarchyTarget( $userKey ) ;

            if( ( $denied = $this->ensureLevelHierarchy( $request , $response , $target ) ) !== null )
            {
                return $denied ;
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
            $this->logger?->error( "DELETE /users/$userKey/email/pending failed: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Email cancellation failed' ) ;
        }
    }

    /**
     * Handles POST /users/{id}/email — admin requests an email change
     * for the user identified by the URL parameter.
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
        $userKey = (string) ( $args[ Arango::ID ] ?? '' ) ;

        if( $userKey === '' )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user id' ) ;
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

            // Strict role-level hierarchy guard. Self-edit through this
            // route does not exist as a distinct case (the admin would
            // pass their own _key) and the level rule short-circuits
            // any same-level peer attempt. The bypass capability is
            // honoured if granted.
            $target = $this->resolveLevelHierarchyTarget( $userKey ) ;

            if( ( $denied = $this->ensureLevelHierarchy( $request , $response , $target ) ) !== null )
            {
                return $denied ;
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
            $this->logger?->error( "POST /users/$userKey/email failed: " . $e->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Email change request failed' ) ;
        }
    }
}
