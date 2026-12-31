<?php

namespace oihana\api\controllers\legal ;

use Throwable ;

use oihana\api\enums\RouteArgument ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\exceptions\http\Error404 ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\legal\LegalDocumentVersion ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * The routes of the versions of a text people read or accept, and of its draft.
 *
 * | Route | Method |
 * |---|---|
 * | `GET /legal/{id}/versions`                   | {@see self::list()}        |
 * | `GET /legal/{id}/versions/{version}`         | {@see self::get()}         |
 * | `POST /legal/{id}/versions/{version}/cancel` | {@see self::cancel()}      |
 * | `GET /legal/{id}/draft`                      | {@see self::getDraft()}    |
 * | `PATCH /legal/{id}/draft`                    | {@see self::patchDraft()}  |
 * | `DELETE /legal/{id}/draft`                   | {@see self::deleteDraft()} |
 * | `POST /legal/{id}/publish`                   | {@see self::publish()}     |
 *
 * What a write answers is the version as those who write see it. {@see LegalController} tells the refusals.
 *
 * @package oihana\api\controllers\legal
 * @author  Marc Alcaraz
 */
class LegalVersionsController extends LegalController
{
    /**
     * Cancels the version in force or the one to come, and tells why : `POST /legal/{id}/versions/{version}/cancel`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text, and `version`, its
     *                                       number.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The version.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function cancel( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name   = $this->nameOf( $args ) ;
            $number = $this->numberOf( $args ) ;
            $reason = $this->input->cancellation( $this->bodyOf( $request ) )[ LegalDocumentVersion::CANCELLED_REASON ] ;

            $this->register->cancel( $name , $number , $reason , $this->callerOf( $request ) ) ;

            return $this->success( $request , $response , $this->reader->version( $name , $number , null ) ) ;
        }) ;
    }

    /**
     * Gives the draft up : `DELETE /legal/{id}/draft?modified=2030-03-03T08:58:12.401Z`.
     *
     * `modified` is the date of the draft that was read : one somebody changed since then is not removed. Without it, neither is it.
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

            $this->register->discard( $this->nameOf( $args ) , is_string( $modified ) ? $modified : null ) ;

            return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
        }) ;
    }

    /**
     * Reads a version, with what it says : `GET /legal/{id}/versions/{version}`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text, and `version`, its
     *                                       number.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `manage` when the request does not.
     *
     * @return mixed The version.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $member  = $this->readerOf( $request , $init ) ;
            $lang    = $this->prepareLang( $request , $init ) ;
            $version = $this->reader->version( $this->nameOf( $args ) , $this->numberOf( $args ) , $member , $lang ) ;

            return $this->success( $request , $response , $version ) ;
        }) ;
    }

    /**
     * Reads the draft, with what it says : `GET /legal/{id}/draft`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `manage` when the request does not.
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
     * Reads the versions, the last one first, without what they say : `GET /legal/{id}/versions`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `manage` when the request does not.
     *
     * @return mixed The versions.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $member   = $this->readerOf( $request , $init ) ;
            $lang     = $this->prepareLang( $request , $init ) ;
            $versions = $this->reader->versions( $this->nameOf( $args ) , $member , $lang ) ;

            return $this->success( $request , $response , $versions , [ Output::TOTAL => count( $versions ) ] ) ;
        }) ;
    }

    /**
     * Writes the draft : `PATCH /legal/{id}/draft`. What the body leaves out stays.
     *
     * A text without a draft gets one, which starts from its last version. Else the body gives `modified`, the date of the draft that
     * was read : one somebody changed since then is not overwritten.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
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
            $name   = $this->nameOf( $args ) ;
            $fields = $this->input->draft( $this->bodyOf( $request ) ) ;

            $this->register->write( $name , $fields , $fields[ Schema::MODIFIED ] ?? null , $this->callerOf( $request ) ) ;

            return $this->success( $request , $response , $this->reader->draft( $name ) ) ;
        }) ;
    }

    /**
     * Publishes the draft, which becomes a version that no longer changes : `POST /legal/{id}/publish`.
     *
     * The body gives `modified`, the date of the draft that was read : a draft somebody changed since then is not published. It may
     * give `validFrom`, now when it is missing, and `validThrough`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the text.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The version.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function publish( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name   = $this->nameOf( $args ) ;
            $fields = $this->input->publication( $this->bodyOf( $request ) ) ;
            $number = $this->register->publish
            (
                $name ,
                $fields[ Schema::MODIFIED ] ,
                $this->callerOf( $request ) ,
                $fields[ LegalDocumentVersion::VALID_FROM    ] ?? null ,
                $fields[ LegalDocumentVersion::VALID_THROUGH ] ?? null
            ) ;

            return $this->success( $request , $response , $this->reader->version( $name , $number , null ) ) ;
        }) ;
    }

    /**
     * Returns the number of the version a route is about.
     *
     * @param array<string, mixed> $args The arguments of the route.
     *
     * @return int
     *
     * @throws Error404 When it is not a number : no version has it.
     */
    private function numberOf( array $args ) :int
    {
        $number = (string) ( $args[ RouteArgument::VERSION ] ?? '' ) ;

        return ctype_digit( $number ) ? (int) $number : throw new Error404( 'Not found' ) ;
    }
}
