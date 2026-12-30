<?php

namespace tests\oihana\api\helpers\markdown ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\markdown\getMarkdownSteps ;

/**
 * The steps of a text in Markdown.
 *
 * @package tests\oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\markdown\getMarkdownSteps' )]
final class GetMarkdownStepsTest extends TestCase
{
    public function testATextIsCutAtItsHeadings() :void
    {
        $markdown = <<<'MARKDOWN'
        Deux minutes suffisent.

        ## 1. Ouvrez le **panier** ##

        1. Choisissez le client
        2. Touchez [Créer](#create)
           - [x] puis attendez

        > ![Le panier](/medias/100042)

        ---

        ### Un prix, si besoin
        | Article | Prix |
        |:--|--:|
        | Chevron | 10 |

        [rules]: https://example.org/rules
        ## 3. Vide
        MARKDOWN ;

        $expected =
        [
            [ null                   , 'Deux minutes suffisent.'                                      ] ,
            [ '1. Ouvrez le panier'  , 'Choisissez le client Touchez Créer puis attendez Le panier'   ] ,
            [ 'Un prix, si besoin'   , 'Article Prix Chevron 10'                                      ] ,
            [ '3. Vide'              , ''                                                             ] ,
        ] ;

        $this->assertSame( $expected , array_map( array_values( ... ) , getMarkdownSteps( $markdown ) ) ) ;
        $this->assertSame( $expected , array_map( array_values( ... ) , getMarkdownSteps( str_replace( "\n" , "\r\n" , $markdown ) ) ) ) ;
    }

    public function testAnUnderlinedParagraphIsAHeading() :void
    {
        $this->assertSame
        (
            [ [ null , 'Avant' ] , [ 'Le devis' , 'Il part.' ] , [ 'La suite' , 'Fin' ] ] ,
            array_map( array_values( ... ) , getMarkdownSteps( "Avant\n\nLe devis\n===\nIl part.\n\nLa suite\n---\nFin" ) )
        ) ;
        $this->assertSame( [ [ null , 'un deux' ] ] , array_map( array_values( ... ) , getMarkdownSteps( "- un\n---\ndeux" ) ) ) ;
    }

    public function testNothingIsASignInABlockOfCode() :void
    {
        $this->assertSame
        (
            [ [ 'Un' , '# pas un titre **a** [b](c) `d` fin' ] ] ,
            array_map( array_values( ... ) , getMarkdownSteps( "# Un\n```php\n# pas un titre **a**\n[b](c) `d`\n```\nfin" ) )
        ) ;
    }

    public function testATextThatShowsNothingHasNoStep() :void
    {
        $this->assertSame( [] , getMarkdownSteps( '' ) ) ;
        $this->assertSame( [] , getMarkdownSteps( "\n***\n" ) ) ;
        $this->assertSame( [ [ null , '#panier' ] ] , array_map( array_values( ... ) , getMarkdownSteps( '#panier' ) ) ) ;
    }
}
