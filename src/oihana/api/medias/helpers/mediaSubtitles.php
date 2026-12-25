<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;
use org\schema\creativeWork\MediaObject ;

/**
 * Returns the subtitles of a video, as its `subtitles` field : one entry for each language, in the order of their codes, so
 * that a list does not move when one of them is replaced.
 *
 * Each holds what a player needs, its address with its version ({@see mediaSubtitleVersion()}) : a reader keeps such an
 * address for good.
 *
 * ```php
 * echo json_encode( mediaSubtitles( $video , 'https://api.example.org/medias/42/content' ) ) ;
 * // [
 * //     {
 * //         "@type"          : "MediaObject" ,
 * //         "@context"       : "https://schema.org" ,
 * //         "name"           : "Français" ,
 * //         "contentUrl"     : "https://api.example.org/medias/42/content?subtitle=fr&v=3f9a1c2e5b7d4a60" ,
 * //         "encodingFormat" : "text/vtt" ,
 * //         "inLanguage"     : "fr"
 * //     }
 * // ]
 * ```
 *
 * @param object $media      The record of the video, with its `companions`.
 * @param string $contentUrl The address of the file of the video.
 *
 * @return list<MediaObject> An empty list when it has none.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaSubtitles( object $media , string $contentUrl ) :array
{
    $companions = MediaCompanion::of( $media , MediaCompanionRole::SUBTITLE ) ;

    usort( $companions , static fn( MediaCompanion $one , MediaCompanion $other ) :int => $one->inLanguage <=> $other->inLanguage ) ;

    return array_map
    (
        static fn( MediaCompanion $companion ) :MediaObject => new MediaObject
        ([
            Schema::NAME            => $companion->name ,
            Schema::CONTENT_URL     => $contentUrl . Char::QUESTION_MARK . http_build_query
            ([
                MediaQuery::SUBTITLE => $companion->inLanguage ,
                MediaQuery::VERSION  => mediaSubtitleVersion( $companion->sha256 ) ,
            ]) ,
            Schema::ENCODING_FORMAT => $companion->encodingFormat ,
            Schema::IN_LANGUAGE     => $companion->inLanguage ,
        ]) ,
        $companions
    ) ;
}
