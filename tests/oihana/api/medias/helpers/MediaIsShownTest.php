<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaIsShown ;

/**
 * Tests of {@see mediaIsShown()} : what a browser shows, what it can only save.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaIsShown' )]
final class MediaIsShownTest extends TestCase
{
    public function testTellsWhatABrowserShows() :void
    {
        foreach ( [ 'image/png' , 'image/svg+xml' , 'audio/mpeg' , 'video/mp4' , 'application/pdf' ] as $shown )
        {
            $this->assertTrue( mediaIsShown( $shown ) , $shown ) ;
        }

        foreach ( [ 'application/zip' , 'text/plain' , 'text/html' , 'application/octet-stream' , '' ] as $saved )
        {
            $this->assertFalse( mediaIsShown( $saved ) , $saved ) ;
        }
    }
}
