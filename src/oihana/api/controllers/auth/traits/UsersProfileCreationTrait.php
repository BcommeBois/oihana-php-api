<?php

namespace oihana\api\controllers\auth\traits;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\clients\exceptions\enums\ErrorCode;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;
use Throwable;

use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\exceptions\http\Error409;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use org\schema\constants\Schema;

use function oihana\core\container\resolveDependency;

/**
 * Profile-based user creation for {@see \oihana\api\controllers\auth\UsersController}.
 *
 * Groups the `POST /users` profile path : resolving a `UserProfile` and its
 * `owner` person ({@see self::resolveProfile()}), and attaching the resulting
 * business identity ({@see self::attachIdentity()}). The profile drives the
 * auth role (validated by the controller's existing role-level guard) ; the
 * owner is linked through the `user_has_identity` edge.
 *
 * Relies on the host class exposing the inherited `fail()` responder and its
 * `$logger`.
 *
 * @package oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
trait UsersProfileCreationTrait
{
    /**
     * Body key for a profile-based creation : the `UserProfile` `_key` whose
     * role + expected person type drive the creation. Goes together with
     * {@see self::OWNER_KEY}.
     */
    public const string PROFILE_KEY = 'profile' ;

    /**
     * Body key for the person (`people` `_key`) to link as the account's
     * business identity in a profile-based creation. Goes together with
     * {@see self::PROFILE_KEY}.
     */
    public const string OWNER_KEY = 'owner' ;

    /**
     * Initialization key for the user profiles Documents model (resolves the
     * profile in a profile-based creation).
     */
    public const string USER_PROFILES_MODEL = 'userProfilesModel' ;

    /**
     * Initialization key for the people Documents model (validates the owner's
     * type in a profile-based creation).
     */
    public const string PEOPLE_MODEL = 'peopleModel' ;

    /**
     * Initialization key for the `user_has_identity` Edges (attaches the
     * business identity in a profile-based creation).
     */
    public const string USER_HAS_IDENTITY = 'userHasIdentity' ;

    /**
     * The user profiles model — resolves a profile in a profile-based creation.
     */
    protected ?Documents $userProfilesModel = null ;

    /**
     * The people model — validates the owner's type in a profile-based creation.
     */
    protected ?Documents $peopleModel = null ;

    /**
     * The `user_has_identity` edges — attaches the business identity.
     */
    protected ?Edges $userHasIdentity = null ;

    /**
     * Resolves the profile-creation dependencies from the init array.
     *
     * @param array $init The controller init properties.
     * @param Container $container The DI container reference.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeUsersProfileCreation( array $init , Container $container ) :static
    {
        $this->userProfilesModel = resolveDependency( $init[ self::USER_PROFILES_MODEL ] ?? null , $container ) ;
        $this->peopleModel       = resolveDependency( $init[ self::PEOPLE_MODEL       ] ?? null , $container ) ;
        $this->userHasIdentity   = resolveDependency( $init[ self::USER_HAS_IDENTITY   ] ?? null , $container ) ;

        return $this ;
    }

    /**
     * Attaches the business identity (`user_has_identity` edge) of a
     * profile-based creation, linking the account to the `owner` person. A
     * missing edge model is a no-op.
     *
     * The owner was free when the creation began ({@see self::failWhenOwnerIsTaken()}) :
     * a link refused here means that another request took them meanwhile. The
     * account is already made, in Zitadel too, so it stays, without identity :
     * the answer shows it, and the log tells why.
     *
     * @param string $userKey The created user `_key`.
     * @param string $ownerKey The linked person `_key`.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    private function attachIdentity( string $userKey , string $ownerKey ) :void
    {
        if( !$this->userHasIdentity )
        {
            return ;
        }

        try
        {
            $this->userHasIdentity->insertEdge( $userKey , $ownerKey ) ;
        }
        catch( Error409 | ArangoException $e )
        {
            if( $e instanceof ArangoException && $e->errorNum !== ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED )
            {
                throw $e ;
            }

            $this->logger?->warning( "POST /users: the person \"$ownerKey\" was linked to an account meanwhile — the account \"$userKey\" is created without identity." ) ;
        }
    }

    /**
     * Refuses a profile-based creation whose `owner` is already the identity
     * of another account : a person belongs to one account only. Comes before
     * anything is created, in Zitadel or here.
     *
     * @param string|null   $ownerKey The linked person `_key`, or null on a regular creation.
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     *
     * @return Response|null The 409, or null when the person is free.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function failWhenOwnerIsTaken( ?string $ownerKey , ?Request $request , ?Response $response ) :?Response
    {
        if( $ownerKey === null || $this->userHasIdentity?->existEdgeTo( $ownerKey ) !== true )
        {
            return null ;
        }

        return $this->fail
        (
            request  : $request ,
            response : $response ,
            code     : HttpStatusCode::CONFLICT ,
            details  : "Owner \"$ownerKey\" is already the identity of another account." ,
            options  : [ Output::REASON => ApiReason::IDENTITY_ALREADY_TAKEN ]
        ) ;
    }

    /**
     * Resolves a profile-based creation from the request body.
     *
     * When the body carries neither `profile` nor `owner`, returns
     * `[ null , null , null ]` (a regular creation). When only one of the two
     * is present, returns a 422 (they go together). Otherwise resolves the
     * profile, validates that `owner` exists and matches the profile's
     * `expectedType`, and returns `[ [ roleKey ] , ownerKey , null ]` — the
     * role to assign (driven by the profile) and the person to link.
     *
     * @param mixed         $body     The parsed request body.
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     *
     * @return array{0: array<string>|null, 1: string|null, 2: Response|null}
     *         `[ $roleKeys , $ownerKey , $error ]`.
     *
     * @throws Throwable
     */
    private function resolveProfile( mixed $body , ?Request $request , ?Response $response ) :array
    {
        $body       = is_array( $body ) ? $body : [] ;
        $profileKey = $body[ self::PROFILE_KEY ] ?? null ;
        $ownerKey   = $body[ self::OWNER_KEY   ] ?? null ;

        $hasProfile = is_string( $profileKey ) && $profileKey !== '' ;
        $hasOwner   = is_string( $ownerKey   ) && $ownerKey   !== '' ;

        if( !$hasProfile && !$hasOwner )
        {
            return [ null , null , null ] ; // regular creation
        }

        if( $hasProfile !== $hasOwner )
        {
            return [ null , null , $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::UNPROCESSABLE_ENTITY ,
                details  : '"profile" and "owner" must be provided together.' ,
                options  : [ Output::REASON => ApiReason::PROFILE_OWNER_REQUIRED ]
            ) ] ;
        }

        $profile = $this->userProfilesModel?->get([ Arango::VALUE => $profileKey ]) ;

        if( !$profile )
        {
            return [ null , null , $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::UNPROCESSABLE_ENTITY ,
                details  : "Profile \"$profileKey\" not found." ,
                options  : [ Output::REASON => ApiReason::PROFILE_UNKNOWN ]
            ) ] ;
        }

        // `Models::USER_PROFILES` projects `role` through a JOIN (+ HYDRATE
        // alter), so a profile whose role resolves to a real document comes
        // back as the joined Role object/list, not the scalar `_key` the
        // assignment pipeline expects. Recover the role `_key`.
        $role         = $this->resolveProfileRoleKey( $profile->role ?? null ) ;
        $expectedType = $profile->expectedType ?? null ;

        if( !is_string( $role ) || $role === '' )
        {
            return [ null , null , $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::UNPROCESSABLE_ENTITY ,
                details  : "Profile \"$profileKey\" has no role to assign." ,
                options  : [ Output::REASON => ApiReason::PROFILE_WITHOUT_ROLE ]
            ) ] ;
        }

        $person = $this->peopleModel?->get([ Arango::VALUE => $ownerKey ]) ;

        if( !$person )
        {
            return [ null , null , $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::UNPROCESSABLE_ENTITY ,
                details  : "Owner \"$ownerKey\" not found." ,
                options  : [ Output::REASON => ApiReason::PROFILE_OWNER_UNKNOWN ]
            ) ] ;
        }

        if( is_string( $expectedType ) && $expectedType !== '' && ( $person->additionalType ?? null ) !== $expectedType )
        {
            return [ null , null , $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::UNPROCESSABLE_ENTITY ,
                details  : "Owner \"$ownerKey\" is not a \"$expectedType\"." ,
                options  : [ Output::REASON => ApiReason::PROFILE_OWNER_MISMATCH , ApiRefusalField::EXPECTED_TYPE => $expectedType ]
            ) ] ;
        }

        return [ [ $role ] , $ownerKey , null ] ;
    }

    /**
     * Normalizes a profile `role` to its scalar role `_key`.
     *
     * The profiles model joins + hydrates `role` (the stored role `_key` is
     * resolved to its Role document), so depending on whether the join matched
     * the value comes back as : the raw `_key` string (no match), a single
     * Role object, or a one-element list. This collapses all three to the
     * role `_key`, or `null` when none can be recovered.
     *
     * @param mixed $role The `role` value as projected by the profiles model.
     *
     * @return string|null The role `_key`, or `null`.
     */
    private function resolveProfileRoleKey( mixed $role ) :?string
    {
        if( is_string( $role ) )
        {
            return $role !== '' ? $role : null ;
        }

        if( is_array( $role ) )
        {
            $role = $role[ 0 ] ?? null ;
        }

        if( is_object( $role ) )
        {
            $key = $role->_key ?? null ;
            return is_string( $key ) && $key !== '' ? $key : null ;
        }

        if( is_array( $role ) )
        {
            $key = $role[ Schema::_KEY ] ?? null ;
            return is_string( $key ) && $key !== '' ? $key : null ;
        }

        return null ;
    }
}
