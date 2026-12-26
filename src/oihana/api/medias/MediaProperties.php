<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaPropertyChange ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\enums\MediaPropertyIssue ;
use oihana\api\medias\enums\MediaPropertyRefusal ;
use oihana\api\medias\exceptions\MediaPropertyRefusedException ;
use oihana\arango\db\options\UpdateOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaDocumentFields ;
use function oihana\api\medias\helpers\mediaIsLabel ;
use function oihana\api\medias\helpers\mediaPropertyIssues ;
use function oihana\api\medias\helpers\mediaPropertyTypeIssues ;

/**
 * The properties of the types of resource that hold media ({@see MediaProperty}) : what the routes of the
 * administrator and the import ask of them before they write.
 *
 * - {@see create()} makes a property, {@see change()} changes it — its type and its name never change ;
 * - {@see find()} returns the document of a key, {@see get()} the property of a type and a name ;
 * - {@see all()} returns every document, in the order of their keys — the export ;
 * - {@see import()} writes a list of documents, all of them read before one is written.
 *
 * Every writing checks the property against its type and its catalogues ({@see MediaProperty::check()}) : a property
 * never asks more than its catalogues allow. The key of a property is its type and its name : `products.photos`.
 *
 * ```php
 * $properties = new MediaProperties( $model , $resources , $catalogues ) ;
 *
 * $properties->create( [ 'resource' => 'products' , 'name' => 'image' , 'catalogues' => [ 'products' ] ] , 'u42' ) ;
 * $properties->get( 'products' , 'image' )?->isList() ; // false
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaProperties
{
    /**
     * Creates the properties.
     *
     * @param GetModel&InsertModel&ListModel&UpdateModel $model      The model of the properties.
     * @param MediaResources                             $resources  The register of the types of resource.
     * @param Catalogues                                 $catalogues The register of the catalogues.
     */
    public function __construct
    (
        private GetModel&InsertModel&ListModel&UpdateModel $model ,
        private MediaResources                             $resources ,
        private Catalogues                                 $catalogues
    )
    {
    }

    /**
     * The fields of a property that change : its rules, but its type and its name, and its label.
     */
    public const array CHANGE_FIELDS =
    [
        MediaPropertyField::ACTIVE         ,
        MediaPropertyField::ALTERNATE_NAME ,
        MediaPropertyField::CATALOGUES     ,
        MediaPropertyField::DESCRIPTION    ,
        MediaPropertyField::MAX            ,
        MediaPropertyField::MAX_BYTES      ,
        MediaPropertyField::MIME_TYPES     ,
        MediaPropertyField::MIN_HEIGHT     ,
        MediaPropertyField::MIN_WIDTH      ,
        MediaPropertyField::ON_REMOVE      ,
        MediaPropertyField::PHOTO_DATA     ,
        MediaPropertyField::REQUIRED       ,
    ] ;

    /**
     * The fields a property takes when it is made : its type, its name, and those that change.
     */
    public const array CREATE_FIELDS =
    [
        MediaPropertyField::NAME     ,
        MediaPropertyField::RESOURCE ,
        ...self::CHANGE_FIELDS ,
    ] ;

    /**
     * The fields of a property read and exported : its key, its rules, its label.
     */
    public const array FIELDS =
    [
        Schema::_KEY                       => Filter::DEFAULT ,
        MediaPropertyField::RESOURCE       => Filter::DEFAULT ,
        MediaPropertyField::NAME           => Filter::DEFAULT ,
        MediaPropertyField::ALTERNATE_NAME => Filter::DEFAULT ,
        MediaPropertyField::DESCRIPTION    => Filter::DEFAULT ,
        MediaPropertyField::MAX            => Filter::DEFAULT ,
        MediaPropertyField::CATALOGUES     => Filter::DEFAULT ,
        MediaPropertyField::MIME_TYPES     => Filter::DEFAULT ,
        MediaPropertyField::MAX_BYTES      => Filter::DEFAULT ,
        MediaPropertyField::MIN_WIDTH      => Filter::DEFAULT ,
        MediaPropertyField::MIN_HEIGHT     => Filter::DEFAULT ,
        MediaPropertyField::PHOTO_DATA     => Filter::DEFAULT ,
        MediaPropertyField::ACTIVE         => Filter::DEFAULT ,
        MediaPropertyField::REQUIRED       => Filter::DEFAULT ,
        MediaPropertyField::ON_REMOVE      => Filter::DEFAULT ,
        MediaPropertyField::SYSTEM         => Filter::DEFAULT ,
    ] ;

    /**
     * The fields an import takes : those of a creation, and the flag no route sets.
     */
    public const array IMPORT_FIELDS =
    [
        ...self::CREATE_FIELDS ,
        MediaPropertyField::SYSTEM ,
    ] ;

    /**
     * The fields that hold a label : a text, or a text by language.
     */
    public const array LABELS =
    [
        MediaPropertyField::ALTERNATE_NAME ,
        MediaPropertyField::DESCRIPTION    ,
    ] ;

    /**
     * The pattern of a language of a label : `fr`, `en`, `fr-CA`.
     */
    public const string LANGUAGE_PATTERN = '/^[a-z]{2}(-[A-Z]{2})?$/' ;

    /**
     * The fields of a property that a change may empty : its limits, its types of file, its rules of the photo, its label.
     */
    public const array NULLABLE =
    [
        MediaPropertyField::ALTERNATE_NAME ,
        MediaPropertyField::DESCRIPTION    ,
        MediaPropertyField::MAX_BYTES      ,
        MediaPropertyField::MIME_TYPES     ,
        MediaPropertyField::MIN_HEIGHT     ,
        MediaPropertyField::MIN_WIDTH      ,
        MediaPropertyField::PHOTO_DATA     ,
    ] ;

    /**
     * Returns every property, as written, in the order of their keys : the fields of {@see self::FIELDS}.
     *
     * @return list<array<string, mixed>>
     */
    public function all() :array
    {
        $documents = [] ;

        foreach ( $this->model->list( [ Arango::QUERY_FIELDS => self::FIELDS ] ) as $document )
        {
            if ( is_object( $document ) || is_array( $document ) )
            {
                $documents[] = array_intersect_key( mediaDocumentFields( $document ) , self::FIELDS ) ;
            }
        }

        usort( $documents , static fn( array $a , array $b ) :int => strcmp( self::text( $a[ Schema::_KEY ] ?? null ) , self::text( $b[ Schema::_KEY ] ?? null ) ) ) ;

        return $documents ;
    }

    /**
     * Changes a property : the fields of {@see self::CHANGE_FIELDS} ; its type and its name never change.
     *
     * A field of {@see self::NULLABLE} set to null is emptied — its limit removed —, and the property, changed, is
     * checked again. It keeps its shape : one media, or a list ({@see keepShape()}).
     *
     * @param string               $key    The key of the property.
     * @param array<mixed, mixed>  $fields The fields to change.
     *
     * @return object|null The property changed ; null when no property has this key.
     *
     * @throws InvalidArgumentException When a field cannot be written, the property changed breaks a rule, or changes
     *                                  its shape.
     */
    public function change( string $key , array $fields ) :?object
    {
        $fields   = $this->read( $fields , self::CHANGE_FIELDS ) ;
        $property = $this->preview( $key , $fields ) ;

        if ( $property === null )
        {
            return null ;
        }

        return $this->write( $key , [ ...$property->toArray() , ...array_intersect_key( $fields , array_flip( self::LABELS ) ) ] ) ;
    }

    /**
     * Makes a property : the fields of {@see self::CREATE_FIELDS} ; `resource`, `name` and `catalogues` are required.
     *
     * @param array<mixed, mixed> $fields The fields of the property.
     * @param string|null         $author The `_key` of the user who makes it ; null for a service (M2M).
     *
     * @return object|null The property made ; null when a property of the same type and name is already there.
     *
     * @throws InvalidArgumentException When a field cannot be written, or the property breaks a rule.
     */
    public function create( array $fields , ?string $author = null ) :?object
    {
        $fields   = $this->read( $fields , self::CREATE_FIELDS ) ;
        $property = $this->checked( $fields ) ;

        if ( $this->find( $property->key() ) !== null )
        {
            return null ;
        }

        return $this->writeObject( $this->model->insert
        ([
            Arango::DOC =>
            [
                Schema::_KEY   => $property->key() ,
                ...$property->toArray() ,
                ...array_intersect_key( $fields , array_flip( self::LABELS ) ) ,
                Schema::AUTHOR => $author ,
            ] ,
        ])) ;
    }

    /**
     * Tells whether the resources of its type show a property.
     *
     * @param array<mixed> $property The document of the property : its `resource` and its `name`.
     *
     * @return bool|null Null when the type does not tell the properties it shows, or the property is read without its
     *                   `resource` ; false when the type is not declared.
     */
    public function declared( array $property ) :?bool
    {
        $resource = $property[ MediaPropertyField::RESOURCE ] ?? null ;

        if ( !is_string( $resource ) )
        {
            return null ;
        }

        $type = $this->resources->get( $resource ) ;

        return $type === null ? false : $type->shows( self::text( $property[ MediaPropertyField::NAME ] ?? null ) ) ;
    }

    /**
     * Returns the document of a property, with the fields of {@see self::FIELDS}.
     *
     * @param string $key The key of the property : `products.photos`.
     *
     * @return object|null Null when no property has this key.
     */
    public function find( string $key ) :?object
    {
        if ( $key === '' )
        {
            return null ;
        }

        $document = $this->model->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::FIELDS ,
            Arango::VALUE        => $key ,
        ]) ;

        return is_object( $document ) ? $document : null ;
    }

    /**
     * Returns what goes wrong with a property, from the catalogues it names ({@see mediaPropertyIssues()}) and from its type
     * of resource ({@see mediaPropertyTypeIssues()}).
     *
     * @param array<mixed> $property The document of the property : its `resource`, its `name`, its `max` and its `catalogues`.
     *
     * @return list<string> One of {@see MediaPropertyIssue} each ; empty when nothing does.
     */
    public function issues( array $property ) :array
    {
        $catalogues = $property[ MediaPropertyField::CATALOGUES ] ?? null ;

        return
        [
            ...mediaPropertyIssues( is_array( $catalogues ) ? $catalogues : [] , $this->catalogues ) ,
            ...mediaPropertyTypeIssues( $property , $this->resources ) ,
        ] ;
    }

    /**
     * Returns the property of a type and a name.
     *
     * @param string $resource The key of the type of resource.
     * @param string $name     The name of the property.
     *
     * @return MediaProperty|null Null when the type has no property of this name.
     *
     * @throws InvalidArgumentException When the document of the property cannot be read.
     */
    public function get( string $resource , string $name ) :?MediaProperty
    {
        $document = $this->find( $resource . MediaProperty::SEPARATOR . $name ) ;

        return $document === null ? null : MediaProperty::fromArray( $document ) ;
    }

    /**
     * Writes a list of properties — an export —, each one made or rewritten by its type and its name.
     *
     * Every document is read and checked before one is written : the first that cannot be read, breaks a rule, names a
     * property twice, or changes the shape of a property ({@see keepShape()}), stops the whole import. A property the
     * list does not name is left as it is.
     *
     * @param array<mixed> $documents The documents : the fields of {@see self::IMPORT_FIELDS} ; a `_key`, when given,
     *                                is the type and the name.
     * @param bool         $apply     Whether to write ; false only tells what would change.
     *
     * @return array<string, string> What each property becomes, by key : one of {@see MediaPropertyChange}.
     *
     * @throws InvalidArgumentException When a document cannot be read, breaks a rule, names a property twice, or changes
     *                                  the shape of a property.
     */
    public function import( array $documents , bool $apply = false ) :array
    {
        $planned  = [] ;
        $currents = [] ;

        foreach ( array_values( $documents ) as $index => $document )
        {
            if ( !is_array( $document ) && !is_object( $document ) )
            {
                throw new InvalidArgumentException( sprintf( 'The property n° %d must be a table.' , $index + 1 ) ) ;
            }

            $document = mediaDocumentFields( $document ) ;
            $key      = $document[ Schema::_KEY ] ?? null ;

            unset( $document[ Schema::_KEY ] ) ;

            $fields   = $this->read( $document , self::IMPORT_FIELDS ) ;
            $property = $this->checked( $fields ) ;

            if ( $key !== null && $key !== $property->key() )
            {
                throw new InvalidArgumentException( sprintf( 'The property n° %d has the key "%s", but its type and its name say "%s".' , $index + 1 , self::text( $key ) , $property->key() ) ) ;
            }

            if ( isset( $planned[ $property->key() ] ) )
            {
                throw new InvalidArgumentException( sprintf( 'The property "%s" is named twice.' , $property->key() ) ) ;
            }

            $current = $this->find( $property->key() ) ;

            if ( $current !== null )
            {
                self::keepShape( MediaProperty::fromArray( $current ) , $property ) ;
            }

            $currents[ $property->key() ] = $current ;

            $planned[ $property->key() ] = [ ...$property->toArray() , ...array_fill_keys( self::LABELS , null ) , ...array_intersect_key( $fields , array_flip( self::LABELS ) ) ] ;
        }

        $changes = [] ;

        foreach ( $planned as $key => $values )
        {
            $current = $currents[ $key ] ?? null ;

            if ( $current === null )
            {
                $changes[ $key ] = MediaPropertyChange::CREATED ;

                if ( $apply )
                {
                    $this->model->insert( [ Arango::DOC => [ Schema::_KEY => $key , ...$values ] ] ) ;
                }

                continue ;
            }

            $stored = mediaDocumentFields( $current ) ;
            $stored = array_map( static fn( string $name ) :mixed => $stored[ $name ] ?? null , array_combine( array_keys( $values ) , array_keys( $values ) ) ) ;

            if ( self::same( $stored , $values ) )
            {
                $changes[ $key ] = MediaPropertyChange::UNCHANGED ;
                continue ;
            }

            $changes[ $key ] = MediaPropertyChange::UPDATED ;

            if ( $apply )
            {
                $this->write( $key , $values ) ;
            }
        }

        return $changes ;
    }

    /**
     * Returns a property as {@see change()} would make it, and writes nothing : a change is tried before it is made.
     *
     * @param string               $key    The key of the property.
     * @param array<mixed, mixed>  $fields The fields to change.
     *
     * @return MediaProperty|null The property as it would be ; null when no property has this key.
     *
     * @throws InvalidArgumentException When {@see change()} would refuse the fields.
     */
    public function preview( string $key , array $fields ) :?MediaProperty
    {
        $fields  = $this->read( $fields , self::CHANGE_FIELDS ) ;
        $current = $this->find( $key ) ;

        if ( $current === null )
        {
            return null ;
        }

        $property = $this->checked( [ ...mediaDocumentFields( $current ) , ...$fields ] ) ;

        self::keepShape( MediaProperty::fromArray( $current ) , $property ) ;

        return $property ;
    }

    /**
     * Sets or clears the flag of a property the application needs ({@see MediaPropertyField::SYSTEM}) : no route does.
     *
     * @param string $key   The key of the property.
     * @param bool   $value The flag.
     *
     * @return object|null The property ; null when no property has this key.
     */
    public function system( string $key , bool $value ) :?object
    {
        return $this->find( $key ) === null
             ? null
             : $this->write( $key , [ MediaPropertyField::SYSTEM => $value ] ) ;
    }

    /**
     * Reads a property, and checks it against its type and its catalogues.
     *
     * @param array<string, mixed> $fields The fields of the property.
     *
     * @return MediaProperty
     *
     * @throws InvalidArgumentException When the property cannot be read, or breaks a rule.
     */
    private function checked( array $fields ) :MediaProperty
    {
        $property = MediaProperty::fromArray( $fields ) ;

        $property->check( $this->resources , $this->catalogues ) ;

        return $property ;
    }

    /**
     * Keeps the shape of a property : one media, or a list. The code of a type shows a property as one or the other ;
     * its `max` cannot make it the other — a property of one media becomes another property.
     *
     * @param MediaProperty $current  The property as it is.
     * @param MediaProperty $property The property as it would be.
     *
     * @return void
     *
     * @throws MediaPropertyRefusedException When the property would change its shape.
     */
    private static function keepShape( MediaProperty $current , MediaProperty $property ) :void
    {
        if ( $current->isList() === $property->isList() )
        {
            return ;
        }

        $key = $property->key() ;

        throw new MediaPropertyRefusedException
        (
            MediaPropertyRefusal::SHAPE ,
            $key ,
            sprintf
            (
                $current->isList()
                    ? 'The property "%s" holds a list of media : its max cannot be 1. To hold one media, make another property.'
                    : 'The property "%s" holds one media : its max cannot be more than 1. To hold a list, make another property.' ,
                $key
            ) ,
            [ MediaPropertyField::MAX => $property->max ]
        ) ;
    }

    /**
     * Reads the fields of a body : only those allowed, a label a text or a text by language, null only for a field of
     * {@see self::NULLABLE}.
     *
     * @param array<mixed, mixed> $fields  The fields.
     * @param list<string>        $allowed The fields the body may hold.
     *
     * @return array<string, mixed> The fields, by name ; an object becomes a table.
     *
     * @throws InvalidArgumentException When the body is empty, or holds a field it may not hold.
     */
    private function read( array $fields , array $allowed ) :array
    {
        $fields = mediaDocumentFields( $fields ) ;

        if ( $fields === [] )
        {
            throw new InvalidArgumentException( 'The body changes nothing.' ) ;
        }

        $unknown = array_diff( array_keys( $fields ) , $allowed ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'The body holds fields a property does not take, or that cannot change : %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        foreach ( $fields as $name => $value )
        {
            if ( $value === null && !in_array( $name , self::NULLABLE , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'The field "%s" of a property is never empty.' , $name ) ) ;
            }

            if ( $value !== null && in_array( $name , self::LABELS , true ) && !mediaIsLabel( $value ) )
            {
                throw new InvalidArgumentException( sprintf( 'The field "%s" of a property is a text, or a text by language.' , $name ) ) ;
            }
        }

        return $fields ;
    }

    /**
     * Tells whether two sets of fields hold the same values, whatever the order of their keys.
     *
     * @param array<string, mixed> $a A set.
     * @param array<string, mixed> $b The other.
     *
     * @return bool
     */
    private static function same( array $a , array $b ) :bool
    {
        ksort( $a ) ;
        ksort( $b ) ;

        return json_encode( $a ) === json_encode( $b ) ;
    }

    /**
     * Returns a value as a text : itself when it is a string or a number, else an empty text.
     *
     * @param mixed $value The value.
     *
     * @return string
     */
    private static function text( mixed $value ) :string
    {
        return is_string( $value ) || is_int( $value ) ? (string) $value : '' ;
    }

    /**
     * Writes fields of a property. An object the fields carry — the labels by language, the data of a photo — replaces the one
     * that is there : merged with it, what is taken out would stay.
     *
     * @param string               $key    The key of the property.
     * @param array<string, mixed> $fields The fields.
     *
     * @return object|null The document written.
     */
    private function write( string $key , array $fields ) :?object
    {
        return $this->writeObject( $this->model->update( [ Arango::DOC => $fields , Arango::OPTIONS => [ UpdateOptions::MERGE_OBJECTS => false ] , Arango::VALUE => $key ] ) ) ;
    }

    /**
     * Returns the object a writing gives back, or null when it gives none.
     *
     * @param mixed $written What the model returns.
     *
     * @return object|null
     */
    private function writeObject( mixed $written ) :?object
    {
        return is_object( $written ) ? $written : null ;
    }
}
