<?php

namespace tests\oihana\api\enums ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use oihana\api\enums\MarkdownThreat ;

/**
 * What a text in Markdown must not hold.
 *
 * @package tests\oihana\api\enums
 * @author  Marc Alcaraz
 */
#[CoversClass( MarkdownThreat::class )]
final class MarkdownThreatTest extends TestCase
{
    public function testTheValues() :void
    {
        $this->assertSame( [ 'HTML' => 'html' , 'IMAGE' => 'image' , 'LINK' => 'link' ] , MarkdownThreat::getAll() ) ;
    }
}
