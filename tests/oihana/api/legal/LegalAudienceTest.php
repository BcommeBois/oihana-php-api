<?php

namespace tests\oihana\api\legal ;

use DateTimeImmutable ;

use oihana\api\legal\LegalAudience ;
use oihana\api\legal\LegalTimeline ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Who a text is for, and which answers suffice.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalAudience::class )]
final class LegalAudienceTest extends TestCase
{
    public function testATextInUseFollowsItsVersions() :void
    {
        $audience = $this->audience( retired : false ) ;

        $this->assertSame( [ 1 ] , $audience->sufficient() ) ;
        $this->assertTrue ( $audience->isPending( []    ) ) ;
        $this->assertFalse( $audience->isPending( [ 1 ] ) ) ;
    }

    public function testARetiredTextWaitsForNobody() :void
    {
        $audience = $this->audience( retired : true ) ;

        $this->assertSame( [] , $audience->sufficient() ) ;
        $this->assertFalse( $audience->isPending( [] ) ) ;
    }

    /**
     * Returns the audience of a text whose only version is in force.
     */
    private function audience( bool $retired ) :LegalAudience
    {
        $version = [ 'version' => 1 , 'datePublished' => '2030-01-05T00:00:00Z' , 'validFrom' => '2030-01-05T00:00:00Z' ] ;

        return new LegalAudience( 'personal-data' , [ '12' ] , $retired , new LegalTimeline( [ $version ] , new DateTimeImmutable( '2030-01-06' ) ) ) ;
    }
}
