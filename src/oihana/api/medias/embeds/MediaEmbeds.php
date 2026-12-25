<?php

namespace oihana\api\medias\embeds ;

use oihana\api\medias\enums\MediaConfig ;

/**
 * The sites whose media the media library takes without their file : the list every catalogue chooses from.
 *
 * 1. {@see self::all()} — the sites the media library reads : the same on every instance.
 * 2. `services` — the sites an instance keeps, by their name : it narrows the list, it never adds. Every site when absent.
 *
 * An entry of the configuration that cannot be read is left out, and said in {@see self::$issues} — the diagnosis of the
 * media library prints them.
 *
 * ```php
 * $embeds = MediaEmbeds::fromConfig( [ 'embeds' => [ 'services' => [ 'youtube' , 'vimeo' ] ] ] ) ;
 *
 * $embeds->knows( 'youtube' )    ;                                // true
 * $embeds->knows( 'soundcloud' ) ;                                // false : not kept by the instance
 * $embeds->read( 'https://youtu.be/jNQXAC9IVRw' )->service->name ; // 'youtube'
 * $embeds->read( 'https://example.org/video' )   ;                // null
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\embeds
 */
final readonly class MediaEmbeds
{
    /**
     * Creates the list of an instance.
     *
     * @param mixed $services The names of the sites it keeps (`[medias.embeds] services`) ; null for every site.
     */
    public function __construct( mixed $services = null )
    {
        $issues = [] ;

        $this->services = self::kept( $services , $issues ) ;
        $this->issues   = $issues ;
    }

    /**
     * What could not be read in the configuration, and was left out.
     *
     * @var list<string>
     */
    public array $issues ;

    /**
     * The sites of the instance, by name, in the order of {@see self::all()}.
     *
     * @var array<string, MediaEmbedService>
     */
    public array $services ;

    /**
     * Returns the sites the media library reads, by name.
     *
     * @return array<string, MediaEmbedService>
     */
    public static function all() :array
    {
        return
        [
            YouTube::NAME    => new YouTube()    ,
            Vimeo::NAME      => new Vimeo()      ,
            SoundCloud::NAME => new SoundCloud() ,
        ] ;
    }

    /**
     * Builds the list of an instance from its `[medias]` section : the key `services` of its table `embeds`.
     *
     * @param array<string, mixed> $medias The `[medias]` section.
     *
     * @return MediaEmbeds
     */
    public static function fromConfig( array $medias ) :MediaEmbeds
    {
        $embeds = $medias[ MediaConfig::EMBEDS ] ?? [] ;

        return new MediaEmbeds( is_array( $embeds ) ? $embeds[ MediaConfig::SERVICES ] ?? null : $embeds ) ;
    }

    /**
     * Tells whether a catalogue may name a site.
     *
     * @param string $name The name of the site.
     *
     * @return bool
     */
    public function knows( string $name ) :bool
    {
        return isset( $this->services[ $name ] ) ;
    }

    /**
     * Reads the address of a media of one of the sites of the list. 🚨 The address is read, never called.
     *
     * @param string $address The address, as someone pasted it.
     *
     * @return MediaEmbed|null Null when no site of the list reads it as the address of one media.
     */
    public function read( string $address ) :?MediaEmbed
    {
        $read = MediaEmbedAddress::from( $address ) ;

        if ( $read === null )
        {
            return null ;
        }

        foreach ( $this->services as $service )
        {
            $embed = $service->read( $read ) ;

            if ( $embed !== null )
            {
                return $embed ;
            }
        }

        return null ;
    }

    /**
     * Returns the names of a list that are not those of a site of the instance.
     *
     * ```php
     * $embeds->unknown( [ 'youtube' , 'elsewhere' ] ) ; // [ 'elsewhere' ]
     * ```
     *
     * @param list<string> $names The names.
     *
     * @return list<string>
     */
    public function unknown( array $names ) :array
    {
        return array_values( array_filter( $names , fn( string $name ) :bool => !$this->knows( $name ) ) ) ;
    }

    /**
     * Narrows the sites the media library reads to those an instance keeps. A name that is not one of them is left out and
     * said ; so is a value that is not a list, and no site is kept then : an instance that means to close some of them opens
     * none by mistake.
     *
     * @param mixed        $services The names of the sites kept ; null for every site.
     * @param list<string> $issues   What is left out, completed.
     *
     * @return array<string, MediaEmbedService>
     */
    private static function kept( mixed $services , array &$issues ) :array
    {
        $all = self::all() ;

        if ( $services === null )
        {
            return $all ;
        }

        if ( !is_array( $services ) || !array_is_list( $services ) )
        {
            $issues[] = sprintf( 'The key "%s" of [medias.embeds] must be a list of names : no site is kept.' , MediaConfig::SERVICES ) ;
            return [] ;
        }

        $names = [] ;

        foreach ( $services as $entry )
        {
            if ( !is_string( $entry ) || !isset( $all[ $entry ] ) )
            {
                $issues[] = sprintf( 'The site %s of [medias.embeds] is not one the media library reads, one of %s : it is left out.' , json_encode( $entry ) , implode( ', ' , array_keys( $all ) ) ) ;
                continue ;
            }

            $names[ $entry ] = true ;
        }

        return array_intersect_key( $all , $names ) ;
    }
}
