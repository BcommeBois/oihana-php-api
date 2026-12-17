<?php

namespace oihana\api\controllers\auth;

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
use org\schema\constants\Schema;

/**
 * Displays audit activities for any user (admin-only).
 *
 * Extends DocumentsController to provide full filtering, pagination,
 * sorting, and search capabilities on the audit_logs collection,
 * scoped to a specific user's activities.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class UsersActivitiesController extends DocumentsController
{
    use InjectFilterTrait ;

    /**
     * Returns a single activity for a given user.
     *
     * Verifies ownership before delegating to parent.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @param array $init
     *
     * @return mixed
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $userKey    = $args[ Param::ID    ] ?? null ;
        $activityId = $args[ RouteArgument::ACTIVITY_ID ] ?? null ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
        }

        if( $activityId )
        {
            $activity = $this->model?->get([ Arango::VALUE => $activityId ]) ;

            if( $activity && ( $activity->agent ?? null ) !== $userKey )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Activity not found for this user' ) ;
            }
        }

        // Remap activityId -> id for parent get()
        $args[ Param::ID ] = $activityId ;

        return parent::get( $request , $response , $args , $init ) ;
    }

    /**
     * Lists activities for a given user.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @param array $init
     *
     * @return mixed
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $userKey = $args[ Param::ID ] ?? null ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
        }

        $this->injectFilter( $init , Schema::AGENT , $userKey ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }
}
