<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\enums\Arango ;
use oihana\enums\Char ;
use oihana\enums\http\RequestAttribute ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use function oihana\api\medias\helpers\mediaCatalogueCapability ;
use function oihana\api\medias\helpers\mediaIsPublic ;
use function oihana\api\medias\helpers\mediaShortForm ;
use function oihana\api\medias\helpers\mediaThumbnails ;
use function oihana\core\container\resolveDependency ;

/**
 * Shows the media of a resource in its own record, for the controller of the resource — one field by property, read
 * through its relation ({@see \oihana\api\medias\helpers\mediaPropertyRelation()}) :
 *
 * - before a query, {@see bindMediaRelations()} binds {@see MediaRelation::BIND} to the catalogues the caller reads ;
 * - after it, {@see presentMediaRelations()} gives the media of the record their copies, `thumbnail`.
 *
 * A record may hold another one that shows media too : the category of a product, and its icon. The field is then given by
 * its path, `category.icon`, and its media may be shown in a short form ({@see MediaRelation::SHORT}).
 *
 * The capabilities of the catalogues are those of the media library, read on its object ({@see MediaRelation::OBJECT}),
 * whatever the object of the controller of the resource.
 *
 * A record a visitor reads without an account shows no media, since a visitor reads no catalogue. The controller names those
 * everybody reads in its records ({@see MediaRelation::OPEN}) : their public media are then shown to all.
 *
 * ```php
 * class ShopsController extends DocumentsController
 * {
 *     public function __construct( Container $container , array $init = [] )
 *     {
 *         parent::__construct( $container , $init ) ;
 *         $this->initializeMediaRelations( $container , $init ) ;
 *     }
 *
 *     use MediaRelationTrait ;
 *
 *     protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) :void
 *     {
 *         parent::afterModelCall( $request , $init , $result ) ;
 *         $this->presentMediaRelations( $result ) ;
 *     }
 *
 *     protected function beforeModelCall( ?Request $request , array &$init ) :void
 *     {
 *         parent::beforeModelCall( $request , $init ) ;
 *         $this->bindMediaRelations( $request , $init ) ;
 *     }
 * }
 * ```
 *
 * The class that uses it holds a capability enforcer (`$capabilityEnforcer`), as every documents controller does.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaRelationTrait
{
    /**
     * The register of the catalogues.
     */
    protected Catalogues $mediaCatalogues ;

    /**
     * The fields of a record that hold media, shown whole — names or paths.
     *
     * @var list<string>
     */
    protected array $mediaRelationFields = [] ;

    /**
     * The object the capabilities of the catalogues are given on.
     */
    protected string $mediaRelationObject = '' ;

    /**
     * The keys of the catalogues everybody reads in the records, whatever the rights of the caller.
     *
     * @var list<string>
     */
    protected array $mediaRelationOpen = [] ;

    /**
     * The absolute address of the route that reads a file without a token ; null keeps every address with a token.
     */
    protected ?string $mediaRelationPublicUrl = null ;

    /**
     * The fields of a record that hold media, shown in their short form — names or paths.
     *
     * @var list<string>
     */
    protected array $mediaRelationShort = [] ;

    /**
     * Returns the keys of the catalogues the caller of a request reads, on the object of the media library.
     *
     * @param Request|null $request The current request.
     *
     * @return list<string> Empty without a request, an authenticated user or a capability enforcer.
     *
     * @throws CasbinException
     */
    public function mediaRelationCatalogues( ?Request $request ) :array
    {
        $userId   = $request?->getAttribute( RequestAttribute::USER_ID ) ;
        $enforcer = $this->capabilityEnforcer ;

        if ( $enforcer === null || !is_string( $userId ) || $userId === '' )
        {
            return [] ;
        }

        return array_values
        (
            array_filter
            (
                $this->mediaCatalogues->keys() ,
                fn( string $key ) :bool => $enforcer->has( $userId , $this->mediaRelationObject , mediaCatalogueCapability( $key ) )
            )
        ) ;
    }

    /**
     * Binds {@see MediaRelation::BIND} to the catalogues the caller reads ({@see mediaRelationCatalogues()}) and to those
     * everybody reads here ({@see MediaRelation::OPEN}), in the init array of a query — unless it is already bound.
     *
     * @param Request|null         $request The current request.
     * @param array<string, mixed> $init    The init array forwarded to the model (by reference).
     *
     * @return void
     *
     * @throws CasbinException
     */
    protected function bindMediaRelations( ?Request $request , array &$init ) :void
    {
        $binds = is_array( $init[ Arango::BINDS ] ?? null ) ? $init[ Arango::BINDS ] : [] ;

        if ( !array_key_exists( MediaRelation::BIND , $binds ) )
        {
            $binds[ MediaRelation::BIND ] = array_values( array_unique( [ ...$this->mediaRelationCatalogues( $request ) , ...$this->mediaRelationOpen ] ) ) ;
        }

        $init[ Arango::BINDS ] = $binds ;
    }

    /**
     * Sets the options of the media of the records : {@see MediaRelation::CATALOGUES}, {@see MediaRelation::FIELDS},
     * {@see MediaRelation::OBJECT} and, optional, {@see MediaRelation::OPEN}, {@see MediaRelation::PUBLIC_URL} and
     * {@see MediaRelation::SHORT}.
     *
     * @param Container               $container The DI container.
     * @param array<array-key, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException    If the register of the catalogues or the object is missing, a field is neither
     *                                     a name nor a path, or the open catalogues or the public address cannot be read.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeMediaRelations( Container $container , array $init ) :static
    {
        $catalogues = resolveDependency( $init[ MediaRelation::CATALOGUES ] ?? null , $container ) ;
        $fields     = $this->mediaRelationPaths( $init[ MediaRelation::FIELDS ] ?? [] ) ;
        $object     = $init[ MediaRelation::OBJECT ] ?? null ;
        $open       = $init[ MediaRelation::OPEN ] ?? [] ;
        $keys       = is_array( $open ) ? array_filter( $open , static fn( mixed $key ) :bool => is_string( $key ) && $key !== Char::EMPTY ) : [] ;
        $publicUrl  = $init[ MediaRelation::PUBLIC_URL ] ?? null ;
        $short      = $this->mediaRelationPaths( $init[ MediaRelation::SHORT ] ?? [] ) ;

        if ( !$catalogues instanceof Catalogues )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s shows media : it needs the register of the catalogues, as an instance or a service of the container.' , static::class ) ) ;
        }

        if ( !is_string( $object ) || $object === '' )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s shows media : it needs the object the capabilities of the catalogues are given on.' , static::class ) ) ;
        }

        if ( !is_array( $open ) || count( $keys ) !== count( $open ) )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s shows media : the catalogues everybody reads must be a list of keys.' , static::class ) ) ;
        }

        if ( $publicUrl !== null && ( !is_string( $publicUrl ) || $publicUrl === Char::EMPTY ) )
        {
            throw new InvalidArgumentException( sprintf( 'The controller %s shows media : the address of their public route must be a text.' , static::class ) ) ;
        }

        $this->mediaCatalogues        = $catalogues ;
        $this->mediaRelationFields    = array_values( array_diff( $fields , $short ) ) ;
        $this->mediaRelationObject    = $object ;
        $this->mediaRelationOpen      = array_values( array_unique( $keys ) ) ;
        $this->mediaRelationPublicUrl = $publicUrl === null ? null : rtrim( $publicUrl , Char::SLASH ) ;
        $this->mediaRelationShort     = $short ;

        return $this ;
    }

    /**
     * Gives the media of the records their copies, and a published media its public addresses ({@see mediaThumbnails()}) :
     * in each field of {@see MediaRelation::FIELDS}, one media or a list — objects or arrays, as the relation gives them.
     * Then takes out of them the end of their rights of use, `expires` : it is read to tell whether a media is public, and
     * shown by the media library only.
     *
     * A media of a catalogue everybody reads here ({@see MediaRelation::OPEN}) that is not public is taken out first, whoever
     * reads : `null` for one media, one less in a list.
     *
     * The fields of {@see MediaRelation::SHORT} are then shown in their short form ({@see mediaShortForm()}).
     *
     * @param mixed $result A record, a list of records, or anything else, left as it is.
     *
     * @return void
     */
    protected function presentMediaRelations( mixed $result ) :void
    {
        foreach ( is_array( $result ) ? $result : [ $result ] as $record )
        {
            if ( !is_object( $record ) )
            {
                continue ;
            }

            foreach ( $this->mediaRelationFields as $field )
            {
                $this->presentMediaAt( $record , explode( Char::DOT , $field ) ) ;
            }

            foreach ( $this->mediaRelationShort as $field )
            {
                $this->presentMediaAt( $record , explode( Char::DOT , $field ) , short : true ) ;
            }
        }
    }

    /**
     * Takes the end of the rights of use, `expires`, out of a media or of a list of media.
     *
     * @param mixed $medias One media or a list — objects or arrays (by reference).
     *
     * @return void
     */
    private function hideRightsEnd( mixed &$medias ) :void
    {
        if ( is_object( $medias ) )
        {
            unset( $medias->{ Schema::EXPIRES } ) ;

            return ;
        }

        if ( !is_array( $medias ) )
        {
            return ;
        }

        if ( !array_is_list( $medias ) )
        {
            unset( $medias[ Schema::EXPIRES ] ) ;

            return ;
        }

        foreach ( $medias as &$media )
        {
            $this->hideRightsEnd( $media ) ;
        }

        unset( $media ) ;
    }

    /**
     * Takes out the media of the catalogues everybody reads that are not public : their record would tell their name.
     *
     * @param mixed $medias One media or a list — objects or arrays (by reference).
     *
     * @return void
     */
    private function hideUnpublished( mixed &$medias ) :void
    {
        if ( $this->mediaRelationOpen === [] || ( !is_array( $medias ) && !is_object( $medias ) ) )
        {
            return ;
        }

        if ( is_array( $medias ) && array_is_list( $medias ) )
        {
            $medias = array_values( array_filter( $medias , fn( mixed $media ) :bool => !$this->isUnpublished( $media ) ) ) ;

            return ;
        }

        if ( $this->isUnpublished( $medias ) )
        {
            $medias = null ;
        }
    }

    /**
     * Whether a media comes from a catalogue everybody reads, and is not public.
     *
     * @param mixed $media A media — an object or an array —, or anything else.
     *
     * @return bool
     */
    private function isUnpublished( mixed $media ) :bool
    {
        if ( !is_array( $media ) && !is_object( $media ) )
        {
            return false ;
        }

        $catalogue = ( is_object( $media ) ? get_object_vars( $media ) : $media )[ MediaProp::CATALOGUE ] ?? null ;

        return is_string( $catalogue )
            && in_array( $catalogue , $this->mediaRelationOpen , true )
            && !mediaIsPublic( $this->mediaCatalogues->get( $catalogue ) , $media ) ;
    }

    /**
     * Returns the fields that hold media, each once.
     *
     * @param mixed $fields The option of the controller : a list of names or of paths.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException If it is not a list, or if one of them is neither a name nor a path.
     */
    private function mediaRelationPaths( mixed $fields ) :array
    {
        $paths = [] ;

        foreach ( is_array( $fields ) ? $fields : [ null ] as $field )
        {
            if ( !is_string( $field ) || in_array( Char::EMPTY , explode( Char::DOT , $field ) , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'The controller %s shows media : the fields that hold them must be a list of names or of paths.' , static::class ) ) ;
            }

            $paths[] = $field ;
        }

        return array_values( array_unique( $paths ) ) ;
    }

    /**
     * Presents the media found at the end of a path — in a record, in the records it holds, or in each record of a list. A
     * path that leads nowhere is left as it is.
     *
     * @param mixed        $node  A record, a list of records or, at the end of the path, the media (by reference).
     * @param list<string> $path  The names left to follow.
     * @param bool         $short Whether the media are shown in their short form.
     *
     * @return void
     */
    private function presentMediaAt( mixed &$node , array $path , bool $short = false ) :void
    {
        if ( $path === [] )
        {
            $this->hideUnpublished( $node ) ;

            mediaThumbnails( $this->mediaCatalogues , $node , $this->mediaRelationPublicUrl ) ;

            $this->hideRightsEnd( $node ) ;

            if ( $short )
            {
                mediaShortForm( $node ) ;
            }

            return ;
        }

        if ( is_array( $node ) && array_is_list( $node ) )
        {
            foreach ( $node as &$record )
            {
                $this->presentMediaAt( $record , $path , $short ) ;
            }

            unset( $record ) ;

            return ;
        }

        $name = array_shift( $path ) ;

        if ( is_object( $node ) && isset( $node->{ $name } ) )
        {
            $this->presentMediaAt( $node->{ $name } , $path , $short ) ;
        }
        elseif ( is_array( $node ) && isset( $node[ $name ] ) )
        {
            $this->presentMediaAt( $node[ $name ] , $path , $short ) ;
        }
    }
}
