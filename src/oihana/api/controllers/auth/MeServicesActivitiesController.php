<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\enums\ApiReason;
use oihana\api\enums\AuditResource;
use oihana\api\enums\RouteArgument;
use oihana\arango\auth\traits\models\ServicesModelTrait;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\traits\inject\InjectFilterTrait;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\enums\Param;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use xyz\oihana\schema\constants\Oihana;

/**
 * Self-service audit activities for the current user's own Service
 * Accounts.
 *
 * Mirrors {@see ServicesActivitiesController} for the
 * `/me/services/{id}/activities` surface, with an extra ownership
 * gate : the service identified by the URL must belong to the
 * authenticated user (`service.owner === currentUserKey`) before
 * the audit_logs are surfaced. Without this gate, a leaked / shared
 * URL would expose another caller's activity timeline.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MeServicesActivitiesController extends DocumentsController
{
    use CurrentUserTrait    ,
        InjectFilterTrait   ,
        ServicesModelTrait  ;

    /**
     * @param Container             $container The DI Container reference.
     * @param array<string, mixed>  $init      Init array. Recognized keys :
     *                                          {@see Arango::MODEL} (audit_logs),
     *                                          {@see self::USERS_MODEL},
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

        $this->initializeUsersModel( $init , $container ) ;

        $this->initializeServicesModel( $init , $container ) ;
    }

    /**
     * Returns a single activity for one of the current user's services.
     *
     * Two guards : (a) the service belongs to the caller ;
     * (b) the activity row references that exact service.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args     Route placeholders (`id`, `activityId`).
     * @param array         $init     Optional model overrides.
     *
     * @return mixed
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $serviceKey = $args[ Param::ID    ] ?? null ;
        $activityId = $args[ RouteArgument::ACTIVITY_ID ] ?? null ;

        $deny = $this->checkOwnership( $request , $response , $serviceKey ) ;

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
     * Lists activities for one of the current user's services.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param array         $args     Route placeholders (`id`).
     * @param array         $init     Optional model overrides.
     *
     * @return mixed
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $serviceKey = $args[ Param::ID ] ?? null ;

        $deny = $this->checkOwnership( $request , $response , $serviceKey ) ;

        if( $deny !== null )
        {
            return $deny ;
        }

        $this->injectFilter( $init , Oihana::RESOURCE    , AuditResource::SERVICES ) ;
        $this->injectFilter( $init , Oihana::RESOURCE_ID , $serviceKey ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }

    /**
     * Validates that `service._key === $serviceKey` and that the
     * service owner matches the authenticated caller. Returns a
     * pre-built fail Response on any guard failure, or `null` when
     * all checks pass (the caller proceeds to delegate to parent).
     */
    private function checkOwnership( ?Request $request , ?Response $response , ?string $serviceKey ) :?Response
    {
        if( !$serviceKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing service ID' ) ;
        }

        $userId  = $this->getCurrentUserId( $request ) ;
        $userKey = $userId ? $this->resolveUserKey( $userId ) : null ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'User not found' ) ;
        }

        $service = $this->servicesModel?->get([ Arango::VALUE => $serviceKey ]) ;

        if( !$service )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Service not found' ) ;
        }

        if( ( $service->owner ?? null ) !== $userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'This service does not belong to you' , [ Output::REASON => ApiReason::SERVICE_NOT_OWNED ] ) ;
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
