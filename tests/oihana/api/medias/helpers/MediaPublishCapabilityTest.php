<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaPublishCapability ;

/**
 * Tests of {@see mediaPublishCapability()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaPublishCapabilityTest extends TestCase
{
    public function testTheCapabilityOfPublishingInACatalogue() :void
    {
        $this->assertSame( 'publish.posters'     , mediaPublishCapability( 'posters' ) ) ;
        $this->assertSame( 'publish.data_sheets' , mediaPublishCapability( 'data_sheets' ) ) ;
    }
}
