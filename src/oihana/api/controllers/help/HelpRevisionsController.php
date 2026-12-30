<?php

namespace oihana\api\controllers\help ;

use Throwable ;

use oihana\api\enums\RouteArgument ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * The routes of the draft of a help guide, and of what it said before.
 *
 * | Route | Method |
 * |---|---|
 * | `GET /help/{id}/draft`                | {@see self::getDraft()}    |
 * | `PATCH /help/{id}/draft`              | {@see self::patchDraft()}  |
 * | `DELETE /help/{id}/draft`             | {@see self::deleteDraft()} |
 * | `GET /help/{id}/revisions`            | {@see self::list()}        |
 * | `GET /help/{id}/revisions/{revision}` | {@see self::get()}         |
 *
 * They are for those who write only : the application gives them the permissions of the drafts. To go back to a former content, its
 * text is sent as the draft. {@see HelpController} tells the refusals.
 *
 * @package oihana\api\controllers\help
 * @author  Marc Alcaraz
 */
class HelpRevisionsController extends HelpController
{
    /**
     * Gives the draft up : `DELETE /help/{id}/draft?modified=…`. What is online stays.
     *
     * @param Request|null         $request  The request : `modified`, in its address, is that of the draft that was shown.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function deleteDraft
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = [] ,
        array     $init     = []
    )
    :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $modified = $request?->getQueryParams()[ Schema::MODIFIED ] ?? null ;

            $this->register->discard( $this->nameOf( $args ) , is_string( $modified ) ? $modified : null , $this->callerOf( $request ) ) ;

            return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
        }) ;
    }

    /**
     * Reads a content the guide had, with what it says : `GET /help/{id}/revisions/{revision}`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide, and `revision`,
     *                                       the key of the content.
     * @param array<string, mixed> $init     The value the route gives to `lang` when the request does not.
     *
     * @return mixed The content.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $key      = (string) ( $args[ RouteArgument::REVISION ] ?? '' ) ;
            $revision = $this->reader->revision( $this->nameOf( $args ) , $key , $this->prepareLang( $request , $init ) ) ;

            return $this->success( $request , $response , $revision ) ;
        }) ;
    }

    /**
     * Reads the draft, with what it says : `GET /help/{id}/draft`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide.
     * @param array<string, mixed> $init     The value the route gives to `lang` when the request does not.
     *
     * @return mixed The draft.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function getDraft( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $draft = $this->reader->draft( $this->nameOf( $args ) , $this->prepareLang( $request , $init ) ) ;

            return $this->success( $request , $response , $draft ) ;
        }) ;
    }

    /**
     * Reads the last contents the guide had, the last one first, without what they say : `GET /help/{id}/revisions`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide.
     * @param array<string, mixed> $init     The value the route gives to `lang` when the request does not.
     *
     * @return mixed The contents.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $revisions = $this->reader->revisions( $this->nameOf( $args ) , $this->prepareLang( $request , $init ) ) ;

            return $this->success( $request , $response , $revisions , [ Output::TOTAL => count( $revisions ) ] ) ;
        }) ;
    }

    /**
     * Writes the draft : `PATCH /help/{id}/draft`. What the body leaves out stays.
     *
     * A guide without a draft gets one, which starts with what is online. Else the body gives `modified`, the date of the draft that
     * was read : one somebody changed since then is not overwritten.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The draft.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function patchDraft( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name     = $this->nameOf( $args ) ;
            $fields   = $this->input->draft( $this->bodyOf( $request ) ) ;
            $modified = $fields[ Schema::MODIFIED ] ?? null ;

            $this->register->write( $name , $fields , $modified , $this->callerOf( $request ) , $this->cataloguesOf( $request ) ) ;

            return $this->success( $request , $response , $this->reader->draft( $name ) ) ;
        }) ;
    }
}
