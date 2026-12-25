<?php

namespace oihana\api\medias\helpers ;

use LogicException ;

use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\exceptions\StorageException ;

use org\schema\constants\Schema ;

/**
 * Refuses a media of the library whose file is a SVG that does more than draw : it may have come in before the way in
 * looked into it. Its file is read again on its storage ({@see mediaSvgThreats()}) ; a media of any other type, or that has no
 * file here, is not read.
 *
 * ```php
 * mediaAssertSafeRecord( 'icons' , $media , $storages ) ; // throws : unsafeSvg, and what was found
 * ```
 *
 * @param string   $catalogue The key of the catalogue the media is for, named by the refusal.
 * @param object   $media     The record : its `nature`, its `encodingFormat`, its `storage` and its `sha256`.
 * @param Storages $storages  The storages.
 *
 * @return void
 *
 * @throws LogicException         When no temporary file can be made to read a SVG.
 * @throws MediaRejectedException When the SVG is not safe ({@see mediaAssertSafeSvg()}).
 * @throws StorageException       When the storage cannot be read.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaAssertSafeRecord( string $catalogue , object $media , Storages $storages ) :void
{
    $hosted = ( $media->{ MediaProp::NATURE } ?? null ) === MediaNature::HOSTED ;

    if ( !$hosted || ( $media->{ Schema::ENCODING_FORMAT } ?? null ) !== ImageMimeType::SVG )
    {
        return ;
    }

    $sha256  = $media->{ Schema::SHA256     } ?? null ;
    $storage = $media->{ MediaProp::STORAGE } ?? null ;

    mediaAssertSafeSvg
    (
        $catalogue ,
        mediaSvgThreats( is_string( $storage ) ? $storages->get( $storage ) : null , is_string( $sha256 ) ? $sha256 : '' )
    ) ;
}
