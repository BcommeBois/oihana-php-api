<?php

namespace oihana\api\medias ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRole ;

use org\schema\constants\Schema ;

/**
 * What a caller may do with a media or a folder he reads, from every source at once — the strongest wins :
 *
 * | Act                             | Capability of the catalogue | Share that covers it                                | Account of the media               |
 * | :--                             | :--                         | :--                                                 | :--                                |
 * | {@see updates()} a media        | manage                      | manage ; contribute with `allFiles`                 | `owner`, `author`, `contributor`   |
 * | {@see leaves()} : trash, restore, file a media | manage       | manage ; contribute with `allFiles`                 | `owner`                            |
 * | {@see purges()}, {@see credits()} a media | manage            | manage                                              | `owner`                            |
 * | {@see transfers()} : change its `owner` | manage              | manage                                              | —                                  |
 * | {@see updates()} a folder       | manage                      | manage ; contribute, his own (`author`) or `allFiles` | —                                |
 * | {@see leaves()} : move, remove a folder | manage              | the same, by a share of a folder above it           | —                                  |
 * | {@see receives()} : make a folder in a folder, send into it | — | contribute, manage                                | —                                  |
 * | {@see ceiling()} : share        | manage                      | manage ; contribute with `canShare`, up to contribute | `owner`, up to view              |
 *
 * In a closed folder (`closedIn`), only the shares made on that folder itself, to the caller himself, count : neither the
 * capability alone, nor a role, a share above or below, nor an account of the media. The capability still adds to a share
 * that manages the folder ({@see self::$manages}). Its own accounts serve who contributes ; the closed folder is shared by
 * who manages it, and what it holds is not shared apart.
 *
 * A share covers an object when it is made on it, or on a folder of its path. The folder shared itself is renamed, never
 * moved nor removed, through that share : that takes a right on the folder it leaves.
 *
 * The gates of the writing and the `can` map of a record read the same object : a record never promises what a route
 * refuses.
 *
 * ```php
 * $access = MediaAccess::of( MediaShareObject::MEDIA , $media , false , '73012' , $shares->grants( '73012' ) ) ;
 *
 * $access->updates() ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaAccess
{
    /**
     * Creates the access.
     *
     * @param string                $type    The type of the object, one of {@see MediaShareObject}.
     * @param bool                  $manages Whether the caller holds the capability that manages its catalogue — and, in
     *                                       a closed folder, a share that manages that folder.
     * @param list<MediaShareGrant> $grants  What the shares that cover the object give.
     * @param list<MediaShareGrant> $above   Among them, those of the folders of its path.
     * @param bool                  $owns    Whether the caller owns the media, or made the folder.
     * @param bool                  $signs   Whether the caller is the author of the media, or one of its contributors.
     * @param bool                  $closed  Whether the object lies in a closed folder, or is one.
     * @param bool                  $sharable Whether the object may be shared : false for what a closed folder holds.
     * @param bool|null             $free    For a closed folder : whether the caller may take it from its parent by the
     *                                       capability alone ; null for any other object.
     */
    private function __construct
    (
        private string $type ,
        public  bool   $manages ,
        private array  $grants = [] ,
        private array  $above  = [] ,
        private bool   $owns   = false ,
        private bool   $signs  = false ,
        public  bool   $closed = false ,
        private bool   $sharable = true ,
        private ?bool  $free   = null
    )
    {
    }

    /**
     * Returns the access of a caller to an object.
     *
     * @param string                $type    The type of the object, one of {@see MediaShareObject}.
     * @param object                $object  The object : its key, its path (`ancestors`), its accounts — `owner`,
     *                                       `author`, `contributor` —, as keys or as served.
     * @param bool                  $manages Whether the caller holds the capability that manages its catalogue.
     * @param string|null           $account The key of the user who calls ; null for a service, or no user.
     * @param MediaShareRights|null $rights  What the shares open to him ; null without the shares.
     *
     * @return self
     */
    public static function of( string $type , object $object , bool $manages , ?string $account = null , ?MediaShareRights $rights = null ) :self
    {
        $closedIn = MediaShareRights::keyOf( $object->{ MediaProp::CLOSED_IN } ?? null ) ;

        if ( $closedIn === '' && ( $manages || $account === null ) )
        {
            return new self( $type , $manages ) ;
        }

        $media     = $type === MediaShareObject::MEDIA ;
        $ancestors = $object->{ MediaProp::ANCESTORS } ?? [] ;
        $ancestors = is_array( $ancestors ) ? array_values( $ancestors ) : [] ;
        $signed    = $object->{ Schema::CONTRIBUTOR } ?? [] ;
        $signed    = [ $object->{ Schema::AUTHOR } ?? null , ...( is_array( $signed ) ? array_values( $signed ) : [] ) ] ;

        $owns  = $account !== null && MediaShareRights::keyOf( $object->{ $media ? Schema::OWNER : Schema::AUTHOR } ?? null ) === $account ;
        $signs = $media && $account !== null && in_array( $account , array_map( MediaShareRights::keyOf( ... ) , $signed ) , true ) ;

        if ( $closedIn !== '' )
        {
            $grants = $account === null ? [] : ( $rights?->closed( $closedIn ) ?? [] ) ;
            $sends  = array_any( $grants , static fn( MediaShareGrant $grant ) :bool => $grant->contributes() ) ;
            $itself = !$media && MediaShareRights::keyOf( $object ) === $closedIn ;
            $outer  = $itself ? MediaShareRights::closedAbove( $ancestors ) : '' ;

            return new self
            (
                $type ,
                $manages && self::manage( $grants ) ,
                $grants ,
                match ( true )
                {
                    !$itself      => $grants ,
                    $outer !== '' => $rights?->closed( $outer ) ?? [] ,
                    default       => $rights?->above( $ancestors ) ?? [] ,
                } ,
                $owns  && $sends ,
                $signs && $sends ,
                true ,
                $itself ,
                $itself ? $manages && $outer === '' : null
            ) ;
        }

        return new self
        (
            $type ,
            false ,
            $rights?->covering( $type , MediaShareRights::keyOf( $object ) , $ancestors ) ?? [] ,
            $rights?->above( $ancestors ) ?? [] ,
            $owns ,
            $signs
        ) ;
    }

    /**
     * Returns the highest role the caller may give on the object.
     *
     * @return string|null One of {@see MediaShareRole} ; null when he does not share it.
     */
    public function ceiling() :?string
    {
        if ( $this->manages && !$this->closed )
        {
            return MediaShareRole::MANAGE ;
        }

        $ceiling = null ;

        foreach ( $this->offers() as $offer )
        {
            if ( $ceiling === null || MediaShareRole::RANKS[ $offer->role ] > MediaShareRole::RANKS[ $ceiling ] )
            {
                $ceiling = $offer->role ;
            }
        }

        return $ceiling ;
    }

    /**
     * Whether the caller changes who wrote the media, `author` and `contributor`.
     *
     * @return bool
     */
    public function credits() :bool
    {
        return $this->purges() ;
    }

    /**
     * Whether the caller takes the object from where it is : trashes, restores or files a media ; moves or removes a
     * folder — by the shares of the folders above it only. A closed folder asks for both : to manage it, and a right on
     * the folder it leaves.
     *
     * @return bool
     */
    public function leaves() :bool
    {
        if ( $this->free !== null )
        {
            return self::manage( $this->grants ) && ( $this->free || self::edit( $this->above , $this->owns ) ) ;
        }

        return $this->type === MediaShareObject::MEDIA
             ? $this->manages || $this->owns || self::edit( $this->grants , false )
             : $this->manages || self::edit( $this->above , $this->owns ) ;
    }

    /**
     * Returns the most the caller may give on the object without the capability of its catalogue : by each share that
     * lets him share it, with its end, and as the owner of a media, `view` without an end. A closed folder is shared by
     * who manages it only ; what it holds, by nobody.
     *
     * @return list<MediaShareGrant> Empty with the capability, which nothing bounds ({@see self::$manages}), or when he
     *                               does not share the object.
     */
    public function offers() :array
    {
        if ( $this->closed )
        {
            return $this->sharable ? array_values( array_filter( $this->grants , static fn( MediaShareGrant $grant ) :bool => $grant->manages() ) ) : [] ;
        }

        $offers = [] ;

        foreach ( $this->grants as $grant )
        {
            $offer = $grant->offer() ;

            if ( $offer !== null )
            {
                $offers[] = $offer ;
            }
        }

        if ( $this->possesses() )
        {
            $offers[] = new MediaShareGrant( MediaShareRole::VIEW ) ;
        }

        return $offers ;
    }

    /**
     * Whether the caller owns the media. A folder has no owner.
     *
     * @return bool
     */
    public function possesses() :bool
    {
        return $this->owns && $this->type === MediaShareObject::MEDIA ;
    }

    /**
     * Whether the caller erases a media of the trash.
     *
     * @return bool
     */
    public function purges() :bool
    {
        return $this->transfers() || $this->possesses() ;
    }

    /**
     * Whether a share, or an account of the media, lets the caller read the object. The capability that reads its
     * catalogue is another : the controllers ask it.
     *
     * @return bool
     */
    public function reads() :bool
    {
        return $this->grants !== [] || $this->signs || $this->possesses() ;
    }

    /**
     * Whether a share lets the caller send into the folder, and make folders in it. The capabilities of the catalogue
     * are two for that — send, manage — : the controllers ask them.
     *
     * @return bool
     */
    public function receives() :bool
    {
        return $this->type === MediaShareObject::FOLDER && array_any( $this->grants , static fn( MediaShareGrant $grant ) :bool => $grant->contributes() ) ;
    }

    /**
     * Whether the caller gives the media to another owner.
     *
     * @return bool
     */
    public function transfers() :bool
    {
        return $this->manages || self::manage( $this->grants ) ;
    }

    /**
     * Whether the caller changes the record : the texts of a media, the name and the description of a folder.
     *
     * @return bool
     */
    public function updates() :bool
    {
        return $this->type === MediaShareObject::MEDIA
             ? $this->signs || $this->leaves()
             : $this->manages || self::edit( $this->grants , $this->owns ) ;
    }

    /**
     * Whether one of the grants changes the object : it changes what others sent — or it contributes, and the object is
     * the caller's.
     *
     * @param list<MediaShareGrant> $grants The grants.
     * @param bool                  $own    Whether the object is the caller's.
     *
     * @return bool
     */
    private static function edit( array $grants , bool $own ) :bool
    {
        return array_any( $grants , static fn( MediaShareGrant $grant ) :bool => $grant->editsAll() || ( $own && $grant->contributes() ) ) ;
    }

    /**
     * Whether one of the grants manages the object.
     *
     * @param list<MediaShareGrant> $grants The grants.
     *
     * @return bool
     */
    private static function manage( array $grants ) :bool
    {
        return array_any( $grants , static fn( MediaShareGrant $grant ) :bool => $grant->manages() ) ;
    }
}
