<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaTrashFields ;

/**
 * Tests of {@see mediaTrashFields()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaTrashFieldsTest extends TestCase
{
    public function testTellsWhenByWhomAndTheDayOfThePurge() :void
    {
        $this->assertSame
        (
            [ 'trashed' => '2027-01-12T09:30:00Z' , 'trashedBy' => 'u42' , 'purgeDate' => '2027-02-11T09:30:00Z' ] ,
            mediaTrashFields( '2027-01-12T09:30:00Z' , 'u42' , new Catalogue( 'posters' , 'Posters' , [ 'application/pdf' ] , 1048576 , trashDays : 30 ) )
        ) ;
    }

    public function testNobodyKnownAndACatalogueThatIsGone() :void
    {
        $this->assertSame
        (
            [ 'trashed' => '2027-01-12T09:30:00Z' , 'trashedBy' => null , 'purgeDate' => null ] ,
            mediaTrashFields( '2027-01-12T09:30:00Z' , null , null )
        ) ;
    }
}
