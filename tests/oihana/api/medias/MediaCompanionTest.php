<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaCompanion ;
use oihana\files\enums\FileMimeType ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaCompanion} : the files kept with a media, as its record names them.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaCompanion::class )]
final class MediaCompanionTest extends TestCase
{
    /**
     * An entry of the record, as it is stored.
     */
    private const array ENTRY =
    [
        MediaCompanion::ROLE    => MediaCompanionRole::THUMBNAIL ,
        Schema::SHA256          => 'aa' ,
        Schema::ENCODING_FORMAT => 'image/webp' ,
        Schema::CONTENT_SIZE    => 51272 ,
        Schema::WIDTH           => 905 ,
        Schema::HEIGHT          => 1280 ,
    ] ;

    public function testAnEntryIsReadAsAnArrayOrAsAnObject() :void
    {
        $companion = new MediaCompanion( MediaCompanionRole::THUMBNAIL , 'aa' , 'image/webp' , 51272 , 905 , 1280 ) ;

        $this->assertEquals( [ $companion , $companion ] , MediaCompanion::of( (object) [ MediaProp::COMPANIONS => [ self::ENTRY , (object) self::ENTRY ] ] ) ) ;
    }

    public function testAFileOfAnUnknownRoleIsFollowedAllTheSame() :void
    {
        $companions = MediaCompanion::of( (object) [ MediaProp::COMPANIONS => [ [ MediaCompanion::ROLE => 'subtitles' , Schema::SHA256 => 'bb' ] , [ Schema::SHA256 => 'cc' ] ] ] ) ;

        $this->assertEquals( [ new MediaCompanion( 'subtitles' , 'bb' ) , new MediaCompanion( '' , 'cc' ) ] , $companions ) ;
    }

    public function testAnEntryWithoutAHashNamesNoFile() :void
    {
        $entries = [ [ MediaCompanion::ROLE => MediaCompanionRole::THUMBNAIL ] , [ Schema::SHA256 => '' ] , [ Schema::SHA256 => 12 ] , 'aa' , null , self::ENTRY ] ;

        $this->assertCount( 1 , MediaCompanion::of( (object) [ MediaProp::COMPANIONS => $entries ] ) ) ;
    }

    public function testAMediaWithoutCompanionsHasNone() :void
    {
        $this->assertSame( [] , MediaCompanion::of( (object) [] ) ) ;
        $this->assertSame( [] , MediaCompanion::of( (object) [ MediaProp::COMPANIONS => null ] ) ) ;
        $this->assertSame( [] , MediaCompanion::of( (object) [ MediaProp::COMPANIONS => 'aa' ] ) ) ;
        $this->assertSame( [] , MediaCompanion::without( (object) [ MediaProp::COMPANIONS => 'aa' ] , MediaCompanionRole::THUMBNAIL ) ) ;
    }

    public function testTheFilesOfOneRoleAreReadApart() :void
    {
        $subtitles = [ MediaCompanion::ROLE => 'subtitles' , Schema::SHA256 => 'bb' , 'inLanguage' => 'fr' ] ;
        $media     = (object) [ MediaProp::COMPANIONS => [ self::ENTRY , $subtitles , (object) self::ENTRY , (object) $subtitles , [ Schema::SHA256 => 'cc' ] ] ] ;

        $this->assertCount( 2 , MediaCompanion::of( $media , MediaCompanionRole::THUMBNAIL ) ) ;
        $this->assertCount( 2 , MediaCompanion::of( $media , 'subtitles' ) ) ;
        $this->assertEquals( [ $subtitles , (object) $subtitles , [ Schema::SHA256 => 'cc' ] ] , MediaCompanion::without( $media , MediaCompanionRole::THUMBNAIL ) , 'what is not read of an entry is not lost' ) ;
    }

    public function testSubtitlesKeepTheirLanguageAndTheirName() :void
    {
        $entry =
        [
            MediaCompanion::ROLE    => MediaCompanionRole::SUBTITLE ,
            Schema::SHA256          => 'aa' ,
            Schema::ENCODING_FORMAT => FileMimeType::VTT ,
            Schema::CONTENT_SIZE    => 2048 ,
            Schema::IN_LANGUAGE     => 'fr' ,
            Schema::NAME            => 'Français' ,
        ] ;

        $companions = MediaCompanion::of( (object) [ MediaProp::COMPANIONS => [ $entry ] ] , MediaCompanionRole::SUBTITLE ) ;

        $this->assertEquals( [ new MediaCompanion( MediaCompanionRole::SUBTITLE , 'aa' , FileMimeType::VTT , 2048 , inLanguage : 'fr' , name : 'Français' ) ] , $companions ) ;
        $this->assertSame( $entry , $companions[ 0 ]->toArray() ) ;
    }

    public function testACompanionIsWrittenAsItsRecordKeepsIt() :void
    {
        $this->assertSame( self::ENTRY , MediaCompanion::of( (object) [ MediaProp::COMPANIONS => [ self::ENTRY ] ] )[ 0 ]->toArray() ) ;
        $this->assertSame( [ MediaCompanion::ROLE => 'subtitles' , Schema::SHA256 => 'bb' ] , new MediaCompanion( 'subtitles' , 'bb' )->toArray() , 'what is not known is left out' ) ;
    }
}
