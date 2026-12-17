<?php

namespace oihana\api\controllers\auth;

use oihana\api\enums\AuditResource;
use oihana\api\enums\RouteArgument;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\traits\inject\InjectFilterTrait;
use oihana\arango\enums\Arango;

use oihana\enums\http\HttpStatusCode;
use oihana\enums\Param;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use xyz\oihana\schema\constants\Oihana;

/**
 * Displays audit activities for any Service Account (admin-only).
 *
 * Mirrors {@see UsersActivitiesController} for the
 * `/services/{id}/activities` surface, but with a different filter
 * shape : a Service Account is mostly **manipulated** by admins
 * (created, configured, key-rotated, deleted) rather than acting on
 * its own. Filtering by `agent = service._key` would miss almost
 * everything (M2M `GET` requests are not audited). We therefore
 * filter the `audit_logs` collection by
 * `resource = "services" AND resourceId = service._key` — i.e.
 * "the trail of writes performed ON this service by humans" — which
 * matches the UX expectation of an "Activity" tab on a service
 * detail page.
 *
 * The single-row `get()` performs an extra ownership check
 * (`activity.resourceId === service._key AND activity.resource === "services"`)
 * so a misformed URL referencing an activity that belongs to another
 * resource surfaces as 404 rather than leaking another row.
 *
 * Possible future refinement :
 * once the GET 4xx audit bug is fixed, expose a complementary
 * "actions performed BY this service" view via `agent =
 * service._key`. Today this filter would yield an empty list for
 * every service.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class ServicesActivitiesController extends DocumentsController
{
    use InjectFilterTrait ;

    /**
     * Returns a single activity for a given service.
     *
     * Verifies that the activity row references the same service
     * (`resource = "services" AND resourceId = service._key`)
     * before delegating to parent.
     *
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     * @param array         $args     Route placeholders (`id`, `activityId`).
     * @param array         $init     Optional model overrides.
     *
     * @return mixed
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $serviceKey = $args[ Param::ID    ] ?? null ;
        $activityId = $args[ RouteArgument::ACTIVITY_ID ] ?? null ;

        if( !$serviceKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing service ID' ) ;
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
     * Lists activities for a given service.
     *
     * @param Request|null  $request  The PSR-7 request.
     * @param Response|null $response The PSR-7 response.
     * @param array         $args     Route placeholders (`id`).
     * @param array         $init     Optional model overrides.
     *
     * @return mixed
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $serviceKey = $args[ Param::ID ] ?? null ;

        if( !$serviceKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing service ID' ) ;
        }

        $this->injectFilter( $init , Oihana::RESOURCE    , AuditResource::SERVICES ) ;
        $this->injectFilter( $init , Oihana::RESOURCE_ID , $serviceKey ) ;

        return parent::list( $request , $response , $args , $init ) ;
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
