<?php

namespace oihana\api\medias ;

use oihana\api\medias\enums\MediaShareObject ;

use org\schema\constants\Schema ;

/**
 * What the shares a user receives open to him : the folders and the media shared with him, or with one of his roles,
 * which still hold — each with its end, `null` when it has none. Read once by {@see MediaShares::grants()}.
 *
 * A share of a folder covers the folder and all it holds, at any depth : a record is covered when its key is shared,
 * or when a folder of its path (`ancestors`) is.
 *
 * ```php
 * $rights = $shares->grants( '73012' ) ;
 *
 * $rights->folders() ;                                  // [ '2048' ]
 * $rights->ends( 'media' , '4096' , [ '512' , '2048' ] ) ; // [ '2027-03-31T23:59:59Z' ]
 * $rights->cut( [ '512' , '2048' ] ) ;                  // [ '2048' ] : from the folder shared downwards
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaShareRights
{
    /**
     * Creates the rights.
     *
     * @param array<string, list<?string>> $folders The keys of the folders shared, each with the ends of its shares.
     * @param array<string, list<?string>> $media   The keys of the media shared, each with the ends of its shares.
     */
    public function __construct
    (
        private array $folders = [] ,
        private array $media   = []
    )
    {
    }

    /**
     * Returns the path a reader through the shares may see : from the first folder shared downwards ; `[]` when no
     * folder of the path is shared.
     *
     * @param list<mixed> $ancestors The path, as keys or as folders served (`{ "_key" , "name" }`).
     *
     * @return list<mixed> The path cut, its folders served as they came.
     */
    public function cut( array $ancestors ) :array
    {
        foreach ( $ancestors as $index => $folder )
        {
            if ( array_key_exists( self::keyOf( $folder ) , $this->folders ) )
            {
                return array_slice( $ancestors , $index ) ;
            }
        }

        return [] ;
    }

    /**
     * Returns the ends of the shares that cover a record : its own, and those of the folders of its path. Empty when
     * no share covers it ; `null` among them for a share without an end.
     *
     * @param string      $type      The type of the record, one of {@see MediaShareObject}.
     * @param string      $key       Its key.
     * @param list<mixed> $ancestors Its path, as keys or as folders served.
     *
     * @return list<?string> The ends.
     */
    public function ends( string $type , string $key , array $ancestors = [] ) :array
    {
        $own  = $type === MediaShareObject::FOLDER ? ( $this->folders[ $key ] ?? [] ) : ( $this->media[ $key ] ?? [] ) ;
        $ends = [ $own ] ;

        foreach ( $ancestors as $folder )
        {
            $ends[] = $this->folders[ self::keyOf( $folder ) ] ?? [] ;
        }

        return array_merge( ...$ends ) ;
    }

    /**
     * Returns the keys of the folders shared.
     *
     * @return list<string>
     */
    public function folders() :array
    {
        return array_map( strval( ... ) , array_keys( $this->folders ) ) ;
    }

    /**
     * Whether nothing is shared.
     *
     * @return bool
     */
    public function isEmpty() :bool
    {
        return $this->folders === [] && $this->media === [] ;
    }

    /**
     * Returns the keys of the media shared.
     *
     * @return list<string>
     */
    public function media() :array
    {
        return array_map( strval( ... ) , array_keys( $this->media ) ) ;
    }

    /**
     * Returns the key of a folder of a path : the key itself, or the `_key` of a folder served.
     *
     * @param mixed $folder The folder.
     *
     * @return string The key ; empty when it cannot be read.
     */
    private static function keyOf( mixed $folder ) :string
    {
        $key = is_object( $folder ) ? ( $folder->{ Schema::_KEY } ?? null ) : ( is_array( $folder ) ? ( $folder[ Schema::_KEY ] ?? null ) : $folder ) ;

        return is_string( $key ) || is_int( $key ) ? (string) $key : '' ;
    }
}
