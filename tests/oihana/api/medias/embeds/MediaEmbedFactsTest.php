<?php

namespace tests\oihana\api\medias\embeds ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\embeds\MediaEmbedFacts ;
use oihana\api\medias\MediaFacts ;

final class MediaEmbedFactsTest extends TestCase
{
    public function testTheAnswerOfASiteIsReadForThreeThingsOnly() :void
    {
        $facts = MediaEmbedFacts::fromAnswer
        ([
            'title'         => 'Me at the zoo' ,
            'author_name'   => 'jawed' ,
            'duration'      => 19 ,
            'html'          => '<iframe src="https://example.org"></iframe>' ,
            'description'   => 'A description' ,
            'thumbnail_url' => 'https://example.org/picture.jpg' ,
        ]) ;

        $this->assertSame( [ 'title' => 'Me at the zoo' , 'author' => 'jawed' , 'duration' => 19.0 ] , get_object_vars( $facts ) ) ;
    }

    public function testNothingIsKnownOfAnEmptyAnswer() :void
    {
        $this->assertSame( [ 'title' => null , 'author' => null , 'duration' => null ] , get_object_vars( MediaEmbedFacts::fromAnswer( [] ) ) ) ;
    }

    /**
     * @return array<string, array{ mixed , string|null }>
     */
    public static function texts() :array
    {
        return
        [
            'blanks'                  => [ "  Me\t at\r\nthe\u{00A0}zoo " , 'Me at the zoo' ] ,
            'a control character'     => [ "Me\x00at\x1Bthe zoo" , 'Me at the zoo' ] ,
            'a direction turned'      => [ "photo\u{202E}gpj.exe" , 'photo gpj.exe' ] ,
            'an emoji in three parts' => [ "Us \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}" , "Us \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}" ] ,
            'accents'                 => [ 'L’été à la scierie' , 'L’été à la scierie' ] ,
            'bytes that are no text'  => [ "Me \xFF at" , 'Me ? at' ] ,
            'signs of HTML'           => [ '<b>1 & 2</b>' , '<b>1 & 2</b>' ] ,
            'zero'                    => [ '0' , '0' ] ,
            'nothing'                 => [ '' , null ] ,
            'only blanks'             => [ " \n\u{202E} " , null ] ,
            'a number'                => [ 12 , null ] ,
            'a list'                  => [ [ 'Me' ] , null ] ,
        ] ;
    }

    #[ DataProvider( 'texts' ) ]
    public function testATextIsCleaned( mixed $given , ?string $expected ) :void
    {
        $facts = MediaEmbedFacts::fromAnswer( [ 'title' => $given , 'author_name' => $given ] ) ;

        $this->assertSame( $expected , $facts->title ) ;
        $this->assertSame( $expected , $facts->author ) ;
    }

    public function testALongTextIsCut() :void
    {
        $kept = str_repeat( 'é' , MediaEmbedFacts::MAX_LENGTH ) ;

        $this->assertSame( $kept       , MediaEmbedFacts::fromAnswer( [ 'title' => $kept         ] )->title ) ;
        $this->assertSame( $kept . '…' , MediaEmbedFacts::fromAnswer( [ 'title' => $kept . 'éé' ] )->title ) ;
    }

    public function testALengthThatIsNotOneIsNotKept() :void
    {
        $this->assertSame( 61.5 , MediaEmbedFacts::fromAnswer( [ 'duration' => '61.5' ] )->duration ) ;

        foreach ( [ 0 , -1 , 'long' , null , [] , true , MediaFacts::MAX_DURATION + 1 ] as $duration )
        {
            $this->assertNull( MediaEmbedFacts::fromAnswer( [ 'duration' => $duration ] )->duration ) ;
        }
    }
}
