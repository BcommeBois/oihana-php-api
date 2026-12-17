<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaPurgeDate ;

/**
 * Tests of {@see mediaPurgeDate()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaPurgeDateTest extends TestCase
{
    public function testTheDayOfThePurge() :void
    {
        $this->assertSame( '2027-02-11T09:30:00Z' , mediaPurgeDate( '2027-01-12T09:30:00Z' , 30 ) ) ;
        $this->assertSame( '2027-01-13T09:30:00Z' , mediaPurgeDate( '2027-01-12T09:30:00Z' , 1  ) ) ;
    }

    public function testTheDayOfThePurgeIsWrittenToTheSecondWhateverTheDayOfTheTrash() :void
    {
        $this->assertSame( '2027-02-11T09:30:00Z' , mediaPurgeDate( '2027-01-12T09:30:00.000Z'      , 30 ) ) ;
        $this->assertSame( '2027-02-11T08:30:00Z' , mediaPurgeDate( '2027-01-12T09:30:00.750+01:00' , 30 ) ) ;
    }

    public function testAnUnreadableDayGivesNothing() :void
    {
        $this->assertNull( mediaPurgeDate( 'someday' , 30 ) ) ;
    }
}
