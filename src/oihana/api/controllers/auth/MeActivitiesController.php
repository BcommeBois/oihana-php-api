<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\enums\Arango;
use oihana\arango\controllers\traits\inject\InjectFilterTrait;
use oihana\enums\http\HttpStatusCode;

use oihana\exceptions\BindException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;

/**
 * Displays audit activities for the currently authenticated user.
 *
 * Extends DocumentsController to provide full filtering, pagination,
 * sorting, and search capabilities on the audit_logs collection,
 * scoped to the current user's activities only.
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class MeActivitiesController extends DocumentsController
{
    use CurrentUserTrait ,
        InjectFilterTrait ;

    /**
     * Creates a new MeActivitiesController instance.
     *
     * @param Container $container
     * @param array     $init Supports all DocumentsController keys + {@see self::USERS_MODEL}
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

        $this->initializeUsersModel( $init , $container ) ;
    }

    /**
     * Returns a single activity for the current user.
     *
     * Verifies ownership before delegating to parent.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @param array $init
     *
     * @return mixed
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws ArangoException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $userId = $this->getCurrentUserId( $request ) ;

        if( !$userId )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        $userKey = $this->resolveUserKey( $userId ) ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
        }

        $activityId = $args[ 'id' ] ?? null ;

        if( $activityId )
        {
            $activity = $this->model?->get([ Arango::VALUE => $activityId ]) ;

            if( $activity && ( $activity->agent ?? null ) !== $userKey )
            {
                return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , 'Access denied' ) ;
            }
        }

        return parent::get( $request , $response , $args , $init ) ;
    }

    /**
     * Lists activities for the current user.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @param array $init
     *
     * @return mixed
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ArangoException
     * @throws BindException
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $userId = $this->getCurrentUserId( $request ) ;

        if( !$userId )
        {
            return $this->fail( $request , $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
        }

        $userKey = $this->resolveUserKey( $userId ) ;

        if( !$userKey )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
        }

        $this->injectFilter( $init , 'agent' , $userKey ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }
}
