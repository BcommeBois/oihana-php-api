<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\files\enums\SvgThreat ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaAssertSafeSvg ;

/**
 * The refusal of a SVG that does more than draw.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaAssertSafeSvg' )]
final class MediaAssertSafeSvgTest extends TestCase
{
    public function testASafeSvgPasses() :void
    {
        $this->expectNotToPerformAssertions() ;

        mediaAssertSafeSvg( 'icons' , [] ) ;
    }

    public function testTheRefusalNamesTheCatalogueAndEveryReason() :void
    {
        try
        {
            mediaAssertSafeSvg( 'icons' , [ SvgThreat::EVENT , SvgThreat::SCRIPT ] ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( MediaRejection::UNSAFE_SVG , $rejection->reason ) ;
            $this->assertSame( 'icons' , $rejection->catalogue ) ;
            $this->assertSame( [ 'threats' => [ 'event' , 'script' ] ] , $rejection->details ) ;
            $this->assertSame( 'The SVG is not safe : event, script.' , $rejection->getMessage() ) ;
            return ;
        }

        $this->fail( 'The SVG should be refused.' ) ;
    }
}
