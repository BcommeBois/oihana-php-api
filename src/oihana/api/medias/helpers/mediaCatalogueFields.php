<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaCatalogueField ;
use oihana\api\medias\enums\MediaConfig ;

/**
 * Returns a catalogue as its reader sees it : the rules a screen needs — what the catalogue takes, its copies, how long
 * its trash keeps a media, what it keeps of a photo —, what the reader may do in it, and how many media it holds.
 *
 * What belongs to the installation stays out : its storage, the room it may take, how and in which formats its copies
 * are made. `photoData` is told for a catalogue that takes images only, every data with its rule.
 *
 * ```php
 * mediaCatalogueFields( $posters , [ 'upload' => true , 'manage' => false ] , 128 ) ;
 * // [ 'key' => 'posters' , 'name' => 'Posters' , 'mimeTypes' => [ 'image/*' ] , 'maxBytes' => 1048576 , … ,
 * //   'sizes' => [ [ 'name' => 'thumb' , 'width' => 160 , 'height' => 160 , 'fit' => 'cover' ] ] , 'public' => false ,
 * //   'can' => [ 'upload' => true , 'manage' => false , 'publish' => false ] , 'total' => 128 ]
 * ```
 *
 * @param Catalogue           $catalogue The catalogue.
 * @param array<string, bool> $can       What the reader may do in it.
 * @param int                 $total     The number of its media out of the trash.
 *
 * @return array<string, mixed>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaCatalogueFields( Catalogue $catalogue , array $can , int $total ) :array
{
    $sizes = [] ;

    foreach ( $catalogue->sizes as $size )
    {
        $sizes[] = array_filter
        (
            [
                MediaConfig::NAME   => $size->name   ,
                MediaConfig::WIDTH  => $size->width  ,
                MediaConfig::HEIGHT => $size->height ,
                MediaConfig::FIT    => $size->fit    ,
            ] ,
            static fn( mixed $value ) :bool => $value !== null
        ) ;
    }

    $photoData = [] ;

    if ( $catalogue->takesImages() )
    {
        foreach ( array_keys( Catalogue::PHOTO_DATA ) as $data )
        {
            $photoData[ $data ] = $catalogue->photoRule( $data ) ;
        }
    }

    return array_filter
    (
        [
            MediaConfig::KEY           => $catalogue->key        ,
            MediaConfig::NAME          => $catalogue->name       ,
            MediaConfig::MIME_TYPES    => $catalogue->mimeTypes  ,
            MediaConfig::MAX_BYTES     => $catalogue->maxBytes   ,
            MediaConfig::MAX_PIXELS    => $catalogue->maxPixels  ,
            MediaConfig::DUPLICATES    => $catalogue->duplicates ,
            MediaConfig::TRASH_DAYS    => $catalogue->trashDays  ,
            MediaConfig::PHOTO_DATA    => $photoData === [] ? null : $photoData ,
            MediaConfig::SIZES         => $sizes                 ,
            MediaConfig::PUBLIC        => $catalogue->public     ,
            MediaCatalogueField::CAN   => $can                   ,
            MediaCatalogueField::TOTAL => $total                 ,
        ] ,
        static fn( mixed $value ) :bool => $value !== null
    ) ;
}
