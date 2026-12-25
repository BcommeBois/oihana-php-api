<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaAdmissionCondition ;

/**
 * Tests of {@see mediaAdmissionCondition()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaAdmissionConditionTest extends TestCase
{
    public function testKeepsTheMediaTheirCatalogueNoLongerTakes() :void
    {
        $binds = [] ;

        $condition = mediaAdmissionCondition
        (
            [ 'posters' => [ 'image/gif' => 3 , 'image/bmp' => 1 ] , 'sheets' => [ 'text/plain' => 2 ] ] ,
            $binds ,
            false ,
            'unadmitted'
        ) ;

        $this->assertSame( '[doc.catalogue, (doc.nature == \'embedded\' ? doc.source.name : doc.encodingFormat)] IN @unadmitted' , $condition ) ;
        $this->assertSame
        (
            [ 'unadmitted' => [ [ 'posters' , 'image/gif' ] , [ 'posters' , 'image/bmp' ] , [ 'sheets' , 'text/plain' ] ] ] ,
            $binds
        ) ;
    }

    public function testKeepsTheMediaTheirCatalogueTakes() :void
    {
        $binds = [] ;

        $condition = mediaAdmissionCondition( [ 'posters' => [ 'image/gif' => 3 ] ] , $binds , true , 'admitted' ) ;

        $this->assertSame( '[doc.catalogue, (doc.nature == \'embedded\' ? doc.source.name : doc.encodingFormat)] NOT IN @admitted' , $condition ) ;
        $this->assertSame( [ 'admitted' => [ [ 'posters' , 'image/gif' ] ] ] , $binds ) ;
    }

    public function testWithoutATypeNoLongerTakenTheListIsEmpty() :void
    {
        $binds = [ 'other' => 1 ] ;

        $this->assertSame( '[doc.catalogue, (doc.nature == \'embedded\' ? doc.source.name : doc.encodingFormat)] IN @unadmitted' , mediaAdmissionCondition( [] , $binds , false , 'unadmitted' ) ) ;
        $this->assertSame( [ 'other' => 1 , 'unadmitted' => [] ] , $binds ) ;
    }
}
