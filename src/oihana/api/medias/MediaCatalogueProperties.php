<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;
use Throwable ;

use oihana\api\medias\enums\MediaPropertyField ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

/**
 * The properties of media that follow their catalogues : what a change of the rules of a catalogue does to the
 * properties that name it ({@see MediaProperty}).
 *
 * A property only narrows the rules of its catalogues, and it is checked when it is written. A catalogue that narrows
 * its own rules may leave a property asking more than it allows : the property would promise what an upload refuses.
 *
 * - {@see broken()} returns the properties a change would break : those that held before it and would no longer hold
 *   after — a property that already broke a rule is not the doing of the change ;
 * - {@see narrow()} narrows them to what their catalogues take ({@see MediaProperty::narrowed()}), all of them checked
 *   before one is written ;
 * - {@see naming()} returns the properties that name a catalogue : a catalogue they name is not destroyed.
 *
 * ```php
 * $broken = $properties->broken( 'datasheets' , $before , $after ) ; // [ 'products.datasheet' => MediaProperty ]
 * $properties->narrow( $broken , $after ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaCatalogueProperties
{
    /**
     * Creates the properties that follow the catalogues.
     *
     * @param ListModel&UpdateModel $model     The model of the properties.
     * @param MediaResources        $resources The register of the types of resource.
     */
    public function __construct
    (
        private ListModel&UpdateModel $model ,
        private MediaResources        $resources
    )
    {
    }

    /**
     * The name of the rules of a property once narrowed, in what {@see narrow()} returns.
     */
    public const string AFTER = 'after' ;

    /**
     * The name of the rules of a property before it is narrowed, in what {@see narrow()} returns.
     */
    public const string BEFORE = 'before' ;

    /**
     * Returns the properties that name a catalogue and that a change of it would break : they hold against the
     * catalogues before the change, and no longer after.
     *
     * @param string     $key    The key of the catalogue that changes.
     * @param Catalogues $before The catalogues before the change.
     * @param Catalogues $after  The catalogues after the change.
     *
     * @return array<string, MediaProperty> The properties broken, by key.
     */
    public function broken( string $key , Catalogues $before , Catalogues $after ) :array
    {
        $broken = [] ;

        foreach ( $this->properties() as $property )
        {
            if ( !in_array( $key , $property->catalogues , true ) || !$this->holds( $property , $before ) || $this->holds( $property , $after ) )
            {
                continue ;
            }

            $broken[ $property->key() ] = $property ;
        }

        return $broken ;
    }

    /**
     * Narrows the properties a change breaks to what their catalogues take after it. Every property is narrowed and
     * checked before one is written.
     *
     * @param array<string, MediaProperty> $broken The properties broken, by key : what {@see broken()} returns.
     * @param Catalogues                   $after  The catalogues after the change.
     *
     * @return array<string, array{before: array<string, mixed>, after: array<string, mixed>}> The rules of each
     *                                                                                          property narrowed.
     *
     * @throws InvalidArgumentException When a property cannot be narrowed : it would take no type of file left — it is
     *                                  to be mended by hand ; nothing is written.
     */
    public function narrow( array $broken , Catalogues $after ) :array
    {
        $planned = [] ;

        foreach ( $broken as $key => $property )
        {
            $narrowed = $property->narrowed( $after ) ;

            if ( $narrowed === null || !$this->holds( $narrowed , $after ) )
            {
                throw new InvalidArgumentException( sprintf( 'The property "%s" cannot be narrowed : none of its types of file would be taken. Change it by hand first.' , $key ) ) ;
            }

            $planned[ $key ] = $narrowed ;
        }

        $narrowed = [] ;

        foreach ( $planned as $key => $property )
        {
            $after = self::rules( $property ) ;

            $this->model->update( [ Arango::DOC => $after , Arango::VALUE => $key ] ) ;

            $narrowed[ $key ] = [ self::BEFORE => self::rules( $broken[ $key ] ) , self::AFTER => $after ] ;
        }

        return $narrowed ;
    }

    /**
     * Returns the keys of the properties that name a catalogue, in their order.
     *
     * @param string $key The key of the catalogue.
     *
     * @return list<string>
     */
    public function naming( string $key ) :array
    {
        $keys = [] ;

        foreach ( $this->properties() as $property )
        {
            if ( in_array( $key , $property->catalogues , true ) )
            {
                $keys[] = $property->key() ;
            }
        }

        sort( $keys ) ;

        return $keys ;
    }

    /**
     * Whether a property holds against the catalogues.
     */
    private function holds( MediaProperty $property , Catalogues $catalogues ) :bool
    {
        try
        {
            $property->check( $this->resources , $catalogues ) ;
            return true ;
        }
        catch ( InvalidArgumentException )
        {
            return false ;
        }
    }

    /**
     * Returns the properties of the base ; a document that cannot be read is left aside.
     *
     * @return list<MediaProperty>
     */
    private function properties() :array
    {
        $properties = [] ;

        foreach ( $this->model->list() as $document )
        {
            if ( !is_array( $document ) && !is_object( $document ) )
            {
                continue ;
            }

            try
            {
                $properties[] = MediaProperty::fromArray( $document ) ;
            }
            catch ( Throwable )
            {
                // A property that cannot be read is told by the diagnosis.
            }
        }

        return $properties ;
    }

    /**
     * Returns the rules a narrowing may change.
     *
     * @return array<string, mixed>
     */
    private static function rules( MediaProperty $property ) :array
    {
        return
        [
            MediaPropertyField::MIME_TYPES => $property->mimeTypes ,
            MediaPropertyField::MAX_BYTES  => $property->maxBytes  ,
            MediaPropertyField::MIN_WIDTH  => $property->minWidth  ,
            MediaPropertyField::MIN_HEIGHT => $property->minHeight ,
        ] ;
    }
}
