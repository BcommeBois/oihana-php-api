<?php

namespace tests\oihana\api\help ;

use oihana\api\help\HelpPage ;
use oihana\api\help\HelpReader ;
use oihana\api\help\HelpSearch ;
use oihana\exceptions\http\Error400 ;
use oihana\exceptions\http\Error404 ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;

/**
 * What is read of the help guides, by their readers and by those who write them.
 *
 * `basket` is online and being corrected, `quotes` is online, `videos` was taken offline, `new` was never published.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpPage::class )]
#[CoversClass( HelpReader::class )]
final class HelpReaderTest extends TestCase
{
    /**
     * What keeps the guides that are for everybody.
     */
    private const string OPEN = '(doc.restricted != true && LENGTH(doc.profiles) == 0 && LENGTH(doc.roles) == 0 && LENGTH(doc.users) == 0)' ;

    protected function setUp() :void
    {
        $media   = [ '_key' => 'media'   , 'position' => 2 , 'alternateName' => [ 'fr' => 'Médias' ] ] ;
        $selling = [ '_key' => 'selling' , 'position' => 1 , 'alternateName' => [ 'fr' => 'Vendre' , 'en' => 'Selling' ] ] ;
        $draft   = [ 'alternateName' => [ 'fr' => 'Le panier corrigé' ] , 'text' => [ 'fr' => 'Corrigé' ] , 'author' => 'marie' , 'modified' => '2030-01-02T00:00:00.000Z' ] ;

        $guides = static fn() :HelpModel => new HelpModel
        (
            [
                'videos' => self::guide( 'videos' , 'media'   , 1 , HelpGuideStatus::UNPUBLISHED ) ,
                'quotes' => self::guide( 'quotes' , 'selling' , 2 , HelpGuideStatus::PUBLISHED   ) ,
                'basket' => self::guide( 'basket' , 'selling' , 1 , HelpGuideStatus::PUBLISHED , $draft ) ,
                'lost'   => self::guide( 'lost'   , 'gone'    , 1 , HelpGuideStatus::PUBLISHED   ) ,
                'new'    => [ '_key' => 'new' , 'name' => 'new' , 'about' => 'media' , 'status' => HelpGuideStatus::DRAFT , 'draft' => $draft ] ,
            ] ,
            [ 'media' => $media , 'selling' => $selling ]
        ) ;

        $this->online = $guides() ;
        $this->guides = $guides() ;
        $this->reader = new HelpReader
        (
            $this->guides ,
            new HelpModel
            ([
                '1' => [ '_key' => '1' , 'isPartOf' => 'basket' , 'datePublished' => '2030-01-01T00:00:00Z' , 'text' => [ 'fr' => 'Avant' ] ] ,
                '2' => [ '_key' => '2' , 'isPartOf' => 'basket' , 'datePublished' => '2030-01-02T00:00:00Z' , 'text' => [ 'fr' => 'Panier' , 'en' => 'Basket' ] ] ,
                '3' => [ '_key' => '3' , 'isPartOf' => 'quotes' , 'datePublished' => '2030-01-03T00:00:00Z' , 'text' => [ 'fr' => 'Devis' ] ] ,
            ]) ,
            'users.model' ,
            'fr' ,
            search : new HelpSearch( HelpSearchTest::ANALYZERS , 'parts' ) ,
            online : $this->online
        ) ;
    }

    /**
     * The guides, for who writes them.
     */
    private HelpModel $guides ;

    /**
     * The guides, for their readers.
     */
    private HelpModel $online ;

    /**
     * The reader.
     */
    private HelpReader $reader ;

    public function testAReaderFindsWhatIsOnlineAndIsToldNothingElse() :void
    {
        $guides = $this->reader->guides() ;

        $this->assertSame( [ 'basket' , 'quotes' , 'lost' ] , array_column( $guides , '_key' ) ) ;

        foreach( [ $guides[ 0 ] , $this->reader->guide( 'basket' ) ] as $guide )
        {
            foreach( [ 'buttons' , 'draft' , 'keywords' , 'modified' , 'modifiedBy' , 'pending' , 'publishedBy' , 'status' ] as $hidden )
            {
                $this->assertObjectNotHasProperty( $hidden , $guide ) ;
            }
        }

        $this->assertObjectNotHasProperty( 'text' , $guides[ 0 ] ) ;
        $this->assertSame( [ 'fr' => 'Contenu basket' , 'en' => 'Content basket' ] , $this->reader->guide( 'basket' )->text ) ;

        foreach( [ 'videos' , 'new' , 'unknown' ] as $name )
        {
            $this->assertNotFound( fn() => $this->reader->guide( $name ) ) ;
        }
    }

    public function testWhoWritesFindsEverything() :void
    {
        $guides = $this->reader->guides( manage : true ) ;

        $this->assertSame( [ 'basket' , 'quotes' , 'videos' , 'new' , 'lost' ] , array_column( $guides , '_key' ) ) ;
        $this->assertSame( [ true , false , false , false , false ] , array_column( $guides , 'pending' ) ) ;
        $this->assertSame( [ 'fr' => 'Le panier corrigé' ] , $guides[ 0 ]->draft[ 'alternateName' ] ) ;
        $this->assertArrayNotHasKey( 'text' , $guides[ 0 ]->draft ) ;
        $this->assertNull( $guides[ 1 ]->draft ) ;
        $this->assertSame( [ 'basket.add' ] , $guides[ 0 ]->buttons ) ;
        $this->assertSame( [ 'basket.add' ] , $this->reader->guide( 'basket' , manage : true )->buttons ) ;
        $this->assertSame( 'new' , $this->reader->guide( 'new' , manage : true )->name ) ;
        $this->assertSame( [ 'videos' , 'new' ] , array_column( $this->reader->guides( manage : true , about : 'media' ) , '_key' ) ) ;
    }

    public function testOneLanguageIsReadWhenItIsAsked() :void
    {
        $guide = $this->reader->guide( 'basket' , manage : true , language : 'en' ) ;

        $this->assertSame( [ 'Title basket' , 'Content basket' , [ 'cart' ] , 'Selling' ] , [ $guide->alternateName , $guide->text , $guide->keywords , $guide->about[ 'alternateName' ] ] ) ;
        $this->assertSame( 'Le panier corrigé' , $guide->draft[ 'alternateName' ] ) ; // not translated yet

        $this->assertSame( 'Médias' , $this->reader->guide( 'new' , true , 'en' )->about[ 'alternateName' ] ) ;
        $this->assertSame( 'gone' , $this->reader->guide( 'lost' , language : 'en' )->about ) ;
    }

    public function testTheDraftIsReadWithWhatItSays() :void
    {
        $draft = $this->reader->draft( 'basket' ) ;

        $this->assertSame( [ [ 'fr' => 'Corrigé' ] , 'marie' , '2030-01-02T00:00:00.000Z' ] , [ $draft->text , $draft->author , $draft->modified ] ) ;
        $this->assertSame( 'Corrigé' , $this->reader->draft( 'basket' , 'en' )->text ) ;

        $this->assertNotFound( fn() => $this->reader->draft( 'quotes'  ) ) ;
        $this->assertNotFound( fn() => $this->reader->draft( 'unknown' ) ) ;
    }

    public function testTheFormerContentsAreReadTheLastOneFirst() :void
    {
        $revisions = $this->reader->revisions( 'basket' ) ;

        $this->assertSame( [ '2' , '1' ] , array_column( $revisions , '_key' ) ) ;
        $this->assertObjectNotHasProperty( 'text' , $revisions[ 0 ] ) ;
        $this->assertSame( [] , $this->reader->revisions( 'new' ) ) ;
        $this->assertSame( [ 'fr' => 'Avant' ] , $this->reader->revision( 'basket' , '1' )->text ) ;
        $this->assertSame( 'Basket' , $this->reader->revision( 'basket' , '2' , 'en' )->text ) ;

        $this->assertNotFound( fn() => $this->reader->revisions( 'unknown' ) ) ;
        $this->assertNotFound( fn() => $this->reader->revision( 'basket' , '3' ) ) ; // that of another guide
        $this->assertNotFound( fn() => $this->reader->revision( 'basket' , '9' ) ) ;
    }

    // =========================================================================
    // The pages, the search
    // =========================================================================

    public function testWithoutASearchThePageHoldsEveryGuideByPlace() :void
    {
        $page = $this->reader->page() ;

        $this->assertSame( [ [ 'basket' , 'quotes' , 'lost' ] , 3 , null ] , [ self::names( $page ) , $page->total , $page->facets ] ) ;
        $this->assertObjectNotHasProperty( 'match' , $page->guides[ 0 ] ) ;
        $this->assertObjectNotHasProperty( 'status' , $page->guides[ 0 ] ) ;
        $this->assertSame( [ 'basket' , 'quotes' , 'lost' ] , self::names( $this->reader->page( [ 'search' => 'comment faire' ] ) ) ) ;
        $this->assertNull( $this->online->asked[ 'search' ] ) ;

        $page = $this->reader->page( [ 'limit' => 1 , 'offset' => 1 ] ) ;

        $this->assertSame( [ [ 'quotes' ] , 3 ] , [ self::names( $page ) , $page->total ] ) ;
        $this->assertSame( [ [] , 3 ] , [ $this->reader->page( [ 'offset' => 9 ] )->guides , $this->reader->page( [ 'offset' => 9 ] )->total ] ) ;
    }

    public function testASearchGivesTheBestFirstWithThePlaceOfTheWords() :void
    {
        $this->online->found = [ 'videos' , 'quotes' , 'new' , 'basket' ] ; // as if the View were late : what is not online is left out
        $page                = $this->reader->page( [ 'search' => 'Comment ouvrir quotes ?' ] ) ;

        $this->assertSame( [ [ 'quotes' , 'basket' ] , 2 ] , [ self::names( $page ) , $page->total ] ) ;
        $this->assertSame( [ 'Contenu quotes' , [ [ 8 , 14 ] ] ] , [ $page->guides[ 0 ]->match->text , $page->guides[ 0 ]->match->marks ] ) ;
        $this->assertNull( $page->guides[ 1 ]->match ) ;
        $this->assertObjectNotHasProperty( 'text' , $page->guides[ 0 ] ) ;

        $page = $this->reader->page( [ 'search' => 'quotes' , 'sort' => 'position' , 'limit' => 1 , 'offset' => 1 ] ) ;

        $this->assertSame( [ [ 'quotes' ] , 2 ] , [ self::names( $page ) , $page->total ] ) ;
        $this->assertSame( [] , $this->guides->asked ) ; // a reader never goes through the model of those who write
    }

    public function testAReaderSearchesTheTextTheyWillRead() :void
    {
        $this->online->found                              = [ 'basket' ] ;
        $this->online->rows[ 'basket' ][ 'text' ][ 'en' ] = 'Choose the cart' ;

        $this->assertSame( 'Choose the cart' , $this->reader->page( [ 'search' => 'cart' ] , language : 'en' )->guides[ 0 ]->match->text ) ;
        $this->assertNull( $this->reader->page( [ 'search' => 'contenu' ] , language : 'en' )->guides[ 0 ]->match ) ;
        $this->assertNull( $this->reader->page( [ 'search' => 'corrigé' ] )->guides[ 0 ]->match ) ; // that of the draft

        unset( $this->online->rows[ 'basket' ][ 'text' ][ 'en' ] ) ;

        $this->assertSame( 'Contenu basket' , $this->reader->page( [ 'search' => 'contenu' ] , language : 'en' )->guides[ 0 ]->match->text ) ;
    }

    public function testTheModelReceivesTheWordsTheLanguageAndTheFilter() :void
    {
        $filter = [ 'key' => 'about' , 'val' => 'selling' ] ;
        $page   = $this->reader->page( [ 'search' => 'comment créer un devis' , 'filter' => $filter , 'facetCounts' => [ 'places' ] , 'facetCountsLimit' => 5 ] , language : 'en' ) ;

        $this->assertSame( [ 'places' => [] ] , $page->facets ) ;

        $asked = $this->online->asked ;

        $this->assertSame
        (
            [ 'comment créer un devis' , 'en' , $filter , [ 'places' ] , 5 , [ 'doc.status == @help_status' , self::OPEN ] ] ,
            [ $asked[ 'search' ] , $asked[ 'lang' ] , $asked[ 'filter' ] , $asked[ 'facetCounts' ] , $asked[ 'facetCountsLimit' ] , $asked[ 'conditions' ] ]
        ) ;

        $this->reader->page( [ 'search' => 'comment créer un devis' ] ) ;

        $this->assertSame( [ 'créer devis' , 'fr' ] , [ $this->online->asked[ 'search' ] , $this->online->asked[ 'lang' ] ] ) ;
    }

    /**
     * No guide has the three words, two have two of them : they are offered, and the page tells it.
     */
    public function testTheClosestGuidesAreOfferedWhenNoneHasAllTheWords() :void
    {
        $this->online->closest = [ 2 => [ 'quotes' , 'basket' ] , 1 => [ 'lost' ] ] ;

        $page = $this->reader->page( [ 'search' => 'contenu quotes imprimante' , 'facetCounts' => [ 'about' ] ] ) ;

        $this->assertTrue( $page->closest ) ;
        $this->assertSame( [ [ 'quotes' , 'basket' ] , 2 ] , [ self::names( $page ) , $page->total ] ) ;
        $this->assertSame( 'Contenu quotes' , $page->guides[ 0 ]->match->text ) ;
        $this->assertSame( [ null , 2 ] , $this->online->words ) ;

        // The facets count the guides that are offered, and no other.
        $asked = $this->online->asked ;

        $this->assertSame( [ null , [ 'doc.status == @help_status' , self::OPEN , 'doc._key IN @help__key' ] ] , [ $asked[ 'search' ] , $asked[ 'conditions' ] ] ) ;
        $this->assertSame( [ 'help_status' => HelpGuideStatus::PUBLISHED , 'help__key' => [ 'quotes' , 'basket' ] ] , $asked[ 'binds' ] ) ;

        // The filter goes with every try.
        $filter = [ 'key' => 'about' , 'val' => 'selling' ] ;

        $this->assertTrue( $this->reader->page( [ 'search' => 'contenu quotes imprimante' , 'filter' => $filter , 'facetCounts' => [ 'about' ] ] )->closest ) ;
        $this->assertSame( $filter , $this->online->asked[ 'filter' ] ) ;
    }

    /**
     * Fewer and fewer words are asked, never less than half of them.
     *
     * @param list<int|null> $tried How many words each search asks for.
     */
    #[DataProvider( 'provideWords' )]
    public function testHalfOfTheWordsAreAskedAtLeast( string $search , array $tried ) :void
    {
        $page = $this->reader->page( [ 'search' => $search ] ) ;

        $this->assertSame( [ [] , 0 , false ] , [ $page->guides , $page->total , $page->closest ] ) ;
        $this->assertSame( $tried , $this->online->words ) ;
    }

    /**
     * @return array<string, array{string, list<int|null>}>
     */
    public static function provideWords() :array
    {
        return
        [
            'one word'       => [ 'comment imprimer ?'        , [ null ] ] ,
            'the same twice' => [ 'imprimer imprimer ?'       , [ null ] ] ,
            'two words'      => [ 'imprimer facture ?'        , [ null , 1 ] ] ,
            'three words'    => [ 'imprimer facture client ?' , [ null , 2 ] ] ,
            'four words'     => [ 'aa bb cc dd ?'             , [ null , 3 , 2 ] ] ,
            'five words'     => [ 'aa bb cc dd ee ?'          , [ null , 4 , 3 ] ] ,
        ] ;
    }

    public function testThreeGuidesAreOfferedAtMostTheBestOnes() :void
    {
        $this->online->rows[ 'more' ] = self::guide( 'more' , 'media' , 1 , HelpGuideStatus::PUBLISHED ) ;
        $this->online->closest        = [ 1 => [ 'lost' , 'quotes' , 'basket' , 'more' ] ] ;

        $names = fn( array $asked ) :array => ( $page = $this->reader->page( [ 'search' => 'contenu imprimante' , ...$asked ] ) )->closest ? [ self::names( $page ) , $page->total ] : [] ;

        $this->assertSame( [ [ 'lost' , 'quotes' , 'basket' ] , 3 ] , $names( [] ) ) ;
        $this->assertSame( [ [ 'basket' , 'quotes' , 'lost' ] , 3 ] , $names( [ 'sort' => 'position' ] ) ) ; // among the best ones
        $this->assertSame( [ [ 'quotes' ] , 3 ] , $names( [ 'limit' => 1 , 'offset' => 1 ] ) ) ;
        $this->assertSame( [ [] , 3 ] , $names( [ 'offset' => 3 ] ) ) ;
    }

    public function testNothingIsOfferedWhenAGuideHasAllTheWordsNorToWhoWrites() :void
    {
        $this->online->found   = [ 'basket' ] ;
        $this->online->closest = [ 1 => [ 'quotes' ] ] ;
        $this->guides->closest = [ 1 => [ 'quotes' ] ] ;

        $page = $this->reader->page( [ 'search' => 'contenu basket' ] ) ;

        $this->assertSame( [ [ 'basket' ] , false , [ null ] ] , [ self::names( $page ) , $page->closest , $this->online->words ] ) ;

        $beyond = $this->reader->page( [ 'search' => 'contenu basket' , 'offset' => 5 ] ) ; // a page that is empty is no search that failed

        $this->assertSame( [ [] , 1 , false ] , [ $beyond->guides , $beyond->total , $beyond->closest ] ) ;

        $written = $this->reader->page( [ 'search' => 'contenu imprimante' ] , manage : true ) ;

        $this->assertSame( [ [] , false , [ null ] ] , [ $written->guides , $written->closest , $this->guides->words ] ) ;
    }

    /**
     * A guide with all the words answers, and the closest ones do not. What is read of it is its key alone.
     */
    public function testTheWordsThatNoGuideAnswersAreTold() :void
    {
        $this->online->closest = [ 1 => [ 'quotes' ] ] ;

        $this->assertSame( [ 'imprimer' , 'devis' ] , $this->reader->unanswered( 'Comment imprimer un devis ?' , 'fr' ) ) ;
        $this->assertSame( [ [ null ] , 'imprimer devis' , 'fr' ] , [ $this->online->words , $this->online->asked[ 'search' ] , $this->online->asked[ 'lang' ] ] ) ;
        $this->assertSame( [ '_key' ] , array_keys( $this->online->asked[ 'queryFields' ] ) ) ;

        $this->online->found = [ 'quotes' ] ;

        $this->assertSame( [] , $this->reader->unanswered( 'Comment imprimer un devis ?' , 'fr' ) ) ;
        $this->assertSame( [] , $this->reader->unanswered( 'comment ?' ) ) ;

        $this->online->found = [ 'videos' ] ; // it is offline

        $this->assertSame( [ 'imprimer' ] , $this->reader->unanswered( 'imprimer' ) ) ;
        $this->assertSame( [] , new HelpReader( $this->guides , $this->guides , 'users.model' , 'fr' )->unanswered( 'imprimer' ) ) ;
    }

    public function testWhoWritesSearchesTheDraftsInAnyLanguage() :void
    {
        $this->guides->found                              = [ 'new' , 'basket' ] ;
        $this->guides->rows[ 'basket' ][ 'text' ][ 'en' ] = 'Choose the cart' ;

        $page = $this->reader->page( [ 'search' => 'corrigé' ] , manage : true ) ;

        $this->assertSame( [ 'new' , 'basket' ] , self::names( $page ) ) ;
        $this->assertSame( [ 'Corrigé' , 'Corrigé' ] , [ $page->guides[ 0 ]->match->text , $page->guides[ 1 ]->match->text ] ) ;
        $this->assertSame( [ true , null , [] ] , [ $page->guides[ 1 ]->pending , $this->guides->asked[ 'lang' ] ?? null , $this->online->asked ] ) ;
        $this->assertSame( 'Choose the cart' , $this->reader->page( [ 'search' => 'cart' ] , true , 'fr' )->guides[ 1 ]->match->text ) ;

        $this->reader->page( [ 'search' => 'the devis' ] , manage : true , language : 'fr' ) ;
        $this->assertSame( [ 'the' , 'devis' ] , array_column( $this->guides->asked[ 'asked' ] , 'word' ) ) ;

        $this->reader->page( [ 'search' => 'the devis' ] , manage : true ) ; // the small words of every language
        $this->assertSame( [ 'devis' ] , array_column( $this->guides->asked[ 'asked' ] , 'word' ) ) ;
    }

    public function testTheGuidesAreSorted() :void
    {
        $this->online->rows[ 'lost'   ][ 'alternateName' ] = [ 'fr' => 'Écrire' ] ;
        $this->online->rows[ 'quotes' ][ 'alternateName' ] = [ 'fr' => 'Zoom' , 'en' => 'a zoom' ] ;
        $this->online->rows[ 'basket' ][ 'alternateName' ] = [ 'fr' => 'faire' ] ;

        $sorted = fn( string $sort , bool $manage = false , ?string $language = null ) :array => self::names( $this->reader->page( [ 'sort' => $sort ] , $manage , $language ) ) ;

        $this->assertSame( [ 'lost' , 'basket' , 'quotes' ] , $sorted( 'alternateName' ) ) ;
        $this->assertSame( [ 'quotes' , 'basket' , 'lost' ] , $sorted( '-alternateName' ) ) ;
        $this->assertSame( [ 'quotes' , 'lost' , 'basket' ] , $sorted( 'alternateName' , language : 'en' ) ) ;
        $this->assertSame( [ 'lost' , 'quotes' , 'basket' ] , $sorted( '-position' ) ) ;
        $this->assertSame( [ 'basket' , 'quotes' , 'lost' ] , $sorted( '' ) ) ;

        foreach( [ 'quotes' => '2' , 'videos' => '3' , 'lost' => '3' , 'new' => '1' ] as $name => $modified )
        {
            $this->guides->rows[ $name ][ 'modified' ] = $modified ;
        }

        $this->assertSame( [ 'videos' , 'lost' , 'quotes' , 'new' , 'basket' ] , $sorted( '-modified' , true ) ) ; // that of `basket` is unknown
        $this->assertSame( 'new' , $sorted( 'alternateName' , true )[ 0 ] ) ; // by the title of its draft

        foreach( array_keys( $this->guides->rows ) as $index => $name )
        {
            $this->guides->rows[ $name ][ 'datePublished' ] = $name === 'new' ? null : (string) ( 9 - $index ) ;
        }

        $published = array_values( array_diff( array_reverse( array_keys( $this->guides->rows ) ) , [ 'new' ] ) ) ;

        $this->assertSame( [ ...$published , 'new' ] , $sorted( 'datePublished' , true ) ) ; // never published : the last one
    }

    public function testAPageOfASearchHasALimit() :void
    {
        for( $index = 0 ; $index < 60 ; $index++ )
        {
            $this->online->rows[ 'g' . $index ] = self::guide( 'g' . $index , 'selling' , 10 + $index , HelpGuideStatus::PUBLISHED ) ;
            $this->online->found[]              = 'g' . $index ;
        }

        foreach( [ 0 => 50 , 5 => 5 , 100 => 50 ] as $limit => $count )
        {
            $page = $this->reader->page( [ 'search' => 'contenu' , 'limit' => $limit ] ) ;

            $this->assertSame( [ $count , 60 ] , [ count( $page->guides ) , $page->total ] ) ;
        }

        $this->assertCount( 63 , $this->reader->page()->guides ) ;
    }

    public function testWhatCannotBeAskedIsRefused() :void
    {
        $alone = new HelpReader( $this->guides , new HelpModel() , 'users.model' , 'fr' ) ;
        $half  = new HelpReader( $this->guides , new HelpModel() , 'users.model' , 'fr' , search : new HelpSearch( HelpSearchTest::ANALYZERS , 'parts' ) ) ;

        $refused =
        [
            'an unknown sort'                  => fn() => $this->reader->page( [ 'sort' => 'name' ] ) ,
            'the sort of who writes'           => fn() => $this->reader->page( [ 'sort' => 'modified' ] ) ,
            'the other sort of who writes'     => fn() => $this->reader->page( [ 'sort' => 'datePublished' ] ) ,
            'two hyphens'                      => fn() => $this->reader->page( [ 'sort' => '--position' ] ) ,
            'a long search'                    => fn() => $this->reader->page( [ 'search' => str_repeat( 'x' , 101 ) ] ) ,
            'a search that is not set'         => fn() => $alone->page( [ 'search' => 'devis' ] , manage : true ) ,
            'a filter that is not set'         => fn() => $alone->page( [ 'filter' => [ 'key' => 'about' , 'val' => 'x' ] ] ) ,
            'facets without the readers model' => fn() => $half->page( [ 'facetCounts' => [ 'about' ] ] ) ,
            'a search without that model'      => fn() => $half->page( [ 'search' => 'devis' ] ) ,
        ] ;

        foreach( $refused as $what => $read )
        {
            try
            {
                $read() ;
            }
            catch( Error400 )
            {
                continue ;
            }

            $this->fail( $what . ' was taken.' ) ;
        }

        $this->assertSame( [ 'basket' , 'quotes' , 'lost' ] , self::names( $alone->page( [ 'search' => 'comment' ] ) ) ) ;
    }

    /**
     * Returns the names of the guides of a page.
     *
     * @return list<string>
     */
    private static function names( HelpPage $page ) :array
    {
        return array_column( $page->guides , '_key' ) ;
    }

    /**
     * Asserts that nothing is found.
     */
    private function assertNotFound( callable $read ) :void
    {
        try
        {
            $read() ;
        }
        catch( Error404 $exception )
        {
            $this->assertSame( 'Not found' , $exception->getMessage() ) ;
            return ;
        }

        $this->fail( 'It was found.' ) ;
    }

    /**
     * Returns a guide that was published.
     *
     * @param array<string, mixed>|null $draft
     *
     * @return array<string, mixed>
     */
    private static function guide( string $name , string $about , int $position , string $status , ?array $draft = null ) :array
    {
        return
        [
            '_key'          => $name ,
            'about'         => $about ,
            'alternateName' => [ 'fr' => 'Titre ' . $name , 'en' => 'Title ' . $name ] ,
            'buttons'       => [ $name . '.add' ] ,
            'draft'         => $draft ,
            'keywords'      => [ 'fr' => [ 'panier' ] , 'en' => [ 'cart' ] ] ,
            'name'          => $name ,
            'position'      => $position ,
            'status'        => $status ,
            'text'          => [ 'fr' => 'Contenu ' . $name , 'en' => 'Content ' . $name ] ,
        ] ;
    }
}
