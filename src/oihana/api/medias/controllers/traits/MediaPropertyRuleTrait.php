<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;
use LogicException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\MediaProperty ;
use oihana\api\medias\MediaPropertyReview ;
use oihana\enums\Char ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaRelationFields ;
use function oihana\api\medias\helpers\mediaThumbnails ;
use function oihana\core\container\resolveDependency ;

/**
 * The rule of a property, asked rather than written :
 *
 * - {@see rule()} tells what a property takes, to who chooses a media for it ;
 * - {@see check()} tries another rule, and tells how many media it would refuse ;
 * - {@see unadmitted()} lists the media the rule refuses today.
 *
 * The class that uses it is the controller of the properties, and calls {@see initializeRules()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaPropertyRuleTrait
{
    use MediaResourceNameTrait ;

    /**
     * The option of the register of the catalogues : an instance, or its service in the container.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The method that tries a rule, {@see check()} : the method of its route.
     */
    public const string CHECK = 'check' ;

    /**
     * The most links a page holds when the request and the controller tell none.
     */
    public const int LIMIT = 50 ;

    /**
     * The option of the object of the media controller, `/medias` : the capabilities of a catalogue are checked on it, and
     * the addresses of the media start with it.
     */
    public const string MEDIAS = 'medias' ;

    /**
     * The method that reads what a property takes, {@see rule()} : the method of its route.
     */
    public const string RULE = 'rule' ;

    /**
     * The method that lists the media a property no longer takes, {@see unadmitted()} : the method of its route.
     */
    public const string UNADMITTED = 'unadmitted' ;

    /**
     * The register of the catalogues.
     */
    protected ?Catalogues $catalogues = null ;

    /**
     * The object of the media controller.
     */
    protected string $medias = Char::EMPTY ;

    /**
     * Tries a rule on the media a property holds : `POST /medias/properties/{id}/check`, a JSON body.
     *
     * The body is the one of a change, and is refused as the change would be ; nothing is written. The answer tells what
     * the property would hold with this rule :
     *
     * ```json
     * { "_key" : "shops.photos" , "mediaCount" : 48 , "trashCount" : 0 , "unadmittedCount" : 3 , "unadmittedReasons" : { "minWidth" : 3 } }
     * ```
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the property.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the counts without a response.
     *
     * @throws BindException
     * @throws LogicException When the controller has no review.
     */
    public function check( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $review = $this->reviewed() ;

        return $this->changed
        (
            $request ,
            $response ,
            $args ,
            $this->properties->preview( ... ) ,
            static fn( MediaProperty $property , string $key ) :array => [ Schema::_KEY => $key , ...( $review->measure( [ $property ] )[ $key ] ?? [] ) ]
        ) ;
    }

    /**
     * Reads what a property takes, for who chooses a media or sends a file : `GET /medias/properties/{id}/rule`.
     *
     * ```json
     * { "_key" : "shops.logo" , "alternateName" : { "en" : "Logo" } , "active" : true , "required" : false , "onRemove" : "keep" ,
     *   "max" : 1 , "minWidth" : null , "minHeight" : null ,
     *   "catalogues" : [ { "_key" : "posters" , "alternateName" : { "en" : "Posters" } , "active" : true ,
     *                      "mimeTypes" : [ "image/webp" ] , "maxBytes" : 512000 } ] }
     * ```
     *
     * - The catalogues are those the caller reads, and those that share a type of file with the property : an empty list
     *   says that the caller can choose nothing.
     * - The types of file are those the catalogue and the property both take, images alone when the property asks for a
     *   smallest one ; the largest file, the smaller of the two.
     * - A catalogue whose `active` is false gives the media it holds, and takes no file.
     * - `onRemove` tells what becomes of a media the property lets go : who removes it is warned before a file is erased.
     * - `alternateName` is null for a property without a label.
     *
     * Nothing else of the property is told : who made it, how many media it holds, what goes wrong with it.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the property.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the rule without a response. `404` for a property that does not exist.
     *
     * @throws CasbinException          When a capability cannot be checked.
     * @throws InvalidArgumentException When the property cannot be read.
     * @throws LogicException           When the controller has no catalogues.
     */
    public function rule( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $register = $this->registered() ;
        $document = $this->properties->find( $this->keyOf( $args ) ) ;

        if ( $document === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $property   = MediaProperty::fromArray( $document ) ;
        $label      = $document->{ MediaPropertyField::ALTERNATE_NAME } ?? null ;
        $catalogues = [] ;

        foreach ( $property->catalogues as $key )
        {
            $catalogue = $register->get( $key ) ;

            if ( $catalogue === null || !$this->readsCatalogue( $request , $key ) )
            {
                continue ;
            }

            $mimeTypes = $property->accepts( $catalogue ) ;

            if ( $mimeTypes === [] && ( $property->mimeTypes !== [] || $property->asksImages() ) )
            {
                continue ;
            }

            $catalogues[] =
            [
                Schema::_KEY                   => $key ,
                Schema::ALTERNATE_NAME         => $this->defaultLang === null ? $catalogue->alternateName ?? $catalogue->name : $catalogue->labels( $this->defaultLang ) ,
                MediaPropertyField::ACTIVE     => $catalogue->active ,
                MediaPropertyField::MIME_TYPES => $mimeTypes ,
                MediaPropertyField::MAX_BYTES  => min( $catalogue->maxBytes , $property->maxBytes ?? $catalogue->maxBytes ) ,
            ] ;
        }

        return $this->success( $request , $response ,
        [
            Schema::_KEY                       => $property->key() ,
            MediaPropertyField::ALTERNATE_NAME => is_string( $label ) && $this->defaultLang !== null ? [ $this->defaultLang => $label ] : $label ,
            MediaPropertyField::ACTIVE         => $property->active ,
            MediaPropertyField::REQUIRED       => $property->required ,
            MediaPropertyField::ON_REMOVE      => $property->onRemove ,
            MediaPropertyField::MAX            => $property->max ,
            MediaPropertyField::MIN_WIDTH      => $property->minWidth ,
            MediaPropertyField::MIN_HEIGHT     => $property->minHeight ,
            MediaPropertyField::CATALOGUES     => $catalogues ,
        ]) ;
    }

    /**
     * Lists the media a property no longer takes : `GET /medias/properties/{id}/unadmitted`, page by page (`limit`,
     * `offset`), by resource and position.
     *
     * ```json
     * [ { "_key" : "7001" , "_from" : "shops/12" , "additionalType" : "shops" , "property" : "photos" , "position" : 0 ,
     *     "reasons" : [ "maxBytes" ] , "media" : { "_key" : "1048576" , "name" : "front.webp" , "contentSize" : 9437184 , … } ,
     *     "resource" : { "additionalType" : "shops" , "id" : "12" , "name" : "Harbour shop" } , "resourceType" : { "_key" : "shops" , … } } ]
     * ```
     *
     * The media of the trash are left out : no resource shows them. A media the caller cannot read — its catalogue, or the
     * closed folder it lies in — keeps its line, its `media` reduced to `_key` : the count of the property counts it.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the property.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the links without a response. `404` for a property that does not exist.
     *
     * @throws BindException
     * @throws CasbinException          When a right cannot be checked.
     * @throws InvalidArgumentException When the property cannot be read.
     * @throws LogicException           When the controller has no review, or no catalogues.
     */
    public function unadmitted( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $review   = $this->reviewed() ;
        $register = $this->registered() ;
        $document = $this->properties->find( $this->keyOf( $args ) ) ;

        if ( $document === null )
        {
            return $this->fail( $request , $response , HttpStatusCode::NOT_FOUND ) ;
        }

        $fields = mediaRelationFields( $this->medias ) ;

        unset( $fields[ MediaLinkField::POSITION ] ) ;

        $params = [] ;
        $limit  = $this->prepareLimit( $request , $init , $params ) ;
        $limit  = $limit > 0 ? $limit : self::LIMIT ;
        $offset = $this->prepareOffset( $request , $init , $params ) ;
        $links  = $review->unadmitted( MediaProperty::fromArray( $document ) , $fields ) ;
        $page   = array_map
        (
            fn( object $link ) :object => (object)
            [
                ...get_object_vars( $link ) ,
                MediaLinkField::MEDIA => $this->shownMedia( $request , $register , (object) ( $link->{ MediaLinkField::MEDIA } ?? null ) ) ,
            ] ,
            array_slice( $links , $offset , $limit )
        ) ;

        return $this->success
        (
            $request ,
            $response ,
            $this->usedBy( $request , $page ) ,
            [
                Output::COUNT  => count( $page ) ,
                Output::LIMIT  => $limit ,
                Output::OFFSET => $offset ,
                Output::TOTAL  => count( $links ) ,
            ]
        ) ;
    }

    /**
     * Reads the options of the rules : {@see self::CATALOGUES}, {@see self::MEDIAS} and {@see self::RESOURCES}. Each is
     * optional : a route that needs one missing says so.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeRules( Container $container , array $init ) :static
    {
        $catalogues = resolveDependency( $init[ self::CATALOGUES ] ?? null , $container ) ;
        $medias     = $init[ self::MEDIAS ] ?? null ;

        $this->catalogues = $catalogues instanceof Catalogues ? $catalogues : null ;
        $this->medias     = is_string( $medias ) ? $medias : Char::EMPTY ;

        return $this->initializeResources( $container , $init ) ;
    }

    /**
     * Whether the caller reads a catalogue : the capability of the catalogue, on the object of the media controller.
     *
     * @param Request|null $request   The request.
     * @param string       $catalogue The key of the catalogue.
     *
     * @return bool
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    private function readsCatalogue( ?Request $request , string $catalogue ) :bool
    {
        $userId = $request?->getAttribute( RequestAttribute::USER_ID ) ;

        return is_string( $userId )
            && $userId !== Char::EMPTY
            && $this->capabilityEnforcer?->has( $userId , $this->medias , mediaCatalogueCapability( $catalogue ) ) === true ;
    }

    /**
     * Returns the register of the catalogues, needed by a route.
     *
     * @throws LogicException When the controller has none, or not the object their capabilities are checked on.
     */
    private function registered() :Catalogues
    {
        if ( $this->catalogues === null || $this->medias === Char::EMPTY )
        {
            throw new LogicException( 'The controller of the properties needs the catalogues, and the object of the media controller, to tell what a property takes.' ) ;
        }

        return $this->catalogues ;
    }

    /**
     * Returns the review, needed by a route.
     *
     * @throws LogicException When the controller has none.
     */
    private function reviewed() :MediaPropertyReview
    {
        return $this->review ?? throw new LogicException( 'The controller of the properties needs the review to tell which media a property refuses.' ) ;
    }

    /**
     * Returns a media of a list as the caller reads it : with its copies, or its key alone when the caller cannot read it.
     *
     * @param Request|null $request  The request.
     * @param Catalogues   $register The register of the catalogues.
     * @param object       $media    The media, as {@see MediaPropertyReview::unadmitted()} gives it.
     *
     * @return object
     *
     * @throws CasbinException When the capability cannot be checked.
     */
    private function shownMedia( ?Request $request , Catalogues $register , object $media ) :object
    {
        $catalogue = $media->{ MediaProp::CATALOGUE } ?? null ;

        if ( ( $media->{ MediaProp::CLOSED_IN } ?? null ) !== null || !is_string( $catalogue ) || !$this->readsCatalogue( $request , $catalogue ) )
        {
            return (object) [ Schema::_KEY => $media->{ Schema::_KEY } ?? null ] ;
        }

        foreach ( [ MediaProp::CLOSED_IN , MediaProp::SOURCE , MediaProp::TRASHED , Schema::EXPIRES ] as $hidden )
        {
            unset( $media->{ $hidden } ) ;
        }

        $shown = $media ; // the same object : its copies are written in it

        mediaThumbnails( $register , $shown ) ;

        return $media ;
    }
}
