<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaHolderConditions ;

/**
 * Tests of {@see mediaHolderConditions()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaHolderConditionsTest extends TestCase
{
    public function testARecordHoldsItsFileAndThoseKeptWithIt() :void
    {
        $binds = [] ;

        $this->assertSame
        (
            [
                'doc.storage == @storage' ,
                '(doc.sha256 == @sha256 || @sha256 IN doc.companions[*].sha256)' ,
            ] ,
            mediaHolderConditions( 'disk' , 'aa' , $binds , 'storage' , 'sha256' )
        ) ;

        $this->assertEquals( [ 'storage' => 'disk' , 'sha256' => 'aa' ] , $binds ) ;
    }
}
