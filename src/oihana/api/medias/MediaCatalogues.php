<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\enums\MediaCatalogueChange ;
use oihana\api\medias\enums\MediaCatalogueOrder ;
use oihana\api\medias\enums\MediaCatalogueOrderRefusal ;
use oihana\api\medias\enums\MediaCatalogueRefusal ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\exceptions\MediaCatalogueOrderRefusedException ;
use oihana\api\medias\exceptions\MediaCatalogueRefusedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\options\UpdateOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateManyModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\api\medias\helpers\mediaDocumentFields ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\api\medias\helpers\mediaUnadmittedFormats ;
use function oihana\arango\db\functions\numerics\sum ;
use function oihana\arango\db\operators\ternary ;
use function oihana\core\strings\key ;

/**
 * The catalogues of the media library, as documents of the base : what the command and the routes ask of them before
 * they write. The register the media library reads ({@see Catalogues}) is built from the same documents.
 *
 * - {@see create()} makes a catalogue — its key never changes —, {@see change()} changes any of its fields (the
 *   command), {@see update()} those a route may change : its display, its rules behind the right of the rules, its
 *   storage behind the right of the storage — neither on a protected catalogue ;
 * - {@see archive()} and {@see restore()} close and open it — a catalogue opened again comes last ; {@see protect()}
 *   and {@see system()} set its flags ;
 * - {@see order()} orders the active catalogues, all of them in one writing, or none ;
 * - {@see find()} returns the document of a key, {@see all()} every document — the export ;
 * - {@see import()} writes a list of documents, all of them read before one is written ;
 * - {@see usage()} tells how many media each catalogue holds, and their bytes.
 * - {@see unadmitted()} tells how many of them it no longer takes.
 *
 * Every writing builds the whole catalogue first ({@see Catalogue::fromArray()}) : a rule it cannot keep is refused,
 * and nothing is written. The storage it names must be declared and active. A field the catalogue does not take is
 * refused. The document written is the catalogue whole : every field, its default when it gives none.
 *
 * A catalogue that takes images names the sizes of their copies, or says it makes none (`copies` on `none`) : else
 * its images would have no copy to be shown by, and the writing is refused ({@see MediaCatalogueRefusal::SIZES}).
 * The rule is held when a catalogue is made or imported, and when a writing changes one of {@see self::COPY_RULES} :
 * a catalogue made before it keeps its other changes.
 *
 * A change of the rules that would break a property of media naming the catalogue ({@see MediaCatalogueProperties})
 * is refused, the properties named ; the command may narrow them instead.
 *
 * A reserved key ({@see self::__construct()}, `$reserved`) is taken by no new catalogue — neither made nor imported
 * ({@see MediaCatalogueRefusal::RESERVED}) : a client uses it for a page of its own, beside those of the catalogues.
 * A catalogue that has it already is kept.
 *
 * The rights of a new catalogue are made apart, by {@see MediaCatalogueRights}. Its icon is a link to a media, not a field :
 * {@see \oihana\api\medias\controllers\MediaCataloguesController} writes and shows it, and it follows the export of the media.
 *
 * ```php
 * $catalogues = new MediaCatalogues( $model , $medias , $storages ) ;
 *
 * $catalogues->create
 * (
 *     'posters' ,
 *     [
 *         'mimeTypes' => [ 'image/*' ] ,
 *         'maxBytes'  => 20971520 ,
 *         'maxPixels' => 50000000 ,
 *         'sizes'     => [ [ 'name' => 'thumb' , 'width' => 320 , 'height' => 320 ] ] ,
 *     ] ,
 *     'u42'
 * ) ;
 * $catalogues->update( 'posters' , [ 'alternateName' => [ 'fr' => 'Affiches' , 'en' => 'Posters' ] ] ) ;
 * $catalogues->update( 'posters' , [ 'maxBytes' => 10485760 ] , rules : true ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaCatalogues
{
    /**
     * Creates the catalogues.
     *
     * @param GetModel&InsertModel&ListModel&UpdateManyModel&UpdateModel $model The model of the catalogues.
     * @param ListModel                                  $medias   The model of the records of the media, to measure
     *                                                             what each catalogue holds.
     * @param Storages                                   $storages The register of the storages, to check the one a
     *                                                             catalogue names.
     * @param MediaCatalogueProperties|null              $properties The properties of media that follow the catalogues :
     *                                                               a change of the rules that would break one is
     *                                                               refused ; null leaves them aside.
     * @param MediaTypes                                 $types      The types of file the media library takes : a
     *                                                               catalogue names none other.
     * @param list<string>                               $reserved   The keys no new catalogue takes.
     * @param MediaEmbeds                                $embeds     The sites the instance keeps : a catalogue names
     *                                                               none other.
     */
    public function __construct
    (
        private GetModel&InsertModel&ListModel&UpdateManyModel&UpdateModel $model ,
        private ListModel                                  $medias   ,
        private Storages                                   $storages ,
        private ?MediaCatalogueProperties                  $properties = null ,
        private MediaTypes                                 $types      = new MediaTypes() ,
        private array                                      $reserved   = [] ,
        private MediaEmbeds                                $embeds     = new MediaEmbeds()
    )
    {
    }

    /**
     * The name of the bytes of the records of a catalogue, in {@see usage()}.
     */
    public const string BYTES = 'bytes' ;

    /**
     * The fields of a catalogue the command changes : all but its key and its flags.
     */
    public const array CHANGE_FIELDS =
    [
        ...self::DISPLAY ,
        ...self::RULES   ,
        MediaCatalogue::STORAGE ,
    ] ;

    /**
     * The rules that say whether the images of a catalogue have copies : a writing that changes one of them holds the
     * catalogue to the rule of the copies ({@see MediaCatalogueRefusal::SIZES}).
     */
    public const array COPY_RULES =
    [
        MediaCatalogue::COPIES     ,
        MediaCatalogue::MIME_TYPES ,
        MediaCatalogue::SIZES      ,
    ] ;

    /**
     * The name of the count of the records of a catalogue out of the trash, in {@see usage()}.
     */
    public const string COUNT = 'count' ;

    /**
     * The fields a catalogue takes when it is made : those that change.
     */
    public const array CREATE_FIELDS = self::CHANGE_FIELDS ;

    /**
     * The fields of the display of a catalogue : a route changes them, on a protected catalogue too.
     */
    public const array DISPLAY =
    [
        Schema::ALTERNATE_NAME ,
        MediaCatalogue::COLOR  ,
        Schema::DESCRIPTION    ,
        Schema::NAME           ,
        MediaCatalogue::ORDER  ,
    ] ;

    /**
     * The fields of a catalogue read and exported.
     */
    public const array FIELDS =
    [
        Schema::_KEY                    => Filter::DEFAULT ,
        Schema::NAME                    => Filter::DEFAULT ,
        Schema::ALTERNATE_NAME          => Filter::DEFAULT ,
        Schema::DESCRIPTION             => Filter::DEFAULT ,
        MediaCatalogue::ORDER           => Filter::DEFAULT ,
        MediaCatalogue::COLOR           => Filter::DEFAULT ,
        MediaCatalogue::STORAGE         => Filter::DEFAULT ,
        MediaCatalogue::MIME_TYPES      => Filter::DEFAULT ,
        MediaCatalogue::MAX_BYTES       => Filter::DEFAULT ,
        MediaCatalogue::MAX_PIXELS      => Filter::DEFAULT ,
        MediaCatalogue::MAX_TOTAL_BYTES => Filter::DEFAULT ,
        MediaCatalogue::DUPLICATES      => Filter::DEFAULT ,
        MediaCatalogue::PHOTO_DATA      => Filter::DEFAULT ,
        MediaCatalogue::SIZES           => Filter::DEFAULT ,
        MediaCatalogue::COPIES          => Filter::DEFAULT ,
        MediaCatalogue::FORMATS         => Filter::DEFAULT ,
        MediaCatalogue::QUALITY         => Filter::DEFAULT ,
        MediaCatalogue::PUBLIC          => Filter::DEFAULT ,
        MediaCatalogue::AUTO_PUBLISH    => Filter::DEFAULT ,
        MediaCatalogue::TRASH_DAYS      => Filter::DEFAULT ,
        MediaCatalogue::SYSTEM          => Filter::DEFAULT ,
        MediaCatalogue::PROTECTED       => Filter::DEFAULT ,
        MediaConfig::SECURITY           => Filter::DEFAULT ,
        MediaCatalogue::CAPTURES        => Filter::DEFAULT ,
        MediaCatalogue::EMBEDS          => Filter::DEFAULT ,
        Schema::ACTIVE                  => Filter::DEFAULT ,
    ] ;

    /**
     * The flags of a catalogue, and their value when it is made : never through a route.
     */
    public const array FLAGS =
    [
        Schema::ACTIVE            => true  ,
        MediaCatalogue::PROTECTED => false ,
        MediaCatalogue::SYSTEM    => false ,
    ] ;

    /**
     * The fields an import takes : those of a creation, and the flags.
     */
    public const array IMPORT_FIELDS =
    [
        ...self::CREATE_FIELDS    ,
        Schema::ACTIVE            ,
        MediaCatalogue::PROTECTED ,
        MediaConfig::SECURITY     ,
        MediaCatalogue::SYSTEM    ,
    ] ;

    /**
     * The fields of a catalogue that may be empty.
     */
    public const array NULLABLE =
    [
        Schema::ALTERNATE_NAME          ,
        MediaCatalogue::COLOR           ,
        Schema::DESCRIPTION             ,
        MediaCatalogue::MAX_PIXELS      ,
        MediaCatalogue::MAX_TOTAL_BYTES ,
        MediaCatalogue::ORDER           ,
        MediaCatalogue::STORAGE         ,
    ] ;

    /**
     * The fields of the rules of a catalogue : a route changes them with the right of the rules only, and never on a
     * protected catalogue.
     */
    public const array RULES =
    [
        MediaCatalogue::AUTO_PUBLISH    ,
        MediaCatalogue::CAPTURES        ,
        MediaCatalogue::COPIES          ,
        MediaCatalogue::DUPLICATES      ,
        MediaCatalogue::EMBEDS          ,
        MediaCatalogue::FORMATS         ,
        MediaCatalogue::MAX_BYTES       ,
        MediaCatalogue::MAX_PIXELS      ,
        MediaCatalogue::MAX_TOTAL_BYTES ,
        MediaCatalogue::MIME_TYPES      ,
        MediaCatalogue::PHOTO_DATA      ,
        MediaCatalogue::PUBLIC          ,
        MediaCatalogue::QUALITY         ,
        MediaCatalogue::SIZES           ,
        MediaCatalogue::TRASH_DAYS      ,
    ] ;

    /**
     * The name of the count of the records of a catalogue in the trash, in {@see usage()}.
     */
    public const string TRASH = 'trash' ;

    /**
     * The name of the bytes of the records of a catalogue in the trash, in {@see usage()}.
     */
    public const string TRASH_BYTES = 'trashBytes' ;

    /**
     * The fields a route changes : all those the command changes, each behind its right.
     */
    public const array UPDATE_FIELDS = self::CHANGE_FIELDS ;

    /**
     * Returns every catalogue, as written, in the order of their keys : the fields of {@see self::FIELDS}.
     *
     * @return list<array<string, mixed>>
     */
    public function all() :array
    {
        return array_map( static fn( array $document ) :array => array_intersect_key( $document , self::FIELDS ) , $this->documents() ) ;
    }

    /**
     * Archives a catalogue : its media are still read, it takes no new one, and it leaves the tabs.
     *
     * @param string $key The key of the catalogue.
     *
     * @return object|null The document written ; null when no catalogue has the key.
     *
     * @throws MediaCatalogueRefusedException When the catalogue is a system catalogue.
     */
    public function archive( string $key ) :?object
    {
        $current = $this->find( $key ) ;

        if ( $current === null )
        {
            return null ;
        }

        if ( ( mediaDocumentFields( $current )[ MediaCatalogue::SYSTEM ] ?? false ) === true )
        {
            throw new MediaCatalogueRefusedException
            (
                MediaCatalogueRefusal::SYSTEM ,
                $key ,
                sprintf( 'The catalogue "%s" is a system catalogue : clear its flag first.' , $key )
            ) ;
        }

        return $this->write( $key , [ Schema::ACTIVE => false ] ) ;
    }

    /**
     * Changes the fields of a catalogue — the command : all but its key and its flags.
     *
     * @param string               $key      The key of the catalogue.
     * @param array<string, mixed> $fields   The fields that change ; null empties a field of {@see self::NULLABLE}.
     * @param bool                 $narrow   Whether to narrow the properties of media the change would break, rather
     *                                       than refuse it.
     * @param array<string, mixed> $narrowed The properties narrowed, by key : their rules before and after
     *                                       ({@see MediaCatalogueProperties::narrow()}).
     *
     * @return object|null The document written ; null when no catalogue has the key.
     *
     * @throws InvalidArgumentException       When a field cannot be read, the catalogue it makes cannot be used, or a
     *                                        property cannot be narrowed.
     * @throws MediaCatalogueRefusedException When the change would break properties of media, not narrowed.
     */
    public function change( string $key , array $fields , bool $narrow = false , array &$narrowed = [] ) :?object
    {
        $fields  = $this->read( $fields , self::CHANGE_FIELDS ) ;
        $current = $this->find( $key ) ;

        if ( $current === null )
        {
            return null ;
        }

        $catalogue = $this->check
        (
            $key ,
            [ ...mediaDocumentFields( $current ) , ...$fields ] ,
            array_key_exists( MediaCatalogue::STORAGE , $fields ) ,
            self::changesCopies( $fields ) ,
            $fields
        ) ;

        if ( array_intersect_key( $fields , array_flip( self::RULES ) ) !== [] )
        {
            $narrowed = $this->follow( $key , $catalogue , $narrow ) ;
        }

        return $this->write( $key , self::document( $catalogue ) ) ;
    }

    /**
     * Makes a catalogue. Its name is its key when it gives none ; it is active, neither protected nor a system
     * catalogue.
     *
     * @param string               $key    The key of the catalogue.
     * @param array<string, mixed> $fields Its fields : {@see self::CREATE_FIELDS}, `mimeTypes` and `maxBytes` at least.
     * @param string|null          $author The `_key` of the user who makes it ; null from the console or a service.
     *
     * @return object|null The document written ; null when a catalogue already has the key.
     *
     * @throws InvalidArgumentException       When a field cannot be read, or the catalogue cannot be used.
     * @throws MediaCatalogueRefusedException When the key is reserved ({@see MediaCatalogueRefusal::RESERVED}), or
     *                                        the catalogue is refused for its types or its copies.
     */
    public function create( string $key , array $fields , ?string $author = null ) :?object
    {
        $this->unreserved( $key ) ;

        $fields    = $this->read( $fields , self::CREATE_FIELDS ) ;
        $catalogue = $this->check( $key , [ Schema::NAME => $key , ...$fields ] , true , true , $fields ) ;

        if ( $this->find( $key ) !== null )
        {
            return null ;
        }

        return self::object( $this->model->insert
        ([
            Arango::DOC =>
            [
                Schema::_KEY   => $key ,
                ...self::document( $catalogue ) ,
                Schema::AUTHOR => $author ,
            ] ,
        ])) ;
    }

    /**
     * Returns the document of a catalogue, or null.
     *
     * @param string $key The key of the catalogue.
     *
     * @return object|null
     */
    public function find( string $key ) :?object
    {
        if ( $key === '' )
        {
            return null ;
        }

        return self::object( $this->model->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::FIELDS ,
            Arango::VALUE        => $key ,
        ])) ;
    }

    /**
     * Writes a list of catalogues — a seed, or an export —, all of them read and checked before one is written. A
     * catalogue is written whole : a field it does not give takes its default, a flag it does not give the value of a
     * new catalogue. A new catalogue does not take a reserved key ; a catalogue that has it already is written as any
     * other.
     *
     * @param list<mixed> $documents The catalogues, each with its key (`_key`).
     * @param bool        $apply     Whether to write ; false tells only what would change.
     *
     * @return array<string, string> What changes, by key : a value of {@see MediaCatalogueChange}.
     *
     * @throws InvalidArgumentException       When a catalogue cannot be read, or cannot be used — nothing is written.
     * @throws MediaCatalogueRefusedException When a new catalogue has a reserved key
     *                                        ({@see MediaCatalogueRefusal::RESERVED}), or a catalogue is refused for its
     *                                        types or its copies — nothing is written.
     */
    public function import( array $documents , bool $apply = false ) :array
    {
        $planned = [] ;

        foreach ( $documents as $index => $document )
        {
            if ( !is_array( $document ) && !is_object( $document ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue n° %d must be a table.' , $index + 1 ) ) ;
            }

            $document = mediaDocumentFields( $document ) ;
            $key      = $document[ Schema::_KEY ] ?? null ;

            if ( !is_string( $key ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue n° %d must have a key, as a string.' , $index + 1 ) ) ;
            }

            if ( isset( $planned[ $key ] ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" is named twice.' , $key ) ) ;
            }

            unset( $document[ Schema::_KEY ] ) ;

            $fields = $this->read( array_filter( $document , static fn( mixed $value ) :bool => $value !== null ) , self::IMPORT_FIELDS ) ;

            if ( $this->find( $key ) === null )
            {
                $this->unreserved( $key ) ;
            }

            $planned[ $key ] = self::document( $this->check( $key , [ Schema::NAME => $key , ...self::FLAGS , ...$fields ] , true , true , $fields ) ) ;
        }

        $changes = [] ;

        foreach ( $planned as $key => $values )
        {
            $current = $this->find( $key ) ;

            if ( $current === null )
            {
                $changes[ $key ] = MediaCatalogueChange::CREATED ;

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
                $changes[ $key ] = MediaCatalogueChange::UNCHANGED ;
                continue ;
            }

            $changes[ $key ] = MediaCatalogueChange::UPDATED ;

            if ( $apply )
            {
                $this->write( $key , $values ) ;
            }
        }

        return $changes ;
    }

    /**
     * Orders the active catalogues : their `order` becomes 1, 2, 3… in the order of the keys given, all of them in one
     * writing, or none ({@see UpdateManyModel}).
     *
     * The keys are exactly those of the active catalogues : an archived catalogue is not ordered — it keeps its
     * `order` —, and an active one left out would take the rank of another.
     *
     * ```php
     * $catalogues->order( [ 'logos' , 'photos' , 'documents' ] ) ;
     * ```
     *
     * @param mixed $keys The keys of the active catalogues, in their new order.
     *
     * @return array<mixed> The documents written.
     *
     * @throws MediaCatalogueOrderRefusedException When the order cannot be read ({@see MediaCatalogueOrderRefusal::INVALID}),
     *                                             or its keys are not exactly those of the active catalogues
     *                                             ({@see MediaCatalogueOrderRefusal::CATALOGUES}) — nothing is written.
     */
    public function order( mixed $keys ) :array
    {
        if ( !is_array( $keys ) || $keys === [] || !array_is_list( $keys ) )
        {
            throw new MediaCatalogueOrderRefusedException
            (
                MediaCatalogueOrderRefusal::INVALID ,
                sprintf( 'The order of the catalogues is the list of their keys, in "%s".' , MediaCatalogueOrder::CATALOGUES )
            ) ;
        }

        $sent = [] ;

        foreach ( $keys as $key )
        {
            if ( !is_string( $key ) || $key === Char::EMPTY )
            {
                throw new MediaCatalogueOrderRefusedException( MediaCatalogueOrderRefusal::INVALID , 'The order of the catalogues holds a value that is not a key.' ) ;
            }

            $sent[] = $key ;
        }

        $duplicates = array_values( array_unique( array_diff_assoc( $sent , array_unique( $sent ) ) ) ) ;

        if ( $duplicates !== [] )
        {
            throw new MediaCatalogueOrderRefusedException
            (
                MediaCatalogueOrderRefusal::INVALID ,
                sprintf( 'The order of the catalogues names a catalogue more than once : %s.' , implode( ', ' , $duplicates ) ) ,
                duplicates : $duplicates
            ) ;
        }

        $register = Catalogues::fromDocuments( $this->documents() ) ;
        $all      = $register->keys() ;
        $active   = array_map( static fn( Catalogue $catalogue ) :string => $catalogue->key , $register->active() ) ;
        $unknown  = array_values( array_diff( $sent , $all ) ) ;
        $archived = array_values( array_diff( array_intersect( $sent , $all ) , $active ) ) ;
        $missing  = array_values( array_diff( $active , $sent ) ) ;

        if ( $unknown !== [] || $archived !== [] || $missing !== [] )
        {
            throw new MediaCatalogueOrderRefusedException
            (
                MediaCatalogueOrderRefusal::CATALOGUES ,
                'The order of the catalogues names exactly the active catalogues, each once.' ,
                unknown  : $unknown  ,
                archived : $archived ,
                missing  : $missing
            ) ;
        }

        $documents = [] ;

        foreach ( $sent as $rank => $key )
        {
            $documents[ $key ] = [ MediaCatalogue::ORDER => $rank + 1 ] ;
        }

        return $this->model->updateMany( [ Arango::DOCUMENTS => $documents ] ) ;
    }

    /**
     * Sets or clears the flag that freezes the rules and the storage of a catalogue through a route.
     *
     * @param string $key   The key of the catalogue.
     * @param bool   $value Whether it is protected.
     *
     * @return object|null The document written ; null when no catalogue has the key.
     */
    public function protect( string $key , bool $value ) :?object
    {
        return $this->find( $key ) === null ? null : $this->write( $key , [ MediaCatalogue::PROTECTED => $value ] ) ;
    }

    /**
     * Opens an archived catalogue again : it comes after the active catalogues, its `order` one more than the
     * greatest of theirs — its former rank may be taken. A catalogue open already keeps its rank.
     *
     * @param string $key The key of the catalogue.
     *
     * @return object|null The document written ; null when no catalogue has the key.
     */
    public function restore( string $key ) :?object
    {
        $current = $this->find( $key ) ;

        if ( $current === null )
        {
            return null ;
        }

        if ( ( mediaDocumentFields( $current )[ Schema::ACTIVE ] ?? true ) !== false )
        {
            return $this->write( $key , [ Schema::ACTIVE => true ] ) ;
        }

        return $this->write( $key , [ Schema::ACTIVE => true , MediaCatalogue::ORDER => $this->last() + 1 ] ) ;
    }

    /**
     * Changes the security of a catalogue ({@see MediaSecurity}), protected or not. A key not given is kept.
     *
     * ```php
     * $catalogues->secure( 'posters' , [ 'external' => [ 'link' ] ] ) ;
     * ```
     *
     * @param string       $key    The key of the catalogue.
     * @param array<mixed> $fields The keys changed, of {@see MediaSecurityField}.
     *
     * @return object|null The catalogue changed ; null when no catalogue has the key.
     *
     * @throws InvalidArgumentException If the body says nothing, or cannot be read.
     */
    public function secure( string $key , array $fields ) :?object
    {
        if ( $fields === [] )
        {
            throw new InvalidArgumentException( 'The body changes nothing.' ) ;
        }

        $current = $this->find( $key ) ;

        if ( $current === null )
        {
            return null ;
        }

        $before   = mediaDocumentFields( $current )[ MediaConfig::SECURITY ] ?? [] ;
        $before   = is_array( $before ) || is_object( $before ) ? mediaDocumentFields( $before ) : [] ;
        $security = MediaSecurity::fromArray( [ ...$before , ...$fields ] ) ;

        return $this->write( $key , [ MediaConfig::SECURITY => self::secured( $security ) ] ) ;
    }

    /**
     * Sets or clears the flag that keeps a catalogue from being archived or destroyed.
     *
     * @param string $key   The key of the catalogue.
     * @param bool   $value Whether it is a system catalogue.
     *
     * @return object|null The document written ; null when no catalogue has the key.
     */
    public function system( string $key , bool $value ) :?object
    {
        return $this->find( $key ) === null ? null : $this->write( $key , [ MediaCatalogue::SYSTEM => $value ] ) ;
    }

    /**
     * Returns how many media each catalogue holds whose type it no longer takes, out of the trash
     * ({@see mediaUnadmittedFormats()}). A catalogue that holds none is not named.
     *
     * ```php
     * $catalogues->unadmitted( Catalogues::fromDocuments( $catalogues->all() ) ) ; // [ 'posters' => 3 ]
     * ```
     *
     * @param Catalogues $register The register of the catalogues, whose rules judge the types.
     *
     * @return array<string, int>
     */
    public function unadmitted( Catalogues $register ) :array
    {
        return array_map( array_sum( ... ) , mediaUnadmittedFormats( $this->medias , $register ) ) ;
    }

    /**
     * Changes what a route may change of a catalogue : its display ; its rules with the right of the rules, its
     * storage with the right of the storage — neither on a protected catalogue.
     *
     * @param string       $key     The key of the catalogue.
     * @param array<mixed> $fields  The fields that change : {@see self::UPDATE_FIELDS} ; a body as a client sends it.
     * @param bool         $rules   Whether the caller may change the rules.
     * @param bool         $storage Whether the caller may change the storage.
     *
     * @return object|null The document written ; null when no catalogue has the key.
     *
     * @throws InvalidArgumentException       When a field is not one a route changes, or cannot be read.
     * @throws MediaCatalogueRefusedException When the rules or the storage change without their right, or on a
     *                                        protected catalogue, or when the rules would break properties of media.
     */
    public function update( string $key , array $fields , bool $rules = false , bool $storage = false ) :?object
    {
        $fields  = $this->read( $fields , self::UPDATE_FIELDS ) ;
        $current = $this->find( $key ) ;

        if ( $current === null )
        {
            return null ;
        }

        $changesRules   = array_intersect_key( $fields , array_flip( self::RULES ) ) !== [] ;
        $changesStorage = array_key_exists( MediaCatalogue::STORAGE , $fields ) ;

        if ( $changesRules && !$rules )
        {
            throw new MediaCatalogueRefusedException( MediaCatalogueRefusal::RULES , $key , sprintf( 'The rules of the catalogue "%s" change with the right of the rules only.' , $key ) ) ;
        }

        if ( $changesStorage && !$storage )
        {
            throw new MediaCatalogueRefusedException( MediaCatalogueRefusal::STORAGE , $key , sprintf( 'The storage of the catalogue "%s" changes with the right of the storage only.' , $key ) ) ;
        }

        if ( ( $changesRules || $changesStorage ) && ( mediaDocumentFields( $current )[ MediaCatalogue::PROTECTED ] ?? false ) === true )
        {
            throw new MediaCatalogueRefusedException( MediaCatalogueRefusal::PROTECTED , $key , sprintf( 'The catalogue "%s" is protected : its rules and its storage do not change through a route.' , $key ) ) ;
        }

        $catalogue = $this->check( $key , [ ...mediaDocumentFields( $current ) , ...$fields ] , $changesStorage , self::changesCopies( $fields ) , $fields ) ;

        if ( $changesRules )
        {
            $this->follow( $key , $catalogue , false ) ;
        }

        return $this->write( $key , self::document( $catalogue ) ) ;
    }

    /**
     * Returns what the records hold in each catalogue, in one reading, by key of catalogue : their count out of the trash,
     * the count of those in the trash, the bytes of them all, and the bytes of those in the trash. A catalogue that
     * holds nothing is not named.
     *
     * ```php
     * $catalogues->usage() ;
     * // [ 'posters' => [ 'count' => 1200 , 'trash' => 50 , 'bytes' => 3221225472 , 'trashBytes' => 134217728 ] ]
     * ```
     *
     * @return array<string, array{count: int, trash: int, bytes: int, trashBytes: int}>
     */
    public function usage() :array
    {
        $bytes = key( Schema::CONTENT_SIZE , AQL::DOC ) ;

        $rows = $this->medias->list
        ([
            Arango::COLLECT =>
            [
                AQL::ASSIGN    => [ MediaProp::CATALOGUE => key( MediaProp::CATALOGUE , AQL::DOC ) ] ,
                AQL::AGGREGATE =>
                [
                    self::BYTES       => sum( $bytes ) ,
                    self::COUNT       => sum( ternary( mediaTrashCondition()       , 1      , 0 ) ) ,
                    self::TRASH       => sum( ternary( mediaTrashCondition( true ) , 1      , 0 ) ) ,
                    self::TRASH_BYTES => sum( ternary( mediaTrashCondition( true ) , $bytes , 0 ) ) ,
                ] ,
            ] ,
        ]) ;

        $usage = [] ;

        foreach ( $rows as $row )
        {
            $row = is_object( $row ) || is_array( $row ) ? mediaDocumentFields( $row ) : [] ;
            $key = $row[ MediaProp::CATALOGUE ] ?? null ;

            if ( !is_string( $key ) )
            {
                continue ;
            }

            $usage[ $key ] =
            [
                self::COUNT       => is_numeric( $row[ self::COUNT       ] ?? null ) ? (int) $row[ self::COUNT       ] : 0 ,
                self::TRASH       => is_numeric( $row[ self::TRASH       ] ?? null ) ? (int) $row[ self::TRASH       ] : 0 ,
                self::BYTES       => is_numeric( $row[ self::BYTES       ] ?? null ) ? (int) $row[ self::BYTES       ] : 0 ,
                self::TRASH_BYTES => is_numeric( $row[ self::TRASH_BYTES ] ?? null ) ? (int) $row[ self::TRASH_BYTES ] : 0 ,
            ] ;
        }

        return $usage ;
    }

    /**
     * Tells whether a writing changes one of the rules that say whether the images of a catalogue have copies.
     *
     * @param array<string, mixed> $fields The fields that change.
     *
     * @return bool
     */
    private static function changesCopies( array $fields ) :bool
    {
        return array_intersect_key( $fields , array_flip( self::COPY_RULES ) ) !== [] ;
    }

    /**
     * Builds the catalogue its fields make, before it is written : its rules, the storage it names, and the copies of
     * its images, when asked.
     *
     * @param string               $key     The key of the catalogue.
     * @param array<string, mixed> $fields  Its fields, whole.
     * @param bool                 $storage Whether to check its storage : declared, and active.
     * @param bool                 $copies  Whether to hold it to the rule of the copies : a catalogue that takes images
     *                                      names their sizes, or makes none.
     * @param array<string, mixed> $sent    The fields the writing sends : each type of file must be one the media library
     *                                      takes ({@see MediaTypes::knows()}), each site one the instance keeps
     *                                      ({@see MediaEmbeds::knows()}) ; those the catalogue names already are left as
     *                                      they are.
     *
     * @return Catalogue
     *
     * @throws InvalidArgumentException       When the catalogue cannot be used.
     * @throws MediaCatalogueRefusedException When it names a type of file the media library does not take, or a site the
     *                                        instance does not keep, or takes images, names no size, and does not say it
     *                                        makes no copy.
     */
    private function check( string $key , array $fields , bool $storage , bool $copies = false , array $sent = [] ) :Catalogue
    {
        $definition = array_filter
        (
            array_intersect_key( $fields , array_flip( Catalogue::KEYS ) ) ,
            static fn( mixed $value ) :bool => $value !== null
        ) ;

        $catalogue = Catalogue::fromArray( [ ...$definition , MediaConfig::KEY => $key ] ) ;
        $mimeTypes = $sent[ MediaCatalogue::MIME_TYPES ] ?? [] ;
        $unknown   = $this->types->unknown( is_array( $mimeTypes ) ? $mimeTypes : [] ) ;

        if ( $unknown !== [] )
        {
            throw new MediaCatalogueRefusedException
            (
                MediaCatalogueRefusal::MIME_TYPES ,
                $key ,
                sprintf( 'The catalogue "%s" names types of file the media library does not take : %s.' , $key , implode( ', ' , $unknown ) ) ,
                mimeTypes : $unknown
            ) ;
        }

        $sites = array_key_exists( MediaCatalogue::EMBEDS , $sent ) ? $this->embeds->unknown( $catalogue->embeds ) : [] ;

        if ( $sites !== [] )
        {
            throw new MediaCatalogueRefusedException
            (
                MediaCatalogueRefusal::EMBEDS ,
                $key ,
                sprintf( 'The catalogue "%s" names sites whose media the media library does not take : %s.' , $key , implode( ', ' , $sites ) ) ,
                embeds : $sites
            ) ;
        }

        if ( $storage )
        {
            $name = $this->storages->keyOf( $catalogue ) ;

            if ( !$this->storages->isActive( $name ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" names the storage "%s", which is archived.' , $key , $name ) ) ;
            }
        }

        if ( $copies && $catalogue->lacksSizes() )
        {
            throw new MediaCatalogueRefusedException
            (
                MediaCatalogueRefusal::SIZES ,
                $key ,
                sprintf( 'The catalogue "%s" takes images : it must name the sizes of their copies (sizes), or say it makes none (copies : none).' , $key )
            ) ;
        }

        return $catalogue ;
    }

    /**
     * Returns the document of a catalogue : every field but its key, its default when it gives none — null for one that
     * offers nothing to make on the spot, or takes the media of no site, as for one written before `captures` and `embeds`.
     *
     * @param Catalogue $catalogue The catalogue.
     *
     * @return array<string, mixed>
     */
    private static function document( Catalogue $catalogue ) :array
    {
        $captures = array_map( static fn( MediaCapture $capture ) :array => $capture->toArray() , $catalogue->captures ) ;
        $sizes    = [] ;

        foreach ( $catalogue->sizes as $size )
        {
            $sizes[] = array_filter
            (
                [
                    MediaConfig::NAME   => $size->name   ,
                    MediaConfig::WIDTH  => $size->width  ,
                    MediaConfig::HEIGHT => $size->height ,
                    MediaConfig::FIT    => $size->fit    ,
                ] ,
                static fn( mixed $value ) :bool => $value !== null
            ) ;
        }

        return
        [
            Schema::NAME                    => $catalogue->name          ,
            Schema::ALTERNATE_NAME          => $catalogue->alternateName ,
            Schema::DESCRIPTION             => $catalogue->description   ,
            MediaCatalogue::ORDER           => $catalogue->order         ,
            MediaCatalogue::COLOR           => $catalogue->color         ,
            MediaCatalogue::STORAGE         => $catalogue->storage       ,
            MediaCatalogue::MIME_TYPES      => $catalogue->mimeTypes     ,
            MediaCatalogue::MAX_BYTES       => $catalogue->maxBytes      ,
            MediaCatalogue::MAX_PIXELS      => $catalogue->maxPixels     ,
            MediaCatalogue::MAX_TOTAL_BYTES => $catalogue->maxTotalBytes ,
            MediaCatalogue::DUPLICATES      => $catalogue->duplicates    ,
            MediaCatalogue::PHOTO_DATA      => $catalogue->photoData     ,
            MediaCatalogue::SIZES           => $sizes                    ,
            MediaCatalogue::COPIES          => $catalogue->copies        ,
            MediaCatalogue::FORMATS         => $catalogue->formats       ,
            MediaCatalogue::QUALITY         => $catalogue->quality       ,
            MediaCatalogue::PUBLIC          => $catalogue->public        ,
            MediaCatalogue::AUTO_PUBLISH    => $catalogue->autoPublish   ,
            MediaCatalogue::TRASH_DAYS      => $catalogue->trashDays     ,
            MediaCatalogue::SYSTEM          => $catalogue->system        ,
            MediaCatalogue::PROTECTED       => $catalogue->protected     ,
            MediaConfig::SECURITY           => self::secured( $catalogue->security ) ,
            MediaCatalogue::CAPTURES        => $captures === [] ? null : $captures ,
            MediaCatalogue::EMBEDS          => $catalogue->embeds === [] ? null : $catalogue->embeds ,
            Schema::ACTIVE                  => $catalogue->active        ,
        ] ;
    }

    /**
     * Returns every document of the base, in the order of their keys.
     *
     * @return list<array<string, mixed>>
     */
    private function documents() :array
    {
        $documents = [] ;

        foreach ( $this->model->list( [ Arango::QUERY_FIELDS => self::FIELDS ] ) as $document )
        {
            if ( is_object( $document ) || is_array( $document ) )
            {
                $documents[] = mediaDocumentFields( $document ) ;
            }
        }

        usort( $documents , static fn( array $a , array $b ) :int => strcmp( self::text( $a[ Schema::_KEY ] ?? null ) , self::text( $b[ Schema::_KEY ] ?? null ) ) ) ;

        return $documents ;
    }

    /**
     * Checks the properties of media that name a catalogue against the catalogues once it changes : those it would
     * break refuse the change, or are narrowed when asked.
     *
     * @param string    $key       The key of the catalogue.
     * @param Catalogue $catalogue The catalogue once changed.
     * @param bool      $narrow    Whether to narrow the properties broken.
     *
     * @return array<string, array{before: array<string, mixed>, after: array<string, mixed>}> The properties narrowed.
     *
     * @throws InvalidArgumentException       When a property cannot be narrowed.
     * @throws MediaCatalogueRefusedException When properties would break, and are not narrowed.
     */
    private function follow( string $key , Catalogue $catalogue , bool $narrow ) :array
    {
        if ( $this->properties === null )
        {
            return [] ;
        }

        $documents = $this->documents() ;
        $before    = Catalogues::fromDocuments( $documents ) ;
        $after     = Catalogues::fromDocuments
        ([
            ...array_filter( $documents , static fn( array $document ) :bool => ( $document[ Schema::_KEY ] ?? null ) !== $key ) ,
            [ Schema::_KEY => $key , ...self::document( $catalogue ) ] ,
        ]) ;

        $broken = $this->properties->broken( $key , $before , $after ) ;

        if ( $broken === [] )
        {
            return [] ;
        }

        if ( !$narrow )
        {
            throw new MediaCatalogueRefusedException
            (
                MediaCatalogueRefusal::PROPERTIES ,
                $key ,
                sprintf( 'The change of the catalogue "%s" would leave properties of media asking more than it takes : %s. Change them first.' , $key , implode( ', ' , array_keys( $broken ) ) ) ,
                null ,
                array_keys( $broken )
            ) ;
        }

        return $this->properties->narrow( $broken , $after ) ;
    }

    /**
     * Returns the greatest `order` of the active catalogues ; 0 when none has one.
     */
    private function last() :int
    {
        $last = 0 ;

        foreach ( $this->documents() as $document )
        {
            $order = $document[ MediaCatalogue::ORDER ] ?? null ;

            if ( ( $document[ Schema::ACTIVE ] ?? true ) !== false && is_int( $order ) && $order > $last )
            {
                $last = $order ;
            }
        }

        return $last ;
    }

    /**
     * Returns what a model wrote when it is an object, null otherwise.
     */
    private static function object( mixed $written ) :?object
    {
        return is_object( $written ) ? $written : null ;
    }

    /**
     * Reads the fields given : none unknown, none empty but those that may be.
     *
     * @param array<mixed> $fields  The fields.
     * @param list<string> $allowed The fields allowed.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException When the fields are empty, or one is unknown or empty.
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
            throw new InvalidArgumentException( sprintf( 'The body holds fields a catalogue does not take, or that cannot change : %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        foreach ( $fields as $name => $value )
        {
            if ( $value === null && !in_array( $name , self::NULLABLE , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'The field "%s" of a catalogue is never empty.' , $name ) ) ;
            }
        }

        return $fields ;
    }

    /**
     * Whether two sets of fields hold the same values, whatever the order of their names.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function same( array $a , array $b ) :bool
    {
        ksort( $a ) ;
        ksort( $b ) ;

        return json_encode( $a ) === json_encode( $b ) ;
    }

    /**
     * Returns the security of a catalogue as it is kept : null for one that says nothing.
     *
     * @param MediaSecurity $security The security.
     *
     * @return array{external: list<string>, maxExpires: int|null, notifyManagers: bool, passwordRequired: bool, canDownload: bool, closedFolders: bool, deposit: bool}|null
     */
    private static function secured( MediaSecurity $security ) :?array
    {
        return $security->toArray() === new MediaSecurity()->toArray() ? null : $security->toArray() ;
    }

    /**
     * Returns a key or a text as a text, anything else as an empty text.
     */
    private static function text( mixed $value ) :string
    {
        return is_string( $value ) || is_int( $value ) ? (string) $value : '' ;
    }

    /**
     * Refuses a reserved key.
     *
     * @param string $key The key of a new catalogue.
     *
     * @return void
     *
     * @throws MediaCatalogueRefusedException When the key is reserved ({@see MediaCatalogueRefusal::RESERVED}).
     */
    private function unreserved( string $key ) :void
    {
        if ( in_array( $key , $this->reserved , true ) )
        {
            throw new MediaCatalogueRefusedException
            (
                MediaCatalogueRefusal::RESERVED ,
                $key ,
                sprintf( 'The key "%s" is reserved : no catalogue takes it.' , $key )
            ) ;
        }
    }

    /**
     * Writes fields of a catalogue. An object the fields carry — the labels by language, the data of a photo — replaces the one
     * that is there : merged with it, what is taken out would stay.
     *
     * @param string               $key    The key of the catalogue.
     * @param array<string, mixed> $fields The fields.
     *
     * @return object|null The document written.
     */
    private function write( string $key , array $fields ) :?object
    {
        return self::object( $this->model->update( [ Arango::DOC => $fields , Arango::OPTIONS => [ UpdateOptions::MERGE_OBJECTS => false ] , Arango::VALUE => $key ] ) ) ;
    }
}
