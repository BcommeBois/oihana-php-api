<?php

namespace tests\oihana\api\legal ;

use DateMalformedStringException ;
use DateTimeImmutable ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use org\schema\constants\Schema ;

use oihana\api\legal\LegalTimeline ;

use xyz\oihana\schema\constants\LegalStrategy ;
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

    /**
     * Whether the text waits for somebody, from the versions they answered to.
     *
     * @param list<array{0:bool|null,1?:bool}> $versions Whether each version asks to be read again, and whether it was cancelled.
     * @param list<int>                        $answered
     */
    #[DataProvider( 'answers' )]
    public function testWhetherTheTextWaitsForSomebody( array $versions , array $answered , bool $pending , ?int $last ) :void
    {
        $timeline = new LegalTimeline( self::asked( $versions ) , new DateTimeImmutable( '2030-06-01T00:00:00Z' ) ) ;

        $this->assertSame( $pending , $timeline->isPending( $answered ) ) ;
        $this->assertSame( $last , $timeline->lastAnswered( $answered ) ) ;
        $this->assertFalse( $timeline->isBlocking( $answered ) ) ; // a reminder never blocks
    }

    /**
     * @return array<string, array{0:list<array{0:bool|null,1?:bool}>,1:list<int>,2:bool,3:int|null}>
     */
    public static function answers() :array
    {
        return
        [
            'nothing was answered'                     => [ [ [ true ] ]                               , []        , true  , null ] ,
            'nothing answered, a mistake is corrected' => [ [ [ true ] , [ false ] ]                   , []        , true  , null ] ,
            'the version in force'                     => [ [ [ true ] ]                               , [ 1 ]     , false , 1    ] ,
            'a mistake was corrected since'            => [ [ [ true ] , [ false ] ]                   , [ 1 ]     , false , 1    ] ,
            'a version to read again came since'       => [ [ [ true ] , [ true ] ]                    , [ 1 ]     , true  , 1    ] ,
            'nothing tells whether to read it again'   => [ [ [ true ] , [ null ] ]                    , [ 1 ]     , true  , 1    ] ,
            'it was missed, a mistake is corrected'    => [ [ [ true ] , [ true ] , [ false ] ]        , [ 1 ]     , true  , 1    ] ,
            'the one to read again was read'           => [ [ [ true ] , [ true ] , [ false ] ]        , [ 2 , 1 ] , false , 2    ] ,
            'the version read was cancelled'           => [ [ [ true ] , [ true , true ] ]             , [ 2 ]     , true  , null ] ,
            'the one before the version cancelled'     => [ [ [ true ] , [ true , true ] ]             , [ 1 , 2 ] , false , 1    ] ,
            'a cancelled version is not asked'         => [ [ [ true ] , [ true , true ] , [ false ] ] , [ 1 ]     , false , 1    ] ,
            'a version that does not exist'            => [ [ [ true ] ]                               , [ 9 ]     , true  , null ] ,
            'no version'                               => [ []                                         , []        , false , null ] ,
            'every version was cancelled'              => [ [ [ true , true ] ]                        , []        , false , null ] ,
        ] ;
    }

    /**
     * The versions of which one has to be answered to : what is asked for everybody at once.
     *
     * @param list<array{0:bool|null,1?:bool}> $versions
     * @param list<int>                        $sufficient
     */
    #[DataProvider( 'sufficient' )]
    public function testWhichVersionsSuffice( array $versions , array $sufficient ) :void
    {
        $timeline = new LegalTimeline( self::asked( $versions ) , new DateTimeImmutable( '2030-06-01T00:00:00Z' ) ) ;

        $this->assertSame( $sufficient , $timeline->sufficient() ) ;

        foreach( array_keys( $versions ) as $index )
        {
            $this->assertSame( !in_array( $index + 1 , $sufficient , true ) && $sufficient !== [] , $timeline->isPending( [ $index + 1 ] ) ) ;
        }
    }

    /**
     * @return array<string, array{0:list<array{0:bool|null,1?:bool}>,1:list<int>}>
     */
    public static function sufficient() :array
    {
        return
        [
            'the only one'                          => [ [ [ true ] ]                                       , [ 1 ]     ] ,
            'the only one, that corrects a mistake' => [ [ [ false ] ]                                      , [ 1 ]     ] ,
            'a mistake was corrected twice'         => [ [ [ true ] , [ false ] , [ false ] ]               , [ 1 , 2 , 3 ] ] ,
            'the last one is to read again'         => [ [ [ true ] , [ false ] , [ true ] ]                , [ 3 ]     ] ,
            'then a mistake was corrected'          => [ [ [ true ] , [ false ] , [ true ] , [ false ] ]    , [ 3 , 4 ] ] ,
            'nothing tells whether to read again'   => [ [ [ true ] , [ null ] ]                            , [ 2 ]     ] ,
            'the one to read again was cancelled'   => [ [ [ true ] , [ true , true ] , [ false ] ]         , [ 1 , 3 ] ] ,
            'every one was cancelled'               => [ [ [ true , true ] ]                                , []        ] ,
            'no version'                            => [ []                                                 , []        ] ,
        ] ;
    }

    public function testNoVersionSufficesWhenTheTextIsOnlyAvailable() :void
    {
        $version = self::version( 1 , '2030-01-01T00:00:00Z' , '2030-01-01T00:00:00Z' , [ LegalDocumentVersion::STRATEGY => LegalStrategy::AVAILABLE ] ) ;

        $this->assertSame( [] , self::at( '2030-06-01T00:00:00Z' , [ $version ] )->sufficient() ) ;
    }

    /**
     * A version to come asks nothing yet, and one that has ended asks nothing any more.
     */
    public function testOnlyAVersionInForceWaits() :void
    {
        $versions =
        [
            ...self::asked( [ [ true ] ] ) ,
            self::version( 2 , '2030-01-02T00:00:00Z' , '2030-03-16T00:00:00Z' , [ LegalDocumentVersion::VALID_THROUGH => '2030-05-01T00:00:00Z' ] ) ,
        ] ;

        $pending  = static fn( string $date ) :bool => new LegalTimeline( $versions , new DateTimeImmutable( $date ) )->isPending( [ 1 ] ) ;

        $this->assertFalse( $pending( '2030-03-15T23:59:59Z' ) ) ;
        $this->assertTrue ( $pending( '2030-03-16T00:00:00Z' ) ) ;
        $this->assertFalse( $pending( '2030-05-01T00:00:00Z' ) ) ;
    }

    /**
     * Whether the application is closed until somebody answers.
     */
    #[DataProvider( 'strategies' )]
    public function testWhetherTheTextBlocks( ?string $strategy , ?string $deadline , bool $pending , bool $blocking ) :void
    {
        $versions =
        [
            self::version( 1 , '2030-01-01T00:00:00Z' , '2030-01-01T00:00:00Z' ,
            [
                LegalDocumentVersion::DEADLINE => $deadline ,
                LegalDocumentVersion::STRATEGY => $strategy ,
            ] ) ,
        ] ;

        $timeline = new LegalTimeline( $versions , new DateTimeImmutable( '2030-06-01T00:00:00Z' ) ) ;

        $this->assertSame( $pending  , $timeline->isPending ( [] ) ) ;
        $this->assertSame( $blocking , $timeline->isBlocking( [] ) ) ;

        $this->assertFalse( $timeline->isPending ( [ 1 ] ) ) ;
        $this->assertFalse( $timeline->isBlocking( [ 1 ] ) ) ;
    }

    /**
     * @return array<string, array{0:string|null,1:string|null,2:bool,3:bool}>
     */
    public static function strategies() :array
    {
        return
        [
            'available'                   => [ LegalStrategy::AVAILABLE , null                   , false , false ] ,
            'reminder'                    => [ LegalStrategy::REMINDER  , null                   , true  , false ] ,
            'immediate'                   => [ LegalStrategy::IMMEDIATE , null                   , true  , true  ] ,
            'deadline, one second before' => [ LegalStrategy::DEADLINE  , '2030-06-01T00:00:01Z' , true  , false ] ,
            'deadline, at its date'       => [ LegalStrategy::DEADLINE  , '2030-06-01T00:00:00Z' , true  , true  ] ,
            'deadline, without a date'    => [ LegalStrategy::DEADLINE  , null                   , true  , false ] ,
            'nothing tells it'            => [ null                     , null                   , true  , false ] ,
        ] ;
    }

    /**
     * Returns the versions of a text, one each month.
     *
     * @param list<array{0:bool|null,1?:bool}> $versions Whether each one asks to be read again, and whether it was cancelled.
     *
     * @return list<array<string, mixed>>
     */
    private static function asked( array $versions ) :array
    {
        $asked = [] ;

        foreach( $versions as $index => $version )
        {
            $date = sprintf( '2030-%02d-01T00:00:00Z' , $index + 1 ) ;

            $asked[] = self::version( $index + 1 , $date , $date ,
            [
                LegalDocumentVersion::CANCELLED_AT    => ( $version[ 1 ] ?? false ) ? '2030-05-15T00:00:00Z' : null ,
                LegalDocumentVersion::REVIEW_REQUIRED => $version[ 0 ] ,
                LegalDocumentVersion::STRATEGY        => LegalStrategy::REMINDER ,
            ] ) ;
        }

        return $asked ;
    }
}
