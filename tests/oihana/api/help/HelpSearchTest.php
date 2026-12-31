<?php

namespace tests\oihana\api\help ;

use InvalidArgumentException ;

use oihana\api\help\HelpSearch ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\Search ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * What the guides keep to be searched, and where they are.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpSearch::class )]
final class HelpSearchTest extends TestCase
{
    /**
     * The Analyzers of two languages.
     */
    public const array ANALYZERS =
    [
        'fr' => [ Search::ANALYZER => 'text_fr' , Search::EXACT => 'words'    ] ,
        'en' => [ Search::ANALYZER => 'text_en' , Search::EXACT => 'words_en' ] ,
    ] ;

    /**
     * What a guide says.
     */
    private const array SAID =
    [
        'alternateName' => [ 'fr' => "L'offre, en bref" ] ,
        'keywords'      => [ 'fr' => [ 'Prix' , 'remise 10%' ] ] ,
        'text'          => [ 'fr' => "Avant.\n\n## 1. Le **panier**\n\nTouchez [Créer](#create-quote)." ] ,
    ] ;

    protected function setUp() :void
    {
        $this->search = new HelpSearch( self::ANALYZERS , 'autocomplete' ) ;
    }

    /**
     * The search.
     */
    private HelpSearch $search ;

    public function testWhatIsKeptIsWhatIsShown() :void
    {
        $french = [ 'alternateName' => 'L offre en bref' , 'keywords' => 'Prix remise 10' , 'heading' => '1 Le panier' , 'text' => 'Avant Touchez Créer' ] ;

        $this->assertSame( [ HelpSearch::DRAFT => [ 'fr' => $french ] ] , $this->search->drafted( self::SAID ) ) ;
        $this->assertSame( [ HelpSearch::DRAFT => null ] , $this->search->drafted( null ) ) ;
        $this->assertSame( [ HelpSearch::DRAFT => [] ] , $this->search->drafted( [ 'text' => null ] ) ) ;
        $this->assertSame( [ HelpSearch::ONLINE => null ] , $this->search->withdrawn() ) ;

        $this->assertSame
        (
            [ HelpSearch::ONLINE => [ 'fr' => $french , 'fallback' => [ 'en' => $french ] ] , HelpSearch::PUBLISHED => [ 'fr' => $french ] ] ,
            $this->search->published( self::SAID )
        ) ;
    }

    public function testATranslatedGuideIsNotSearchedInAnotherLanguage() :void
    {
        $online = $this->search->published( [ 'alternateName' => (object) [ 'fr' => 'Devis' , 'en' => 'Quote' ] ] )[ HelpSearch::ONLINE ] ;

        $this->assertSame( [ 'fr' => [ 'alternateName' => 'Devis' ] , 'en' => [ 'alternateName' => 'Quote' ] ] , $online ) ;
        $this->assertSame( [ 'en' => [ 'alternateName' => 'Quote' ] ] , $this->search->published( [ 'alternateName' => [ 'en' => 'Quote' ] ] )[ HelpSearch::ONLINE ] ) ;
    }

    public function testTheViewOfTheReadersHoldsWhatIsOnlineAndNothingElse() :void
    {
        $view = $this->search->model( 'online' )[ AQL::VIEW ] ;

        $this->assertSame( 'online' , $view[ Search::NAME ] ) ;
        $this->assertCount( 15 , $view[ Search::FIELDS ] ) ;

        foreach( $view[ Search::FIELDS ] as $path => $options )
        {
            $this->assertStringStartsWith( HelpSearch::ONLINE . '.' , $path ) ;
            $this->assertContains( $options[ Search::LANG ] , [ 'fr' , 'en' ] ) ;
        }

        $fallback = $view[ Search::FIELDS ][ 'searchOnline.fallback.en.alternateName' ] ;

        $this->assertSame( [ 'text_fr' , 5 , 'words' , 'en' ] , [ $fallback[ Search::ANALYZER ] , $fallback[ Search::BOOST ] , $fallback[ Search::EXACT ] , $fallback[ Search::LANG ] ] ) ;
        $this->assertSame( 'text_en' , $view[ Search::FIELDS ][ 'searchOnline.en.text' ][ Search::ANALYZER ] ) ;
    }

    public function testWhoWritesSearchesTheDraftsInEveryLanguage() :void
    {
        $fields = $this->search->model( 'all' , manage : true )[ AQL::VIEW ][ Search::FIELDS ] ;

        $this->assertCount( 20 , $fields ) ;
        $this->assertArrayHasKey( 'searchDraft.en.heading' , $fields ) ;
        $this->assertArrayHasKey( 'searchPublished.fr.keywords' , $fields ) ;

        foreach( $fields as $options )
        {
            $this->assertArrayNotHasKey( Search::LANG , $options ) ;
        }
    }

    public function testTheStateOfAGuideIsForWhoWritesOnly() :void
    {
        $readers = $this->search->model( 'online' ) ;
        $writers = $this->search->model( 'all' , manage : true ) ;

        $this->assertSame( [ 'about' , 'places' , 'restricted' ] , array_keys( $readers[ AQL::FILTERS ] ) ) ;
        $this->assertSame( [ 'about' , 'places' ] , array_keys( $readers[ AQL::FACETS  ] ) ) ;

        $this->assertEqualsCanonicalizing( [ 'about' , 'buttons' , 'places' , 'restricted' , 'modifiedBy' , 'outdated' , 'pending' , 'status' , 'inLanguage' , 'modified' ] , array_keys( $writers[ AQL::FILTERS ] ) ) ;
        $this->assertEqualsCanonicalizing( [ 'about' , 'buttons' , 'places' , 'outdated' , 'pending' , 'status' , 'inLanguage' ] , array_keys( $writers[ AQL::FACETS ] ) ) ;
    }

    public function testAGuideBeingCorrectedIsFilteredAndCounted() :void
    {
        $writers = $this->search->model( 'all' , manage : true ) ;
        $filter  = $writers[ AQL::FILTERS ][ 'pending' ] ;
        $binds   = [] ;
        $pending = $writers[ AQL::FACETS ][ 'pending' ][ Facet::EXPRESSION ]( $binds , 'g' ) ;

        $this->assertMatchesRegularExpression( '~^\(g\.draft != null && g\.status == [\'"].+Published[\'"]\)$~' , $pending ) ;
        $this->assertSame( $pending , $filter( [ 'key' => 'pending' , 'val' => true ] , $binds , 'g' ) ) ;
        $this->assertSame( $pending , $filter( [ 'key' => 'pending' , 'op' => 'ne' , 'val' => false ] , $binds , 'g' ) ) ;

        foreach( [ [ 'val' => false ] , [ 'op' => 'ne' , 'val' => true ] ] as $init )
        {
            $this->assertStringStartsWith( '!' , $filter( [ 'key' => 'pending' , ...$init ] , $binds , 'g' ) ) ;
        }

        foreach( [ [] , [ 'val' => 'true' ] , [ 'op' => 'in' , 'val' => [ true ] ] , [ 'op' => 'gt' , 'val' => true ] , [ 'op' => 'in' , 'val' => true ] ] as $init )
        {
            try
            {
                $filter( [ 'key' => 'pending' , ...$init ] , $binds , 'g' ) ;
                $this->fail( json_encode( $init ) ) ;
            }
            catch( RequestValidationException $exception )
            {
                $this->assertStringContainsString( 'pending' , $exception->getMessage() ) ;
            }
        }
    }

    public function testAGuideForSomeReadersIsFilteredByAnyReader() :void
    {
        foreach( [ false , true ] as $manage )
        {
            $filter = $this->search->model( 'view' , $manage )[ AQL::FILTERS ][ 'restricted' ] ;
            $binds  = [] ;

            $this->assertSame( '(g.restricted == true)' , $filter( [ 'key' => 'restricted' , 'val' => true ] , $binds , 'g' ) ) ;
            $this->assertSame( '(g.restricted == true)' , $filter( [ 'key' => 'restricted' , 'op' => 'ne' , 'val' => false ] , $binds , 'g' ) ) ;

            // A guide written before the field is one of those that are for everybody.
            $this->assertSame( '!(g.restricted == true)' , str_replace( ' (' , '(' , $filter( [ 'key' => 'restricted' , 'val' => false ] , $binds , 'g' ) ) ) ;
            $this->assertSame( [] , $binds ) ;

            try
            {
                $filter( [ 'key' => 'restricted' , 'val' => 'true' ] , $binds , 'g' ) ;
                $this->fail( 'A text was taken.' ) ;
            }
            catch( RequestValidationException $exception )
            {
                $this->assertStringContainsString( 'restricted' , $exception->getMessage() ) ;
            }
        }
    }

    public function testAReaderSearchesInTheirLanguageOrInTheFirstOne() :void
    {
        $this->assertSame( [ 'fr' , 'en' ] , $this->search->languages ) ;
        $this->assertSame( [ 'en' , 'fr' , 'fr' ] , [ $this->search->languageOf( 'en' ) , $this->search->languageOf( 'de' ) , $this->search->languageOf( null ) ] ) ;
    }

    public function testAMissingAnalyzerIsRefused() :void
    {
        foreach( [ [ [] , 'parts' ] , [ self::ANALYZERS , '' ] , [ [ 'fr' => [ Search::ANALYZER => 'text_fr' ] ] , 'parts' ] ] as [ $analyzers , $parts ] )
        {
            try
            {
                new HelpSearch( $analyzers , $parts ) ;
                $this->fail( 'taken' ) ;
            }
            catch( InvalidArgumentException $exception )
            {
                $this->assertStringContainsString( 'Analyzer' , $exception->getMessage() ) ;
            }
        }
    }
}
