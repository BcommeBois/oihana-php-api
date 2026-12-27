<?php

namespace oihana\api\controllers\auth;

use ReflectionException;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\controllers\enums\ControllerParam;
use oihana\controllers\enums\Skin;
use oihana\controllers\traits\prepare\PrepareSkin;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\exceptions\BindException;
use oihana\exceptions\http\Error400;
use oihana\medias\controllers\traits\MediaHeldTrait;
use oihana\medias\controllers\traits\MediaPortraitTrait;
use oihana\medias\enums\MediaRelation;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\Oihana;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use function oihana\core\accessors\getKeyValue;
use function oihana\core\accessors\setKeyValue;
use function oihana\core\container\resolveDependency;

/**
 * Returns the profile of the currently authenticated user, and lets
 * them edit their own profile via PATCH /me.
 *
 * GET resolves the user from ArangoDB using the Zitadel identifier
 * (JWT sub claim) and returns the full document including roles and
 * permissions (skin = FULL).
 *
 * An application may ask for `/me` at each page, and a role may hold hundreds of
 * permissions : {@see ControllerParam::SKIN_DEFAULT} names a lighter skin to read
 * the account with. {@see ControllerParam::SKINS} lists the skins the request may
 * ask for (`?skin=full`) ; without this list the request never chooses, so that no
 * skin kept for the server is ever served.
 *
 * With a base role ({@see self::BASE_ROLE}), the role every other role inherits
 * from, GET tells in `inheritedPermissions` what it gives the caller beyond his
 * own permissions and those of his roles : the graph does not show them, and a
 * client that builds its menu from `roles[].permissions` would hide them.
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
    use CurrentUserTrait   ,
        MediaHeldTrait     ,
        MediaPortraitTrait ,
        PrepareSkin        ,
        RolesModelTrait    ;

    /**
     * Initialization key for the name of the role every other role inherits
     * from. Empty by default : `inheritedPermissions` is not told, nor is it
     * without {@see self::ROLES_MODEL}, the model that reads this role.
     */
    public const string BASE_ROLE = 'baseRole' ;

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
     * The name of the role every other role inherits from ; empty, none.
     */
    protected string $baseRole = '' ;

    /**
     * Reference to the {@see UsersController} used by PATCH /me to
     * delegate the actual update flow.
     */
    protected ?UsersController $usersController = null ;

    /**
     * Creates a new MeController instance.
     *
     * @param Container $container
     * @param array     $init Supports the models of the users and of the roles, {@see self::BASE_ROLE},
     *                        {@see self::USERS_CONTROLLER}, {@see ControllerParam::SKIN_DEFAULT}: the skin
     *                        the user is read with (optional, FULL), {@see ControllerParam::SKINS}: those the
     *                        request may ask for (optional, none), and {@see MediaRelation::HELD} with
     *                        {@see MediaRelation::HELD_READER}: the media of the records held (optional), and
     *                        {@see MediaRelation::PORTRAITS}: the photo of the user (optional)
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

        $this->initializeRolesModel    ( $init , $container ) ;
        $this->initializeUsersModel    ( $init , $container ) ;
        $this->initializeMediaHeld     ( $container , $init ) ;
        $this->initializeMediaPortraits( $container , $init ) ;
        $this->initializeSkins         ( $init ) ;

        $baseRole = $init[ self::BASE_ROLE ] ?? null ;

        $this->baseRole        = is_string( $baseRole ) ? $baseRole : '' ;
        $this->usersController = resolveDependency( $init[ self::USERS_CONTROLLER ] ?? null , $container ) ;
    }

    /**
     * Returns the current user profile (like /users/{id} with skin=full, unless the definition names another skin).
     *
     * @param Request|null $request
     * @param Response|null $response
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws Error400 If the `skin` parameter holds several values (`?skin[]=…`).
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

        $skin = $this->prepareListedSkin( $request , Skin::FULL ) ;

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
            Arango::SKIN  => $skin ,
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

        $inherited = $this->inheritedPermissions( $user , $skin ) ;

        if( $inherited !== null )
        {
            $user = setKeyValue( $user , User::INHERITED_PERMISSIONS , $inherited ) ;
        }

        $this->showMediaHeld( $request , $user ) ;
        $this->showMediaPortraits( $user ) ;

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

    /**
     * Returns the permissions the base role gives a user, beyond those he and his roles hold on their own.
     *
     * The inheritance goes through a role : a user without any inherits nothing. When the user is read without
     * roles — the caller may not read them, for example —, what they inherit is not told either.
     *
     * @param object $user The user, read with his roles, their permissions and his own.
     * @param string $skin The skin the user was read with : the base role is read with the same one, so that every
     *                     permission of the answer has the same fields.
     *
     * @return list<mixed>|null The permissions ; null when the inheritance is not told.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function inheritedPermissions( object $user , string $skin ) :?array
    {
        $roles = $user->{ User::ROLES } ?? null ;

        if( $this->baseRole === '' || $this->rolesModel === null || !is_array( $roles ) )
        {
            return null ;
        }

        if( $roles === [] )
        {
            return [] ;
        }

        // Read without the authorizer of the caller : these permissions are his own, not those of a role he looks at.
        $base = $this->rolesModel->get
        ([
            Arango::KEY   => Schema::NAME ,
            Arango::VALUE => $this->baseRole ,
            Arango::SKIN  => $skin ,
        ]) ;

        if( $base === null )
        {
            $this->warning( "GET /me does not tell the inherited permissions : the base role \"$this->baseRole\" is not found." ) ;
            return null ;
        }

        $held = self::subjectsOf( $user->{ User::PERMISSIONS } ?? null ) ;

        foreach( $roles as $role )
        {
            $held = [ ...$held , ...self::subjectsOf( is_array( $role ) || is_object( $role ) ? getKeyValue( $role , User::PERMISSIONS ) : null ) ] ;
        }

        $permissions = $base->{ User::PERMISSIONS } ?? null ;

        return array_values( array_filter
        (
            is_array( $permissions ) ? $permissions : [] ,
            fn( mixed $permission ) :bool => array_diff( self::subjectsOf( [ $permission ] ) , $held ) !== []
        ) ) ;
    }

    /**
     * Returns the subjects of a list of permissions, each an object or an array.
     *
     * @param mixed $permissions The permissions ; anything but a list has no subject.
     *
     * @return list<string>
     */
    private static function subjectsOf( mixed $permissions ) :array
    {
        $subjects = [] ;

        foreach( is_array( $permissions ) ? $permissions : [] as $permission )
        {
            $subject = is_array( $permission ) || is_object( $permission ) ? getKeyValue( $permission , Oihana::SUBJECT ) : null ;

            if( is_string( $subject ) )
            {
                $subjects[] = $subject ;
            }
        }

        return $subjects ;
    }
}
