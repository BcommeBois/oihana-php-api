<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\controllers\MediaFoldersController ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateManyModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaFolder ;

/**
 * The model of the folders, in memory : it reads a folder under the rule of the catalogues it is given, and counts the
 * folders of a parent — by name too — the way the tree of the folders asks for them.
 */
final class MediaFoldersModel implements CountModel , DeleteModel , GetModel , InsertModel , ListModel , UpdateManyModel , UpdateModel
{
    use ReadsDocuments ;

    /**
     * The class of the documents, as `AQL::SCHEMA` gives it to a model ; null : plain objects.
     *
     * @var class-string|null
     */
    public ?string $schema = MediaFolder::class ;

    /**
     * The folders.
     *
     * @var list<array<string, mixed>>
     */
    public array $folders = [] ;

    /**
     * Adds a folder.
     *
     * @return string Its key.
     */
    public function add( string $name , string $catalogue , ?string $parent = null ) :string
    {
        $key  = (string) ( 100 + count( $this->folders ) ) ;
        $path = [] ;

        foreach ( $this->folders as $folder )
        {
            if ( $folder[ Schema::_KEY ] === $parent )
            {
                $path = [ ...(array) ( $folder[ MediaProp::ANCESTORS ] ?? [] ) , $parent ] ;
            }
        }

        $this->folders[] = [ Schema::_KEY => $key , Schema::NAME => $name , 'catalogue' => $catalogue , Schema::IS_PART_OF => $parent , MediaProp::ANCESTORS => $path ] ;

        return $key ;
    }

    /**
     * Counts the folders of a parent — with a name, out of a key, in a catalogue, when the binds say so.
     *
     * @param array<mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        return count( $this->children( (array) ( $init[ Arango::BINDS ] ?? [] ) ) ) ;
    }

    /**
     * Removes the folder of a key.
     *
     * @param array<mixed> $init
     */
    public function delete( array $init = [] ) :?object
    {
        foreach ( $this->folders as $index => $folder )
        {
            if ( $folder[ Schema::_KEY ] === ( $init[ Arango::VALUE ] ?? null ) )
            {
                array_splice( $this->folders , $index , 1 ) ;
                return $this->document( $folder ) ;
            }
        }

        return null ;
    }

    /**
     * Whether a folder of a key is there, under the rule of the catalogues.
     *
     * @param array<mixed> $init
     */
    public function exist( array $init = [] ) :bool
    {
        return $this->get( $init ) !== null ;
    }

    /**
     * Returns the folder of a key — none when the rule of the catalogues leaves it out —, with the fields asked.
     *
     * @param array<mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $binds    = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $readable = array_key_exists( MediaFoldersController::BIND , $binds ) ? (array) $binds[ MediaFoldersController::BIND ] : null ;
        $fields   = (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ;

        foreach ( $this->folders as $folder )
        {
            if ( $folder[ Schema::_KEY ] === ( $init[ Arango::VALUE ] ?? null ) )
            {
                $closedIn = $folder[ MediaProp::CLOSED_IN ] ?? null ;

                $read = $closedIn === null
                      ? $readable === null || in_array( $folder[ 'catalogue' ] , $readable , true ) || self::shared( $folder , $binds )
                      : $readable === null || in_array( $closedIn , (array) ( $binds[ MediaFoldersController::BIND . MediaFoldersController::BIND_CLOSED ] ?? [] ) , true ) ;

                if ( !$read )
                {
                    return null ;
                }

                if ( is_array( $fields[ MediaProp::ANCESTORS ] ?? null ) )
                {
                    $folder[ MediaProp::ANCESTORS ] = array_map( $this->joined( ... ) , (array) ( $folder[ MediaProp::ANCESTORS ] ?? [] ) ) ;
                }

                return $this->document( $fields === [] ? $folder : array_intersect_key( $folder , $fields ) ) ;
            }
        }

        return null ;
    }

    /**
     * Writes a folder, with a key.
     *
     * @param array<mixed> $init
     */
    public function insert( array $init = [] ) :mixed
    {
        $folder = [] ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $folder[ (string) $name ] = $value ;
        }

        $folder[ Schema::_KEY ] = (string) ( 100 + count( $this->folders ) ) ;

        $this->folders[] = $folder ;

        return $this->document( $folder ) ;
    }

    /**
     * Changes the properties of the folder of a key.
     *
     * @param array<mixed> $init
     */
    public function update( array $init = [] ) :mixed
    {
        foreach ( $this->folders as $index => $folder )
        {
            if ( $folder[ Schema::_KEY ] === ( $init[ Arango::VALUE ] ?? null ) )
            {
                foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
                {
                    $folder[ (string) $name ] = $value ;
                }

                $this->folders[ $index ] = $folder ;

                return $this->document( $folder ) ;
            }
        }

        return null ;
    }

    /**
     * Returns what a folder holds at any depth, or the folder of a parent that has a name.
     *
     * @param array<mixed> $init
     */
    public function list( array $init = [] ) :array
    {
        $binds = (array) ( $init[ Arango::BINDS ] ?? [] ) ;

        if ( array_key_exists( MediaFolders::BIND_NAME , $binds ) )
        {
            return array_map( $this->document( ... ) , $this->children( $binds ) ) ;
        }

        return array_map( $this->document( ... ) , MediaRecordsModel::heldBy( $this->folders , $init ) ) ;
    }

    /**
     * Changes several folders, each by its key.
     *
     * @param array<mixed> $init
     */
    public function updateMany( array $init = [] ) :array
    {
        $this->folders = MediaRecordsModel::updatedMany( $this->folders , $init ) ;

        return [] ;
    }

    /**
     * Returns the folders of a parent — with a name, out of a key, in a catalogue, when the binds say so.
     *
     * @param array<mixed> $binds
     *
     * @return list<array<string, mixed>>
     */
    private function children( array $binds ) :array
    {
        $parent = $binds[ MediaFolders::BIND_PARENT ] ?? null ;

        return array_values
        (
            array_filter
            (
                $this->folders ,
                fn( array $folder ) :bool =>
                    ( $folder[ Schema::IS_PART_OF ] ?? null ) === $parent
                    && ( !array_key_exists( MediaFolders::BIND_CATALOGUE , $binds ) || $folder[ 'catalogue' ] === $binds[ MediaFolders::BIND_CATALOGUE ] )
                    && ( !array_key_exists( MediaFolders::BIND_NAME      , $binds ) || mb_strtolower( is_string( $folder[ Schema::NAME ] ) ? $folder[ Schema::NAME ] : '' ) === $binds[ MediaFolders::BIND_NAME ] )
                    && ( !array_key_exists( MediaFolders::BIND_EXCEPT    , $binds ) || $folder[ Schema::_KEY ] !== $binds[ MediaFolders::BIND_EXCEPT ] )
            )
        ) ;
    }

    /**
     * Returns a folder of a path as a join serves it.
     */
    private function joined( mixed $key ) :mixed
    {
        $folder = array_find( $this->folders , fn( array $folder ) :bool => $folder[ Schema::_KEY ] === $key ) ;

        return $folder === null
             ? $key
             : $this->document( [ Schema::_KEY => $key , Schema::NAME => $folder[ Schema::NAME ] ?? null , MediaProp::CLOSED => ( $folder[ MediaProp::CLOSED ] ?? false ) === true ] ) ;
    }

    /**
     * Whether the branches of the shares of a rule open a folder : shared itself, or a folder shared on its path.
     *
     * @param array<string, mixed> $folder
     * @param array<mixed>         $binds
     */
    private static function shared( array $folder , array $binds ) :bool
    {
        $shared = (array) ( $binds[ MediaFoldersController::BIND . MediaFoldersController::BIND_SHARED_FOLDERS ] ?? [] ) ;

        return in_array( $folder[ Schema::_KEY ] , $shared , true ) || array_intersect( $shared , (array) ( $folder[ MediaProp::ANCESTORS ] ?? [] ) ) !== [] ;
    }
}
