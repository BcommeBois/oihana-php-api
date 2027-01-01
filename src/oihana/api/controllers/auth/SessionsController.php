<?php

namespace oihana\api\controllers\auth;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\auth\SessionsClosedAlerter;
use oihana\api\auth\SessionsCloser;
use oihana\api\controllers\auth\enums\AuthResponse;
use oihana\api\controllers\auth\traits\CurrentSessionTrait;
use oihana\api\controllers\traits\BodyExtractorTrait;
use oihana\api\enums\ApiReason;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\DocumentsController;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\exceptions\BindException;
use oihana\medias\controllers\traits\MediaPortraitTrait;
use oihana\medias\enums\MediaRelation;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

use xyz\oihana\schema\auth\Session;

use function oihana\core\container\resolveDependency;

/**
 * Lists the sessions of every account : who is connected, from where, and why a session was closed. It closes all of them too,
 * after a security incident.
 *
 * One session is closed by the route of its account, `DELETE /users/{id}/sessions/{sessionId}` ({@see UsersSessionsController}).
 *
 * - `current` is true on the session the request comes from : closing it signs the caller out.
 * - `user`, when the model joins it, is the person the session belongs to. {@see MediaRelation::PORTRAITS} gives them their
 *   photo, read once for the whole list. A session that no longer tells whose it is has none.
 * - {@see self::deleteAll()} needs {@see self::CLOSER}. With {@see self::ALERTER}, the team receives an email.
 *
 * ```php
 * new SessionsController( $container ,
 * [
 *     Arango::MODEL               => Models::SESSIONS             ,
 *     MediaRelation::PORTRAITS    => MediaPortraits::class        , // optional
 *     SessionsController::CLOSER  => SessionsCloser::class        , // optional : DELETE /sessions
 *     SessionsController::ALERTER => SessionsClosedAlerter::class , // optional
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
     * @param array<string, mixed> $init      The keys of {@see DocumentsController}, {@see MediaRelation::PORTRAITS},
     *                                        {@see self::CLOSER} and {@see self::ALERTER}.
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

        $this->alerter = resolveDependency( $init[ self::ALERTER ] ?? null , $container ) ;
        $this->closer  = resolveDependency( $init[ self::CLOSER  ] ?? null , $container ) ;
    }

    use BodyExtractorTrait  ,
        CurrentSessionTrait ,
        MediaPortraitTrait  ;

    /**
     * Init key for the {@see SessionsClosedAlerter} service.
     */
    public const string ALERTER = 'alerter' ;

    /**
     * Init key for the {@see SessionsCloser} service.
     */
    public const string CLOSER = 'closer' ;

    /**
     * The field of the body that holds {@see SessionsCloser::CONFIRMATION_PHRASE}.
     */
    public const string CONFIRMATION = 'confirmation' ;

    /**
     * The seconds the sessions have to be closed in Zitadel before the answer leaves.
     */
    public const int ZITADEL_BUDGET = 20 ;

    /**
     * What tells the team that the sessions of everyone were closed ; `null` : nobody is told.
     */
    protected ?SessionsClosedAlerter $alerter = null ;

    /**
     * What closes the sessions of everyone ; `null` : {@see self::deleteAll()} fails.
     */
    protected ?SessionsCloser $closer = null ;

    /**
     * Closes the sessions of everyone, those of the highest accounts included : each person has to sign in again.
     *
     * The caller keeps the session they use, and loses their other ones. A caller without a session, as a service, keeps none.
     *
     * The body holds the phrase that confirms it, `{ "confirmation" : "REVOKE-ALL" }` : without it, `400` `confirmation_required`.
     * The answer tells how many sessions were closed (`revoked`), and how many of them are still open in Zitadel
     * (`zitadelFailed`) : these are refused here all the same.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     *
     * @return mixed The answer.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function deleteAll( ?Request $request = null , ?Response $response = null ) :mixed
    {
        if( $this->extractStringField( $request?->getParsedBody() , self::CONFIRMATION ) !== SessionsCloser::CONFIRMATION_PHRASE )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::BAD_REQUEST ,
                sprintf( 'The body must hold "%s" : "%s".' , self::CONFIRMATION , SessionsCloser::CONFIRMATION_PHRASE ) ,
                [ Output::REASON => ApiReason::CONFIRMATION_REQUIRED ]
            ) ;
        }

        if( $this->closer === null )
        {
            $this->logger?->error( 'The sessions of everyone cannot be closed : the controller has no ' . SessionsCloser::class . '.' ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to revoke sessions' ) ;
        }

        try
        {
            $token    = $request?->getAttribute( CheckJwtAuthentication::ATTR_JWT ) ;
            $issuedAt = is_object( $token ) ? ( $token->iat ?? null ) : null ;
            $closed   = $this->closer->close
            (
                keptSession       : $this->currentSessionKey( $request ) ,
                keptTokenIssuedAt : is_int( $issuedAt ) ? $issuedAt : null ,
            ) ;
        }
        catch( Throwable $exception )
        {
            $this->logger?->error( 'The sessions of everyone cannot be closed : ' . $exception->getMessage() ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Failed to revoke sessions' ) ;
        }

        $this->alerter?->onAllClosed( $closed ) ;

        $told = $this->closer->tellZitadel( $closed->sids , self::ZITADEL_BUDGET ) ;

        return $this->success( $request , $response ,
        [
            Output::MESSAGE              => 'The sessions of everyone are revoked' ,
            AuthResponse::REVOKED        => $closed->sessions ,
            AuthResponse::ZITADEL_FAILED => count( $closed->sids ) - $told ,
        ]) ;
    }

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
