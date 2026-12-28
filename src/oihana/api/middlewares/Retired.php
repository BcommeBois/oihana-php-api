<?php

namespace oihana\api\middlewares ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use oihana\api\enums\ApiReason;
use oihana\controllers\Controller;
use oihana\enums\Char;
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
 * Answers `410 Gone` to every request once this version of the API is retired, and
 * names the version to use instead.
 *
 * Configuration is injected via `$init` (DI factory pattern) — the middleware never reads
 * `$this->config[...]` directly.
 *
 * 🚨 Without a definition that sets {@see self::ENABLED}, nothing is ever retired : the container
 * builds the middleware on its own, with the defaults.
 *
 * ```php
 * Retired::class => fn( Container $container ) => new Retired( $container ,
 * [
 *     Retired::ENABLED => true    ,
 *     Retired::NEXT    => '2.0.0' ,
 *     Retired::VERSION => '1.0.0' ,
 * ]) ,
 * ```
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class Retired extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new Retired middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ENABLED}: bool, `true` alone retires the version
     *                             - {@see self::NEXT}: string
     *                             - {@see self::VERSION}: string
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

        $next    = $init[ self::NEXT    ] ?? Char::EMPTY ;
        $version = $init[ self::VERSION ] ?? Char::EMPTY ;

        $this->enabled = ( $init[ self::ENABLED ] ?? false ) === true ;
        $this->next    = is_string( $next    ) ? $next    : Char::EMPTY ;
        $this->version = is_string( $version ) ? $version : Char::EMPTY ;
    }

    /**
     * Initialization key for the flag that retires the version.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for the version to use instead.
     */
    public const string NEXT = 'next' ;

    /**
     * Initialization key for the version that is retired.
     */
    public const string VERSION = 'version' ;

    /**
     * Whether the version is retired. When `false`, the request is forwarded untouched.
     */
    protected bool $enabled = false ;

    /**
     * The version to use instead.
     */
    protected string $next = Char::EMPTY ;

    /**
     * The version that is retired.
     */
    protected string $version = Char::EMPTY ;

    /**
     * Refuses the request once the version is retired, or forwards it.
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
            HttpStatusCode::GONE ,
            "You use the version `$this->version` which you need to retire. Use now the version `$this->next`." ,
            [ Output::REASON => ApiReason::RETIRED ]
        ) ;
    }
}
