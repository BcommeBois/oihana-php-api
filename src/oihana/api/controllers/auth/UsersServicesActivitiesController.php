<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\enums\AuditResource;
use oihana\api\enums\RouteArgument;
use oihana\arango\auth\traits\models\ServicesModelTrait;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\traits\inject\InjectFilterTrait;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Param;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use xyz\oihana\schema\constants\Oihana;

/**
 * Admin audit shortcut on a user's profile : list / get the
 * activities of one of his/her Service Accounts.
 *
 * Mirrors {@see ServicesActivitiesController} for the
 * `/users/{id}/services/{serviceId}/activities` surface, with a
 * double guard : the service identified by `{serviceId}` must
 * exist AND its `owner` must equal `{id}`. This keeps the
 * route a strict shortcut into the central `/services/{id}/activities`
 * — a misformed URL pointing at a service owned by another user
 * is refused as 404 rather than leaking the activity timeline.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UsersServicesActivitiesController extends DocumentsController
{
    use InjectFilterTrait  ,
        ServicesModelTrait ;

    /**
     * @param Container             $container The DI Container reference.
     * @param array<string, mixed>  $init      Init array. Recognized keys :
     *                                          {@see Arango::MODEL} (audit_logs),
     *                                          {@see self::SERVICES_MODEL}.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeServicesModel( $init , $container ) ;
    }

    /**
     * Returns a single activity for a user's service.
     *
     * Three guards : (a) the URL carries both `id` (user) and
     * `serviceId` ; (b) the service exists and is owned by the
     * user ; (c) the activity row references that exact service.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args     Route placeholders (`id`, `serviceId`, `activityId`).
     * @param array         $init     Optional model overrides.
     *
     * @return mixed
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $userKey    = $args[ Param::ID ] ?? null ;
        $serviceKey = $args[ RouteArgument::SERVICE_ID ] ?? null ;
        $activityId = $args[ RouteArgument::ACTIVITY_ID ] ?? null ;

        $deny = $this->checkOwnership( $request , $response , $userKey , $serviceKey ) ;

        if( $deny !== null )
        {
            return $deny ;
        }

        if( $activityId )
        {
            $activity = $this->model?->get([ Arango::VALUE => $activityId ]) ;

            if( $activity && ! $this->matchesService( $activity , $serviceKey ) )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Activity not found for this service' ) ;
            }
        }

        // Remap activityId -> id for parent get()
        $args[ Param::ID ] = $activityId ;

        return parent::get( $request , $response , $args , $init ) ;
    }

    /**
     * Lists activities for a user's service.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args     Route placeholders (`id`, `serviceId`).
     * @param array         $init     Optional model overrides.
     *
     * @return mixed
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $userKey    = $args[ Param::ID ] ?? null ;
        $serviceKey = $args[ RouteArgument::SERVICE_ID ] ?? null ;

        $deny = $this->checkOwnership( $request , $response , $userKey , $serviceKey ) ;

        if( $deny !== null )
        {
            return $deny ;
        }

        $this->injectFilter( $init , Oihana::RESOURCE    , AuditResource::SERVICES ) ;
        $this->injectFilter( $init , Oihana::RESOURCE_ID , $serviceKey ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }

    /**
     * Validates that `serviceKey` and `userKey` are present on the
     * URL and that the service belongs to the user. Returns a
     * pre-built fail Response on any guard failure, or `null` when
     * all checks pass.
     */
    private function checkOwnership( ?Request $request , ?Response $response , ?string $userKey , ?string $serviceKey ) :?Response
    {
        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
        }

        if( !$serviceKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing service ID' ) ;
        }

        $service = $this->servicesModel?->get([ Arango::VALUE => $serviceKey ]) ;

        if( !$service )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Service not found' ) ;
        }

        if( ( $service->owner ?? null ) !== $userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Service not found for this user' ) ;
        }

        return null ;
    }

    /**
     * Tells whether an audit row references the given service —
     * i.e. `activity.resource === "services" AND activity.resourceId === $serviceKey`.
     */
    private function matchesService( object $activity , string $serviceKey ) :bool
    {
        return ( $activity->resource ?? null ) === AuditResource::SERVICES
            && ( $activity->resourceId ?? null ) === $serviceKey ;
    }
}
