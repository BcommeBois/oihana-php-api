<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaManageCapability ;

/**
 * Tests of {@see mediaManageCapability()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaManageCapabilityTest extends TestCase
{
    public function testTheCapabilityOfManagingACatalogue() :void
    {
        $this->assertSame( 'manage.posters'     , mediaManageCapability( 'posters' ) ) ;
        $this->assertSame( 'manage.data_sheets' , mediaManageCapability( 'data_sheets' ) ) ;
    }
}
