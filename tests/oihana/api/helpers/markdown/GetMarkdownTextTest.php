<?php

namespace tests\oihana\api\helpers\markdown ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\markdown\getMarkdownText ;

/**
 * What a piece of Markdown shows.
 *
 * @package tests\oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\markdown\getMarkdownText' )]
final class GetMarkdownTextTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function texts() :array
    {
        return
        [
            'a text'                    => [ 'Ouvrez le panier.'                                       , 'Ouvrez le panier.'             ] ,
            'nothing'                   => [ " \n "                                                    , ''                              ] ,
            'a link'                    => [ 'Touchez [Créer le devis](#bouton-basket.createQuote).'   , 'Touchez Créer le devis.'       ] ,
            'a link with a title'       => [ '[Aide](https://example.org/a_(b) "Le titre") ici'        , 'Aide ici'                      ] ,
            'a bold link'               => [ '**[Créer](/quotes)**'                                    , 'Créer'                         ] ,
            'a link by its name'        => [ 'Voir [les règles][rules] et [la suite]'                  , 'Voir les règles et la suite'   ] ,
            'an image'                  => [ 'Ici![Le panier](/medias/100042)'                         , 'Ici Le panier'                 ] ,
            'an image in a link'        => [ '[![Le panier](/medias/1)](/basket)'                      , 'Le panier'                     ] ,
            'an address alone'          => [ 'Voir https://example.org/prix-devis puis <https://x.org>' , 'Voir puis'                    ] ,
            'a link shown as its address' => [ '[https://example.org](https://example.org) ici'        , 'ici'                           ] ,
            'an email'                  => [ '<aide@example.org> ou contact@example.org'               , 'aide@example.org ou contact@example.org' ] ,
            'bold, italic, both'        => [ '**a** *b* __c__ _d_ ***e*** ~~f~~'                       , 'a b c d e f'                   ] ,
            'one in the other'          => [ '**gras *et italique* ici**'                              , 'gras et italique ici'          ] ,
            'signs that are no style'   => [ '2 * 3 et 4 * 5, plan_v2_final'                           , '2 * 3 et 4 * 5, plan_v2_final' ] ,
            'code'                      => [ 'Tapez `a*b*c` ou ``x`y``'                                , 'Tapez a*b*c ou x`y'            ] ,
            'an address in code'        => [ '`[a](b)`'                                                , '[a](b)'                        ] ,
            'a backslash'               => [ '\*pas gras\* \`a\` 1\. C:\dossier'                       , '*pas gras* `a` 1. C:\dossier'  ] ,
            'an entity'                 => [ 'Achats &amp; ventes &eacute;'                            , 'Achats & ventes é'             ] ,
            'several lines'             => [ "un\\\ndeux  \ntrois"                                     , 'un deux trois'                 ] ,
        ] ;
    }

    #[DataProvider( 'texts' )]
    public function testOnlyWhatIsShownStays( string $markdown , string $expected ) :void
    {
        $this->assertSame( $expected , getMarkdownText( $markdown ) ) ;
    }

    public function testALongTextIsReadAtOnce() :void
    {
        $start = hrtime( true ) ;

        foreach( [ '**' , '[' , '![' , '`' , '_a ' , '[a](' , '~~' , '\\' ] as $sign )
        {
            getMarkdownText( str_repeat( $sign , intdiv( 100_000 , strlen( $sign ) ) ) ) ;
        }

        $this->assertLessThan( 5 , ( hrtime( true ) - $start ) / 1e9 ) ;
    }
}
