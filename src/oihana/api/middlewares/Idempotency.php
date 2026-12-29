<?php

namespace oihana\api\middlewares ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;

use ReflectionException ;
use Throwable ;

use Slim\Psr7\Response ;

use oihana\api\enums\ApiReason ;
use oihana\controllers\Controller ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\middleware\enums\IdempotencyOption ;
use oihana\middleware\enums\IdempotencyOutcome ;
use oihana\middleware\idempotency\IdempotencyDecision ;
use oihana\middleware\idempotency\IdempotencyStore ;

use function oihana\api\helpers\routing\matchPathPattern ;
use function oihana\middleware\helpers\idempotency\beginIdempotency ;
use function oihana\middleware\helpers\idempotency\completeIdempotency ;
use function oihana\middleware\helpers\idempotency\respondIdempotentReplay ;

/**
 * Guards the authenticated writes carrying an `Idempotency-Key` header : a replay of the key
 * gets the first answer again, marked `Idempotent-Replayed: true`, instead of running the
 * action a second time.
 *
 * A client that never received the answer — the connection dropped after the API stored the
 * record — sends the same request again with the same key. The decision, the fingerprint of
 * the body and the kept response come from the `oihana/php-middleware` helpers
 * ({@see beginIdempotency()}, {@see completeIdempotency()}, {@see respondIdempotentReplay()}) ;
 * this middleware reads the account, translates the refusals into the error format of the API
 * and keeps the response in the store.
 *
 * - The key belongs to the account (`RequestAttribute::USER_ID`, the `sub` of the token), the
 *   method and the path : two accounts never share a key.
 * - 🚨 A request **without** an authenticated account passes untouched : a key without an
 *   account would be shared by every anonymous caller, and no public route is replayed by a
 *   client queue.
 * - A write without the header passes untouched too, unless its path is listed in
 *   {@see self::REQUIRED_PATHS} (`400 idempotency_key_missing`).
 * - A path listed in {@see self::EXCLUDED_PATHS} passes untouched, with or without the header : nothing of the request nor of
 *   its response is kept. It is for the routes whose answer must not lie in the base, as the data of a person.
 * - Refusals : `400 idempotency_key_invalid`, `422 idempotency_key_reused`, `429
 *   idempotency_key_in_use` with `Retry-After`.
 * - When the action throws, the key is released : the replay runs it again.
 * - When the response cannot be kept (the store fails after the action succeeded), the
 *   response is still returned and an error is logged : answering an error would make the
 *   client retry an action that already ran.
 *
 * Its place in the stack — inside `Authorized`, so a replay goes through the token and the
 * permissions again and a `401` / `403` never touches the store — is declared by
 * {@see \oihana\api\init\applicationMiddlewares()}.
 *
 * Kill switch : set {@see self::ENABLED} to `false` to let every request through.
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class Idempotency extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new Idempotency middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init      Supports :
     *                                        - {@see self::ENABLED}: bool
     *                                        - {@see self::EXCLUDED_PATHS}: list of path patterns
     *                                        - {@see self::LEASE}: int (seconds, positive)
     *                                        - {@see self::REQUIRED_PATHS}: list of path patterns
     *                                        - {@see self::STORE}: the {@see IdempotencyStore}
     *                                        - {@see self::TTL}: int (seconds, positive)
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

        $enabled       = $init[ self::ENABLED        ] ?? false ;
        $excludedPaths = $init[ self::EXCLUDED_PATHS ] ?? [] ;
        $lease         = $init[ self::LEASE          ] ?? self::DEFAULT_LEASE ;
        $requiredPaths = $init[ self::REQUIRED_PATHS ] ?? [] ;
        $store         = $init[ self::STORE          ] ?? null ;
        $ttl           = $init[ self::TTL            ] ?? self::DEFAULT_TTL ;

        $this->enabled       = $enabled === true ;
        $this->excludedPaths = is_array( $excludedPaths ) ? array_values( array_filter( $excludedPaths , 'is_string' ) ) : [] ;
        $this->lease         = is_int( $lease ) && $lease > 0 ? $lease : self::DEFAULT_LEASE ;
        $this->requiredPaths = is_array( $requiredPaths ) ? array_values( array_filter( $requiredPaths , 'is_string' ) ) : [] ;
        $this->store         = $store instanceof IdempotencyStore ? $store : null ;
        $this->ttl           = is_int( $ttl ) && $ttl > 0 ? $ttl : self::DEFAULT_TTL ;
    }

    /**
     * Default lease of a running request (seconds) — above the longest execution time.
     */
    public const int DEFAULT_LEASE = 120 ;

    /**
     * Default lifetime of a kept response (seconds) — seven days, so a device switched off over
     * a weekend still gets the first answer.
     */
    public const int DEFAULT_TTL = 604800 ;

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for the path patterns whose requests and responses are never kept. It wins over
     * {@see self::REQUIRED_PATHS}.
     */
    public const string EXCLUDED_PATHS = 'excludedPaths' ;

    /**
     * Initialization key for the lease of a running request.
     */
    public const string LEASE = 'lease' ;

    /**
     * Initialization key for the path patterns requiring the header.
     */
    public const string REQUIRED_PATHS = 'requiredPaths' ;

    /**
     * Initialization key for the store of the keys.
     */
    public const string STORE = 'store' ;

    /**
     * Initialization key for the lifetime of a kept response.
     */
    public const string TTL = 'ttl' ;

    /**
     * Whether the middleware is active. When `false`, every request passes untouched.
     */
    protected bool $enabled = false ;

    /**
     * Path patterns whose requests and responses are never kept, matched by {@see matchPathPattern()}.
     *
     * @var list<string>
     */
    protected array $excludedPaths = [] ;

    /**
     * Seconds a running request holds its key.
     */
    protected int $lease = self::DEFAULT_LEASE ;

    /**
     * Path patterns on which a write without the header is refused, matched by {@see matchPathPattern()}.
     *
     * @var list<string>
     */
    protected array $requiredPaths = [] ;

    /**
     * The store of the keys ; `null` lets every request through.
     */
    protected ?IdempotencyStore $store = null ;

    /**
     * Seconds a kept response is served again.
     */
    protected int $ttl = self::DEFAULT_TTL ;

    /**
     * Guards the request.
     *
     * @param Request        $request The incoming request.
     * @param RequestHandler $handler The next handler.
     *
     * @return ResponseInterface The response of the action, a kept response, or a refusal.
     *
     * @throws Throwable When the action throws (the key is released first).
     */
    public function process( Request $request , RequestHandler $handler ) :ResponseInterface
    {
        $userId = $request->getAttribute( RequestAttribute::USER_ID ) ;

        if( !$this->enabled || $this->store === null || !is_string( $userId ) || $userId === '' )
        {
            return $handler->handle( $request ) ;
        }

        $path = $request->getUri()->getPath() ;

        if( $this->isExcluded( $path ) )
        {
            return $handler->handle( $request ) ;
        }

        $options =
        [
            IdempotencyOption::SCOPE    => $userId ,
            IdempotencyOption::REQUIRED => $this->isRequired( $path ) ,
            IdempotencyOption::LEASE    => $this->lease ,
            IdempotencyOption::TTL      => $this->ttl ,
        ] ;

        $decision = beginIdempotency( $request , $this->store , $options ) ;

        return match( $decision->outcome )
        {
            IdempotencyOutcome::PROCEED     => $this->proceed( $request , $handler , $decision , $options , $userId ) ,
            IdempotencyOutcome::REPLAY      => $decision->record !== null ? respondIdempotentReplay( new Response() , $decision->record ) : $handler->handle( $request ) ,
            IdempotencyOutcome::IN_PROGRESS => $this->refuse( $request , HttpStatusCode::TOO_MANY_REQUESTS    , ApiReason::IDEMPOTENCY_KEY_IN_USE  , 'The Idempotency-Key is used by a request still running.' )
                                                    ->withHeader( HttpHeader::RETRY_AFTER , (string) $decision->retryAfter ) ,
            IdempotencyOutcome::MISMATCH    => $this->refuse( $request , HttpStatusCode::UNPROCESSABLE_ENTITY , ApiReason::IDEMPOTENCY_KEY_REUSED  , 'The Idempotency-Key was first sent with another body.' ) ,
            IdempotencyOutcome::MISSING     => $this->refuse( $request , HttpStatusCode::BAD_REQUEST          , ApiReason::IDEMPOTENCY_KEY_MISSING , 'This route requires an Idempotency-Key header.' ) ,
            IdempotencyOutcome::INVALID     => $this->refuse( $request , HttpStatusCode::BAD_REQUEST          , ApiReason::IDEMPOTENCY_KEY_INVALID , 'The Idempotency-Key header is empty or too long.' ) ,
            default                         => $handler->handle( $request ) ,
        } ;
    }

    /**
     * Indicates whether nothing may be kept of the path.
     *
     * The router decodes a path before it finds its route : `/%70rivacy/export` runs the action of `/privacy/export`, and has to
     * be excluded with it.
     *
     * @param string $path The request path, as it was sent.
     *
     * @return bool `true` when one of the {@see self::EXCLUDED_PATHS} patterns matches.
     */
    protected function isExcluded( string $path ) :bool
    {
        $decoded = rawurldecode( $path ) ;

        return array_any( $this->excludedPaths , fn( string $pattern ) :bool => matchPathPattern( $pattern , $decoded ) ) ;
    }

    /**
     * Indicates whether the path requires the header.
     *
     * @param string $path The request path.
     *
     * @return bool `true` when one of the {@see self::REQUIRED_PATHS} patterns matches.
     */
    protected function isRequired( string $path ) :bool
    {
        return array_any( $this->requiredPaths , fn( string $pattern ) :bool => matchPathPattern( $pattern , $path ) ) ;
    }

    /**
     * Runs the action with the key claimed, then keeps its response.
     *
     * @param Request              $request  The incoming request.
     * @param RequestHandler       $handler  The next handler.
     * @param IdempotencyDecision  $decision The `proceed` decision.
     * @param array<string, mixed> $options  The options of the decision.
     * @param string               $userId   The account the key belongs to.
     *
     * @return ResponseInterface The response of the action.
     *
     * @throws Throwable When the action throws (the key is released first).
     */
    protected function proceed( Request $request , RequestHandler $handler , IdempotencyDecision $decision , array $options , string $userId ) :ResponseInterface
    {
        $key = (string) $decision->key ;

        try
        {
            $response = $handler->handle( $request ) ;
        }
        catch( Throwable $exception )
        {
            try
            {
                $this->store?->release( $key ) ;
            }
            catch( Throwable $releaseFailure )
            {
                $this->error( "Idempotency : the key $key could not be released after the action failed — " . $releaseFailure->getMessage() ) ;
            }
            throw $exception ;
        }

        if( $this->store === null )
        {
            return $response ;
        }

        try
        {
            return completeIdempotency( $decision , $response , $this->store , $options ) ;
        }
        catch( Throwable $failure )
        {
            // 🚨 The action ran : an error answer would make the client retry it. A replay of
            // this key would run it again — this line is what finds that duplicate.
            $method = $request->getMethod() ;
            $path   = $request->getUri()->getPath() ;

            $this->error( "Idempotency : the response of $method $path (account $userId, key $key) could not be kept — " . $failure->getMessage() ) ;

            if( $response->getBody()->isSeekable() )
            {
                $response->getBody()->rewind() ;
            }

            return $response ;
        }
    }

    /**
     * Builds a refusal in the error format of the API, carrying its `reason`.
     *
     * @param Request $request The incoming request.
     * @param int     $status  The status code.
     * @param string  $reason  The {@see ApiReason} code.
     * @param string  $details The human-readable explanation.
     *
     * @return ResponseInterface The refusal.
     */
    protected function refuse( Request $request , int $status , string $reason , string $details ) :ResponseInterface
    {
        return $this->fail( $request , new Response() , $status , $details , [ Output::REASON => $reason ] ) ?? new Response( $status ) ;
    }
}
