<?php

namespace oihana\api\medias ;

use LogicException ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

/**
 * The folders of an archive, found again in the catalogue its media enter, or made there ({@see MediaImporter}).
 *
 * A folder is known by the names that lead to it : the one that has the same name at the same place is used, whatever its
 * key, and stays as it is. A closed folder is never entered, nor one it holds.
 *
 * ```php
 * $folders = new MediaImportFolders( $tree , 'posters' , apply : true ) ;
 *
 * $folders->place( [ 'Shows' , 'Summer' ] ) ; // '102' : found, or made with « Shows » when it was missing too
 * $folders->made ;                            // 2
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final class MediaImportFolders
{
    /**
     * Creates the folders of an import.
     *
     * @param MediaFolders $tree      The tree of the folders.
     * @param string       $catalogue The key of the catalogue the media enter.
     * @param bool         $apply     Whether a missing folder is made ; false only counts it.
     */
    public function __construct
    (
        private readonly MediaFolders $tree ,
        private readonly string       $catalogue ,
        private readonly bool         $apply = false
    )
    {
    }

    /**
     * How many folders are made — or would be.
     */
    public private(set) int $made = 0 ;

    /**
     * The key of each folder already placed, null when it is still to be made, false when it is closed.
     *
     * @var array<string, string|false|null>
     */
    private array $places = [] ;

    /**
     * Finds a folder, or makes it, with those that lead to it.
     *
     * @param list<string> $path        The names that lead to it, from the root ; none for the root.
     * @param string|null  $description Its description, when it is made.
     * @param string|null  $color       Its color, when it is made.
     *
     * @return string|false|null Its key ; null for the root, and for a folder that is only counted ; false when it lies in a
     *                           closed folder, or is one.
     */
    public function place( array $path , ?string $description = null , ?string $color = null ) :string|false|null
    {
        if ( $path === [] )
        {
            return null ;
        }

        $id = mb_strtolower( implode( PHP_EOL , $path ) ) ;

        if ( !array_key_exists( $id , $this->places ) )
        {
            $this->places[ $id ] = $this->find( $path , $description , $color ) ;
        }

        return $this->places[ $id ] ;
    }

    /**
     * Returns the folders that lead to what lies in a folder, from the root.
     *
     * @param string|null $folder The key of the folder ; null for the root.
     *
     * @return list<string>
     */
    public function ancestorsOf( ?string $folder ) :array
    {
        return $this->tree->ancestorsOf( $folder ) ;
    }

    /**
     * Gives a media just written the mark of its folder, when it was closed meanwhile ({@see MediaFolders::settle()}).
     *
     * @param string $media  The key of the media.
     * @param string $folder The key of its folder.
     *
     * @return void
     */
    public function settle( string $media , string $folder ) :void
    {
        $this->tree->settle( MediaShareObject::MEDIA , $media , $folder , null ) ;
    }

    /**
     * Finds a folder in its parent, or makes it.
     *
     * @param non-empty-list<string> $path
     *
     * @throws LogicException When the folder made cannot be read.
     */
    private function find( array $path , ?string $description , ?string $color ) :string|false|null
    {
        $above  = array_slice( $path , 0 , -1 ) ;
        $name   = $path[ count( $path ) - 1 ] ;
        $parent = $this->place( $above ) ;

        if ( $parent === false )
        {
            return false ;
        }

        $key = $above !== [] && $parent === null ? null : $this->tree->childOf( $this->catalogue , $parent , $name ) ;

        if ( $key !== null )
        {
            return $this->tree->closedInOf( $key ) === null ? $key : false ;
        }

        $this->made++ ;

        if ( !$this->apply )
        {
            return null ;
        }

        $folder = $this->tree->make
        (
            [
                Schema::NAME         => $name ,
                MediaProp::CATALOGUE => $this->catalogue ,
                ...( $description === null || $description === Char::EMPTY ? [] : [ Schema::DESCRIPTION => $description ] ) ,
                ...( $color === null ? [] : [ MediaProp::COLOR => $color ] ) ,
            ] ,
            $parent
        ) ;

        $key = is_object( $folder ) ? ( $folder->{ Schema::_KEY } ?? null ) : null ;

        return is_string( $key ) ? $key : throw new LogicException( sprintf( 'The folder "%s" could not be made.' , $name ) ) ;
    }
}
