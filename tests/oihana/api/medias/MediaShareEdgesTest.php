<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaShareEdges ;
use oihana\arango\models\Edges ;
use oihana\arango\models\traits\edges\callbacks\OnDeleteVertex ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaShareEdges} : edges that an end which goes takes with it.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareEdges::class )]
final class MediaShareEdgesTest extends TestCase
{
    public function testTheSharesAreEdgesThatFollowTheDeletionOfAnEnd() :void
    {
        $this->assertTrue( is_subclass_of( MediaShareEdges::class , Edges::class ) ) ;
        $this->assertContains( OnDeleteVertex::class , class_uses( MediaShareEdges::class ) ) ;
        $this->assertTrue( method_exists( MediaShareEdges::class , MediaShareEdges::ON_DELETE_VERTEX ) ) ;
    }
}
