<?php

namespace tests\oihana\api\search ;

use oihana\api\search\SearchQuestion ;
use oihana\exceptions\http\Error400 ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * What is kept of a question.
 *
 * @package tests\oihana\api\search
 * @author  Marc Alcaraz
 */
#[CoversClass( SearchQuestion::class )]
final class SearchQuestionTest extends TestCase
{
    /**
     * @return array<string, array{string|null, list<string>, list<string>}>
     */
    public static function questions() :array
    {
        return
        [
            'nothing'                              => [ null                         , [ 'fr' ] , []                         ] ,
            'signs'                                => [ ' ?! , '                     , [ 'fr' ] , []                         ] ,
            'a whole question'                     => [ 'Comment faire un devis ?'   , [ 'fr' ] , [ 'devis' ]                ] ,
            'an apostrophe, straight'              => [ "annuler l'offre"            , [ 'fr' ] , [ 'annuler' , 'offre' ]    ] ,
            'an apostrophe, curly'                 => [ 'annuler l’offre'            , [ 'fr' ] , [ 'annuler' , 'offre' ]    ] ,
            'a comma and a hyphen'                 => [ 'rendez-vous,client'         , [ 'fr' ] , [ 'rendez' , 'client' ]    ] ,
            'the same word twice'                  => [ 'Devis devis DEVIS'          , [ 'fr' ] , [ 'devis' ]                ] ,
            'an accent'                            => [ 'Où créer'                   , [ 'fr' ] , [ 'créer' ]                ] ,
            'a word that may become a small one'   => [ 'devis comm'                 , [ 'fr' ] , [ 'devis' ]                ] ,
            'the same, once it is finished'        => [ 'devis comm '                , [ 'fr' ] , [ 'devis' , 'comm' ]       ] ,
            'the same, that is not the last one'   => [ 'comm devis'                 , [ 'fr' ] , [ 'comm' , 'devis' ]       ] ,
            'small words only'                     => [ 'comment fai'                , [ 'fr' ] , []                         ] ,
            'a small word of another language'     => [ 'comment'                    , [ 'en' ] , [ 'comment' ]              ] ,
            'several languages'                    => [ 'how comment quote'          , [ 'fr' , 'en' ] , [ 'quote' ]         ] ,
            'a language without small words'       => [ 'wie macht man'              , [ 'de' ] , [ 'wie' , 'macht' , 'man' ] ] ,
            'a number'                             => [ 'plan 2030'                  , [ 'fr' ] , [ 'plan' , '2030' ]        ] ,
        ] ;
    }

    /**
     * @param list<string> $languages
     * @param list<string> $expected
     */
    #[DataProvider( 'questions' )]
    public function testOnlyTheWordsThatMatterAreKept( ?string $search , array $languages , array $expected ) :void
    {
        $question = SearchQuestion::of( $search , $languages ) ;

        $this->assertSame( $expected , $question->words ) ;
        $this->assertSame( $expected === [] , $question->isEmpty() ) ;
    }

    public function testAQuestionHasALimitInCharacters() :void
    {
        $this->assertCount( 1 , SearchQuestion::of( str_repeat( 'é' , SearchQuestion::MAX_LENGTH ) , [ 'fr' ] )->words ) ;

        $this->expectException( Error400::class ) ;

        SearchQuestion::of( str_repeat( 'é' , SearchQuestion::MAX_LENGTH + 1 ) , [ 'fr' ] ) ;
    }
}
