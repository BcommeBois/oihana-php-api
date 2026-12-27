<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaPortraits ;
use oihana\api\medias\enums\MediaDuplicates ;

use PHPUnit\Framework\Attributes\CoversClass ;

/**
 * Tests of {@see MediaPortraits} in a catalogue that gives back the record it holds : a photo still belongs to one person.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaPortraits::class )]
final class MediaPortraitsReuseTest extends PortraitTestCase
{
    protected function duplicates() :string
    {
        return MediaDuplicates::REUSE ;
    }

    public function testTwoPersonsNeverShareARecord() :void
    {
        $this->portraits->replace( '12' , $this->photo( 'red' ) ) ;
        $this->portraits->replace( '13' , $this->photo( 'red' ) ) ;

        $this->assertSame( [ '12' , '13' ] , array_column( $this->records->records , 'owner' ) ) ;
    }
}
