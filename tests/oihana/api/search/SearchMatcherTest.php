<?php

namespace tests\oihana\api\search ;

use oihana\api\search\SearchMatch ;
use oihana\api\search\SearchMatcher ;
use oihana\api\search\SearchQuestion ;
use oihana\arango\models\enums\Search ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\help\HelpModel ;

/**
 * Where the words of a question are in a text.
 *
 * @package tests\oihana\api\search
 * @author  Marc Alcaraz
 */
#[CoversClass( SearchMatch::class )]
#[CoversClass( SearchMatcher::class )]
final class SearchMatcherTest extends TestCase
{
    /**
     * The Analyzers of two languages.
     */
    private const array ANALYZERS =
    [
        'fr' => [ Search::ANALYZER => 'text_fr' , Search::EXACT => 'words'    ] ,
        'en' => [ Search::ANALYZER => 'text_en' , Search::EXACT => 'words_en' ] ,
    ] ;

    public function testTheStepThatHoldsTheMostWordsWins() :void
    {
        $markdown = "Le devis, le devis.\n\n## 1. Le client\n\nSon devis.\n\n## 2. Le prix\n\nLe devis du client, le devis." ;

        $this->assertSame( [ '1. Le client' , 'Son devis.' , [ 'devis' ] ] , self::shown( $this->find( [ 'client' , 'devis' , 'zz' ] , "## 1. Le client\n\nSon devis.\n\n## 2.\n\nLe devis, le devis." ) ) ) ;
        $this->assertSame( [ '2. Le prix' , 'Le devis du client, le devis.' , [ 'devis' , 'client' , 'devis' ] ] , self::shown( $this->find( [ 'client' , 'devis' ] , $markdown ) ) ) ;
        $this->assertSame( [ null , 'Le devis, le devis.' , [ 'devis' , 'devis' ] ] , self::shown( $this->find( [ 'devis' ] , $markdown ) ) ) ;
    }

    public function testAWordOfTheHeadingAloneHasNoMark() :void
    {
        $this->assertSame( [ '2. Le prix' , 'Rien ici.' , [] ] , self::shown( $this->find( [ 'prix' ] , "Avant\n\n## 2. Le prix\n\nRien ici." ) ) ) ;
        $this->assertSame( [ 'Le prix' , '' , [] ] , self::shown( $this->find( [ 'prix' ] , '# Le prix' ) ) ) ;
    }

    public function testNothingIsFoundInAContentWithoutTheWords() :void
    {
        $this->assertNull( $this->find( [ 'zanzibar' ] , 'Voir [ici](#zanzibar)' ) ) ;
        $this->assertNull( $this->find( [ 'zanzibar' ] , '' ) ) ;
    }

    public function testALongTextIsCutAroundTheWordsWithoutCuttingOne() :void
    {
        $before = str_repeat( 'avant ' , 100 ) ;
        $after  = str_repeat( ' après' , 100 ) ;

        [ , $text , $marks ] = self::shown( $this->find( [ 'offre' , 'prix' ] , 'Le prix. ' . $before . "l'offre au prix" . $after ) ) ;

        $this->assertSame( [ 'offre' , 'prix' ] , $marks ) ;
        $this->assertMatchesRegularExpression( "~^… (avant )+l'offre au prix( après)+ …\$~u" , $text ) ;
        $this->assertLessThanOrEqual( SearchMatcher::EXTRACT + 4 , mb_strlen( $text ) ) ;
        $this->assertGreaterThan( SearchMatcher::EXTRACT - 20 , mb_strlen( $text ) ) ;

        $this->assertStringStartsWith( 'Un prix' , self::shown( $this->find( [ 'prix' ] , 'Un prix' . $after ) )[ 1 ] ) ;
        $this->assertStringEndsWith( 'avant prix' , self::shown( $this->find( [ 'prix' ] , $before . 'prix' ) )[ 1 ] ) ;
    }

    public function testAWordLongerThanAnExtractIsShownWhole() :void
    {
        $word = str_repeat( 'long' , 60 ) ;

        $this->assertSame( [ $word ] , self::shown( $this->find( [ $word ] , str_repeat( 'avant ' , 50 ) . $word . ' après' ) )[ 2 ] ) ;
    }

    public function testTheMarksAreCountedAsJavaScriptDoes() :void
    {
        $match = $this->find( [ 'prix' ] , '😀 é prix' ) ;

        $this->assertSame( [ [ 5 , 9 ] ] , $match?->marks ) ;
    }

    public function testATypoAndAPartOfAWordAreForgivenAsTheSearchDoes() :void
    {
        $model = new HelpModel() ;

        new SearchMatcher( $model , self::ANALYZERS )->match
        (
            new SearchQuestion( [ 'ab' , 'prix' , 'panier' , 'plan2030' ] ) ,
            [ 'a' => [ [ 'en' , '2030 text Text' ] ] ]
        ) ;

        $this->assertSame( [ false , true , true , true   ] , array_column( $model->asked[ 'asked' ] , 'part' ) ) ;
        $this->assertSame( [ false , false , true , false ] , array_column( $model->asked[ 'asked' ] , 'typo' ) ) ;
        $this->assertSame( [ '2030' , 'text' ] , $model->asked[ 'words' ] ) ;
        $this->assertSame( [ 'text_en' , 'words_en' ] , [ $model->asked[ 'analyzer' ] , $model->asked[ 'exact' ] ] ) ;
    }

    public function testOfTwoContentsAsGoodTheFirstIsKept() :void
    {
        $matches = $this->matcher()->match( new SearchQuestion( [ 'prix' ] ) ,
        [
            'a' => [ [ 'fr' , '# Un' . "\n\nprix" ] , [ 'en' , '# Deux' . "\n\nprix" ] ] ,
            'b' => [ [ 'fr' , 'rien' ] , [ 'en' , 'prix' ] ] ,
            'c' => [ [ 'fr' , 'rien' ] ] ,
        ]) ;

        $this->assertSame( [ 'a' , 'b' ] , array_keys( $matches ) ) ;
        $this->assertSame( 'Un' , $matches[ 'a' ]->heading ) ;
    }

    /**
     * Finds some words in a content.
     *
     * @param list<string> $words
     */
    private function find( array $words , string $markdown ) :?SearchMatch
    {
        return $this->matcher()->match( new SearchQuestion( $words ) , [ 'text' => [ [ 'fr' , $markdown ] ] ] )[ 'text' ] ?? null ;
    }

    private function matcher() :SearchMatcher
    {
        return new SearchMatcher( new HelpModel() , self::ANALYZERS ) ;
    }

    /**
     * Returns the heading, the extract, and the words its marks show.
     *
     * @return array{string|null, string, list<string>}
     */
    private static function shown( ?SearchMatch $match ) :array
    {
        self::assertNotNull( $match ) ;

        $text = mb_convert_encoding( $match->text , 'UTF-16LE' , 'UTF-8' ) ;
        $said = static fn( array $mark ) :string => mb_convert_encoding( substr( $text , 2 * $mark[ 0 ] , 2 * ( $mark[ 1 ] - $mark[ 0 ] ) ) , 'UTF-8' , 'UTF-16LE' ) ;

        return [ $match->heading , $match->text , array_map( $said , $match->marks ) ] ;
    }
}
