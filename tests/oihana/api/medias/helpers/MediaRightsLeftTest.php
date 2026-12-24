<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaRightsLeft ;

/**
 * How long the rights of use of a media still last : no end, an end to come, an end passed, an end that cannot be read.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaRightsLeft' )]
final class MediaRightsLeftTest extends TestCase
{
    /**
     * 2027-03-31T21:59:59Z.
     */
    private const int END = 1806530399 ;

    public function testRightsWithoutAnEndAlwaysLast() :void
    {
        $this->assertNull( mediaRightsLeft( null ) ) ;
        $this->assertNull( mediaRightsLeft( '' ) ) ;
    }

    public function testTheSecondsLeftUntilTheEnd() :void
    {
        $this->assertSame( 10 , mediaRightsLeft( '2027-03-31T21:59:59Z'      , self::END - 10 ) ) ;
        $this->assertSame( 10 , mediaRightsLeft( '2027-03-31T23:59:59+02:00' , self::END - 10 ) , 'the same moment' ) ;
        $this->assertSame( 0  , mediaRightsLeft( '2027-03-31T21:59:59Z'      , self::END      ) ) ;
        $this->assertSame( 0  , mediaRightsLeft( '2027-03-31T21:59:59Z'      , self::END + 10 ) , 'never less than 0' ) ;
    }

    public function testADateWithoutAnOffsetIsReadInUtc() :void
    {
        $timezone = date_default_timezone_get() ;

        date_default_timezone_set( 'Asia/Tokyo' ) ;

        try
        {
            $this->assertSame( 60 , mediaRightsLeft( '1970-01-02' , 86340 ) ) ;
        }
        finally
        {
            date_default_timezone_set( $timezone ) ;
        }
    }

    public function testAnEndThatCannotBeReadCountsAsPassed() :void
    {
        foreach ( [ 'someday' , '   ' , 42 , false , [] ] as $expires )
        {
            $this->assertSame( 0 , mediaRightsLeft( $expires ) , (string) json_encode( $expires ) ) ;
        }
    }

    public function testTheClockIsTheOneOfTheSystemByDefault() :void
    {
        $this->assertSame( 0 , mediaRightsLeft( '2020-01-01T00:00:00Z' ) ) ;
        $this->assertEqualsWithDelta( 600 , mediaRightsLeft( gmdate( 'Y-m-d\TH:i:s\Z' , time() + 600 ) ) , 5 ) ;
    }
}
