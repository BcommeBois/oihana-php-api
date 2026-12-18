<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\MediaHistory ;
use oihana\api\medias\enums\MediaHistoryType ;
use oihana\api\medias\enums\MediaRoomCase ;
use oihana\api\medias\enums\MediaRoomField ;
use oihana\api\medias\enums\MediaRoomSubject ;
use oihana\arango\enums\Arango ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

#[CoversClass( MediaHistory::class )]
final class MediaHistoryTest extends TestCase
{
    private const int NOW = 1_797_580_800 ; // 2026-12-18T08:00:00Z

    private MediaHistoryModel $model ;

    protected function setUp() :void
    {
        $this->model = new MediaHistoryModel() ;
    }

    private function history( int $keepDays = MediaHistory::KEEP_DAYS , int $now = self::NOW ) :MediaHistory
    {
        return new MediaHistory( $this->model , $keepDays , fn() => $now ) ;
    }

    public function testAMeasureIsACheckActionWithItsRoomAndItsRetention() :void
    {
        $this->history( keepDays : 2 )->writeMeasure( MediaRoomSubject::STORAGE , 'disk' , [ MediaRoomField::FREE_BYTES => 1000 ] ) ;

        $this->assertSame
        (
            [
                Schema::AT_TYPE         => 'CheckAction' ,
                Schema::ADDITIONAL_TYPE => MediaHistoryType::ROOM ,
                Schema::OBJECT          => [ Schema::AT_TYPE => MediaRoomSubject::STORAGE , Schema::ID => 'disk' ] ,
                Schema::RESULT          => [ MediaRoomField::FREE_BYTES => 1000 ] ,
                Schema::START_TIME      => '2026-12-18T08:00:00Z' ,
                MediaHistory::PURGE_AT  => '2026-12-20T08:00:00Z' ,
            ] ,
            $this->model->lines[ 0 ]
        ) ;
    }

    public function testAnAlertKeepsItsCase() :void
    {
        $this->history()->writeAlert( MediaRoomSubject::CATALOGUE , 'library' , MediaRoomCase::REFUSED , [ MediaRoomField::USED_BYTES => 90 ] ) ;

        $line = $this->model->lines[ 0 ] ;

        $this->assertSame( MediaHistoryType::ROOM_ALERT , $line[ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( [ MediaRoomField::CASE => MediaRoomCase::REFUSED , MediaRoomField::USED_BYTES => 90 ] , $line[ Schema::RESULT ] ) ;
    }

    public function testTheLastLineIsReadByItsKindItsSubjectAndItsKey() :void
    {
        $this->history( now : self::NOW       )->writeMeasure( MediaRoomSubject::STORAGE        , 'disk' , [ MediaRoomField::FREE_BYTES => 1 ] ) ;
        $this->history( now : self::NOW + 60  )->writeMeasure( MediaRoomSubject::STORAGE        , 'disk' , [ MediaRoomField::FREE_BYTES => 2 ] ) ;
        $this->history( now : self::NOW + 120 )->writeMeasure( MediaRoomSubject::STORAGE_COPIES , 'disk' , [ MediaRoomField::FREE_BYTES => 3 ] ) ;
        $this->history( now : self::NOW + 180 )->writeAlert  ( MediaRoomSubject::STORAGE        , 'disk' , MediaRoomCase::ALERT ) ;

        $history = $this->history() ;

        $this->assertSame( 2 , $history->lastMeasure( MediaRoomSubject::STORAGE , 'disk' )?->{ Schema::RESULT }->{ MediaRoomField::FREE_BYTES } ) ;
        $this->assertSame( MediaRoomCase::ALERT , $history->lastAlert( MediaRoomSubject::STORAGE , 'disk' )?->{ Schema::RESULT }->{ MediaRoomField::CASE } ) ;
        $this->assertNull( $history->lastAlert( MediaRoomSubject::CATALOGUE , 'disk' ) ) ;

        $call = $this->model->calls[ 0 ] ;

        $this->assertSame( '-' . Schema::START_TIME , $call[ Arango::SORT ] ) ;
        $this->assertSame( 1 , $call[ Arango::LIMIT ] ) ;
    }

    public function testTheLastLineIsAskedInAqlTheBaseCanRead() :void
    {
        $this->history()->lastAlert( MediaRoomSubject::STORAGE , 'disk' ) ;

        $call = $this->model->calls[ 0 ] ;

        $this->assertSame
        (
            [
                'doc.object.id == @' . MediaHistory::BIND_KEY ,
                'doc.additionalType == @' . MediaHistory::BIND_KIND ,
                'doc.object.`@type` == @' . MediaHistory::BIND_SUBJECT ,
            ] ,
            $call[ Arango::CONDITIONS ] ,
            'a bare @type is a bind parameter AQL refuses'
        ) ;
        $this->assertSame
        (
            [ MediaHistory::BIND_KEY , MediaHistory::BIND_KIND , MediaHistory::BIND_SUBJECT ] ,
            array_keys( $call[ Arango::BINDS ] )
        ) ;
    }

    public function testTheTimeOfALine() :void
    {
        $this->assertSame( self::NOW , MediaHistory::timeOf( (object) [ Schema::START_TIME => '2026-12-18T08:00:00Z' ] ) ) ;
        $this->assertNull( MediaHistory::timeOf( null ) ) ;
        $this->assertNull( MediaHistory::timeOf( (object) [ Schema::START_TIME => 42 ] ) ) ;
    }

    public function testALineKeptLessThanADayIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaHistory( $this->model , 0 ) ;
    }
}
