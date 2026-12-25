<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;

/**
 * Refuses a SVG that does more than draw : the refusal lists every reason found, under {@see MediaRecorder::THREATS}.
 *
 * ```php
 * mediaAssertSafeSvg( 'icons' , getSvgThreats( $file ) ) ;
 * ```
 *
 * @param string       $catalogue The key of the catalogue the SVG is for, named by the refusal.
 * @param list<string> $threats   What makes the SVG unsafe, values of {@see \oihana\files\enums\SvgThreat} ; empty when it is
 *                                safe.
 *
 * @return void
 *
 * @throws MediaRejectedException When the SVG is not safe : {@see MediaRejection::UNSAFE_SVG}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaAssertSafeSvg( string $catalogue , array $threats ) :void
{
    if ( $threats === [] )
    {
        return ;
    }

    throw new MediaRejectedException
    (
        MediaRejection::UNSAFE_SVG ,
        $catalogue ,
        sprintf( 'The SVG is not safe : %s.' , implode( ', ' , $threats ) ) ,
        details : [ MediaRecorder::THREATS => $threats ]
    ) ;
}
