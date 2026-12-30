<?php

namespace oihana\api\controllers\traits ;

use Throwable ;

use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\exceptions\RefusedException ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\http\Error400 ;
use oihana\exceptions\http\Error403 ;
use oihana\exceptions\http\Error404 ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * Turns the refusals a route meets into its answer. It goes on a {@see \oihana\controllers\Controller}.
 *
 * | What is thrown | Answer |
 * |---|---|
 * | {@see Error400} | `400` |
 * | {@see Error403} | `403` |
 * | {@see Error404} | `404`, without telling why |
 * | {@see InvalidFieldsException} | `422` : `errors` tells what is wrong, by field |
 * | {@see RefusedException} | `409` : `reason` tells why |
 *
 * ```php
 * return $this->answer( $request , $response , fn() => $this->success( $request , $response , $this->reader->read( $id ) ) ) ;
 * ```
 *
 * @package oihana\api\controllers\traits
 * @author  Marc Alcaraz
 */
trait AnswerRefusalTrait
{
    /**
     * Answers a request, or tells why it is refused.
     *
     * @param Request|null     $request  The request.
     * @param Response|null    $response The response.
     * @param callable():mixed $work     Does what is asked, and returns the answer.
     *
     * @return mixed
     *
     * @throws Throwable When something else than a refusal happens : the error handler of the application answers.
     */
    protected function answer( ?Request $request , ?Response $response , callable $work ) :mixed
    {
        try
        {
            return $work() ;
        }
        catch( Error400 $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , $exception->getMessage() ) ;
        }
        catch( Error403 $exception )
        {
            return $this->fail( $request , $response , HttpStatusCode::FORBIDDEN , $exception->getMessage() ) ;
        }
        catch( Error404 )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }
        catch( InvalidFieldsException $exception )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::UNPROCESSABLE_ENTITY ,
                $exception->getMessage() ,
                [ Output::ERRORS => $exception->errors ]
            ) ;
        }
        catch( RefusedException $exception )
        {
            return $this->fail
            (
                $request ,
                $response ,
                HttpStatusCode::CONFLICT ,
                $exception->getMessage() ,
                [ Output::REASON => $exception->reason ]
            ) ;
        }
    }

    /**
     * Returns the body of a request, as a table.
     *
     * @param Request|null $request The request.
     *
     * @return array<array-key, mixed>
     */
    protected function bodyOf( ?Request $request ) :array
    {
        return (array) ( $request?->getParsedBody() ?? [] ) ;
    }
}
