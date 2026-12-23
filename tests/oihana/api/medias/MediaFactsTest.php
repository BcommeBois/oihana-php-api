<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\MediaFacts ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaFacts} : what the sender of a file tells of it, checked, and the types of file it tells something of.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaFacts::class )]
final class MediaFactsTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function readable() :array
    {
        return
        [
            'nothing'                       => [ [] , [] ] ,
            'a duration, a text'            => [ [ 'duration' => '192.4' ]      , [ 'duration' => 192.4    ] ] ,
            'a duration, a number'          => [ [ 'duration' => 192.4 ]        , [ 'duration' => 192.4    ] ] ,
            'a duration, whole'             => [ [ 'duration' => 192 ]          , [ 'duration' => 192.0    ] ] ,
            'a duration, rounded'           => [ [ 'duration' => '12.34567' ]   , [ 'duration' => 12.346   ] ] ,
            'the shortest duration'         => [ [ 'duration' => '0.001' ]      , [ 'duration' => 0.001    ] ] ,
            'the longest duration'          => [ [ 'duration' => '604800' ]     , [ 'duration' => 604800.0 ] ] ,
            'no duration'                   => [ [ 'duration' => null ]         , [ 'duration' => null     ] ] ,
            'an empty duration'             => [ [ 'duration' => ' ' ]          , [ 'duration' => null     ] ] ,
            'the size of a video'           => [ [ 'width' => '1920' , 'height' => '1080' ]  , [ 'width' => 1920 , 'height' => 1080  ] ] ,
            'the smallest and the largest'  => [ [ 'width' => 1 , 'height' => 16384 ]        , [ 'width' => 1    , 'height' => 16384 ] ] ,
            'no size'                       => [ [ 'width' => null , 'height' => null ]      , [ 'width' => null , 'height' => null  ] ] ,
            'a waveform, a text'            => [ [ 'peaks' => '[0,0.061,0.426,1]' ]          , [ 'peaks' => [ 0.0 , 0.06 , 0.43 , 1.0 ] ] ] ,
            'a waveform, a list'            => [ [ 'peaks' => [ 0 , 0.061 , 0.426 , 1 ] ]    , [ 'peaks' => [ 0.0 , 0.06 , 0.43 , 1.0 ] ] ] ,
            'the shortest waveform'         => [ [ 'peaks' => '[0.5]' ]                      , [ 'peaks' => [ 0.5 ] ] ] ,
            'the longest waveform'          => [ [ 'peaks' => array_fill( 0 , 1000 , 0.5 ) ] , [ 'peaks' => array_fill( 0 , 1000 , 0.5 ) ] ] ,
            'no waveform'                   => [ [ 'peaks' => null ]                         , [ 'peaks' => null ] ] ,
            'the fewest pages'              => [ [ 'numberOfPages' => '1' ]                  , [ 'numberOfPages' => 1      ] ] ,
            'the most pages'                => [ [ 'numberOfPages' => 100000 ]               , [ 'numberOfPages' => 100000 ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $expected
     */
    #[DataProvider( 'readable' )]
    public function testAValueIsReadAsATextOrAsItIs( array $values , array $expected ) :void
    {
        $this->assertSame( $expected , new MediaFacts( $values )->values ) ;
    }

    /**
     * @return array<string, array{0: array<array-key, mixed>, 1: string}>
     */
    public static function unreadable() :array
    {
        return
        [
            'a duration in words'          => [ [ 'duration' => 'long' ]     , 'duration' ] ,
            'a duration of zero'           => [ [ 'duration' => '0' ]        , 'duration' ] ,
            'a duration rounded to zero'   => [ [ 'duration' => '0.0004' ]   , 'duration' ] ,
            'a duration below zero'        => [ [ 'duration' => '-1' ]       , 'duration' ] ,
            'a duration too long'          => [ [ 'duration' => '604800.1' ] , 'duration' ] ,
            'a duration that is no number' => [ [ 'duration' => 'NAN' ]      , 'duration' ] ,
            'a duration, not a number'     => [ [ 'duration' => NAN ]        , 'duration' ] ,
            'an endless duration'          => [ [ 'duration' => INF ]        , 'duration' ] ,
            'a duration beyond a number'   => [ [ 'duration' => '1e400' ]    , 'duration' ] ,
            'a duration that is a list'    => [ [ 'duration' => [ 12 ] ]     , 'duration' ] ,
            'a duration that is true'      => [ [ 'duration' => true ]       , 'duration' ] ,
            'a width alone'                => [ [ 'width'  => '1920' ]       , 'width'    ] ,
            'a height alone'               => [ [ 'height' => '1080' ]       , 'height'   ] ,
            'a width cleared alone'        => [ [ 'width'  => null ]         , 'width'    ] ,
            'a width without its height'   => [ [ 'width' => 1920 , 'height' => null ] , 'height' ] ,
            'a width of zero'              => [ [ 'width' => 0     , 'height' => 1080 ] , 'width'  ] ,
            'a width too large'            => [ [ 'width' => 16385 , 'height' => 1080 ] , 'width'  ] ,
            'a height with a fraction'     => [ [ 'width' => 1920  , 'height' => 10.5 ] , 'height' ] ,
            'a height too large'           => [ [ 'width' => 1920  , 'height' => '16385' ] , 'height' ] ,
            'a height that is true'        => [ [ 'width' => 1920  , 'height' => true ] , 'height' ] ,
            'a waveform that is no JSON'   => [ [ 'peaks' => '0.1,0.2' ]           , 'peaks' ] ,
            'a waveform cut'               => [ [ 'peaks' => '[0.1,0.2' ]          , 'peaks' ] ,
            'a waveform that is a number'  => [ [ 'peaks' => '0.1' ]               , 'peaks' ] ,
            'a waveform that says null'    => [ [ 'peaks' => 'null' ]              , 'peaks' ] ,
            'an empty waveform'            => [ [ 'peaks' => '[]' ]                , 'peaks' ] ,
            'a waveform too long'          => [ [ 'peaks' => array_fill( 0 , 1001 , 0.5 ) ] , 'peaks' ] ,
            'a waveform with names'        => [ [ 'peaks' => '{"a":0.1}' ]         , 'peaks' ] ,
            'a peak below zero'            => [ [ 'peaks' => '[0.1,-0.1]' ]        , 'peaks' ] ,
            'a peak above one'             => [ [ 'peaks' => '[0.1,1.001]' ]       , 'peaks' ] ,
            'a peak that is a text'        => [ [ 'peaks' => '["0.1"]' ]           , 'peaks' ] ,
            'a peak that is null'          => [ [ 'peaks' => '[0.1,null]' ]        , 'peaks' ] ,
            'a peak beyond a number'       => [ [ 'peaks' => '[1e400]' ]           , 'peaks' ] ,
            'a peak that is not a number'  => [ [ 'peaks' => [ NAN ] ]             , 'peaks' ] ,
            'no page'                      => [ [ 'numberOfPages' => 0 ]           , 'numberOfPages' ] ,
            'too many pages'               => [ [ 'numberOfPages' => '100001' ]    , 'numberOfPages' ] ,
            'a page and a half'            => [ [ 'numberOfPages' => '1.5' ]       , 'numberOfPages' ] ,
            'pages in words'               => [ [ 'numberOfPages' => 'twelve' ]    , 'numberOfPages' ] ,
            'another field'                => [ [ 'sha256' => 'abc' ]              , 'sha256' ] ,
            'another field, cleared'       => [ [ 'sha256' => null ]               , 'sha256' ] ,
            'no field'                     => [ [ 12 ]                             , '0' ] ,
        ] ;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    #[DataProvider( 'unreadable' )]
    public function testAValueThatCannotBeReadIsRefusedByItsName( array $values , string $field ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessageMatches( '/"' . $field . '"/' ) ;

        new MediaFacts( $values ) ;
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function types() :array
    {
        return
        [
            'a sound'             => [ 'audio/mpeg'      , [ 'duration' , 'peaks' ] ] ,
            'a video'             => [ 'video/webm'      , [ 'duration' , 'height' , 'peaks' , 'width' ] ] ,
            'a video in capitals' => [ 'VIDEO/MP4'       , [ 'duration' , 'height' , 'peaks' , 'width' ] ] ,
            'a PDF'               => [ 'application/pdf' , [ 'numberOfPages' ] ] ,
            'an image'            => [ 'image/jpeg'      , [] ] ,
            'an archive'          => [ 'application/zip' , [] ] ,
            'no type'             => [ ''                , [] ] ,
        ] ;
    }

    /**
     * @param list<string> $taken
     */
    #[DataProvider( 'types' )]
    public function testATypeOfFileTakesWhatTellsSomethingOfIt( string $mimeType , array $taken ) :void
    {
        $facts = new MediaFacts( [ 'duration' => 12.5 , 'height' => 1080 , 'numberOfPages' => 3 , 'peaks' => [ 0.5 ] , 'width' => 1920 ] ) ;

        $this->assertSame( $taken , array_keys( $facts->of( $mimeType ) ) ) ;
        $this->assertSame( array_values( array_diff( [ 'duration' , 'height' , 'numberOfPages' , 'peaks' , 'width' ] , $taken ) ) , $facts->foreignTo( $mimeType ) ) ;
    }

    public function testAValueClearedIsStillToldOfItsType() :void
    {
        $facts = new MediaFacts( [ 'duration' => null ] ) ;

        $this->assertSame( [ 'duration' => null ] , $facts->of( 'audio/mpeg' ) ) ;
        $this->assertSame( [ 'duration' ] , $facts->foreignTo( 'image/jpeg' ) ) ;
    }

    public function testTheFormNamesTheFieldsItReads() :void
    {
        $this->assertSame( [ Schema::DURATION , Schema::HEIGHT , Schema::NUMBER_OF_PAGES , MediaProp::PEAKS , Schema::WIDTH ] , MediaUploadField::FACT_FIELDS ) ;
        $this->assertSame( [] , array_intersect( MediaUploadField::FACT_FIELDS , MediaUploadField::RECORD_FIELDS ) ) ;
    }
}
