<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaProp ;
use oihana\files\enums\FileMimeType ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaSubtitles ;

/**
 * Tests of {@see mediaSubtitles()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaSubtitles' )]
final class MediaSubtitlesTest extends TestCase
{
    /**
     * The address of the file of the video.
     */
    private const string ADDRESS = 'https://api.example.org/medias/42/content' ;

    /**
     * A video with the files given.
     */
    private static function video( MediaCompanion ...$companions ) :object
    {
        return (object) [ MediaProp::COMPANIONS => array_map( static fn( MediaCompanion $companion ) :array => $companion->toArray() , $companions ) ] ;
    }

    /**
     * Subtitles in a language.
     */
    private static function subtitle( string $language , string $name , string $digit ) :MediaCompanion
    {
        return new MediaCompanion( MediaCompanionRole::SUBTITLE , str_repeat( $digit , 64 ) , FileMimeType::VTT , 2048 , inLanguage : $language , name : $name ) ;
    }

    public function testEachLanguageHasWhatAPlayerNeeds() :void
    {
        $subtitles = mediaSubtitles( self::video( self::subtitle( 'pt-BR' , 'Português (Brasil)' , 'a' ) ) , self::ADDRESS ) ;

        $this->assertEquals
        (
            [
                Schema::AT_TYPE         => 'MediaObject' ,
                Schema::AT_CONTEXT      => 'https://schema.org' ,
                Schema::NAME            => 'Português (Brasil)' ,
                Schema::CONTENT_URL     => self::ADDRESS . '?subtitle=pt-BR&v=' . str_repeat( 'a' , 16 ) ,
                Schema::ENCODING_FORMAT => FileMimeType::VTT ,
                Schema::IN_LANGUAGE     => 'pt-BR' ,
            ] ,
            json_decode( (string) json_encode( $subtitles[ 0 ] ?? null ) , true )
        ) ;
    }

    public function testTheLanguagesAreInTheOrderOfTheirCodes() :void
    {
        $video = self::video( self::subtitle( 'fr' , 'Français' , 'a' ) , self::subtitle( 'de' , 'Deutsch' , 'b' ) , self::subtitle( 'en' , 'English' , 'c' ) ) ;

        $this->assertSame( [ 'de' , 'en' , 'fr' ] , array_column( mediaSubtitles( $video , self::ADDRESS ) , Schema::IN_LANGUAGE ) ) ;
    }

    public function testThePictureOfAVideoIsNotOneOfThem() :void
    {
        $this->assertSame( [] , mediaSubtitles( self::video( new MediaCompanion( MediaCompanionRole::THUMBNAIL , str_repeat( 'a' , 64 ) , 'image/webp' ) ) , self::ADDRESS ) ) ;
        $this->assertSame( [] , mediaSubtitles( (object) [] , self::ADDRESS ) ) ;
    }
}
