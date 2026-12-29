<?php

namespace tests\oihana\api\legal ;

use DateMalformedStringException ;
use DateTimeImmutable ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use org\schema\constants\Schema ;

use oihana\api\legal\LegalTimeline ;

use xyz\oihana\schema\enumerations\LegalDocumentStatus ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

/**
 * The versions of a text, as they stood at a given date.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalTimeline::class )]
final class LegalTimelineTest extends TestCase
{
    /**
     * Returns the versions of a text : the first one in January, the second one published on the 3rd of March for the 16th and
     * cancelled on the 18th, a third one in April, and a draft. The last ones are first : their order must not count.
     *
     * @return list<array<string, mixed>>
     */
    private static function versions() :array
    {
        return
        [
            [ Schema::CREATED => '2030-05-01T00:00:00Z' ] ,
            self::version( 3 , '2030-04-01T00:00:00Z' , '2030-04-01T00:00:00Z' ) ,
            self::version( 2 , '2030-03-03T09:00:00Z' , '2030-03-16T00:00:00Z' , [ LegalDocumentVersion::CANCELLED_AT => '2030-03-18T10:00:00Z' ] ) ,
            self::version( 1 , '2030-01-05T09:00:00Z' , '2030-01-05T09:00:00Z' ) ,
        ] ;
    }

    /**
     * Returns a published version.
     *
     * @param int                  $number
     * @param string               $published
     * @param string               $from
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private static function version( int $number , string $published , string $from , array $more = [] ) :array
    {
        return
        [
            Schema::VERSION                  => $number ,
            Schema::DATE_PUBLISHED           => $published ,
            LegalDocumentVersion::VALID_FROM => $from ,
            ...$more ,
        ] ;
    }

    /**
     * Returns the timeline of the versions of a text at a date.
     *
     * @param string                                  $at
     * @param list<array<string, mixed>|object>|null  $versions
     *
     * @return LegalTimeline
     */
    private static function at( string $at , ?array $versions = null ) :LegalTimeline
    {
        return new LegalTimeline( $versions ?? self::versions() , new DateTimeImmutable( $at ) ) ;
    }

    /**
     * The date, the number of the version in force, the number of the one to come, and the state of the first three versions.
     *
     * @return array<string,array{string,int|null,int|null,list<string>}>
     */
    public static function days() :array
    {
        $cancelled = LegalDocumentStatus::CANCELLED ;
        $draft     = LegalDocumentStatus::DRAFT     ;
        $published = LegalDocumentStatus::PUBLISHED ;
        $replaced  = LegalDocumentStatus::REPLACED  ;

        return
        [
            'before the first one'            => [ '2030-01-01T00:00:00Z' , null , null , [ $draft     , $draft     , $draft     ] ] ,
            'the first one'                   => [ '2030-01-05T09:00:00Z' , 1    , null , [ $published , $draft     , $draft     ] ] ,
            'the second one is being written' => [ '2030-03-01T00:00:00Z' , 1    , null , [ $published , $draft     , $draft     ] ] ,
            'the second one is to come'       => [ '2030-03-03T09:00:00Z' , 1    , 2    , [ $published , $published , $draft     ] ] ,
            'a second before its date'        => [ '2030-03-15T23:59:59Z' , 1    , 2    , [ $published , $published , $draft     ] ] ,
            'its date has come'               => [ '2030-03-16T00:00:00Z' , 2    , null , [ $replaced  , $published , $draft     ] ] ,
            'its date has come elsewhere'     => [ '2030-03-16T01:00:00+02:00' , 1 , 2  , [ $published , $published , $draft     ] ] ,
            'the second one is cancelled'     => [ '2030-03-18T10:00:00Z' , 1    , null , [ $published , $cancelled , $draft     ] ] ,
            'the third one'                   => [ '2030-04-01T00:00:00Z' , 3    , null , [ $replaced  , $cancelled , $published ] ] ,
        ] ;
    }

    /**
     * 🔑 The whole story of a text, day after day.
     *
     * @param string       $at
     * @param int|null     $current
     * @param int|null     $upcoming
     * @param list<string> $statuses
     *
     * @return void
     */
    #[DataProvider( 'days' )]
    public function testTheStoryOfAText( string $at , ?int $current , ?int $upcoming , array $statuses ) :void
    {
        $timeline = self::at( $at ) ;

        [ $draft , $third , $second , $first ] = self::versions() ;

        $this->assertSame( $current  , $timeline->current()[ Schema::VERSION ]  ?? null ) ;
        $this->assertSame( $upcoming , $timeline->upcoming()[ Schema::VERSION ] ?? null ) ;
        $this->assertSame( $statuses , array_map( $timeline->statusOf( ... ) , [ $first , $second , $third ] ) ) ;
        $this->assertSame( LegalDocumentStatus::DRAFT , $timeline->statusOf( $draft ) ) ;
    }

    /**
     * A version ends when the next one starts, or when it is cancelled. The one to come is not told : it is not for every reader.
     *
     * @return void
     */
    public function testTheEndOfAVersion() :void
    {
        [ $draft , $third , $second , $first ] = self::versions() ;

        $this->assertNull( self::at( '2030-03-10' )->endOf( $first  ) ) ;
        $this->assertNull( self::at( '2030-03-10' )->endOf( $second ) ) ;
        $this->assertSame( '2030-03-16T00:00:00Z' , self::at( '2030-03-17' )->endOf( $first ) ) ;

        $this->assertNull( self::at( '2030-03-19' )->endOf( $first ) ) ;
        $this->assertSame( '2030-03-18T10:00:00Z' , self::at( '2030-03-19' )->endOf( $second ) ) ;

        $this->assertSame( '2030-04-01T00:00:00Z' , self::at( '2030-05-02' )->endOf( $first  ) ) ;
        $this->assertSame( '2030-03-18T10:00:00Z' , self::at( '2030-05-02' )->endOf( $second ) ) ;
        $this->assertNull( self::at( '2030-05-02' )->endOf( $third ) ) ;
        $this->assertNull( self::at( '2030-05-02' )->endOf( $draft ) ) ;
    }

    public function testAVersionCancelledBeforeItsDateNeverHadAnEnd() :void
    {
        $first  = self::version( 1 , '2030-01-05' , '2030-01-05' ) ;
        $second = self::version( 2 , '2030-03-03' , '2030-03-16' , [ LegalDocumentVersion::CANCELLED_AT => '2030-03-10' ] ) ;

        $timeline = self::at( '2030-03-20' , [ $first , $second ] ) ;

        $this->assertSame( $first , $timeline->current() ) ;
        $this->assertNull( $timeline->upcoming() ) ;
        $this->assertNull( $timeline->endOf( $first  ) ) ;
        $this->assertNull( $timeline->endOf( $second ) ) ;
        $this->assertSame( LegalDocumentStatus::CANCELLED , $timeline->statusOf( $second ) ) ;
    }

    public function testAVersionCancelledTheMomentItStartsNeverHadAnEnd() :void
    {
        $only = self::version( 1 , '2030-01-05' , '2030-01-05' , [ LegalDocumentVersion::CANCELLED_AT => '2030-01-05' ] ) ;

        $this->assertNull( self::at( '2030-01-07' , [ $only ] )->endOf( $only ) ) ;
    }

    public function testAVersionNotPublishedYetHasNoEnd() :void
    {
        $only = self::version( 1 , '2030-01-05' , '2030-01-05' , [ LegalDocumentVersion::VALID_THROUGH => '2030-06-01' ] ) ;

        $this->assertNull( self::at( '2030-01-01' , [ $only ] )->endOf( $only ) ) ;
        $this->assertSame( '2030-06-01' , self::at( '2030-01-06' , [ $only ] )->endOf( $only ) ) ;
    }

    public function testATextWhoseOnlyVersionIsCancelledIsNoLongerInForce() :void
    {
        $only = self::version( 1 , '2030-01-05' , '2030-01-05' , [ LegalDocumentVersion::CANCELLED_AT => '2030-01-06' ] ) ;

        $this->assertNull( self::at( '2030-01-07' , [ $only ] )->current() ) ;
    }

    /**
     * 🔑 When the end a version was given has passed, the version before does not come back.
     *
     * @return void
     */
    public function testAnEndThatHasPassedBringsNothingBack() :void
    {
        $first  = self::version( 1 , '2030-01-05' , '2030-01-05' ) ;
        $second = self::version( 2 , '2030-03-01' , '2030-03-01' , [ LegalDocumentVersion::VALID_THROUGH => '2030-03-31T00:00:00Z' ] ) ;

        $before = self::at( '2030-03-30' , [ $first , $second ] ) ;
        $after  = self::at( '2030-03-31T00:00:00Z' , [ $first , $second ] ) ;

        $this->assertSame( $second , $before->current() ) ;
        $this->assertSame( '2030-03-31T00:00:00Z' , $before->endOf( $second ) ) ;

        $this->assertNull( $after->current() ) ;
        $this->assertSame( LegalDocumentStatus::REPLACED  , $after->statusOf( $first  ) ) ;
        $this->assertSame( LegalDocumentStatus::PUBLISHED , $after->statusOf( $second ) ) ;
    }

    /**
     * The first of the dates that end a version is its end, whatever their time zones.
     *
     * @return void
     */
    public function testTheFirstEndCounts() :void
    {
        $long  = self::version( 1 , '2030-01-05' , '2030-01-05' , [ LegalDocumentVersion::VALID_THROUGH => '2030-06-01T00:00:00Z'      ] ) ;
        $short = self::version( 1 , '2030-01-05' , '2030-01-05' , [ LegalDocumentVersion::VALID_THROUGH => '2030-03-01T01:00:00+02:00' ] ) ;
        $empty = self::version( 1 , '2030-01-05' , '2030-01-05' , [ LegalDocumentVersion::VALID_THROUGH => '' ] ) ;
        $next  = self::version( 2 , '2030-03-01' , '2030-03-01T00:00:00Z' ) ;

        $this->assertSame( '2030-03-01T00:00:00Z'      , self::at( '2030-07-01' , [ $long  , $next ] )->endOf( $long  ) ) ;
        $this->assertSame( '2030-03-01T01:00:00+02:00' , self::at( '2030-07-01' , [ $short , $next ] )->endOf( $short ) ) ;
        $this->assertSame( '2030-03-01T00:00:00Z'      , self::at( '2030-07-01' , [ $empty , $next ] )->endOf( $empty ) ) ;
        $this->assertSame( $empty , self::at( '2030-02-01' , [ $empty ] )->current() ) ;
    }

    /**
     * The versions come from a base as objects, whose missing fields may never have been read.
     *
     * @return void
     */
    public function testTheVersionsMayBeObjects() :void
    {
        $plain    = (object) self::version( 1 , '2030-01-05' , '2030-01-05' ) ;
        $hydrated = new LegalDocumentVersion( self::version( 2 , '2030-03-01' , '2030-03-16' ) ) ;

        $timeline = self::at( '2030-03-10' , [ $hydrated , $plain ] ) ;

        $this->assertSame( $plain    , $timeline->current()  ) ;
        $this->assertSame( $hydrated , $timeline->upcoming() ) ;
        $this->assertSame( $hydrated , self::at( '2030-03-16' , [ $hydrated , $plain ] )->current() ) ;
    }

    public function testATextWithoutAVersion() :void
    {
        $timeline = self::at( '2030-03-10' , [] ) ;

        $this->assertNull( $timeline->current()  ) ;
        $this->assertNull( $timeline->upcoming() ) ;
    }

    public function testADateThatCannotBeReadIsNotSilent() :void
    {
        $this->expectException( DateMalformedStringException::class ) ;

        self::at( '2030-03-10' , [ self::version( 1 , '2030-01-05' , 'not a date' ) ] ) ;
    }
}
