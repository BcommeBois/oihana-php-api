<?php

namespace oihana\api\medias\helpers ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

/**
 * Returns the copies of an image, as its `thumbnail` field : one entry by size of its catalogue, with its name, the
 * dimensions of the copy and its address — the address of the file of the media, with the size asked for, and its
 * version when the hash of the original is given ({@see mediaCopyVersion()}) : a reader keeps such an address for good.
 *
 * Nothing is read on the disk : the dimensions are computed from those of the original, upright. The format is not
 * told : it is the one the reader accepts, chosen when the copy is read.
 *
 * ```php
 * mediaThumbnail( $products , 'https://api.example.org/medias/42/content' , 4032 , 3024 ) ;
 * // [
 * //     [ 'name' => 'thumb'  , 'width' => 160 , 'height' => 160 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=thumb'  ] ,
 * //     [ 'name' => 'medium' , 'width' => 640 , 'height' => 480 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=medium' ] ,
 * // ]
 * ```
 *
 * @param Catalogue   $catalogue  The catalogue of the media ; an empty list when it makes no copies.
 * @param string      $contentUrl The address of the file of the media.
 * @param int         $width      The width of the original, upright.
 * @param int         $height     The height of the original, upright.
 * @param string|null $sha256     The SHA-256 hash of the original, for the version of each copy ; none without it.
 *
 * @return list<array<string, int|string>>
 *
 * @throws InvalidArgumentException If a dimension of the original is not positive.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaThumbnail( Catalogue $catalogue , string $contentUrl , int $width , int $height , ?string $sha256 = null ) :array
{
    if ( !$catalogue->hasCopies() )
    {
        return [] ;
    }

    $thumbnail = [] ;

    foreach ( $catalogue->sizes as $size )
    {
        [ $copyWidth , $copyHeight ] = $size->dimensions( $width , $height ) ;

        $query = [ MediaQuery::SIZE => $size->name ] ;

        if ( $sha256 !== null && $sha256 !== Char::EMPTY )
        {
            $query[ MediaQuery::VERSION ] = mediaCopyVersion( $sha256 , $catalogue , $size ) ;
        }

        $thumbnail[] =
        [
            Schema::NAME        => $size->name ,
            Schema::WIDTH       => $copyWidth  ,
            Schema::HEIGHT      => $copyHeight ,
            Schema::CONTENT_URL => $contentUrl . Char::QUESTION_MARK . http_build_query( $query ) ,
        ] ;
    }

    return $thumbnail ;
}
