<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\MediaSize ;

/**
 * Returns the version of the subtitles of a video : the first characters of the hash of their file.
 *
 * Their address carries it (`?subtitle=fr&v=…`) : a reader may keep the file for good, and gets another address when the
 * subtitles are replaced. It is no secret, as the version of a copy ({@see mediaCopyVersion()}).
 *
 * ```php
 * mediaSubtitleVersion( '3f9a1c2e5b7d4a60c81e…' ) ; // '3f9a1c2e5b7d4a60'
 * ```
 *
 * @param string $sha256 The SHA-256 hash of the file.
 *
 * @return string {@see MediaSize::VERSION_LENGTH} hexadecimal characters.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaSubtitleVersion( string $sha256 ) :string
{
    return substr( $sha256 , 0 , MediaSize::VERSION_LENGTH ) ;
}
