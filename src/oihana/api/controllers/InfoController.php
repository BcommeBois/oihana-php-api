<?php

namespace oihana\api\controllers;

use oihana\controllers\Controller;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Controller responsible for displaying PHP configuration information.
 *
 * This controller provides an endpoint to output the result of `phpinfo()`,
 * which can be useful for debugging or checking the PHP environment.
 */
class InfoController extends Controller
{
    /**
     * Handles a GET request to display PHP information.
     *
     * This method executes `phpinfo()` and returns the given response object.
     * Note that the output of `phpinfo()` is sent directly to the browser,
     * and the returned Response object is typically empty.
     *
     * @param Request|null  $request  The current HTTP request instance, optional.
     * @param Response|null $response The HTTP response instance to return, optional.
     *
     * @return Response|null The same response object passed in, or null if none was provided.
     */
    public function get( ?Request $request = null, ?Response $response = null ) : ?Response
    {
        phpinfo();
        return $response ;
    }
}

