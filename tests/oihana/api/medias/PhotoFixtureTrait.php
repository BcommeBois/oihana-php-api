<?php

namespace tests\oihana\api\medias ;

use Imagick ;
use ImagickPixel ;

use oihana\files\enums\ExifTag ;
use oihana\files\enums\ExifType ;
use oihana\files\enums\IptcTag ;
use oihana\files\images\ExifEntry ;

use function oihana\files\images\buildExifProfile ;
use function oihana\files\images\buildIptcBlock ;

/**
 * A photo of a phone, made in memory : 40 × 20 pixels, its camera, its date, its position, its author, its caption and
 * its keywords — every value fictive.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
trait PhotoFixtureTrait
{
    /**
     * Writes the photo in a directory, and returns its path.
     *
     * @param string      $directory   The directory.
     * @param int         $orientation The orientation the camera writes : 6 for a photo taken sideways.
     * @param string|null $offset      The offset of the date of the shot ; null for a camera that writes none.
     */
    private static function phonePhoto( string $directory , int $orientation = 1 , ?string $offset = '+02:00' ) :string
    {
        $image = new Imagick() ;
        $image->newImage( 40 , 20 , new ImagickPixel( 'white' ) ) ;
        $image->setImageFormat( 'jpeg' ) ;

        $exif = buildExifProfile
        (
            [
                ExifEntry::text( ExifTag::MAKE , 'Fictive' ) ,
                ExifEntry::text( ExifTag::MODEL , 'Model One' ) ,
                ExifEntry::numbers( ExifTag::ORIENTATION , ExifType::SHORT , [ $orientation ] ) ,
            ] ,
            [
                ExifEntry::text( ExifTag::DATE_TIME_ORIGINAL , '2026:05:14 10:32:07' ) ,
                ...( $offset === null ? [] : [ ExifEntry::text( ExifTag::OFFSET_TIME_ORIGINAL , $offset ) ] ) ,
            ] ,
            [
                ExifEntry::text( ExifTag::GPS_LATITUDE_REF , 'N' ) ,
                ExifEntry::fractions( ExifTag::GPS_LATITUDE , [ [ 43 , 1 ] , [ 36 , 1 ] , [ 0 , 1 ] ] ) ,
                ExifEntry::text( ExifTag::GPS_LONGITUDE_REF , 'E' ) ,
                ExifEntry::fractions( ExifTag::GPS_LONGITUDE , [ [ 1 , 1 ] , [ 27 , 1 ] , [ 0 , 1 ] ] ) ,
                ExifEntry::numbers( ExifTag::GPS_ALTITUDE_REF , ExifType::BYTE , [ 0 ] ) ,
                ExifEntry::fractions( ExifTag::GPS_ALTITUDE , [ [ 146 , 1 ] ] ) ,
            ]
        ) ;

        $jpeg = "\xFF\xD8" . "\xFF\xE1" . pack( 'n' , strlen( $exif ) + 2 ) . $exif . substr( $image->getImageBlob() , 2 ) ;
        $file = $directory . '/' . bin2hex( random_bytes( 4 ) ) . '.jpg' ;

        file_put_contents( $file , $jpeg ) ;

        $iptc = buildIptcBlock
        ([
            IptcTag::BY_LINE          => 'Élise Martin' ,
            IptcTag::CAPTION          => 'Façade nord' ,
            IptcTag::COPYRIGHT_NOTICE => '© Example' ,
            IptcTag::KEYWORDS         => [ 'cladding' , 'larch' ] ,
        ]) ;

        file_put_contents( $file , (string) iptcembed( $iptc , $file ) ) ;

        $image->clear() ;

        return $file ;
    }
}
