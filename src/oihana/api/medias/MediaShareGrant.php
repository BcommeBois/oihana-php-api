<?php

namespace oihana\api\medias ;

use oihana\api\medias\enums\MediaShareRole ;

/**
 * What one share gives to its recipient : a role, its options, and its end. Read by {@see MediaShares::grants()} ; and
 * the most a caller may give in turn ({@see MediaAccess::offers()}).
 *
 * ```php
 * $grant = new MediaShareGrant( 'contribute' , canShare : true , expires : '2027-03-31T23:59:59Z' ) ;
 *
 * $grant->contributes() ;            // true
 * $grant->offer()?->role ;           // 'contribute' : what its recipient may give in turn
 * $grant->gives( 'manage' ) ;        // false : more than it holds
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaShareGrant
{
    /**
     * Creates the grant.
     *
     * @param string      $role     One of {@see MediaShareRole}.
     * @param bool        $allFiles Contribute only : every file, not only those the recipient sent.
     * @param bool        $canShare Contribute only : the recipient may share in turn.
     * @param string|null $expires  The end of the share ; null for none.
     */
    public function __construct
    (
        public string  $role ,
        public bool    $allFiles = false ,
        public bool    $canShare = false ,
        public ?string $expires  = null
    )
    {
    }

    /**
     * Whether the recipient sends into the folder shared, and makes folders in it : contribute, or manage.
     *
     * @return bool
     */
    public function contributes() :bool
    {
        return $this->reaches( MediaShareRole::CONTRIBUTE ) ;
    }

    /**
     * Whether the recipient changes what others sent : manage, or contribute with `allFiles`.
     *
     * @return bool
     */
    public function editsAll() :bool
    {
        return $this->manages() || ( $this->contributes() && $this->allFiles ) ;
    }

    /**
     * Whether the grant holds the rights of a share to give — its end apart : a role no higher than its own, and only
     * the options it carries.
     *
     * @param string $role     The role to give, one of {@see MediaShareRole}.
     * @param bool   $allFiles Whether `allFiles` is given.
     * @param bool   $canShare Whether `canShare` is given.
     *
     * @return bool
     */
    public function gives( string $role , bool $allFiles = false , bool $canShare = false ) :bool
    {
        return $this->reaches( $role )
            && ( !$allFiles || $this->editsAll() )
            && ( !$canShare || $this->offer() !== null ) ;
    }

    /**
     * Whether the recipient manages what is shared.
     *
     * @return bool
     */
    public function manages() :bool
    {
        return $this->reaches( MediaShareRole::MANAGE ) ;
    }

    /**
     * Returns the most the recipient may give in turn : the grant itself, when it manages, or contributes with
     * `canShare`.
     *
     * @return self|null Null when the recipient shares nothing.
     */
    public function offer() :?self
    {
        return $this->manages() || ( $this->contributes() && $this->canShare ) ? $this : null ;
    }

    /**
     * Whether the role of the grant is at least another. A role the media library does not know reaches none.
     *
     * @param string $role One of {@see MediaShareRole}.
     *
     * @return bool
     */
    private function reaches( string $role ) :bool
    {
        $rank = MediaShareRole::RANKS[ $this->role ] ?? null ;

        return $rank !== null && $rank >= ( MediaShareRole::RANKS[ $role ] ?? PHP_INT_MAX ) ;
    }
}
