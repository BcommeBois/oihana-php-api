<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaExifData ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\enums\Char ;
use oihana\files\images\ImageData ;

use org\schema\constants\Schema ;

/**
 * Returns the properties of a record a photo fills with what it tells of itself — only the data kept
 * ({@see mediaKeptPhotoData()}), only those the photo gives.
 *
 * | Data kept     | Property                                                                               |
 * | :--           | :--                                                                                    |
 * | `author`      | `exifData` : `author`, `copyright`                                                     |
 * | `camera`      | `exifData` : `make`, `model`                                                           |
 * | `caption`     | `caption`                                                                              |
 * | `dateCreated` | `dateCreated` — ISO 8601, with the offset the camera wrote                             |
 * | `keywords`    | `keywords` — one text, as a sending writes it : the keywords joined by `, `            |
 * | `location`    | `contentLocation` : `{ "geo" : { "latitude" , "longitude" , "elevation" } }`, a `Place` — `elevation` only when the photo gives its altitude |
 *
 * `exifData` is a list of `{ "name" , "value" }` ({@see MediaExifData}), never the whole EXIF.
 *
 * ```php
 * mediaPhotoFields( readImageData( $image ) , [ 'camera' , 'location' ] ) ;
 * // [
 * //     'contentLocation' => [ 'geo' => [ 'latitude' => 43.6047 , 'longitude' => 1.4442 , 'elevation' => 146.0 ] ] ,
 * //     'exifData'        => [ [ 'name' => 'make' , 'value' => 'Fictive' ] , [ 'name' => 'model' , 'value' => 'Model One' ] ] ,
 * // ]
 * ```
 *
 * @param ImageData    $data The data of the photo.
 * @param list<string> $kept The data kept, of {@see MediaPhotoData}.
 *
 * @return array<string, mixed>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPhotoFields( ImageData $data , array $kept ) :array
{
    $fields = [] ;
    $exif   = [] ;

    $keeps = static fn( string $name ) :bool => in_array( $name , $kept , true ) ;

    if ( $keeps( MediaPhotoData::AUTHOR ) )
    {
        $exif[ MediaExifData::AUTHOR    ] = $data->author ;
        $exif[ MediaExifData::COPYRIGHT ] = $data->copyright ;
    }

    if ( $keeps( MediaPhotoData::CAMERA ) )
    {
        $exif[ MediaExifData::MAKE  ] = $data->make ;
        $exif[ MediaExifData::MODEL ] = $data->model ;
    }

    if ( $keeps( MediaPhotoData::CAPTION ) && $data->caption !== null )
    {
        $fields[ Schema::CAPTION ] = $data->caption ;
    }

    if ( $keeps( MediaPhotoData::DATE_CREATED ) && $data->dateCreated !== null )
    {
        $fields[ Schema::DATE_CREATED ] = $data->dateCreated ;
    }

    if ( $keeps( MediaPhotoData::KEYWORDS ) && $data->keywords !== [] )
    {
        $fields[ Schema::KEYWORDS ] = implode( Char::COMMA . Char::SPACE , $data->keywords ) ;
    }

    if ( $keeps( MediaPhotoData::LOCATION ) && $data->hasLocation() )
    {
        $geo =
        [
            Schema::LATITUDE  => $data->latitude  ,
            Schema::LONGITUDE => $data->longitude ,
        ] ;

        if ( $data->altitude !== null )
        {
            $geo[ Schema::ELEVATION ] = $data->altitude ;
        }

        $fields[ Schema::CONTENT_LOCATION ] = [ Schema::GEO => $geo ] ;
    }

    $exif = array_filter( $exif , static fn( ?string $value ) :bool => $value !== null ) ;

    if ( $exif !== [] )
    {
        $fields[ Schema::EXIF_DATA ] = array_map
        (
            static fn( string $name , string $value ) :array => [ Schema::NAME => $name , Schema::VALUE => $value ] ,
            array_keys( $exif ) ,
            $exif
        ) ;
    }

    ksort( $fields ) ;

    return $fields ;
}
