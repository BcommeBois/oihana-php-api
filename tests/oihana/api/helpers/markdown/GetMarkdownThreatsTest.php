<?php

namespace tests\oihana\api\helpers\markdown ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\enums\MarkdownThreat ;

use function oihana\api\helpers\markdown\getMarkdownThreats ;

/**
 * What a text in Markdown holds and must not.
 *
 * @package tests\oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\markdown\getMarkdownThreats' )]
final class GetMarkdownThreatsTest extends TestCase
{
    /**
     * @return array<string,array{string}>
     */
    public static function taken() :array
    {
        return
        [
            'an empty text'                => [ '' ] ,
            'a comparison'                 => [ 'When a < b, and 3 <4, and c > d.' ] ,
            'a link to a site'             => [ '[The rules](https://example.org/rules?a=1&b=2#top "Title")' ] ,
            'a scheme in capitals'         => [ '[The rules](HTTPS://example.org)' ] ,
            'a link in angle brackets'     => [ '[The rules](<https://example.org/a>)' ] ,
            'an address after a line'      => [ "[The rules](\n  https://example.org)" ] ,
            'an email and a phone'         => [ '[Write](mailto:contact@example.org) or [call](tel:+33100000000)' ] ,
            'a page of the application'    => [ '[Your profile](/profile) and [the periods](#periods) and [home](/)' ] ,
            'a reference'                  => [ "See [the rules][1].\n\n[1]: https://example.org/rules" ] ,
            'an address in angle brackets' => [ 'See <https://example.org> or <contact@example.org>.' ] ,
            'an address alone'             => [ 'See https://example.org or www.example.org.' ] ,
            'brackets that are not a link' => [ 'See [1] (below), [2]: it says more.' ] ,
            'a list of tasks'              => [ "- [x] done\n- [ ] to do" ] ,
        ] ;
    }

    /**
     * @return array<string,array{string,list<string>}>
     */
    public static function refused() :array
    {
        $html  = [ MarkdownThreat::HTML  ] ;
        $image = [ MarkdownThreat::IMAGE ] ;
        $link  = [ MarkdownThreat::LINK  ] ;

        return
        [
            'a script'                             => [ '<script>alert(1)</script>' , $html ] ,
            'a tag in capitals'                    => [ 'Hello <IMG SRC=x onerror=alert(1)>' , $html ] ,
            'a tag that is not closed'             => [ '<div onclick=alert(1)' , $html ] ,
            'a closing tag'                        => [ 'Hello </div>' , $html ] ,
            'a comment'                            => [ '<!-- hidden -->' , $html ] ,
            'an instruction'                       => [ '<?php ?>' , $html ] ,
            'a tag around an email'                => [ '<b title=a@example.org>' , $html ] ,
            'a tag beside an address'              => [ '<https://example.org><b>' , $html ] ,
            'a tag between backticks'              => [ '`<b>`' , $html ] ,
            'an image'                             => [ '![A logo](https://example.org/a.png)' , $image ] ,
            'an image by reference'                => [ "![A logo][1]\n\n[1]: https://example.org/a.png" , $image ] ,
            'a link that runs code'                => [ '[Click](javascript:alert(1))' , $link ] ,
            'a link that runs code, in capitals'   => [ '[Click](JavaScript:alert(1))' , $link ] ,
            'a link that runs code, on two lines'  => [ "[Click](\n\tjavascript:alert(1))" , $link ] ,
            'a link spelt with entities'           => [ '[Click](java&#115;cript:alert(1))' , $link ] ,
            'a link in angle brackets'             => [ '[Click](<javascript:alert(1)>)' , $link ] ,
            'a link to a file'                     => [ '[Click](data:text/plain,hello)' , $link ] ,
            'a link without a protection'          => [ '[Click](http://example.org)' , $link ] ,
            'a link without an address'            => [ '[Click]()' , $link ] ,
            'a link to a relative page'            => [ '[Click](page)' , $link ] ,
            'a site that looks like a page'        => [ '[Click](//example.org)' , $link ] ,
            'the same with a backslash'            => [ '[Click](/\example.org)' , $link ] ,
            'the second link'                      => [ '[One](https://example.org) [Two](javascript:alert(1))' , $link ] ,
            'a reference that runs code'           => [ "[Click][1]\n\n[1]: javascript:alert(1)" , $link ] ,
            'a reference on the next line'         => [ "[Click][1]\n\n[1]:\n  javascript:alert(1)" , $link ] ,
            'a reference in a quote'               => [ "> [Click][1]\n>\n> [1]: javascript:alert(1)" , $link ] ,
            'a reference in a list'                => [ "1. [Click]: javascript:alert(1)" , $link ] ,
            'a reference on two lines'             => [ "[Click\nhere]: javascript:alert(1)" , $link ] ,
            'a reference with an escape'           => [ '[Click\]]: javascript:alert(1)' , $link ] ,
            'a reference after a lone return'      => [ "Hello\r[1]: javascript:alert(1)" , $link ] ,
            'an address that runs code'            => [ '<javascript:alert(1)>' , $link ] ,
            'an address alone, not protected'      => [ 'See http://example.org' , $link ] ,
            'the same, behind a sign'              => [ 'See !http://example.org' , $link ] ,
            'the same, within another address'     => [ 'See https://example.org/?from=http://example.org' , $link ] ,
            'a link inside the address of another' => [ '](#a[Click](javascript:alert(1))' , $link ] ,
            'a link inside a reference'            => [ '[a]:#a[Click](javascript:alert(1))' , $link ] ,
            'a footnote'                           => [ "A word[^1].\n\n[^1]: The note." , $link ] ,
            'everything'                           => [ '<b>![](javascript:alert(1))</b>' , [ MarkdownThreat::HTML , MarkdownThreat::IMAGE , MarkdownThreat::LINK ] ] ,
            'everything, the other way round'      => [ '[a](page) ![](/a.png) <b>' , [ MarkdownThreat::HTML , MarkdownThreat::IMAGE , MarkdownThreat::LINK ] ] ,
        ] ;
    }

    /**
     * What is written around an image of the media library, or in its place.
     *
     * @return array<string,array{string,list<string>}>
     */
    public static function images() :array
    {
        $image = [ MarkdownThreat::IMAGE ] ;

        return
        [
            'an image'                              => [ '![The basket](/medias/100042)' , [] ] ,
            'two images on a line'                  => [ '![One](/medias/1) ![Two](/medias/2)' , [] ] ,
            'an image in a link'                    => [ '[![The basket](/medias/100042)](https://example.org)' , [] ] ,
            'an image behind an exclamation'        => [ 'Here !![The basket](/medias/100042)' , [] ] ,
            'an image without a description'        => [ '![](/medias/100042)' , $image ] ,
            'a description made of spaces'          => [ '![  ](/medias/100042)' , $image ] ,
            'a description on two lines'            => [ "![The\nbasket](/medias/100042)" , $image ] ,
            'a description with a bracket'          => [ '![The [basket]](/medias/100042)' , $image ] ,
            'a description with a backslash'        => [ '![The basket\\](/medias/100042)' , $image ] ,
            'a title'                               => [ '![The basket](/medias/100042 "Title")' , $image ] ,
            'a size'                                => [ '![The basket](/medias/100042?size=small)' , $image ] ,
            'a key that is not a number'            => [ '![The basket](/medias/../users)' , $image ] ,
            'another page of the application'       => [ '![The basket](/users/100042)' , $image ] ,
            'an address elsewhere'                  => [ '![The basket](https://example.org/medias/100042)' , $image ] ,
            'a site that looks like a page'         => [ '![The basket](//medias/100042)' , [ MarkdownThreat::IMAGE , MarkdownThreat::LINK ] ] ,
            'an image by reference'                 => [ "![The basket][1]\n\n[1]: /medias/100042" , $image ] ,
            'one that is taken, then one that is not' => [ '![One](/medias/1) ![Two](https://example.org/b.png)' , $image ] ,
            'one inside the description of another' => [ '![a ![b](/medias/1) c](https://example.org/a.png)' , $image ] ,
            'an image followed by another address'  => [ '!![b](/medias/1)[a](https://example.org/a.png)' , [] ] ,
            'an image beside HTML'                  => [ '<b>![The basket](/medias/100042)</b>' , [ MarkdownThreat::HTML ] ] ,
            'an image between the signs of HTML'    => [ '<![b](/medias/1)b>' , [ MarkdownThreat::HTML ] ] ,
            'an image that hides a link'            => [ '[Click](![b](/medias/1)javascript:alert(1))' , [ MarkdownThreat::LINK ] ] ,
        ] ;
    }

    /**
     * An image of the media library is taken when it is asked, any other one never.
     *
     * @param string       $markdown
     * @param list<string> $threats
     *
     * @return void
     */
    #[DataProvider( 'images' )]
    public function testAnImageOfTheMediaLibraryIsTakenWhenAsked( string $markdown , array $threats ) :void
    {
        $this->assertSame( $threats , getMarkdownThreats( $markdown , medias : true ) ) ;
        $this->assertContains( MarkdownThreat::IMAGE , getMarkdownThreats( $markdown ) ) ;
    }

    /**
     * @param string $markdown
     *
     * @return void
     */
    #[DataProvider( 'taken' )]
    public function testWhatIsTaken( string $markdown ) :void
    {
        $this->assertSame( [] , getMarkdownThreats( $markdown ) ) ;
    }

    /**
     * @param string       $markdown
     * @param list<string> $threats
     *
     * @return void
     */
    #[DataProvider( 'refused' )]
    public function testWhatIsRefused( string $markdown , array $threats ) :void
    {
        $this->assertSame( $threats , getMarkdownThreats( $markdown ) ) ;
    }

    /**
     * A whole text, with a title, a list, a quote and a table.
     *
     * @return void
     */
    public function testAWholeTextIsTaken() :void
    {
        $this->assertSame( [] , getMarkdownThreats( <<<'MARKDOWN'
        # Your data in the application

        **Who keeps it ?** Your company. *It is never sold.*

        | What              | How long |
        |-------------------|----------|
        | Your sessions     | 90 days  |
        | Your activities   | < 1 year |

        1. Read [your rights](https://example.org/rights).
        2. Write to <privacy@example.org>.

        > A question ? See [the page](/help).
        MARKDOWN ) ) ;
    }

    /**
     * 🔑 A long text made to slow the reading down is read at once.
     *
     * @return void
     */
    public function testALongTextIsReadAtOnce() :void
    {
        $start = hrtime( true ) ;

        foreach( [ '[' , '[a' , "[\n" , '](' , '<a:' , '\\[' , '[\\' , '- ' , '> [' , '![' , '![a' , '![a](/medias/1' ] as $piece )
        {
            getMarkdownThreats( str_repeat( $piece , intdiv( 100_000 , strlen( $piece ) ) ) , medias : true ) ;
        }

        $this->assertLessThan( 2.0 , ( hrtime( true ) - $start ) / 1e9 ) ;
    }
}
