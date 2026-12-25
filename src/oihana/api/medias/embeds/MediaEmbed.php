<?php

namespace oihana\api\medias\embeds ;

use oihana\enums\Char ;

/**
 * A media of another site, read from its address : the site, its identifier there, and the address of its page, written
 * again by the {@see MediaEmbedService} that read it.
 *
 * Two addresses of one media give the same identifier : it tells a duplicate, the page does not.
 *
 * 🚨 The page may hold the key of a media its author did not list : whoever reads the page may play the media. It is never
 * written in a log.
 *
 * ```php
 * $embed = new MediaEmbeds()->read( 'https://youtu.be/jNQXAC9IVRw?si=abc' ) ;
 *
 * $embed->identifier    ; // 'jNQXAC9IVRw'
 * $embed->page          ; // 'https://www.youtube.com/watch?v=jNQXAC9IVRw'
 * $embed->service->name ; // 'youtube'
 * $embed->label()       ; // 'YouTube jNQXAC9IVRw'
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\embeds
 */
final readonly class MediaEmbed
{
    /**
     * Creates a media of another site.
     *
     * @param MediaEmbedService $service    The site.
     * @param string            $identifier The identifier of the media on the site, without its key.
     * @param string            $page       The address of its page, its key included when it has one.
     */
    public function __construct
    (
        public MediaEmbedService $service    ,
        public string            $identifier ,
        public string            $page
    ) {}

    /**
     * Returns what the media is called when nobody gives its title : the site and its identifier there.
     *
     * @return string
     */
    public function label() :string
    {
        return $this->service->label . Char::SPACE . $this->identifier ;
    }
}
