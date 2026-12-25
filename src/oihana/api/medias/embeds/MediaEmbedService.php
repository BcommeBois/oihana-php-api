<?php

namespace oihana\api\medias\embeds ;

/**
 * A site whose media may enter the media library without their file : how its addresses are read, and where it tells the
 * title of a media (its oEmbed address).
 *
 * A site is code, not a setting : each has its class, which knows the form of its addresses. To take one more, write its
 * class and add it to {@see MediaEmbeds::all()}.
 *
 * ```php
 * $youtube = new YouTube() ;
 *
 * $youtube->read( MediaEmbedAddress::from( 'https://youtu.be/jNQXAC9IVRw' ) )->identifier ; // 'jNQXAC9IVRw'
 * $youtube->read( MediaEmbedAddress::from( 'https://vimeo.com/76979871'   ) )             ; // null
 * ```
 *
 * @see https://oembed.com
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\embeds
 */
abstract readonly class MediaEmbedService
{
    /**
     * Creates a site.
     *
     * @param string $name           Its name in the rules of a catalogue and in the source of a media : lowercase letters.
     * @param string $label          Its name, as it writes it.
     * @param string $additionalType The type of its media : the class that describes them.
     * @param string $endpoint       Where it answers the title of a media. 🚨 It is the only address called : a constant
     *                               of the class, never what someone pasted.
     */
    public function __construct
    (
        public string $name           ,
        public string $label          ,
        public string $additionalType ,
        public string $endpoint
    ) {}

    /**
     * Reads the address of one media of the site. A list, a channel, a profile or an album is not one media.
     *
     * The host is compared whole to those of the site, the identifier to a strict pattern, and the address of the page is
     * written again : nothing of the address given goes further unchecked.
     *
     * @param MediaEmbedAddress $address The address.
     *
     * @return MediaEmbed|null Null when the address is not the one of a media of the site.
     */
    abstract public function read( MediaEmbedAddress $address ) :?MediaEmbed ;
}
