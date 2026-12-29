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
use oihana\enums\Param;

use oihana\exceptions\BindException;
use oihana\exceptions\ValidationException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use org\schema\constants\Schema;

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
     * Verifies ownership before delegating to parent : an activity of another
     * agent is answered 404, as an unknown one.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @param array $init
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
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

        $activityId = $args[ Param::ID ] ?? null ;

        if( $activityId )
        {
            $activity = $this->model?->get([ Arango::VALUE => $activityId ]) ;

            // The activity of someone else is answered as an unknown one : a
            // different answer would tell the caller that the id exists.
            if( !$activity || ( $activity->agent ?? null ) !== $userKey )
            {
                return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND , 'Activity not found' ) ;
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
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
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

        $this->injectFilter( $init , Schema::AGENT , $userKey ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }

    /**
     * Reads the activities of the caller without the authorizer : what they sent is theirs, even when the model keeps it for
     * those who hold a permission ({@see \oihana\arango\enums\Field::REQUIRES}). Both reads are scoped to the caller first.
     *
     * @param Request|null         $request The request of the caller.
     * @param array<string, mixed> $init    What the model is called with. An authorizer already there is kept.
     *
     * @return void
     */
    protected function beforeModelCall( ?Request $request , array &$init ) :void
    {
        $init += [ Arango::AUTHORIZER => null ] ;

        parent::beforeModelCall( $request , $init ) ;
    }
}
