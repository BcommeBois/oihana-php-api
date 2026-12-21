<?php

namespace oihana\api\medias ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareObject ;

use org\schema\constants\Schema ;

/**
 * What the shares a user receives open to him : the folders and the media shared with him, or with one of his roles,
 * which still hold — each with what its shares give ({@see MediaShareGrant}). Read once by {@see MediaShares::grants()}.
 *
 * A share of a folder covers the folder and all it holds, at any depth : a record is covered when its key is shared,
 * or when a folder of its path (`ancestors`) is.
 *
 * A closed folder is open to the shares made on it to the user himself only ({@see closed()}) ; the others open nothing of
 * what it holds.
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
     * @param array<array-key, list<MediaShareGrant>> $folders The keys of the folders shared, each with what its shares give.
     * @param array<array-key, list<MediaShareGrant>> $media   The keys of the media shared, each with what its shares give.
     * @param array<array-key, list<MediaShareGrant>> $personal Among the folders, those shared with the user himself — not
     *                                                          through a role —, each with what these shares give.
     */
    public function __construct
    (
        private array $folders = [] ,
        private array $media   = [] ,
        private array $personal = []
    )
    {
    }

    /**
     * Returns what the shares of the folders of a path give.
     *
     * @param list<mixed> $ancestors The path, as keys or as folders served.
     *
     * @return list<MediaShareGrant>
     */
    public function above( array $ancestors ) :array
    {
        $grants = [] ;

        foreach ( $ancestors as $folder )
        {
            $grants[] = $this->folders[ self::keyOf( $folder ) ] ?? [] ;
        }

        return array_merge( ...$grants ) ;
    }

    /**
     * Returns what the shares of a closed folder give : those made on it, to the user himself.
     *
     * @param string $folder The key of the closed folder.
     *
     * @return list<MediaShareGrant> Empty when he does not enter it.
     */
    public function closed( string $folder ) :array
    {
        return $this->personal[ $folder ] ?? [] ;
    }

    /**
     * Returns the key of the nearest closed folder of a path.
     *
     * @param list<mixed> $ancestors The path, as folders served — a key alone does not tell whether its folder is closed.
     *
     * @return string The key ; empty when no folder of the path is closed.
     */
    public static function closedAbove( array $ancestors ) :string
    {
        foreach ( array_reverse( $ancestors ) as $folder )
        {
            if ( self::isClosed( $folder ) )
            {
                return self::keyOf( $folder ) ;
            }
        }

        return '' ;
    }

    /**
     * Returns what the shares that cover a record give : its own, then those of the folders of its path. Empty when no
     * share covers it.
     *
     * @param string      $type      The type of the record, one of {@see MediaShareObject}.
     * @param string      $key       Its key.
     * @param list<mixed> $ancestors Its path, as keys or as folders served.
     *
     * @return list<MediaShareGrant>
     */
    public function covering( string $type , string $key , array $ancestors = [] ) :array
    {
        $own = $type === MediaShareObject::FOLDER ? ( $this->folders[ $key ] ?? [] ) : ( $this->media[ $key ] ?? [] ) ;

        return [ ...$own , ...$this->above( $ancestors ) ] ;
    }

    /**
     * Returns the path a reader may see : from the last folder he does not read downwards. Through the shares, that is
     * from the first folder shared ; a closed folder is seen only by who enters it, whatever he reads above.
     *
     * @param list<mixed> $ancestors The path, as keys or as folders served (`{ "_key" , "name" , "closed" }`).
     * @param string      $closedIn  The key of the closed folder the record lies in ; empty when there is none.
     * @param bool        $readable  Whether he reads the catalogue.
     *
     * @return list<mixed> The path cut, its folders served as they came.
     */
    public function cut( array $ancestors , string $closedIn = '' , bool $readable = false ) :array
    {
        $closed = '' ;
        $seen   = $readable ;
        $start  = 0 ;

        foreach ( $ancestors as $index => $folder )
        {
            $key    = self::keyOf( $folder ) ;
            $seen   = $seen || array_key_exists( $key , $this->folders ) ;
            $closed = self::isClosed( $folder ) || ( $key !== '' && $key === $closedIn ) ? $key : $closed ;

            if ( $closed === '' ? !$seen : $this->closed( $closed ) === [] )
            {
                $start = $index + 1 ;
            }
        }

        return array_slice( $ancestors , $start ) ;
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
        return array_map( static fn( MediaShareGrant $grant ) :?string => $grant->expires , $this->covering( $type , $key , $ancestors ) ) ;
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
     * Returns the key of a folder of a path, or of an account : the key itself, or the `_key` of a document served.
     *
     * @param mixed $document The folder, or the account.
     *
     * @return string The key ; empty when it cannot be read.
     */
    public static function keyOf( mixed $document ) :string
    {
        $key = is_object( $document ) ? ( $document->{ Schema::_KEY } ?? null ) : ( is_array( $document ) ? ( $document[ Schema::_KEY ] ?? null ) : $document ) ;

        return is_string( $key ) || is_int( $key ) ? (string) $key : '' ;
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
     * Whether one of the shares lets its recipient share in turn ({@see MediaShareGrant::offer()}).
     *
     * @return bool
     */
    public function offers() :bool
    {
        return array_any
        (
            array_merge( ...array_values( $this->folders ) , ...array_values( $this->media ) ) ,
            static fn( MediaShareGrant $grant ) :bool => $grant->offer() !== null
        ) ;
    }

    /**
     * Returns the keys of the folders shared with the user himself : the closed ones he enters are among them.
     *
     * @return list<string>
     */
    public function personal() :array
    {
        return array_map( strval( ... ) , array_keys( $this->personal ) ) ;
    }

    /**
     * Whether a folder of a path is served as closed.
     *
     * @param mixed $folder The folder, or its key.
     *
     * @return bool
     */
    private static function isClosed( mixed $folder ) :bool
    {
        return is_object( $folder ) ? ( $folder->{ MediaProp::CLOSED } ?? null ) === true : is_array( $folder ) && ( $folder[ MediaProp::CLOSED ] ?? null ) === true ;
    }
}
