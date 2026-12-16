<?php

namespace oihana\api\middlewares ;

use Closure ;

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
use RequestParseBodyException ;

use Slim\Psr7\Response ;

use oihana\api\enums\ApiReason ;
use oihana\controllers\Controller ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\MediaType ;
use oihana\enums\IniOptions ;
use oihana\enums\Output ;

use function oihana\api\helpers\http\maxBodyBytesFor ;
use function oihana\api\helpers\http\normalizeUploadedFiles ;

/**
 * Reads the `multipart/form-data` body of a `PUT`, a `PATCH` or a `DELETE`, the way PHP reads
 * the body of a `POST`.
 *
 * PHP fills `$_POST` and `$_FILES` for a `POST` only, Slim takes them for a `POST` only, and
 * Slim's `BodyParsingMiddleware` reads JSON, XML and `x-www-form-urlencoded` — never a
 * multipart body. Without this middleware, a `PUT` or a `PATCH` sending a file reaches its
 * controller with no field and no file, and its replay with the same `Idempotency-Key` is
 * refused (`422 idempotency_key_reused`) : the fingerprint falls back on the raw body, whose
 * boundary changes at every send.
 *
 * This middleware calls `request_parse_body()` (PHP 8.4), then puts the fields on the request
 * (`getParsedBody()`) and the files (`getUploadedFiles()`, normalized by
 * {@see normalizeUploadedFiles()}). A controller reads them as it reads those of a `POST`, and
 * the fingerprint of the replay works unchanged.
 *
 * - Only the methods of {@see self::METHODS} are read. A `POST` is already read by PHP ; a `GET`,
 *   a `HEAD` or an `OPTIONS` carries no body worth reading, and reading it — before the
 *   authentication — would let anyone have files written to the disk.
 * - A body that is not `multipart/form-data` passes untouched : JSON is read further down by
 *   Slim's `BodyParsingMiddleware`.
 * - The ceiling of the path is given to PHP (`post_max_size`) : the general one of
 *   {@see self::MAX_BYTES}, or the one of the most precise route of {@see self::ROUTES} — the
 *   same as {@see MaxBodySize} enforces first on the `Content-Length`, from the same settings.
 * - A body PHP cannot read is refused : `400 multipart_body_invalid`. In practice, a missing
 *   boundary — a client that wrote `Content-Type: multipart/form-data` by hand, so its library
 *   could not add the `boundary` parameter.
 * - Kill switch : {@see self::ENABLED} (`[security.body] multipart`) set to `false` lets every
 *   request through untouched — the former behavior.
 *
 * 🚨 **It must run before every reader of the body.** `request_parse_body()` reads the body of
 * the request itself : once anything has read it — `RateLimit` hashing a field of the public
 * auth routes, `BodyParsingMiddleware` — it returns no field and no file, **without any
 * error**. Afterwards the raw body is empty. The order is declared by
 * {@see \oihana\api\init\applicationMiddlewares()}, right under {@see MaxBodySize}, and held by
 * its test.
 *
 * Configuration is injected via `$init` (DI factory pattern, see
 * `definitions/@api/security/middlewares.php`) — the middleware never reads
 * `$this->config[...]` directly.
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class MultipartBodyParsing extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new MultipartBodyParsing middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ENABLED}: bool
     *                             - {@see self::MAX_BYTES}: int (positive)
     *                             - {@see self::ROUTES}: list of arrays with {@see MaxBodySize::PATH} and {@see MaxBodySize::MAX_BYTES}
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $enabled  = $init[ self::ENABLED   ] ?? true ;
        $maxBytes = $init[ self::MAX_BYTES ] ?? MaxBodySize::DEFAULT_MAX_BYTES ;
        $routes   = $init[ self::ROUTES    ] ?? [] ;

        $this->enabled  = is_bool( $enabled ) ? $enabled : true ;
        $this->maxBytes = is_int( $maxBytes ) && $maxBytes > 0 ? $maxBytes : MaxBodySize::DEFAULT_MAX_BYTES ;
        $this->routes   = is_array( $routes ) ? $routes : [] ;
        $this->parser   = request_parse_body( ... ) ;
    }

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for the maximum body size (bytes).
     */
    public const string MAX_BYTES = 'maxBytes' ;

    /**
     * The methods whose multipart body is read : the writes PHP does not read.
     */
    public const array METHODS = [ HttpMethod::DELETE , HttpMethod::PATCH , HttpMethod::PUT ] ;

    /**
     * Initialization key for the routes given their own ceiling — the same as {@see MaxBodySize::ROUTES}.
     */
    public const string ROUTES = 'routes' ;

    /**
     * Whether the middleware is active. When `false`, every request is forwarded to the handler
     * untouched. Break-glass switch.
     */
    protected bool $enabled = true ;

    /**
     * The general ceiling of the body in bytes, given to PHP as `post_max_size` for a path no route
     * of {@see self::$routes} covers.
     */
    protected int $maxBytes = MaxBodySize::DEFAULT_MAX_BYTES ;

    /**
     * Reads the body of the request : `request_parse_body()`, replaced in the tests, which have
     * no real request body.
     *
     * @var Closure( array<string, string> ) : array<array-key, mixed>
     */
    protected Closure $parser ;

    /**
     * The routes given their own ceiling, each an array with {@see MaxBodySize::PATH} and
     * {@see MaxBodySize::MAX_BYTES}.
     *
     * @var array<mixed>
     */
    protected array $routes = [] ;

    /**
     * Puts the fields and the files of a multipart body on the request, for the methods of
     * {@see self::METHODS}.
     *
     * @param Request        $request
     * @param RequestHandler $handler
     *
     * @return ResponseInterface
     */
    public function process( Request $request , RequestHandler $handler ) : ResponseInterface
    {
        if( !$this->enabled || !in_array( strtoupper( $request->getMethod() ) , self::METHODS , true ) || !$this->isMultipart( $request ) )
        {
            return $handler->handle( $request ) ;
        }

        try
        {
            $parsed = $this->parseBody( maxBodyBytesFor( $request->getUri()->getPath() , $this->routes , $this->maxBytes ) ) ;
        }
        catch( RequestParseBodyException $exception )
        {
            return $this->fail
            (
                $request ,
                new Response() ,
                HttpStatusCode::BAD_REQUEST ,
                'The multipart/form-data body cannot be read : ' . $exception->getMessage() ,
                [ Output::REASON => ApiReason::MULTIPART_BODY_INVALID ]
            )
            ?? new Response( HttpStatusCode::BAD_REQUEST ) ;
        }

        $fields = $parsed[ 0 ] ?? [] ;
        $files  = $parsed[ 1 ] ?? [] ;

        return $handler->handle
        (
            $request->withParsedBody( is_array( $fields ) ? $fields : [] )
                    ->withUploadedFiles( normalizeUploadedFiles( is_array( $files ) ? $files : [] ) )
        ) ;
    }

    /**
     * Indicates whether the request declares a `multipart/form-data` body, whatever its
     * parameters (`boundary`) and its case.
     *
     * @param Request $request The incoming request.
     *
     * @return bool True for a multipart body.
     */
    protected function isMultipart( Request $request ) :bool
    {
        $contentType = explode( ';' , $request->getHeaderLine( HttpHeader::CONTENT_TYPE ) , 2 )[ 0 ] ;

        return strtolower( trim( $contentType ) ) === MediaType::MULTIPART_FORM_DATA ;
    }

    /**
     * Reads the multipart body through {@see self::$parser}, under the given ceiling.
     *
     * @param int $maxBytes The ceiling of the path, in bytes, given to PHP as `post_max_size`.
     *
     * @return array<array-key, mixed> The fields, then the files, as PHP parses them.
     *
     * @throws RequestParseBodyException When PHP cannot read the body : no boundary, a malformed
     *                                   part, a body above the ceiling.
     */
    protected function parseBody( int $maxBytes ) :array
    {
        return ( $this->parser )( [ IniOptions::POST_MAX_SIZE => (string) $maxBytes ] ) ;
    }
}
