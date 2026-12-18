<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaPurgeDateOf ;

/**
 * Tests of {@see mediaPurgeDateOf()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaPurgeDateOfTest extends TestCase
{
    private static function posters( int $trashDays ) :Catalogue
    {
        return new Catalogue( 'posters' , 'posters' , [ 'application/pdf' ] , 1024 , trashDays : $trashDays ) ;
    }

    public function testTheDayWrittenIsKeptWhateverTheCatalogueKeepsToday() :void
    {
        $media = (object) [ 'trashed' => '2027-03-02T09:00:00Z' , 'purgeDate' => '2027-04-01T09:00:00Z' ] ;

        $this->assertSame( '2027-04-01T09:00:00Z' , mediaPurgeDateOf( $media , self::posters( 7 ) ) ) ;
        $this->assertSame( '2027-04-01T09:00:00Z' , mediaPurgeDateOf( $media , null ) , 'its catalogue no longer declared' ) ;
    }

    public function testADayNeverWrittenIsReckonedFromTheCatalogue() :void
    {
        $media = (object) [ 'trashed' => '2027-03-02T09:00:00Z' , 'purgeDate' => null ] ;

        $this->assertSame( '2027-03-09T09:00:00Z' , mediaPurgeDateOf( $media , self::posters( 7 ) ) ) ;
        $this->assertNull( mediaPurgeDateOf( $media , null ) ) ;
    }

    public function testAMediaOutOfTheTrashHasNoDay() :void
    {
        $this->assertNull( mediaPurgeDateOf( (object) [ 'trashed' => null , 'purgeDate' => '2027-04-01T09:00:00Z' ] , self::posters( 30 ) ) ) ;
        $this->assertNull( mediaPurgeDateOf( (object) [] , self::posters( 30 ) ) ) ;
    }
}
