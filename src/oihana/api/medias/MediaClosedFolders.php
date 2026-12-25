<?php

namespace oihana\api\medias ;

use DateInvalidTimeZoneException ;
use DateMalformedStringException ;
use LogicException ;

use oihana\api\medias\enums\MediaClosedField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\enums\Filter ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaInCatalogue ;
use function oihana\api\medias\helpers\mediaPurgeDate ;
use function oihana\core\date\now ;

/**
 * The closed folders, for who administers them without reading them : what each one is, how much it holds and how many
 * manage it — never the name of a file.
 *
 * ```php
 * $closed = new MediaClosedFolders( $folders , $shares , $catalogues ) ;
 *
 * $closed->all() ;                  // the closed folders, those nobody manages first
 * $closed->find( '4096' ) ;         // one of them
 * $closed->sweep( '4096' , '73005' ) ; // what it holds goes to the trash
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaClosedFolders
{
    /**
     * Creates the closed folders.
     *
     * @param MediaFolders         $folders    The tree of the folders, with the model of the media and a transaction.
     * @param MediaShares          $shares     The shares.
     * @param Catalogues           $catalogues The register of the catalogues.
     * @param MediaShareLinks|null $links      The share links, to count those that open each folder ; null counts none.
     * @param MediaAttacher|null   $attacher   The links between the media and the resources : a folder that holds a media a
     *                                         property needs is not emptied ; null checks none.
     */
    public function __construct
    (
        private MediaFolders     $folders ,
        private MediaShares      $shares ,
        private Catalogues       $catalogues ,
        private ?MediaShareLinks $links    = null ,
        private ?MediaAttacher   $attacher = null
    )
    {
    }

    /**
     * Returns the closed folders : those nobody manages first, then by name.
     *
     * ```json
     * {
     *     "_key"        : "4096" ,
     *     "name"        : "Contracts" ,
     *     "catalogue"   : "posters" ,
     *     "inCatalogue" : { "_key" : "posters" , "name" : "posters" , "alternateName" : null , "color" : null } ,
     *     "ancestors"   : [ { "_key" : "4000" , "name" : "Clients" , "closed" : false } ] ,
     *     "medias"      : 12 ,
     *     "folders"     : 3 ,
     *     "bytes"       : 5242880 ,
     *     "trash"       : 1 ,
     *     "managers"    : 0 ,
     *     "links"       : 1
     * }
     * ```
     *
     * @return list<object> Each with the fields of {@see MediaClosedField}.
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media.
     */
    public function all() :array
    {
        $closed = [] ;
        $held   = [] ;

        foreach ( $this->folders->closed() as $folder )
        {
            $key = MediaShareRights::keyOf( $folder ) ;
            $in  = MediaShareRights::keyOf( $folder->{ MediaProp::CLOSED_IN } ?? null ) ;

            if ( $key === $in )
            {
                $closed[] = $folder ;
            }
            else
            {
                $held[ $in ] = ( $held[ $in ] ?? 0 ) + 1 ;
            }
        }

        if ( $closed === [] )
        {
            return [] ;
        }

        $keys     = array_map( MediaShareRights::keyOf( ... ) , $closed ) ;
        $links    = $this->links?->countActive( MediaShareObject::FOLDER , $keys ) ?? [] ;
        $managers = $this->shares->managers( $keys ) ;
        $weights  = $this->folders->weigh() ;
        $served   = [] ;

        foreach ( $closed as $folder )
        {
            $key      = MediaShareRights::keyOf( $folder ) ;
            $served[] = self::present( $folder , $weights[ $key ] ?? [] , $held[ $key ] ?? 0 , count( $managers[ $key ] ?? [] ) , $links[ $key ] ?? 0 ) ;
        }

        mediaInCatalogue( $this->catalogues , $served ) ;

        usort
        (
            $served ,
            static fn( object $a , object $b ) :int =>
                self::sortable( $a ) <=> self::sortable( $b )
        ) ;

        return $served ;
    }

    /**
     * Returns a closed folder, as {@see all()} serves it.
     *
     * @param string $key Its key.
     *
     * @return object|null Null when no closed folder has this key.
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media.
     */
    public function find( string $key ) :?object
    {
        return array_find( $this->all() , static fn( object $folder ) :bool => MediaShareRights::keyOf( $folder ) === $key ) ;
    }

    /**
     * Returns the shares of those who manage a closed folder ({@see MediaShares::managers()}).
     *
     * @param string $key The key of the folder.
     *
     * @return list<object>
     *
     * @throws BindException
     */
    public function managersOf( string $key ) :array
    {
        return $this->shares->managers( [ $key ] )[ $key ] ?? [] ;
    }

    /**
     * Returns the closed folders nobody manages : no share that lets a user not disabled do it still holds.
     *
     * @return list<object>
     *
     * @throws BindException  If a bind variable is already bound to another value.
     * @throws LogicException When the tree has no model of the media.
     */
    public function orphans() :array
    {
        return array_values( array_filter( $this->all() , static fn( object $folder ) :bool => ( $folder->{ MediaClosedField::MANAGERS } ?? 0 ) === 0 ) ) ;
    }

    /**
     * Puts in the trash all the media a closed folder holds ({@see MediaFolders::sweep()}), for the days their catalogue
     * keeps them : a user of the folder may still restore them. None goes when a property needs one of them
     * ({@see MediaAttacher::assertReleasable()}).
     *
     * @param string $key  The key of the folder.
     * @param string $user The key of the user who empties it.
     *
     * @return int The number of media put in the trash.
     *
     * @throws BindException                If a bind variable is already bound to another value.
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws LogicException               When the tree has no model of the media, or no transaction.
     * @throws MediaRejectedException       When a property needs one of the media.
     */
    public function sweep( string $key , string $user ) :int
    {
        if ( $this->attacher !== null )
        {
            [ $medias ] = $this->folders->enclosed( $key , $key , [ MediaProp::TRASHED => Filter::DEFAULT ] ) ;

            $kept = array_filter( $medias , static fn( object $media ) :bool => ( $media->{ MediaProp::TRASHED } ?? null ) === null ) ;

            $this->attacher->assertReleasable( array_values( array_map( MediaShareRights::keyOf( ... ) , $kept ) ) , confirmed : true ) ;
        }

        $folder    = $this->folders->find( $key ) ;
        $catalogue = $folder === null ? null : ( $folder->{ MediaProp::CATALOGUE } ?? null ) ;
        $rules     = is_string( $catalogue ) ? $this->catalogues->get( $catalogue ) : null ;
        $now       = now() ;

        return $this->folders->sweep
        (
            $key ,
            [
                MediaProp::TRASHED    => $now ,
                MediaProp::TRASHED_BY => $user ,
                MediaProp::PURGE_DATE => $rules === null ? null : mediaPurgeDate( $now , $rules->trashDays ) ,
            ]
        ) ;
    }

    /**
     * Serves a closed folder.
     *
     * @param object            $folder   The folder.
     * @param array<string,int> $weight   What it holds ({@see MediaFolders::weigh()}).
     * @param int               $folders  How many folders it holds.
     * @param int               $managers How many manage it.
     * @param int               $links    How many share links open it.
     *
     * @return object
     */
    private static function present( object $folder , array $weight , int $folders , int $managers , int $links ) :object
    {
        return (object)
        [
            Schema::_KEY               => MediaShareRights::keyOf( $folder ) ,
            Schema::NAME               => $folder->{ Schema::NAME } ?? null ,
            MediaProp::CATALOGUE       => $folder->{ MediaProp::CATALOGUE } ?? null ,
            MediaProp::ANCESTORS       => $folder->{ MediaProp::ANCESTORS } ?? [] ,
            MediaClosedField::MEDIAS   => $weight[ MediaClosedField::MEDIAS ] ?? 0 ,
            MediaClosedField::FOLDERS  => $folders ,
            MediaClosedField::BYTES    => $weight[ MediaClosedField::BYTES ] ?? 0 ,
            MediaClosedField::TRASH    => $weight[ MediaClosedField::TRASH ] ?? 0 ,
            MediaClosedField::MANAGERS => $managers ,
            MediaClosedField::LINKS    => $links ,
        ] ;
    }

    /**
     * Returns what a folder is sorted by : whether someone manages it, then its name.
     *
     * @param object $folder The folder.
     *
     * @return array{bool, string}
     */
    private static function sortable( object $folder ) :array
    {
        $name = $folder->{ Schema::NAME } ?? null ;

        return [ ( $folder->{ MediaClosedField::MANAGERS } ?? 0 ) > 0 , is_string( $name ) ? mb_strtolower( $name ) : '' ] ;
    }
}
