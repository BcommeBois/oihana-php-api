<?php

namespace oihana\api\controllers\legal ;

use Throwable ;

use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * The routes of the texts people read or accept.
 *
 * | Route | Method |
 * |---|---|
 * | `GET /legal`               | {@see self::list()}    |
 * | `POST /legal`              | {@see self::post()}    |
 * | `GET /legal/{id}`          | {@see self::get()}     |
 * | `PATCH /legal/{id}`        | {@see self::patch()}   |
 * | `DELETE /legal/{id}`       | {@see self::delete()}  |
 * | `POST /legal/{id}/retire`  | {@see self::retire()}  |
 * | `POST /legal/{id}/restore` | {@see self::restore()} |
 *
 * What a write answers is the text as those who write see it. {@see LegalController} tells the refusals.
 *
 * @package oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
class LegalDocumentsController extends LegalController
{
    /**
     * Removes a text that was never published : `DELETE /legal/{id}`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $this->register->remove( $this->nameOf( $args ) ) ;

            return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
        }) ;
    }

    /**
     * Reads a text, with what its version in force says : `GET /legal/{id}`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `manage` when the request does not.
     *
     * @return mixed The text.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $roles = $this->readerOf( $request , $init ) ;
            $lang  = $this->prepareLang( $request , $init ) ;

            return $this->success( $request , $response , $this->reader->document( $this->nameOf( $args ) , $roles , $lang ) ) ;
        }) ;
    }

    /**
     * Reads the texts, without what they say : `GET /legal`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `manage` when the request does not.
     *
     * @return mixed The texts.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $documents = $this->reader->documents( $this->readerOf( $request , $init ) , $this->prepareLang( $request , $init ) ) ;

            return $this->success( $request , $response , $documents , [ Output::TOTAL => count( $documents ) ] ) ;
        }) ;
    }

    /**
     * Changes a text, not what its versions say : `PATCH /legal/{id}`. What the body leaves out stays.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The text.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name = $this->nameOf( $args ) ;

            $this->register->change( $name , $this->input->change( $this->bodyOf( $request ) ) ) ;

            return $this->written( $request , $response , $name ) ;
        }) ;
    }

    /**
     * Creates a text, which has no version yet : `POST /legal`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The text, `201`.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $fields = $this->input->creation( $this->bodyOf( $request ) ) ;
            $name   = $fields[ Schema::NAME ] ;

            $this->register->create( $name , $fields ) ;

            return $this->written( $request , $response , $name , HttpStatusCode::CREATED ) ;
        }) ;
    }

    /**
     * Puts a retired text back : `POST /legal/{id}/restore`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The text.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function restore( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name = $this->nameOf( $args ) ;

            $this->register->restore( $name ) ;

            return $this->written( $request , $response , $name ) ;
        }) ;
    }

    /**
     * Retires a text, which nobody reads any more but those who write : `POST /legal/{id}/retire`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The text.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function retire( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name = $this->nameOf( $args ) ;

            $this->register->retire( $name , $this->callerOf( $request ) ) ;

            return $this->written( $request , $response , $name ) ;
        }) ;
    }

    /**
     * Answers the text that was just written.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $name     The short name of the text.
     * @param int           $status   The status of the answer.
     *
     * @return mixed
     *
     * @throws Throwable When the base cannot be read.
     */
    private function written( ?Request $request , ?Response $response , string $name , int $status = HttpStatusCode::OK ) :mixed
    {
        return $this->success( $request , $response , $this->reader->document( $name , null ) , [ Output::STATUS => $status ] ) ;
    }
}
