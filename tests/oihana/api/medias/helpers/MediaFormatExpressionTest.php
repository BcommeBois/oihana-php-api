<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaFormatExpression ;

/**
 * Tests of {@see mediaFormatExpression()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[ CoversFunction( 'oihana\api\medias\helpers\mediaFormatExpression' ) ]
final class MediaFormatExpressionTest extends TestCase
{
    public function testTheSiteOfAnEmbeddedMediaTheTypeOfAnyOther() :void
    {
        $this->assertSame( "(doc.nature == 'embedded' ? doc.source.name : doc.encodingFormat)"          , mediaFormatExpression() ) ;
        $this->assertSame( "(media.nature == 'embedded' ? media.source.name : media.encodingFormat)" , mediaFormatExpression( 'media' ) ) ;
    }
}
