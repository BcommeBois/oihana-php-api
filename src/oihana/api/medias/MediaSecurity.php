<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaExternal ;
use oihana\api\medias\enums\MediaSecurityField ;

/**
 * The security of a catalogue of the media library : what of it may reach someone without an account, and whether he may
 * send files into it.
 *
 * A catalogue that does not say lets nothing out, and takes nothing in. What it says only tightens the configuration :
 * its `maxExpires` shortens the longest a share link lasts, and never lengthens it. It may also ask a password of every
 * link that is not personal, keep its links from letting download, and keep its folders from being closed.
 *
 * ```php
 * $security = MediaSecurity::fromArray( [ 'external' => [ 'link' ] , 'maxExpires' => 15 , 'canDownload' => false ] ) ;
 *
 * $security->allows( MediaExternal::LINK ) ; // true
 * $security->canDownload ; // false
 * new MediaSecurity()->allows( MediaExternal::LINK ) ; // false
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaSecurity
{
    /**
     * Creates the security of a catalogue.
     *
     * @param list<string> $external         The ways out it lets, some of {@see MediaExternal} ; none by default.
     * @param int|null     $maxExpires       The most days a share with someone without an account lasts ; null for the one
     *                                       of the configuration.
     * @param bool         $notifyManagers   Whether the others who manage a closed folder are told when a link to it is
     *                                       made, or resumed.
     * @param bool         $passwordRequired Whether a link that is not personal must have a password.
     * @param bool         $canDownload      Whether the links may let download ; else they only let see.
     * @param bool         $closedFolders    Whether a folder may be closed.
     * @param bool         $deposit          Whether a link may take files into a folder. It lets nothing out : no way of
     *                                       `$external` is needed, but {@see MediaExternal::CLOSED} for a closed folder.
     *
     * @throws InvalidArgumentException If a way out is not known or is named twice, or the days are not positive.
     */
    public function __construct
    (
        public array $external         = [] ,
        public ?int  $maxExpires       = null ,
        public bool  $notifyManagers   = false ,
        public bool  $passwordRequired = false ,
        public bool  $canDownload      = true ,
        public bool  $closedFolders    = true ,
        public bool  $deposit          = false
    )
    {
        foreach ( $external as $way )
        {
            if ( !MediaExternal::includes( $way , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'A catalogue lets its media out by one of %s, not by "%s".' , implode( ', ' , MediaExternal::getAll() ) , $way ) ) ;
            }
        }

        if ( count( array_unique( $external ) ) !== count( $external ) )
        {
            throw new InvalidArgumentException( 'A catalogue names a way out once.' ) ;
        }

        if ( $maxExpires !== null && $maxExpires < 1 )
        {
            throw new InvalidArgumentException( sprintf( 'A share with someone without an account lasts at least one day, %d given.' , $maxExpires ) ) ;
        }
    }

    /**
     * Creates the security from the block `security` of a catalogue.
     *
     * @param array<mixed> $definition The block, with the keys of {@see MediaSecurityField}.
     *
     * @return self
     *
     * @throws InvalidArgumentException If the block cannot be read, or holds a key it does not know.
     */
    public static function fromArray( array $definition ) :self
    {
        $unknown = array_diff( array_map( strval( ... ) , array_keys( $definition ) ) , MediaSecurityField::getAll() ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'The security of a catalogue has keys it does not know : %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        $external   = $definition[ MediaSecurityField::EXTERNAL    ] ?? [] ;
        $maxExpires = $definition[ MediaSecurityField::MAX_EXPIRES ] ?? null ;
        $switches   =
        [
            MediaSecurityField::NOTIFY_MANAGERS   => $definition[ MediaSecurityField::NOTIFY_MANAGERS   ] ?? false ,
            MediaSecurityField::PASSWORD_REQUIRED => $definition[ MediaSecurityField::PASSWORD_REQUIRED ] ?? false ,
            MediaSecurityField::CAN_DOWNLOAD      => $definition[ MediaSecurityField::CAN_DOWNLOAD      ] ?? true  ,
            MediaSecurityField::CLOSED_FOLDERS    => $definition[ MediaSecurityField::CLOSED_FOLDERS    ] ?? true  ,
            MediaSecurityField::DEPOSIT           => $definition[ MediaSecurityField::DEPOSIT           ] ?? false ,
        ] ;

        if ( !is_array( $external ) || !array_is_list( $external ) || !array_all( $external , static fn( mixed $way ) :bool => is_string( $way ) ) )
        {
            throw new InvalidArgumentException( sprintf( 'The ways out of a catalogue, "%s", are a list of texts.' , MediaSecurityField::EXTERNAL ) ) ;
        }

        if ( $maxExpires !== null && !is_int( $maxExpires ) )
        {
            throw new InvalidArgumentException( sprintf( 'The property "%s" of the security of a catalogue is a number of days.' , MediaSecurityField::MAX_EXPIRES ) ) ;
        }

        foreach ( $switches as $key => $switch )
        {
            if ( !is_bool( $switch ) )
            {
                throw new InvalidArgumentException( sprintf( 'The property "%s" of the security of a catalogue is true or false.' , $key ) ) ;
            }
        }

        return new self
        (
            array_values( array_filter( $external , is_string( ... ) ) ) ,
            $maxExpires ,
            $switches[ MediaSecurityField::NOTIFY_MANAGERS   ] === true ,
            $switches[ MediaSecurityField::PASSWORD_REQUIRED ] === true ,
            $switches[ MediaSecurityField::CAN_DOWNLOAD      ] === true ,
            $switches[ MediaSecurityField::CLOSED_FOLDERS    ] === true ,
            $switches[ MediaSecurityField::DEPOSIT           ] === true
        ) ;
    }

    /**
     * Whether the catalogue lets its media out by a way.
     *
     * @param string $way One of {@see MediaExternal}.
     *
     * @return bool
     */
    public function allows( string $way ) :bool
    {
        return in_array( $way , $this->external , true ) ;
    }

    /**
     * Returns the rules the security sets on the share links : whether each ordinary link needs a password, and whether
     * any link lets download.
     *
     * ```php
     * new MediaSecurity( [ 'link' ] , passwordRequired : true )->linkRules() ;
     * // [ 'passwordRequired' => true , 'canDownload' => true ]
     * ```
     *
     * @return array{passwordRequired: bool, canDownload: bool}
     */
    public function linkRules() :array
    {
        return
        [
            MediaSecurityField::PASSWORD_REQUIRED => $this->passwordRequired ,
            MediaSecurityField::CAN_DOWNLOAD      => $this->canDownload ,
        ] ;
    }

    /**
     * Returns the security as a block, its seven keys always there.
     *
     * @return array{external: list<string>, maxExpires: int|null, notifyManagers: bool, passwordRequired: bool, canDownload: bool, closedFolders: bool, deposit: bool}
     */
    public function toArray() :array
    {
        return
        [
            MediaSecurityField::EXTERNAL          => $this->external ,
            MediaSecurityField::MAX_EXPIRES       => $this->maxExpires ,
            MediaSecurityField::NOTIFY_MANAGERS   => $this->notifyManagers ,
            MediaSecurityField::PASSWORD_REQUIRED => $this->passwordRequired ,
            MediaSecurityField::CAN_DOWNLOAD      => $this->canDownload ,
            MediaSecurityField::CLOSED_FOLDERS    => $this->closedFolders ,
            MediaSecurityField::DEPOSIT           => $this->deposit ,
        ] ;
    }
}
