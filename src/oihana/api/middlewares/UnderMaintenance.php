<?php

namespace oihana\api\middlewares ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use oihana\api\enums\ApiReason;
use oihana\controllers\Controller;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use ReflectionException;
use Slim\Psr7\Response;

/**
 * Answers `503 Service Unavailable` to every request while the API is under maintenance.
 *
 * The `503` carries a `Retry-After` ({@see self::RETRY_AFTER}, 300 seconds by default) : a client
 * queue then waits that delay without counting an attempt, and holds for as long as the maintenance
 * lasts. Without it, each `503` counts as an attempt, and a maintenance longer than the queue's
 * back-off would mark every waiting action as exhausted.
 *
 * Configuration is injected via `$init` (DI factory pattern) — the middleware never reads
 * `$this->config[...]` directly.
 *
 * 🚨 Without a definition that sets {@see self::ENABLED}, the maintenance is never on : the
 * container builds the middleware on its own, with the defaults.
 *
 * ```php
 * UnderMaintenance::class => fn( Container $container ) => new UnderMaintenance( $container ,
 * [
 *     UnderMaintenance::ENABLED     => true ,
 *     UnderMaintenance::RETRY_AFTER => 600  ,
 * ]) ,
 * ```
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class UnderMaintenance extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new UnderMaintenance middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ENABLED}: bool, `true` alone starts the maintenance
     *                             - {@see self::RETRY_AFTER}: int (positive), in seconds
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

        $retryAfter = $init[ self::RETRY_AFTER ] ?? self::DEFAULT_RETRY_AFTER ;

        $this->enabled    = ( $init[ self::ENABLED ] ?? false ) === true ;
        $this->retryAfter = is_int( $retryAfter ) && $retryAfter > 0 ? $retryAfter : self::DEFAULT_RETRY_AFTER ;
    }

    /**
     * Default delay suggested in `Retry-After` while the API is in maintenance, in seconds.
     */
    public const int DEFAULT_RETRY_AFTER = 300 ;

    /**
     * Initialization key for the flag that starts the maintenance.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for the delay suggested in `Retry-After`, in seconds.
     */
    public const string RETRY_AFTER = 'retryAfter' ;

    /**
     * Whether the API is under maintenance. When `false`, the request is forwarded untouched.
     */
    protected bool $enabled = false ;

    /**
     * The delay suggested in `Retry-After`, in seconds.
     */
    protected int $retryAfter = self::DEFAULT_RETRY_AFTER ;

    /**
     * Refuses the request while the API is under maintenance, or forwards it.
     *
     * @param Request        $request
     * @param RequestHandler $handler
     *
     * @return ResponseInterface
     */
    public function process( Request $request , RequestHandler $handler ) : ResponseInterface
    {
        if( !$this->enabled )
        {
            return $handler->handle( $request ) ;
        }

        return $this->fail
        (
            $request ,
            new Response() ,
            HttpStatusCode::SERVICE_UNAVAILABLE ,
            options : [ Output::REASON => ApiReason::MAINTENANCE ]
        )
        ->withHeader( HttpHeader::RETRY_AFTER , (string) $this->retryAfter ) ;
    }
}
