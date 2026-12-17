<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaFolderCondition ;

/**
 * Tests of {@see mediaFolderCondition()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaFolderConditionTest extends TestCase
{
    public function testWhatAFolderHolds() :void
    {
        $binds = [] ;

        $this->assertSame( 'doc.isPartOf == @folder' , mediaFolderCondition( '2048' , $binds , 'folder' ) ) ;
        $this->assertSame( [ 'folder' => '2048' ] , $binds ) ;
    }

    public function testTheRootBindsNothing() :void
    {
        $binds = [] ;

        $this->assertSame( 'doc.isPartOf == null' , mediaFolderCondition( null , $binds , 'folder' ) ) ;
        $this->assertSame( [] , $binds ) ;
    }
}
