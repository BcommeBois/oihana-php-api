<?php

namespace oihana\api\controllers\help ;

use InvalidArgumentException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\help\HelpUnansweredSearches ;
use oihana\controllers\traits\prepare\PrepareLimit ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\help\HelpUnansweredSearch ;

use function oihana\core\container\resolveDependency ;

/**
 * The routes of the searches that no help guide answers.
 *
 * | Route | Method | For |
 * |---|---|---|
 * | `GET /help/searches`         | {@see self::list()}   | those who write the guides |
 * | `POST /help/searches`        | {@see self::post()}   | those who read them |
 * | `DELETE /help/searches/{id}` | {@see self::delete()} | those who write the guides |
 *
 * The application gives each one its permission. It declares `/help/searches` before `/help/{id}`, and no guide takes this name : see
 * {@see \oihana\api\help\HelpInput::RESERVED_NAMES}.
 *
 * 🚨 The searches do not tell who made them. An application that keeps a log of what is written leaves `POST /help/searches` out of it.
 *
 * {@see HelpController} tells the refusals.
 *
 * @package oihana\api\controllers\help
 * @author  Marc Alcaraz
 */
class HelpSearchesController extends HelpController
{
    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of {@see HelpController}, with {@see self::SEARCHES}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When an option of {@see HelpController} is missing, or the memory of the searches.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $searches = resolveDependency( $init[ self::SEARCHES ] ?? null , $container ) ;

        if( !$searches instanceof HelpUnansweredSearches )
        {
            throw new InvalidArgumentException( static::class . ' needs the memory of the searches.' ) ;
        }

        $this->searches = $searches ;
    }

    use PrepareLimit ;

    /**
     * The option of the memory of the searches : a {@see HelpUnansweredSearches}, or its service in the container.
     */
    public const string SEARCHES = 'searches' ;

    /**
     * The memory of the searches.
     */
    private readonly HelpUnansweredSearches $searches ;

    /**
     * Removes a search, once its guide is written : `DELETE /help/searches/{id}`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the key of the search.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed `204`.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function delete( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $response , $args ) :mixed
        {
            $this->searches->remove( $this->nameOf( $args ) ) ;

            return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
        }) ;
    }

    /**
     * Reads the searches, the most searched first : `GET /help/searches`, with `limit` and `offset` for a page of them.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     The values the route gives to `limit` and `offset` when the request does not.
     *
     * @return mixed The searches ; `total` counts them all.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $init ) :mixed
        {
            $searches = $this->searches->all() ;
            $limit    = $this->prepareLimit( $request , $init ) ;
            $page     = array_slice( $searches , $this->prepareOffset( $request , $init ) , $limit > 0 ? $limit : null ) ;

            return $this->success( $request , $response , $page , [ Output::COUNT => count( $page ) , Output::TOTAL => count( $searches ) ] ) ;
        }) ;
    }

    /**
     * Tells a search that no guide answers : `POST /help/searches`, with `{ "search" : "redo an invoice" }`, and `?lang=`, the language the
     * guides were searched in.
     *
     * The guides are searched again before it is counted. The answer never tells whether it was.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     The value the route gives to `lang` when the request does not.
     *
     * @return mixed `204`.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $init ) :mixed
        {
            $search = $this->input->search( $this->bodyOf( $request ) )[ HelpUnansweredSearch::SEARCH ] ;

            $this->searches->record( $search , $this->prepareLang( $request , $init ) ) ;

            return $response?->withStatus( HttpStatusCode::NO_CONTENT ) ;
        }) ;
    }
}
