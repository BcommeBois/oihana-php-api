<?php

namespace oihana\api\controllers;

use oihana\enums\Output;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\api\enums\ApiReason;

use oihana\controllers\Controller;
use oihana\enums\http\HttpStatusCode;

use Throwable;

/**
 * Answers the errors no controller answered itself : the last resort of every route of the API.
 *
 * Wired in `definitions/@api/error.php` on the Slim error middleware, it answers three cases :
 * - {@see self::notFound()} — no route matches the path : `404` ;
 * - {@see self::methodNotAllowed()} — the route exists, not for this HTTP method : `405`, with the
 *   methods it accepts in `allowed` ;
 * - {@see self::serverError()} — any other exception thrown out of a route.
 *
 * Every answer is the error envelope of the API (`status`, `code`, `message`, `details`). When
 * `app.whoops` is on, the Whoops middleware takes the place of this controller.
 *
 * @package oihana\api\controllers
 * @author  Marc Alcaraz
 * @since   1.0.0
 */
class ErrorController extends Controller
{
    /**
     * Answers `405` : the route exists, but not for the HTTP method of the request.
     *
     * @param Request|null     $request        The request that was refused.
     * @param Response|null    $response       The response to write the error into.
     * @param array<int,string> $allowedMethods The HTTP methods the route accepts, sent back in `allowed`.
     *
     * @return Response
     */
    public function methodNotAllowed
    (
        ?Request  $request ,
        ?Response $response ,
        array     $allowedMethods
    )
    : Response
    {
        return $this->fail
        (
            request  : $request  ,
            response : $response ,
            code     : HttpStatusCode::METHOD_NOT_ALLOWED ,
            details  : 'Method not allowed' ,
            options  : [ Output::ALLOWED => $allowedMethods ]
        );
    }

    /**
     * Answers `404` : no route matches the path of the request.
     *
     * @param Request|null  $request  The request that was refused.
     * @param Response|null $response The response to write the error into.
     *
     * @return Response
     */
    public function notFound
    (
        ?Request  $request ,
        ?Response $response
    )
    : Response
    {
        return $this->fail
        (
            request  : $request  ,
            response : $response ,
            code     : HttpStatusCode::NOT_FOUND ,
            details  : 'Route not found' ,
            options  : [ Output::REASON => ApiReason::ROUTE_NOT_FOUND ]
        ) ;
    }

    /**
     * Answers any exception thrown out of a route.
     *
     * The status is always an error status : the code of the exception when it is one (4xx/5xx),
     * `500` otherwise. The code of an exception is not always an HTTP status — an ODBC failure carries
     * a SQLSTATE such as `HY000`, others carry `0`, `1` or even `200` — and handed as is, it would
     * answer a success for a failure, or make the response itself throw.
     *
     * What travels in `details` depends on the status :
     * - **a 4xx** keeps the message of the exception : it was raised on purpose, with a message written
     *   for the client ;
     * - **a 5xx** comes from a failure nobody planned, whose text was never meant for the outside — an
     *   ODBC SQLSTATE and its driver text, a query fragment, a file path. Unless `$displayErrorDetails`
     *   is on, the response carries no `details` : the class, message, file and line of the exception go
     *   to the log instead, when logging is on.
     *
     * @param Request|null  $request             The request that failed.
     * @param Response|null $response            The response to write the error into.
     * @param Throwable     $exception           The exception thrown out of the route.
     * @param bool          $displayErrorDetails Whether a 5xx may show its message — Slim derives it from `app.debug`.
     *
     * @return Response
     */
    public function serverError
    (
        ?Request  $request  ,
        ?Response $response ,
        Throwable $exception ,
        bool      $displayErrorDetails = false
    )
    : Response
    {
        $code   = HttpStatusCode::fromException( $exception ) ;
        $hidden = $code >= HttpStatusCode::INTERNAL_SERVER_ERROR && !$displayErrorDetails ;

        if( $hidden && $this->loggable )
        {
            $this->logger?->error( sprintf
            (
                '%s : %s in %s:%d' ,
                $exception::class ,
                $exception->getMessage() ,
                $exception->getFile() ,
                $exception->getLine()
            )) ;
        }

        return $this->fail
        (
            request  : $request ,
            response : $response ,
            code     : $code ,
            details  : $hidden ? null : ( $exception->getMessage() ?: 'Internal server error' )
        );
    }
}