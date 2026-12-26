<?php

namespace oihana\api\medias\controllers\traits ;

use LogicException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;

use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaUsageField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpParamStrategy ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\controllers\helpers\getParamBool ;
use function oihana\core\container\resolveDependency ;

/**
 * Where a media is used : {@see usages()}, `GET /medias/{id}/usages` — the resources it is linked to
 * ({@see MediaAttacher}), named as their type says ({@see MediaResources}) — and what refuses to take it away from them,
 * {@see useRefusal()}.
 *
 * The class that uses it uses {@see CatalogueRuleTrait}, and calls {@see initializeUsages()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaUsagesTrait
{
    /**
     * The option of the links between the media and the resources : a {@see MediaAttacher} instance, or its service in
     * the container — needed by {@see usages()}.
     */
    public const string ATTACHER = 'attacher' ;

    /**
     * The option of the types of resource that hold media : a {@see MediaResources} instance, or its service in the
     * container — {@see usages()} reads with it the name of a resource.
     */
    public const string RESOURCES = 'resources' ;

    /**
     * The method that reads where a media is used, {@see usages()} : the method of its route.
     */
    public const string USAGES = 'usages' ;

    /**
     * The links between the media and the resources, needed by {@see usages()}.
     */
    protected ?MediaAttacher $attacher = null ;

    /**
     * The types of resource that hold media.
     */
    protected ?MediaResources $resources = null ;

    /**
     * Reads where a media is used : `GET /medias/{id}/usages` — the links of the media to the resources, by type,
     * resource, property and position.
     *
     * ```json
     * [ { "_key" : "7001" , "_from" : "shops/12" , "additionalType" : "shops" , "property" : "photos" , "position" : 0 , "origin" : "manual" ,
     *     "resource" : { "additionalType" : "shops" , "id" : "12" , "name" : "Harbour shop" } ,
     *     "resourceType" : { "_key" : "shops" , "alternateName" : { "en" : "Shops" } , "path" : "/shops" , "fields" : { "photos" : true } } } ]
     * ```
     *
     * Each link names its resource ({@see MediaUsageField}) ; its name is read only for a caller who may read the
     * resource — the route `GET {path}/:id` of its type —, null for any other, for a type the controller does not know,
     * and for a resource gone. `resourceType` tells the label and the path of its type ({@see MediaResource::type()}), null for a
     * type the controller does not know.
     *
     * A media of a catalogue the caller cannot read answers `404`. A media of the trash keeps its links : they are read
     * by whoever manages its catalogue — the others get `404`, or `403` when they read the catalogue.
     *
     * @param Request|null        $request  The request.
     * @param Response|null       $response The response.
     * @param array<string,mixed> $args     The arguments of the route : `id`, the key of the media.
     * @param array<string,mixed> $init     Unused, kept for the signature of a route.
     *
     * @return mixed The response, or the links without a response.
     *
     * @throws BindException   If the bind variable of the rule is already bound to another value.
     * @throws CasbinException When the capability cannot be checked.
     * @throws LogicException  When the controller has no links.
     */
    public function usages( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        $attacher = $this->attacher ?? throw new LogicException( 'The media controller needs the links to read where a media is used.' ) ;

        $key    = $this->keyOf( $args ) ;
        $denial = null ;

        if ( !is_object( $this->readMedia( $request , $key ) ) && $this->managed( $request , $args , true , $denial ) === null )
        {
            return $this->fail( $request , $response , $denial ?? HttpStatusCode::NOT_FOUND ) ;
        }

        return $this->success( $request , $response , $this->usedBy( $request , $attacher->usages( $key ) ) ) ;
    }

    /**
     * Whether the caller confirms that the resources that use a media no longer show it : `?force=true`, in the address
     * only — never in a body, which holds the properties of the media.
     *
     * @param Request|null $request The request.
     *
     * @return bool
     */
    protected function confirms( ?Request $request ) :bool
    {
        return getParamBool( $request , MediaQuery::FORCE , [] , false , HttpParamStrategy::QUERY ) === true ;
    }

    /**
     * Reads the links between the media and the resources, and the types of resource, from the options of the
     * controller : {@see self::ATTACHER} and {@see self::RESOURCES}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeUsages( Container $container , array $init ) :static
    {
        $attacher  = resolveDependency( $init[ self::ATTACHER  ] ?? null , $container ) ;
        $resources = resolveDependency( $init[ self::RESOURCES ] ?? null , $container ) ;

        $this->attacher  = $attacher  instanceof MediaAttacher  ? $attacher  : null ;
        $this->resources = $resources instanceof MediaResources ? $resources : null ;

        return $this ;
    }

    /**
     * Why a media is not taken away from the resources that use it ({@see MediaAttacher::assertReleasable()}), whatever the
     * caller confirms. Asked once the caller is known to have the right : the refusal tells how many times it is used.
     *
     * @param Request|null $request The request.
     * @param string       $key     The key of the media.
     *
     * @return MediaRejectedException|null Null when it may be taken away, or when the controller has no links.
     *
     * @throws BindException
     */
    protected function useRefusal( ?Request $request , string $key ) :?MediaRejectedException
    {
        try
        {
            $this->attacher?->assertReleasable( [ $key ] , $this->confirms( $request ) ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $rejection ;
        }

        return null ;
    }

    /**
     * The name of a resource, read by the model of its type with the field its type names ; null when the model cannot
     * read one, or the resource is gone.
     *
     * @return string|array<mixed>|object|null A text, or the texts of its languages.
     */
    private function resourceName( MediaResource $resource , string $id ) :string|array|object|null
    {
        if ( $id === Char::EMPTY || !$this->container->has( $resource->model ) )
        {
            return null ;
        }

        $model = $this->container->get( $resource->model ) ;

        if ( !$model instanceof GetModel )
        {
            return null ;
        }

        $document = $model->get( [ Arango::VALUE => $id , Arango::QUERY_FIELDS => [ $resource->name => Filter::DEFAULT ] ] ) ;
        $name     = is_object( $document ) ? ( $document->{ $resource->name } ?? null ) : null ;

        return is_string( $name ) || is_array( $name ) || is_object( $name ) ? $name : null ;
    }

    /**
     * Adds to each link its resource — its type, its key, and its name when the caller may read it —, and the label and the
     * path of this type ({@see MediaUsageField}). The right to read a type is asked once.
     *
     * @param list<object> $links The links of a media.
     *
     * @return list<object>
     *
     * @throws CasbinException When a right cannot be checked.
     */
    private function usedBy( ?Request $request , array $links ) :array
    {
        $userId   = $request?->getAttribute( RequestAttribute::USER_ID ) ;
        $readable = [] ;
        $named    = [] ;

        foreach ( $links as $link )
        {
            $type     = $link->{ Schema::ADDITIONAL_TYPE } ?? null ;
            $from     = $link->{ Schema::_FROM } ?? null ;
            $type     = is_string( $type ) ? $type : Char::EMPTY ;
            $id       = is_string( $from ) && str_contains( $from , Char::SLASH ) ? substr( $from , strpos( $from , Char::SLASH ) + 1 ) : Char::EMPTY ;
            $resource = $this->resources?->get( $type ) ;
            $name     = null ;

            if ( $resource !== null )
            {
                $readable[ $type ] ??= is_string( $userId ) && $userId !== Char::EMPTY
                    && ( $this->capabilityEnforcer?->enforceObjectAction( $userId , $resource->path . Char::SLASH . Char::COLON . Arango::ID , HttpMethod::GET ) ?? false ) ;

                $name = $readable[ $type ] ? $this->resourceName( $resource , $id ) : null ;
            }

            $usage = (object) get_object_vars( $link ) ;

            $usage->{ MediaUsageField::RESOURCE } =
            [
                Schema::ADDITIONAL_TYPE => $type ,
                MediaUsageField::ID     => $id ,
                MediaUsageField::NAME   => $name ,
            ] ;

            $usage->{ MediaUsageField::RESOURCE_TYPE } = $resource?->type() ;

            $named[] = $usage ;
        }

        return $named ;
    }
}
