<?php

namespace oihana\api\medias ;

use LogicException ;

use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateManyModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaFolderCondition ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\strings\lower ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\key ;

/**
 * The tree of the folders of the media library : what the controllers ask of it before they write.
 *
 * A folder belongs to one catalogue ; `isPartOf` holds the key of its parent, null at the root of the catalogue. A
 * media lies in one folder the same way. Both keep their path, `ancestors` : the keys of the folders above them, from
 * the root to the parent — `[]` at the root. The questions :
 *
 * - {@see ancestorsOf()} — the path of what lies in a folder ;
 * - {@see find()} — the folder of a key ;
 * - {@see belongsTo()} — whether a key names a folder of a catalogue (null : the root, always) ;
 * - {@see isWithin()} — whether a folder lies under another, or is that one : a folder never goes under itself ;
 * - {@see nameTaken()} — whether a name is already taken among the folders of a parent, case and edge spaces ignored ;
 * - {@see isEmpty()} — whether a folder holds no folder and no media out of the trash.
 *
 * And one write : {@see carry()} — the path of everything a folder holds, once the folder has moved.
 *
 * ```php
 * $folders = new MediaFolders( $foldersModel , $mediasModel ) ;
 *
 * if ( !$folders->belongsTo( $parent , 'products' ) ) { ... } // 422
 * if ( $folders->nameTaken( 'products' , $parent , 'Pin' ) ) { ... } // 409
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final class MediaFolders
{
    /**
     * Creates the tree.
     *
     * @param CountModel&GetModel&ListModel&UpdateManyModel $model  The model of the folders.
     * @param (CountModel&ListModel&UpdateManyModel)|null     $medias The model of the media ; needed by {@see isEmpty()} and {@see carry()} only.
     */
    public function __construct
    (
        private readonly CountModel&GetModel&ListModel&UpdateManyModel   $model ,
        private readonly ( CountModel&ListModel&UpdateManyModel )|null   $medias = null
    )
    {
    }

    /**
     * The name of the bind variable of the catalogue, in the count of the names.
     */
    public const string BIND_CATALOGUE = 'mediaFoldersCatalogue' ;

    /**
     * The name of the bind variable of the folder left out of the count of the names : the one renamed or moved.
     */
    public const string BIND_EXCEPT = 'mediaFoldersExcept' ;

    /**
     * The name of the bind variable of the folder moved, in the search of what it holds.
     */
    public const string BIND_FOLDER = 'mediaFoldersFolder' ;

    /**
     * The name of the bind variable of the name, in lowercase.
     */
    public const string BIND_NAME = 'mediaFoldersName' ;

    /**
     * The name of the bind variable of the parent : the folder whose content is counted.
     */
    public const string BIND_PARENT = 'mediaFoldersParent' ;

    /**
     * The fields of a folder read by {@see find()}.
     */
    public const array FIELDS =
    [
        Schema::_KEY         => Filter::DEFAULT ,
        Schema::NAME         => Filter::DEFAULT ,
        Schema::IS_PART_OF   => Filter::DEFAULT ,
        MediaProp::ANCESTORS => Filter::DEFAULT ,
        MediaProp::CATALOGUE => Filter::DEFAULT ,
    ] ;

    /**
     * The fields read of what a folder moved holds.
     */
    public const array PATH_FIELDS =
    [
        Schema::_KEY         => Filter::DEFAULT ,
        MediaProp::ANCESTORS => Filter::DEFAULT ,
    ] ;

    /**
     * The path of what lies in a folder : the path of the folder, then the folder.
     *
     * The folder carries its own path : one reading. A folder written before the paths were kept has none ; its
     * parents are then read up to the root, one after the other.
     *
     * ```php
     * $folders->ancestorsOf( null  ) ; // [] — the root of the catalogue
     * $folders->ancestorsOf( '200' ) ; // [ '100' , '200' ] — « Photos » (200) lies in « Works » (100)
     * ```
     *
     * @param string|null $folder The key of the folder ; null for the root of the catalogue.
     *
     * @return list<string> The keys, from the root to the folder ; `[ $folder ]` when no folder has this key.
     */
    public function ancestorsOf( ?string $folder ) :array
    {
        if ( $folder === null || $folder === '' )
        {
            return [] ;
        }

        $found = $this->find( $folder ) ;
        $path  = $found === null ? null : self::keysOf( get_object_vars( $found )[ MediaProp::ANCESTORS ] ?? null ) ;

        return $path === null ? $this->climb( $folder ) : [ ...$path , $folder ] ;
    }

    /**
     * Whether a key names a folder of a catalogue. Null names the root of the catalogue, which always is.
     *
     * @param string|null $key       The key of the folder, or null.
     * @param string      $catalogue The key of the catalogue.
     *
     * @return bool
     */
    public function belongsTo( ?string $key , string $catalogue ) :bool
    {
        if ( $key === null )
        {
            return true ;
        }

        return self::textOf( $this->find( $key ) , MediaProp::CATALOGUE ) === $catalogue ;
    }

    /**
     * Writes the path of everything a folder holds, at any depth — folders and media, the trash included — once the
     * folder has moved : the part of their path up to the folder becomes its new path.
     *
     * « Photos » (200) moves from « Works » (100) to the root : a media of « Photos » goes from `[ '100' , '200' ]`
     * to `[ '200' ]`. One reading and one writing by collection ; the writing is all or none, and changes no
     * `modified` : nothing of the content was edited.
     *
     * @param string       $folder    The key of the folder moved.
     * @param list<string> $ancestors Its new path, from the root to its new parent.
     *
     * @return int The number of folders and media whose path is written.
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media.
     */
    public function carry( string $folder , array $ancestors ) :int
    {
        $medias = $this->medias ?? throw new LogicException( 'The tree of the folders needs the model of the media to carry the path of what a folder holds.' ) ;

        return $this->carryIn( $this->model , $folder , $ancestors ) + $this->carryIn( $medias , $folder , $ancestors ) ;
    }

    /**
     * Returns the folder of a key, with the fields of {@see self::FIELDS}.
     *
     * @param string $key The key of the folder.
     *
     * @return object|null Null when no folder has this key.
     */
    public function find( string $key ) :?object
    {
        if ( $key === '' )
        {
            return null ;
        }

        $folder = $this->model->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::FIELDS ,
            Arango::VALUE        => $key ,
        ]) ;

        return is_object( $folder ) ? $folder : null ;
    }

    /**
     * Whether a folder holds nothing : no folder, and no media out of the trash. A media of the trash keeps its folder ;
     * restored once its folder is gone, it goes back to the root of its catalogue.
     *
     * @param string $key The key of the folder.
     *
     * @return bool
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media.
     */
    public function isEmpty( string $key ) :bool
    {
        $binds = [] ;

        $folders = $this->model->count
        ([
            Arango::CONDITIONS => [ mediaFolderCondition( $key , $binds , self::BIND_PARENT ) ] ,
            Arango::BINDS      => $binds ,
        ]) ;

        if ( $folders > 0 )
        {
            return false ;
        }

        $medias = $this->medias ?? throw new LogicException( 'The tree of the folders needs the model of the media to tell whether a folder is empty.' ) ;
        $binds  = [] ;

        return $medias->count
        ([
            Arango::CONDITIONS => [ mediaFolderCondition( $key , $binds , self::BIND_PARENT ) , mediaTrashCondition() ] ,
            Arango::BINDS      => $binds ,
        ]) === 0 ;
    }

    /**
     * Whether a folder lies under another, or is that one : the other is in its path ({@see ancestorsOf()}).
     *
     * @param string $folder   The key of the folder.
     * @param string $ancestor The key of the folder it may lie under.
     *
     * @return bool True as soon as the ancestor is met ; false at the root, or on a loop already in the data.
     */
    public function isWithin( string $folder , string $ancestor ) :bool
    {
        return in_array( $ancestor , $this->ancestorsOf( $folder ) , true ) ;
    }

    /**
     * Whether a name is already taken among the folders of a parent, in a catalogue — case and edge spaces ignored.
     *
     * @param string      $catalogue The key of the catalogue.
     * @param string|null $parent    The key of the parent ; null for the root of the catalogue.
     * @param string      $name      The name.
     * @param string|null $except    The key of a folder left out : the one renamed or moved.
     *
     * @return bool
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    public function nameTaken( string $catalogue , ?string $parent , string $name , ?string $except = null ) :bool
    {
        $binds = [] ;

        $conditions =
        [
            equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $catalogue , $binds , self::BIND_CATALOGUE ) ) ,
            mediaFolderCondition( $parent , $binds , self::BIND_PARENT ) ,
            equal( lower( key( Schema::NAME , AQL::DOC ) ) , aqlBind( mb_strtolower( trim( $name ) ) , $binds , self::BIND_NAME ) ) ,
        ] ;

        if ( $except !== null )
        {
            $conditions[] = notEqual( key( Schema::_KEY , AQL::DOC ) , aqlBind( $except , $binds , self::BIND_EXCEPT ) ) ;
        }

        return $this->model->count( [ Arango::CONDITIONS => $conditions , Arango::BINDS => $binds ] ) > 0 ;
    }

    /**
     * Writes the path of what a folder holds, in one collection.
     *
     * @param ListModel&UpdateManyModel $model     The model of the folders or of the media.
     * @param string                    $folder    The key of the folder moved.
     * @param list<string>              $ancestors Its new path.
     *
     * @return int The number of documents written.
     *
     * @throws BindException If a bind variable is already bound to another value.
     */
    private function carryIn( ListModel&UpdateManyModel $model , string $folder , array $ancestors ) :int
    {
        $binds = [] ;

        $held = $model->list
        ([
            Arango::CONDITIONS   => [ in( aqlBind( $folder , $binds , self::BIND_FOLDER ) , key( MediaProp::ANCESTORS , AQL::DOC ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::PATH_FIELDS ,
        ]) ;

        $documents = [] ;

        foreach ( $held as $document )
        {
            $fields = is_object( $document ) ? get_object_vars( $document ) : [] ;
            $key    = $fields[ Schema::_KEY ] ?? null ;
            $path   = self::keysOf( $fields[ MediaProp::ANCESTORS ] ?? null ) ;
            $index  = $path === null ? false : array_search( $folder , $path , true ) ;

            if ( !is_string( $key ) || $path === null || $index === false )
            {
                continue ;
            }

            $documents[] =
            [
                Schema::_KEY         => $key ,
                MediaProp::ANCESTORS => [ ...$ancestors , ...array_slice( $path , $index ) ] ,
            ] ;
        }

        if ( $documents === [] )
        {
            return 0 ;
        }

        $model->updateMany( [ Arango::DOCUMENTS => $documents , Arango::TOUCH => false ] ) ;

        return count( $documents ) ;
    }

    /**
     * The path of a folder written before the paths were kept : its parents read up to the root, one after the
     * other. A loop already in the data ends the climb where it closes.
     *
     * @param string $folder The key of the folder.
     *
     * @return list<string> The keys, from the root to the folder.
     */
    private function climb( string $folder ) :array
    {
        $path    = [] ;
        $current = $folder ;

        while ( $current !== null && !isset( $path[ $current ] ) )
        {
            $path[ $current ] = true ;

            $parent  = self::textOf( $this->find( $current ) , Schema::IS_PART_OF ) ;
            $current = $parent !== '' ? $parent : null ;
        }

        return array_reverse( array_map( strval( ... ) , array_keys( $path ) ) ) ;
    }

    /**
     * Returns a list of keys, or null when the value is not one.
     *
     * @param mixed $value The value.
     *
     * @return list<string>|null
     */
    private static function keysOf( mixed $value ) :?array
    {
        if ( !is_array( $value ) || !array_is_list( $value ) )
        {
            return null ;
        }

        foreach ( $value as $key )
        {
            if ( !is_string( $key ) )
            {
                return null ;
            }
        }

        return $value ;
    }

    /**
     * Returns a text property of an object, or null.
     *
     * @param object|null $object   The object.
     * @param string      $property The name of the property.
     *
     * @return string|null Null when the object is null, or the property is absent or not a text.
     */
    private static function textOf( ?object $object , string $property ) :?string
    {
        $value = $object === null ? null : ( get_object_vars( $object )[ $property ] ?? null ) ;

        return is_string( $value ) ? $value : null ;
    }
}
