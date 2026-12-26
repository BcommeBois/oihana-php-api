<?php

namespace oihana\api\medias\controllers\traits ;

use Casbin\Exceptions\CasbinException ;
use DI\Container ;
use oihana\api\medias\enums\MediaUsageField ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\RequestAttribute ;
use oihana\models\interfaces\GetModel ;
use org\schema\constants\Schema ;
use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use function oihana\core\container\resolveDependency ;

/**
 * Names the resources that hold media, in the links a controller answers : where a media is used
 * ({@see MediaUsagesTrait}), which media a property no longer takes ({@see MediaPropertyRuleTrait}).
 *
 * The name of a resource is read only for a caller who may read the resource — for everybody when its type is read without an
 * account ({@see MediaResource::$open}). A resource without a label is told by its `name` : null says that the caller may not
 * read it, or that it is gone.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaResourceNameTrait
{
    /**
     * The option of the types of resource that hold media : a {@see MediaResources} instance, or its service in the
     * container — the name of a resource is read with it.
     */
    public const string RESOURCES = 'resources' ;

    /**
     * The types of resource that hold media.
     */
    protected ?MediaResources $resources = null ;

    /**
     * Reads the types of resource from the options of the controller : {@see self::RESOURCES}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function initializeResources( Container $container , array $init ) :static
    {
        $resources = resolveDependency( $init[ self::RESOURCES ] ?? null , $container ) ;

        $this->resources = $resources instanceof MediaResources ? $resources : null ;

        return $this ;
    }

    /**
     * Adds to each link its resource — its type, its key, and its name when the caller may read it —, and the label and the
     * path of this type ({@see MediaUsageField}). The right to read a type is asked once, and never for one read without an
     * account : its route asks for none, so nobody holds it.
     *
     * @param Request|null $request The request.
     * @param list<object> $links   The links, of one media or of several.
     *
     * @return list<object>
     *
     * @throws CasbinException When a right cannot be checked.
     */
    protected function usedBy( ?Request $request , array $links ) :array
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
                $readable[ $type ] ??= $resource->open || is_string( $userId ) && $userId !== Char::EMPTY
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

    /**
     * Tells whether a value names a resource : a text, or the texts of its languages, one of them at least.
     */
    private function isResourceName( mixed $value ) :bool
    {
        $texts = is_object( $value ) ? get_object_vars( $value ) : (array) $value ;

        return array_any( $texts , static fn( mixed $text ) :bool => is_string( $text ) && trim( $text ) !== Char::EMPTY ) ;
    }

    /**
     * The name of a resource, read by the model of its type with the field its type names, else with its `name` : a label may
     * be left out. Null when the model cannot read one, or the resource is gone.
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

        $fields   = [ $resource->name => Filter::DEFAULT , MediaResource::DEFAULT_NAME => Filter::DEFAULT ] ;
        $document = $model->get( [ Arango::VALUE => $id , Arango::QUERY_FIELDS => $fields ] ) ;

        foreach ( is_object( $document ) ? array_keys( $fields ) : [] as $field )
        {
            $name = $document->{ $field } ?? null ;

            if ( ( is_string( $name ) || is_array( $name ) || is_object( $name ) ) && $this->isResourceName( $name ) )
            {
                return $name ;
            }
        }

        return null ;
    }
}
