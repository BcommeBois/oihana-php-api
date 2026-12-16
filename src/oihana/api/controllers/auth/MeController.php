<?php

namespace oihana\api\controllers\auth;

use ReflectionException;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\controllers\enums\Skin;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\exceptions\BindException;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\User;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use function oihana\core\container\resolveDependency;

/**
 * Returns the profile of the currently authenticated user, and lets
 * them edit their own profile via PATCH /me.
 *
 * GET resolves the user from ArangoDB using the Zitadel identifier
 * (JWT sub claim) and returns the full document including roles and
 * permissions (skin = FULL).
 *
 * PATCH validates the body against the /me-specific contract (no
 * `status` allowed, ever — anti self-disable lockout) and delegates
 * the actual write to {@see UsersController::patch()} so the Zitadel
 * `givenName` / `familyName` synchronisation, the `Rules::PROHIBITED`
 * refusal on `email`, the level-hierarchy short-circuit and the
 * Arango update flow are all reused untouched. Future per-field
 * gating (phone, avatar) will follow the same pre-validation pattern.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MeController extends Controller
{
    use CurrentUserTrait ;

    /**
     * Initialization key for the {@see UsersController} dependency.
     *
     * The PATCH /me handler delegates the heavy lifting (Zitadel sync,
     * payload validation, model write) to the existing
     * {@see UsersController::patch()} pipeline. Injected by service id
     * to keep the DI graph lazy.
     */
    public const string USERS_CONTROLLER = 'usersController' ;

    /**
     * Reference to the {@see UsersController} used by PATCH /me to
     * delegate the actual update flow.
     */
    protected ?UsersController $usersController = null ;

    /**
     * Creates a new MeController instance.
     *
     * @param Container $container
     * @param array $init
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeUsersModel( $init , $container ) ;

        $this->usersController = resolveDependency( $init[ self::USERS_CONTROLLER ] ?? null , $container ) ;
    }

    /**
     * Returns the current user profile (like /users/{id} with skin=full).
     *
     * @param Request|null $request
     * @param Response|null $response
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function get( ?Request $request = null , ?Response $response = null ) :mixed
    {
        $userId = $this->getCurrentUserId( $request ) ;

        if( !$userId )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        if( !$this->usersModel )
        {
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Users model not available' ) ;
        }

        // Field-level gating on the projection: drop `roles[]` and
        // `permissions[]` from the response when the caller lacks the
        // matching HTTP permission. We delegate the closure construction
        // to UsersController so the same resolver / enforcer wiring is
        // shared with `GET /users` and `GET /users/{id}` — see
        // docs/fr/auth/field-level-gating.md for the rationale, and
        // UsersController::authorizerForRequest() for the public proxy
        // over the protected trait method.
        $init =
        [
            Arango::KEY   => Schema::IDENTIFIER ,
            Arango::VALUE => $userId ,
            Arango::SKIN  => Skin::FULL ,
        ] ;

        $authorizer = $this->usersController?->authorizerForRequest( $request ) ;

        if ( $authorizer !== null )
        {
            $init[ Arango::AUTHORIZER ] = $authorizer ;
        }

        $user = $this->usersModel->get( $init ) ;

        if( !$user )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
        }

        return $this->success( $request , $response , $user ) ;
    }

    /**
     * Updates the currently authenticated user's profile.
     *
     * Resolves the caller's Arango _key from the JWT identifier, runs
     * the /me-specific pre-validation (rejects `status` outright — an
     * authenticated user must never be able to disable their own
     * account through any path, capability or not), then delegates to
     * {@see UsersController::patch()} which already handles:
     *
     * - Zitadel `givenName` / `familyName` synchronisation (V2 UpdateUser)
     * - `Rules::PROHIBITED` refusal on `email` → 400/422 + body.errors.email
     * - PAYLOAD whitelist filtering (drops `metadata` and any unknown field)
     * - Level-hierarchy short-circuit (`isSelf` exemption)
     * - Arango parent update + session revocation cascade if applicable
     *
     * The `status` rejection is intentionally upstream of any
     * `Capability::FIELDS` gate: granting a self-disable capability
     * would defeat the lockout-prevention invariant.
     *
     * @param Request|null  $request  The PSR-7 request object.
     * @param Response|null $response The PSR-7 response object.
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function patch( ?Request $request = null , ?Response $response = null ) :mixed
    {
        $userId = $this->getCurrentUserId( $request ) ;

        if( !$userId )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        if( !$this->usersModel || !$this->usersController )
        {
            return $this->fail
            (
                $request  ,
                $response ,
                HttpStatusCode::INTERNAL_SERVER_ERROR ,
                'MeController is not fully wired (usersModel + usersController required)'
            ) ;
        }

        $body = $request?->getParsedBody() ;

        // /me-specific pre-validation : `status` is rejected outright.
        // Detected via array_key_exists so that even an explicit
        // `status: null` is refused — the only ambiguous case left is
        // a non-array body, which the framework will reject downstream.
        if( is_array( $body ) && array_key_exists( User::STATUS , $body ) )
        {
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::UNPROCESSABLE_ENTITY ,
                details  : 'The status field is not allowed on /me' ,
                options  :
                [
                    Output::ERRORS =>
                    [
                        User::STATUS => [ 'The status field is not allowed.' ] ,
                    ] ,
                ]
            ) ;
        }

        $userKey = $this->resolveUserKey( $userId ) ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
        }

        return $this->usersController->patch
        (
            $request  ,
            $response ,
            [ Arango::ID => $userKey ]
        ) ;
    }
}
