<?php

namespace oihana\api\controllers\help ;

use InvalidArgumentException ;
use ReflectionException ;
use Throwable ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\controllers\traits\IconWriteTrait ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpPage ;
use oihana\arango\controllers\traits\PrepareFacetCountsLimitTrait ;
use oihana\arango\controllers\traits\PrepareFacetCountsTrait ;
use oihana\arango\enums\Arango ;
use oihana\auth\controllers\traits\CapabilityFieldsTrait ;
use oihana\controllers\traits\prepare\PrepareFilter ;
use oihana\controllers\traits\prepare\PrepareLimit ;
use oihana\controllers\traits\prepare\PrepareSearch ;
use oihana\controllers\traits\prepare\PrepareSort ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\medias\controllers\traits\MediaHeldTrait ;
use oihana\medias\controllers\traits\MediaPropertyWriteTrait ;
use oihana\medias\enums\MediaRelation ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\help\HelpGuide ;

/**
 * The routes of the help guides.
 *
 * | Route | Method |
 * |---|---|
 * | `GET /help`                 | {@see self::list()}      |
 * | `POST /help`                | {@see self::post()}      |
 * | `PUT /help/order`           | {@see self::order()}     |
 * | `GET /help/{id}`            | {@see self::get()}       |
 * | `PATCH /help/{id}`          | {@see self::patch()}     |
 * | `DELETE /help/{id}`         | {@see self::delete()}    |
 * | `POST /help/{id}/publish`   | {@see self::publish()}   |
 * | `POST /help/{id}/unpublish` | {@see self::unpublish()} |
 *
 * The application declares `/help/order` before `/help/{id}`, and refuses `order` as a name : see
 * {@see HelpInput::RESERVED_NAMES}. {@see HelpSearchesController} has the routes of the searches without an answer.
 *
 * What a write answers is the guide as those who write see it. {@see HelpController} tells the refusals.
 *
 * A guide has an icon once the application gives the options of {@see MediaPropertyWriteTrait}. Its key is written with the other
 * fields, and `null` takes it out :
 *
 * ```http
 * PATCH /help/from-basket-to-quote
 *
 * { "color" : "#22C55E" , "icon" : "1048576" }
 * ```
 *
 * The media is checked first : when it is refused, nothing is written, not even the color. The answer tells the `reason`, and the
 * field under `property`. Without these options, `icon` is refused as any unknown field.
 *
 * A guide is for everybody, or for some readers once the register has its {@see \oihana\api\audience\AudienceRegister}. The lists are
 * sent together, and empty ones open the guide to everybody. `profiles` may be left out of a guide that has none :
 *
 * ```http
 * PATCH /help/set-a-role
 *
 * { "profiles" : [ "4101" ] , "roles" : [ "2101" ] , "users" : [ "73005" ] }
 * ```
 *
 * The application says which permission they need, with the capabilities of the controller ({@see CapabilityFieldsTrait}). Without this
 * permission, the answer is `403`. Only who writes is told the readers.
 *
 * ```php
 * ControllerParam::CAPABILITIES =>
 * [
 *     Capability::OBJECT => '/help' ,
 *     Capability::FIELDS => [ Capability::VALUES => [ 'help:audience.update' => HelpRegister::AUDIENCE_FIELDS ] ] ,
 * ] ,
 * ```
 *
 * The icon is shown once the application gives those of {@see MediaHeldTrait} : the model that reads the icon of the guides, under
 * {@see MediaRelation::ITSELF}. The icon is read apart, once the guides are : one that cannot be read keeps no guide from being
 * shown.
 *
 * @package oihana\api\controllers\help
 * @author  Marc Alcaraz
 */
class HelpGuidesController extends HelpController
{
    /**
     * Creates the controller.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The options of {@see HelpController}, and those of {@see MediaHeldTrait}, for the
     *                                        icon ; with {@see MediaRelation::RESOURCE}, those of {@see MediaPropertyWriteTrait}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When an option of {@see HelpController} is missing, or when the icon is half set.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeMediaHeld( $container , $init ) ;

        if( isset( $init[ MediaRelation::RESOURCE ] ) )
        {
            $this->initializeMediaWrites( $container , $init ) ;
        }
    }

    use CapabilityFieldsTrait        ,
        IconWriteTrait               ,
        MediaHeldTrait               ,
        PrepareFacetCountsLimitTrait ,
        PrepareFacetCountsTrait      ,
        PrepareFilter                ,
        PrepareLimit                 ,
        PrepareSearch                ,
        PrepareSort                  ;

    /**
     * Removes a guide, whatever its state, with its draft and what it said before : `DELETE /help/{id}`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide.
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
     * Reads a guide, with what it says : `GET /help/{id}`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `manage` when the request does not.
     *
     * @return mixed The guide.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function get( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $manage = $this->manages( $request , $init ) ;
            $guide  = $this->reader->guide
            (
                $this->nameOf( $args ) ,
                $manage ,
                $this->prepareLang( $request , $init ) ,
                $this->memberOf( $request , $manage )
            ) ;

            $this->showMediaHeld( $request , $guide ) ;

            return $this->success( $request , $response , $guide ) ;
        }) ;
    }

    /**
     * Reads the guides, without what they say : `GET /help`.
     *
     * | Parameter | What it does |
     * |---|---|
     * | `search`           | gives the guides that say it, the best one first, each with `match` |
     * | `filter`           | keeps some guides : by `about` and `places`, and for who writes by `status`, `pending`, `inLanguage`, `modified` and `modifiedBy` |
     * | `facetCounts`      | counts the guides kept by `about` or `places`, and for who writes by `status`, `pending` or `inLanguage` : the answer gives them under `facets` |
     * | `facetCountsLimit` | how many values each one counts |
     * | `sort`             | `position`, the default, or `alternateName`, and `modified` for who writes ; `-` before it turns the order round |
     * | `limit`, `offset`  | a page of them ; `total` counts them all |
     *
     * When no guide has all the words that are searched, a reader is given the closest ones, and the answer holds `closest: true`.
     *
     * They are read by {@see \oihana\api\help\HelpReader::page()}.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     The values the route gives to `lang` and `manage` when the request does not.
     *
     * @return mixed The guides.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $manage = $this->manages( $request , $init ) ;
            $page   = $this->reader->page
            (
                [
                    Arango::FACET_COUNTS       => $this->prepareFacetCounts     ( $request , $init ) ,
                    Arango::FACET_COUNTS_LIMIT => $this->prepareFacetCountsLimit( $request , $init ) ,
                    Arango::FILTER             => $this->prepareFilter          ( $request , $init ) ,
                    Arango::LIMIT              => $this->prepareLimit           ( $request , $init ) ,
                    Arango::OFFSET             => $this->prepareOffset          ( $request , $init ) ,
                    Arango::SEARCH             => $this->prepareSearch          ( $request , $init ) ,
                    Arango::SORT               => $this->prepareSort            ( $request , $init ) ,
                ] ,
                $manage ,
                $this->prepareLang( $request , $init ) ,
                $this->memberOf( $request , $manage )
            ) ;

            $options =
            [
                ...( $page->closest         ? [ HelpPage::CLOSEST => true          ] : [] ) ,
                ...( $page->facets !== null ? [ Arango::FACETS    => $page->facets ] : [] ) ,
            ] ;

            return $this->listed( $request , $response , $page->guides , $page->total , $options ) ;
        }) ;
    }

    /**
     * Sorts the guides of a subject : `PUT /help/order`.
     *
     * The body gives `about`, the subject, and `guides`, the names of all its guides, those that are not online included. When one is
     * missing or unknown, nothing is written : somebody added or moved one meanwhile.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The guides of the subject, in their new order.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function order( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $fields = $this->input->ordering( $this->bodyOf( $request ) ) ;
            $about  = $fields[ HelpGuide::ABOUT ] ;

            $this->register->order( $about , $fields[ HelpInput::GUIDES ] ) ;

            return $this->listed( $request , $response , $this->reader->guides( manage : true , about : $about ) ) ;
        }) ;
    }

    /**
     * Changes what belongs to a guide, not what it says : `PATCH /help/{id}`. What the body leaves out stays.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The guide.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function patch( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name   = $this->nameOf( $args ) ;
            $body   = $this->enforceFields( $request , $this->bodyOf( $request ) ) ;
            $icon   = $this->takeIcon( $body ) ;
            $fields = $this->input->change( $body ) ;

            $this->checkIcon( $request , $name , $icon ) ;

            $this->register->change( $name , $fields , $this->callerOf( $request ) , touched : $icon !== [] ) ;

            $this->linkIcon( $request , $name , $icon ) ;

            return $this->written( $request , $response , $name ) ;
        }) ;
    }

    /**
     * Creates a guide, that its readers do not see yet : `POST /help`.
     *
     * What the body says of the guide, its title for instance, makes its first draft.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     Unused, kept for the signature of a route.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The guide, `201`.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function post( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $body   = $this->enforceFields( $request , $this->bodyOf( $request ) ) ;
            $icon   = $this->takeIcon( $body ) ;
            $fields = $this->input->creation( $body ) ;
            $name   = $fields[ Schema::NAME ] ;

            $this->checkIcon( $request , null , $icon ) ;

            $this->register->create( $name , $fields , $this->callerOf( $request ) , $this->cataloguesOf( $request ) ) ;

            $this->linkIcon( $request , $name , $icon ) ;

            return $this->written( $request , $response , $name , HttpStatusCode::CREATED ) ;
        }) ;
    }

    /**
     * Publishes the draft of a guide, which replaces what is online : `POST /help/{id}/publish`.
     *
     * The body gives `modified`, the date of the draft that was read : a draft somebody changed since then is not published. Without
     * a draft, a guide taken offline is put online again.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The guide.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function publish( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name     = $this->nameOf( $args ) ;
            $modified = $this->input->publication( $this->bodyOf( $request ) )[ Schema::MODIFIED ] ?? null ;

            $this->register->publish( $name , $modified , $this->callerOf( $request ) ) ;

            return $this->written( $request , $response , $name ) ;
        }) ;
    }

    /**
     * Takes a guide offline : `POST /help/{id}/unpublish`.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param array<string, mixed> $args     The arguments of the route : `id`, the short name of the guide.
     * @param array<string, mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The guide.
     *
     * @throws Throwable When the base cannot be read or written.
     */
    public function unpublish( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->answer( $request , $response , function() use ( $request , $response , $args , $init ) :mixed
        {
            $name = $this->nameOf( $args ) ;

            $this->register->unpublish( $name , $this->callerOf( $request ) ) ;

            return $this->written( $request , $response , $name ) ;
        }) ;
    }

    /**
     * Answers some guides, with their icons.
     *
     * @param Request|null         $request  The request.
     * @param Response|null        $response The response.
     * @param list<object>         $guides   The guides.
     * @param int|null             $total    How many there are, whatever the page ; `null` when these are all of them.
     * @param array<string, mixed> $options  What the answer gives beside them.
     *
     * @return mixed
     *
     * @throws Throwable When the icons cannot be asked.
     */
    private function listed( ?Request $request , ?Response $response , array $guides , ?int $total = null , array $options = [] ) :mixed
    {
        $this->showMediaHeld( $request , $guides ) ;

        return $this->success( $request , $response , $guides ,
        [
            Output::COUNT   => count( $guides ) ,
            Output::OPTIONS => $options ,
            Output::TOTAL   => $total ?? count( $guides ) ,
        ]) ;
    }

    /**
     * Answers the guide that was just written.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param string        $name     The short name of the guide.
     * @param int           $status   The status of the answer.
     *
     * @return mixed
     *
     * @throws Throwable When the base cannot be read.
     */
    private function written( ?Request $request , ?Response $response , string $name , int $status = HttpStatusCode::OK ) :mixed
    {
        $guide = $this->reader->guide( $name , manage : true ) ;

        $this->showMediaHeld( $request , $guide ) ;

        return $this->success( $request , $response , $guide , [ Output::STATUS => $status ] ) ;
    }
}
