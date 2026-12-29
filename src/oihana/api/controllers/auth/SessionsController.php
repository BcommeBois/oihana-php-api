<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\traits\CurrentSessionTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\DocumentsController;
use oihana\exceptions\BindException;
use oihana\medias\controllers\traits\MediaPortraitTrait;
use oihana\medias\enums\MediaRelation;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;

use xyz\oihana\schema\auth\Session;

/**
 * Lists the sessions of every account : who is connected, from where, and why a session was closed.
 *
 * It only reads. A session is closed by the route of its account, `DELETE /users/{id}/sessions/{sessionId}`
 * ({@see UsersSessionsController}).
 *
 * - `current` is true on the session the request comes from : closing it signs the caller out.
 * - `user`, when the model joins it, is the person the session belongs to. {@see MediaRelation::PORTRAITS} gives them their
 *   photo, read once for the whole list. A session that no longer tells whose it is has none.
 *
 * ```php
 * new SessionsController( $container ,
 * [
 *     Arango::MODEL            => Models::SESSIONS      ,
 *     MediaRelation::PORTRAITS => MediaPortraits::class , // optional
 * ]) ;
 * ```
 *
 * @package oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
class SessionsController extends DocumentsController
{
    /**
     * Creates a new SessionsController instance.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The keys of {@see DocumentsController}, and {@see MediaRelation::PORTRAITS}.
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
        $this->initializeMediaPortraits( $container , $init ) ;
    }

    use CurrentSessionTrait ,
        MediaPortraitTrait  ;

    /**
     * Lists the sessions of every account.
     *
     * `?filter={"key":"current","val":false}` leaves the session of the caller out, as in `GET /me/sessions`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route.
     * @param array<string, mixed> $init     The options given to the model.
     *
     * @return mixed The answer.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $this->injectCurrentFilterCondition( $request , $init ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }

    /**
     * Tells the session of the caller, and gives the persons their photo, before the output.
     *
     * {@inheritDoc}
     */
    protected function outputDocuments
    (
        ?Request  $request   = null ,
        ?Response $response  = null ,
        ?array    $documents = null ,
        array     $params    = []   ,
        ?array    $options   = null
    )
    :array|object|null
    {
        if( $documents )
        {
            $this->flagCurrentSession( $request , $documents ) ;

            $this->showUsersPhotos( $documents ) ;
        }

        return parent::outputDocuments( $request , $response , $documents , $params , $options ) ;
    }

    /**
     * Gives the person of each session their photo, all of them read at once.
     *
     * The model gives a person as an array, or as an object once hydrated : an array is a copy, written back on its session.
     *
     * @param array<object> $sessions The sessions about to be shown.
     *
     * @return void
     */
    private function showUsersPhotos( array $sessions ) :void
    {
        $sessions = array_values( array_filter( $sessions , static fn( object $session ) :bool => !empty( $session->{ Session::USER } ) ) ) ;
        $users    = array_column( $sessions , Session::USER ) ;

        $this->showMediaPortraits( $users ) ;

        foreach( $sessions as $index => $session )
        {
            $session->{ Session::USER } = $users[ $index ] ;
        }
    }
}
