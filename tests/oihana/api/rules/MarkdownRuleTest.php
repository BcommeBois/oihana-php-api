<?php

namespace tests\oihana\api\rules ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Somnambulist\Components\Validation\Factory ;

use oihana\api\rules\MarkdownRule ;

/**
 * A text in Markdown that other people will read.
 *
 * @package tests\oihana\api\rules
 * @author  Marc Alcaraz
 */
#[CoversClass( MarkdownRule::class )]
final class MarkdownRuleTest extends TestCase
{
    /**
     * The name of the field the tests validate.
     */
    private const string FIELD = 'text' ;

    /**
     * Returns what is told of a value, or null when it is taken.
     *
     * @param mixed        $value
     * @param MarkdownRule $rule
     *
     * @return string|null
     */
    private function refusal( mixed $value , MarkdownRule $rule = new MarkdownRule() ) :?string
    {
        $factory = new Factory() ;

        $factory->addRule( MarkdownRule::NAME , $rule ) ;

        return $factory->validate( [ self::FIELD => $value ] , [ self::FIELD => MarkdownRule::NAME ] )->errors()->first( self::FIELD ) ;
    }

    /**
     * @return array<string,array{mixed}>
     */
    public static function taken() :array
    {
        return
        [
            'a text'                           => [ '## Kept' ] ,
            'a text by language'               => [ [ 'en' => '## Kept' , 'fr' => '## Gardé' ] ] ,
            'a text by language, as an object' => [ (object) [ 'en' => '## Kept' ] ] ,
            'a language without a text'        => [ [ 'en' => null , 'fr' => '## Gardé' ] ] ,
            'nothing'                          => [ null ] ,
        ] ;
    }

    /**
     * @return array<string,array{mixed,string}>
     */
    public static function refused() :array
    {
        return
        [
            'HTML'                         => [ '<b>Kept</b>' , 'text must not hold HTML' ] ,
            'an image'                     => [ '![](/a.png)' , 'text must not hold an image' ] ,
            'a link'                       => [ '[a](page)' , 'text holds a link that does not start with https://, mailto:, tel:, / or #' ] ,
            'HTML in the second language'  => [ [ 'en' => 'Kept' , 'fr' => '<b>Gardé</b>' ] , 'text must not hold HTML' ] ,
            'HTML in an object'            => [ (object) [ 'en' => '<b>Kept</b>' ] , 'text must not hold HTML' ] ,
            'a number'                     => [ 42 , 'text must be a text, or a text by language' ] ,
            'a number in a language'       => [ [ 'en' => 42 ] , 'text must be a text, or a text by language' ] ,
        ] ;
    }

    /**
     * @param mixed $value
     *
     * @return void
     */
    #[DataProvider( 'taken' )]
    public function testWhatIsTaken( mixed $value ) :void
    {
        $this->assertNull( $this->refusal( $value ) ) ;
    }

    /**
     * @param mixed  $value
     * @param string $message
     *
     * @return void
     */
    #[DataProvider( 'refused' )]
    public function testWhatIsRefused( mixed $value , string $message ) :void
    {
        $this->assertSame( $message , $this->refusal( $value ) ) ;
    }

    /**
     * The length counts the characters, not the bytes, in each language.
     *
     * @return void
     */
    public function testALengthIsNotExceeded() :void
    {
        $rule = new MarkdownRule( 5 ) ;

        $this->assertNull( $this->refusal( [ 'en' => 'ééééé' , 'fr' => 'ààààà' ] , $rule ) ) ;
        $this->assertSame( 'text must not exceed 5 characters' , $this->refusal( [ 'en' => 'éé' , 'fr' => 'àààààà' ] , $rule ) ) ;
    }

    /**
     * With the media library, one of its images is taken, and the message of another one tells how to write it.
     *
     * @return void
     */
    public function testAnImageOfTheMediaLibraryIsTaken() :void
    {
        $rule = new MarkdownRule( medias : true ) ;

        $this->assertNull( $this->refusal( [ 'en' => '![The basket](/medias/100042)' ] , $rule ) ) ;
        $this->assertSame( 'text must not hold an image' , $this->refusal( '![The basket](/medias/100042)' ) ) ;
        $this->assertSame( 'text must not hold HTML' , $this->refusal( '<b>![The basket](/medias/100042)</b>' , $rule ) ) ;
        $this->assertSame
        (
            'text holds an image that is not written ![description](/medias/123)' ,
            $this->refusal( '![](/medias/100042)' , $rule )
        ) ;
    }

    public function testTheLengthWhenNothingIsSaid() :void
    {
        $this->assertNull( $this->refusal( str_repeat( 'a' , MarkdownRule::MAX_LENGTH ) ) ) ;
        $this->assertSame( 'text must not exceed 100000 characters' , $this->refusal( str_repeat( 'a' , MarkdownRule::MAX_LENGTH + 1 ) ) ) ;
    }
}
