<?php

namespace oihana\api\controllers;

use DI\DependencyException;
use DI\NotFoundException;

use DI\Container;

use oihana\controllers\Controller;
use oihana\controllers\traits\TwigTrait;
use oihana\enums\Char;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;
use oihana\files\exceptions\DirectoryException;
use oihana\files\exceptions\FileException;
use oihana\logging\LoggerManager;
use oihana\logging\LoggerManagerTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;

/**
 * LogsController exposes HTTP endpoints to browse, read, clear and delete application log files.
 *
 * It relies on:
 * - a LoggerManager to list/read/clear files in the log directory;
 * - Twig (Slim\Views\Twig) to render HTML views for list and detail pages.
 */
class LogsController extends Controller
{
    /**
     * Creates a new LogsController instance.
     *
     * The controller depends on a LoggerManager and a Twig view renderer. You can provide
     * the LoggerManager either as an instance or as a container service id through $manager,
     * and provide Twig either directly in $init or via the container.
     *
     * $init is forwarded to the base Controller to configure common behaviors and may contain
     * many optional keys. The most relevant ones for this controller include (non‑exhaustive list
     * of supported keys from oihana\controllers\enums\ControllerParam):
     *
     * - 'twig' (Slim\Views\Twig): pass an already built Twig instance used to render templates.
     * - 'path' (string): base path of the controller/component, used to build URLs.
     * - 'fullPath' (string): full path of the current route if you need to override detection.
     * - 'baseUrl' (string): base URL used to generate absolute links.
     * - 'httpCache' (array|bool): HTTP caching options (e.g. etag/last-modified handling) or boolean to enable/disable.
     * - 'jsonOptions' (int|array): JSON encoding options/flags for JSON responses.
     * - 'bench' (bool): enable/disable benchmarking utilities.
     * - 'mock' (bool): enable/disable mock mode for endpoints.
     * - 'languages' (string[]|array): supported languages list.
     * - 'timezone' (string): default timezone.
     *
     * LoggerManager provisioning via $manager:
     * - instance of oihana\logging\LoggerManager
     * - or a container service id (string) resolvable from the container
     * - or null (no manager available => endpoints using it will fail)
     *
     * Twig provisioning via $init or the container:
     * - if $init['twig'] is a Slim\Views\Twig instance, it will be used;
     * - otherwise, the constructor tries to fetch 'twig' or Slim\Views\Twig::class from the container;
     * - if none is found, an \InvalidArgumentException is thrown.
     *
     * @param Container $container The DI container reference.
     * @param null|LoggerManager|string $manager LoggerManager instance, or its container service id, or null.
     * @param array $init Optional configuration array (see keys above).
     *
     * @throws ContainerExceptionInterface If retrieving services from the container fails.
     * @throws NotFoundExceptionInterface If expected services are not found in the container.
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ReflectionException
     *
     * @example
     * ```php
     * use DI\Container;
     * use oihana\api\controllers\LogsController;
     * use oihana\logging\LoggerManager;
     * use Slim\Views\Twig;
     *
     * $container = new Container();
     * // Register Twig and LoggerManager in the container (examples only)
     * $container->set('twig', Twig::create(__DIR__.'/templates'));
     * $container->set('logger.manager', new LoggerManager(__DIR__.'/logs'));
     *
     * // Provide manager by service id, Twig resolved from container
     * $controller = new LogsController($container, 'logger.manager',
     * [
     *     'baseUrl' => 'https://example.org',
     *     'jsonOptions' => JSON_PRETTY_PRINT,
     * ]);
     * ```
     *
     * @example
     * ```php
     * use DI\Container;
     * use oihana\api\controllers\LogsController;
     * use oihana\logging\LoggerManager;
     * use Slim\Views\Twig;
     *
     * $container = new Container();
     *
     * // Provide explicit Twig instance via $init and a LoggerManager instance directly
     * $twig = Twig::create(__DIR__.'/templates');
     * $manager = new LoggerManager(__DIR__.'/logs');
     *
     * $controller = new LogsController($ container, $manager,
     * [
     *     'twig' => $twig,
     *     'path' => '/admin/logs'
     * ]);
     * ```
     */
    public function __construct( Container $container , null|LoggerManager|string $manager , array $init = [] )
    {
        parent::__construct( $container , $init ) ;
        $this->initializeLoggerManager ( $manager , $container )
             ->initializeTwig          ( $init    , $container ) ;
    }

    use LoggerManagerTrait ,
        TwigTrait ;

    /**
     * The 'id' reference parameter — Slim route placeholder for `/logs/{id}`
     * where `{id}` is the log file name (e.g. `api-2026-05-18.log`).
     * Matches the project-wide `:id` Casbin permission convention.
     */
    public const string ID = 'id' ;

    /**
     * The variables the views of the logs read (`logs/get.twig`, `logs/list.twig`) — the
     * application provides the views, so these names are the contract with them.
     */
    public const string VIEW_BASE_PATH    = 'basePath'    ;
    public const string VIEW_COUNT        = 'count'       ;
    public const string VIEW_CURRENT_PATH = 'currentPath' ;
    public const string VIEW_FILES        = 'files'       ;
    public const string VIEW_LINES        = 'lines'       ;

    /**
     * The list of the templates.
     * @var array|string[]
     */
    public array $templates =
    [
        HttpMethod::get  => 'logs/get.twig' ,
        HttpMethod::list => 'logs/list.twig' ,
    ];

    /**
     * Count the number of log files register in the log folder of the application.
     *
     * A folder that cannot be read is a server error : it goes up to the error handler,
     * which logs it and never shows the client the path of the folder.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @return ?Response
     * @throws DirectoryException If the log folder cannot be read.
     */
    public function count( ?Request $request = null, ?Response $response = null ) : ?Response
    {
        return $this->success( $request , $response , count( $this->manager->getLoggerFiles() ) ) ;
    }

    /**
     * Delete the specific log file.
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @return ?Response
     */
    public function delete( ?Request $request = null, ?Response $response = null , array $args = []  ) : ?Response
    {
        $path = $this->manager->getDirectory() . DIRECTORY_SEPARATOR . $args[ self::ID ] ;
        if( file_exists( $path ) )
        {
            $result = unlink( $path ) ;
            return $this->success( $request , $response , $result ) ;
        }
        else
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND  ) ;
        }
    }

    /**
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @return ?Response
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     * @throws FileException
     */
    public function get( ?Request $request = null, ?Response $response = null , array $args = [] ) : ?Response
    {
        $lines = $this->manager->getLogLines( $args[ self::ID ] ) ;
        if( is_array( $lines ) )
        {
            $currentPath = $this->getCurrentPath( $request ) ;

            $logPath = dirname( $currentPath ) ;

            // return $this->success( $request , $response , $lines ) ;

            return $this->render
            (
                $this->denyCache( $response ) ,
                $this->templates[ HttpMethod::get ] ,
                [
                    self::VIEW_BASE_PATH    => $logPath ,
                    self::VIEW_COUNT        => count( $lines ) ,
                    self::VIEW_CURRENT_PATH => $currentPath ,
                    self::VIEW_LINES        => $lines ,
                ]
            );
        }
        else
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND  ) ;
        }
    }

    /**
     * Returns the number of lines of a log file.
     *
     * An unknown file is not found, like everywhere else in this controller. A file that
     * cannot be read is a server error : it goes up to the error handler, which logs it and
     * never shows the client the path of the file.
     *
     * @param ?Request $request
     * @param ?Response $response
     * @param array $args
     * @return Response|int The number of items.
     * @throws FileException If the file cannot be read.
     */
    public function lines( ?Request $request = null , ?Response $response = null , array $args = [] ) :Response|int
    {
        $file = $args[ self::ID ] ?? Char::EMPTY ;

        if( !is_file( $this->manager->getFilePath( $file ) ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->success( $request , $response , $this->manager->countLines( $file ) ) ;
    }

    /**
     * List all log files register in the log folder of the application.
     * @param Request|null $request
     * @param Response|null $response
     * @return ?Response
     * @throws LoaderError
     * @throws RuntimeError
     * @throws SyntaxError
     * @throws DirectoryException
     */
    public function list( ?Request $request = null, ?Response $response = null /* , array $args = [] */  ) : ?Response
    {
        $files = $this->manager->getLoggerFiles() ;
        return $this->render
        (
            $this->denyCache( $response ) ,
            $this->templates[ HttpMethod::list ] ,
            [
                self::VIEW_COUNT        => count( $files ) ,
                self::VIEW_FILES        => $files ,
                self::VIEW_CURRENT_PATH => $this->getCurrentPath( $request )
            ]
        ) ;
    }

    /**
     * Clear the specific log file.
     *
     * An unknown file is not found. A file that exists but cannot be cleared — not writable —
     * is a server error, logged with its path ; the client only reads that it was not cleared.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @return ?Response
     */
    public function put( ?Request $request = null, ?Response $response = null , array $args = []  ) : ?Response
    {
        $file = $args[ self::ID ] ?? Char::EMPTY ;
        $path = $this->manager->getFilePath( $file ) ;

        if( !is_file( $path ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        if( !$this->manager->clear( $file ) )
        {
            $this->logger?->error( 'LogsController: the log file ' . $path . ' cannot be cleared.' ) ;
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'The log file cannot be cleared.' ) ;
        }

        return $this->success( $request , $response , true ) ;
    }
}