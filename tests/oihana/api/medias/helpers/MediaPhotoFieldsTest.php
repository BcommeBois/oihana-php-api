<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaExifData ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\files\images\ImageData ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaPhotoFields ;

/**
 * Tests of {@see mediaPhotoFields()} : the properties a photo fills, only for the data kept and given.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaPhotoFieldsTest extends TestCase
{
    /**
     * Every data of a photo.
     */
    private const array EVERY_DATA =
    [
        MediaPhotoData::AUTHOR       ,
        MediaPhotoData::CAMERA       ,
        MediaPhotoData::CAPTION      ,
        MediaPhotoData::DATE_CREATED ,
        MediaPhotoData::KEYWORDS     ,
        MediaPhotoData::LOCATION     ,
    ] ;

    private static function photo() :ImageData
    {
        return new ImageData
        (
            latitude    : 43.6047 ,
            longitude   : 1.4442 ,
            altitude    : 146.0 ,
            dateCreated : '2026-05-14T10:32:07+02:00' ,
            make        : 'Fictive' ,
            model       : 'Model One' ,
            author      : 'Élise Martin' ,
            copyright   : '© Example' ,
            caption     : 'Façade nord' ,
            keywords    : [ 'cladding' , 'larch' ] ,
            orientation : 1 ,
        ) ;
    }

    public function testEveryDataKept() :void
    {
        $this->assertSame
        (
            [
                Schema::CAPTION          => 'Façade nord' ,
                Schema::CONTENT_LOCATION => [ Schema::GEO => [ Schema::LATITUDE => 43.6047 , Schema::LONGITUDE => 1.4442 , Schema::ELEVATION => 146.0 ] ] ,
                Schema::DATE_CREATED     => '2026-05-14T10:32:07+02:00' ,
                Schema::EXIF_DATA        =>
                [
                    [ Schema::NAME => MediaExifData::AUTHOR    , Schema::VALUE => 'Élise Martin' ] ,
                    [ Schema::NAME => MediaExifData::COPYRIGHT , Schema::VALUE => '© Example'    ] ,
                    [ Schema::NAME => MediaExifData::MAKE      , Schema::VALUE => 'Fictive'      ] ,
                    [ Schema::NAME => MediaExifData::MODEL     , Schema::VALUE => 'Model One'    ] ,
                ] ,
                Schema::KEYWORDS         => 'cladding, larch' ,
            ] ,
            mediaPhotoFields( self::photo() , self::EVERY_DATA )
        ) ;
    }

    public function testOnlyTheDataKept() :void
    {
        $this->assertSame
        (
            [
                Schema::EXIF_DATA =>
                [
                    [ Schema::NAME => MediaExifData::MAKE  , Schema::VALUE => 'Fictive'   ] ,
                    [ Schema::NAME => MediaExifData::MODEL , Schema::VALUE => 'Model One' ] ,
                ] ,
            ] ,
            mediaPhotoFields( self::photo() , [ MediaPhotoData::CAMERA ] )
        ) ;

        $this->assertSame( [] , mediaPhotoFields( self::photo() , [] ) ) ;
    }

    public function testOnlyTheDataThePhotoGives() :void
    {
        $data = new ImageData( make : 'Fictive' ) ;

        $this->assertSame
        (
            [ Schema::EXIF_DATA => [ [ Schema::NAME => MediaExifData::MAKE , Schema::VALUE => 'Fictive' ] ] ] ,
            mediaPhotoFields( $data , self::EVERY_DATA )
        ) ;

        $this->assertSame( [] , mediaPhotoFields( new ImageData() , self::EVERY_DATA ) ) ;
    }

    public function testADateWithoutOffsetTakesTheOffsetOfItsTimezoneOnThatDay() :void
    {
        $summer = mediaPhotoFields( new ImageData( dateCreated : '2026-07-14T16:45:12' ) , [ MediaPhotoData::DATE_CREATED ] , 'Europe/Paris' ) ;
        $winter = mediaPhotoFields( new ImageData( dateCreated : '2026-01-14T16:45:12' ) , [ MediaPhotoData::DATE_CREATED ] , 'Europe/Paris' ) ;

        $this->assertSame( '2026-07-14T16:45:12+02:00' , $summer[ Schema::DATE_CREATED ] ) ;
        $this->assertSame( '2026-01-14T16:45:12+01:00' , $winter[ Schema::DATE_CREATED ] ) ;
    }

    public function testADateWithItsOffsetIsKeptAsItIs() :void
    {
        $fields = mediaPhotoFields( new ImageData( dateCreated : '2026-07-14T16:45:12-05:00' ) , [ MediaPhotoData::DATE_CREATED ] , 'Europe/Paris' ) ;

        $this->assertSame( '2026-07-14T16:45:12-05:00' , $fields[ Schema::DATE_CREATED ] ) ;
    }

    public function testADateWithoutOffsetIsReadInUtcByDefault() :void
    {
        $fields = mediaPhotoFields( new ImageData( dateCreated : '2026-07-14T16:45:12' ) , [ MediaPhotoData::DATE_CREATED ] ) ;

        $this->assertSame( '2026-07-14T16:45:12+00:00' , $fields[ Schema::DATE_CREATED ] ) ;
    }

    public function testAPositionWithoutAltitudeHasNoElevation() :void
    {
        $fields = mediaPhotoFields( new ImageData( latitude : -33.8688 , longitude : 151.2093 ) , [ MediaPhotoData::LOCATION ] ) ;

        $this->assertSame( [ Schema::GEO => [ Schema::LATITUDE => -33.8688 , Schema::LONGITUDE => 151.2093 ] ] , $fields[ Schema::CONTENT_LOCATION ] ) ;
    }
}
