<?php

namespace oihana\api\controllers\auth\webhooks ;

use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\auth\LoginAlerter ;
use oihana\api\controllers\auth\enums\PasswordLogField ;
use oihana\api\controllers\auth\enums\PasswordLogOutcome ;
use oihana\api\controllers\auth\webhooks\traits\ZitadelWebhookTrait ;
use oihana\api\middlewares\ClientIp ;
use oihana\api\webhooks\enums\SignatureVerificationResult ;
use oihana\api\webhooks\enums\ZitadelEventType ;
use oihana\api\webhooks\ZitadelEvent ;

use oihana\controllers\Controller ;
use oihana\enums\http\HttpStatusCode ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\core\container\resolveDependency ;

/**
 * Receives the wrong passwords and the locked accounts of Zitadel, and hands them to {@see LoginAlerter}.
 *
 * Zitadel signs each Target with its own secret : an application declares one route and one instance for each event, with the
 * verifier of that Target. The type of the event says what to do, not the route.
 *
 * | Answer | When                                                                                   |
 * |--------|----------------------------------------------------------------------------------------|
 * | `200`  | the event was handled, was already handled, or is of a type that is not followed here  |
 * | `400`  | the body cannot be read, or names no account                                           |
 * | `401`  | the signature is missing, wrong or too old                                             |
 * | `500`  | the event could not be handled ; it is given back, and a new delivery is handled       |
 *
 * The answer has no body : the reason of a refusal is in the logs of the server.
 *
 * @package oihana\api\controllers\auth\webhooks
 * @author  Marc Alcaraz
 */
class ZitadelLoginAlertWebhookController extends Controller
{
    use ZitadelWebhookTrait ;

    /**
     * Creates the receiver.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options : {@see self::IDEMPOTENCY}, {@see self::LOGIN_ALERTER} and
     *                                        {@see self::SIGNATURE_VERIFIER}.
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

        $this->initializeZitadelWebhook( $init , $container ) ;

        $this->loginAlerter = resolveDependency( $init[ self::LOGIN_ALERTER ] ?? null , $container ) ;
    }

    /**
     * The name of the lines this receiver writes in the logs of the server.
     */
    public const string LOG_EVENT = 'webhook.zitadel.login_alert' ;

    /**
     * Init key for the {@see LoginAlerter} service.
     */
    public const string LOGIN_ALERTER = 'loginAlerter' ;

    /**
     * The outcome of an event whose type is not followed here.
     */
    public const string OUTCOME_IGNORED = 'ignored' ;

    /**
     * What counts, traces and sends ; `null` : every event is ignored.
     */
    protected ?LoginAlerter $loginAlerter = null ;

    /**
     * Receives an event.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     *
     * @return Response|null The response, without a body.
     */
    public function post( ?Request $request = null , ?Response $response = null ) :?Response
    {
        $start = microtime( true ) ;

        if( $request === null || $response === null )
        {
            return $response?->withStatus( HttpStatusCode::INTERNAL_SERVER_ERROR ) ;
        }

        $rawBody      = $this->readRawBody( $request ) ;
        $verification = $this->verifySignature( $request , $rawBody ) ;

        if( $verification !== SignatureVerificationResult::VALID )
        {
            $this->logOutcome( $request , null , PasswordLogOutcome::SIGNATURE_PREFIX . $verification , $start ) ;
            return $response->withStatus( HttpStatusCode::UNAUTHORIZED ) ;
        }

        $event = ZitadelEvent::fromBody( $rawBody ) ;

        if( $event === null )
        {
            $this->logOutcome( $request , null , PasswordLogOutcome::MALFORMED_PAYLOAD , $start ) ;
            return $response->withStatus( HttpStatusCode::BAD_REQUEST ) ;
        }

        try
        {
            $outcome = $this->reserveEvent( $event ) ? $this->handle( $event ) : PasswordLogOutcome::DUPLICATE ;

            $this->logOutcome( $request , $event , $outcome , $start ) ;

            return $response->withStatus( HttpStatusCode::OK ) ;
        }
        catch( Throwable $exception )
        {
            $this->releaseEvent( $event ) ;

            $this->logger?->error( 'Zitadel login-alert webhook failed: ' . $exception->getMessage() ) ;
            $this->logOutcome( $request , $event , PasswordLogOutcome::ERROR , $start ) ;

            return $response->withStatus( HttpStatusCode::INTERNAL_SERVER_ERROR ) ;
        }
    }

    /**
     * Hands an event to the alerter, by its type.
     *
     * @param ZitadelEvent $event The event.
     *
     * @return string What was done.
     */
    private function handle( ZitadelEvent $event ) :string
    {
        return match( $event->type )
        {
            ZitadelEventType::PASSWORD_CHECK_FAILED => $this->loginAlerter?->onPasswordFailed( $event ) ,
            ZitadelEventType::USER_LOCKED           => $this->loginAlerter?->onAccountLocked( $event ) ,
            default                                 => null ,
        }
        ?? self::OUTCOME_IGNORED ;
    }

    /**
     * Writes a line in the logs of the server.
     *
     * @param Request           $request The request.
     * @param ZitadelEvent|null $event   The event, if it was read.
     * @param string            $outcome How it ended.
     * @param float             $start   When the request began.
     *
     * @return void
     */
    private function logOutcome( Request $request , ?ZitadelEvent $event , string $outcome , float $start ) :void
    {
        $this->logger?->info
        (
            self::LOG_EVENT ,
            [
                PasswordLogField::EVENT        => self::LOG_EVENT ,
                PasswordLogField::IP           => ClientIp::from( $request ) ,
                PasswordLogField::EVENT_ID     => $event?->id ,
                PasswordLogField::EVENT_TYPE   => $event?->type ,
                PasswordLogField::AGGREGATE_ID => $event?->aggregateId ,
                PasswordLogField::OUTCOME      => $outcome ,
                PasswordLogField::DURATION_MS  => (int) round( ( microtime( true ) - $start ) * 1000 ) ,
            ]
        ) ;
    }
}
