<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaBrokenLinkCondition ;

/**
 * Tests of {@see mediaBrokenLinkCondition()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaBrokenLinkConditionTest extends TestCase
{
    public function testALinkWhoseResourceOrMediaIsGone() :void
    {
        $this->assertSame( 'DOCUMENT(doc._from) == null || DOCUMENT(doc._to) == null' , mediaBrokenLinkCondition() ) ;
    }
}
