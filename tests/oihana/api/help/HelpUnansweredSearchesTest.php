<?php

namespace tests\oihana\api\help ;

use DateTimeImmutable ;

use oihana\api\help\HelpReader ;
use oihana\api\help\HelpSearch ;
use oihana\api\help\HelpUnansweredSearches ;
use oihana\api\search\SearchQuestion ;
use oihana\arango\db\options\UpsertOptions ;
use oihana\arango\enums\Arango ;
use oihana\exceptions\http\Error400 ;
use oihana\exceptions\http\Error404 ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * The searches that no guide answers : which ones are counted, what is kept of them, and how few they stay.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpUnansweredSearches::class )]
final class HelpUnansweredSearchesTest extends TestCase
{
    protected function setUp() :void
    {
        $this->now      = new DateTimeImmutable( '2030-01-14T09:41:07Z' ) ;
        $this->online   = new HelpModel() ;
        $this->store    = new HelpSearchesModel() ;
        $this->searches = new HelpUnansweredSearches
        (
            $this->store ,
            new HelpReader( new HelpModel() , new HelpModel() , 'users.model' , 'fr' , search : new HelpSearch( HelpSearchTest::ANALYZERS , 'parts' ) , online : $this->online ) ,
            clock : fn() :DateTimeImmutable => $this->now
        ) ;
    }

    /**
     * The current date.
     */
    private DateTimeImmutable $now ;

    /**
     * The guides online.
     */
    private HelpModel $online ;

    /**
     * What is tested.
     */
    private HelpUnansweredSearches $searches ;

    /**
     * The searches kept, in memory.
     */
    private HelpSearchesModel $store ;

    /**
     * The same words make one line, whatever their order, their capitals, their accents and the small words. It is written as it was
     * searched first.
     */
    public function testTheSameWordsMakeOneLine() :void
    {
        foreach( [ 'Comment créer une facture ?' , 'facture créer' , 'CREER FACTURE' ] as $search )
        {
            $this->assertTrue( $this->searches->record( $search ) , $search ) ;
        }

        $this->assertTrue( $this->searches->record( 'facture' ) ) ;

        $this->assertSame( [ [ 'créer facture' , 3 ] , [ 'facture' , 1 ] ] , array_map( static fn( array $row ) :array => [ $row[ 'search' ] , $row[ 'count' ] ] , array_values( $this->store->rows ) ) ) ;
    }

    /**
     * Neither who searched nor the time : a day, and the day it is forgotten. The write is exclusive, and leaves out the dates every
     * document has.
     */
    public function testNothingTellsWhoSearchedNorAtWhatTime() :void
    {
        $this->searches->record( 'refaire facture' ) ;

        $row = array_values( $this->store->rows )[ 0 ] ;

        $this->assertSame( [ '_key' , 'count' , 'expiresAt' , 'lastSearched' , 'search' ] , array_keys( $row ) ) ;
        $this->assertSame( [ '2030-04-15T00:00:00Z' , '2030-01-14' ] , [ $row[ 'expiresAt' ] , $row[ 'lastSearched' ] ] ) ;

        $this->assertFalse( $this->store->written[ Arango::TOUCH ] ) ;
        $this->assertSame( [ UpsertOptions::EXCLUSIVE => true ] , $this->store->written[ Arango::OPTIONS ] ) ;
        $this->assertSame( '{count:OLD.count + 1,expiresAt:@help_search_expiresAt,lastSearched:@help_search_lastSearched}' , $this->store->written[ Arango::UPDATE ] ) ;
        $this->assertSame( [ 'help_search_expiresAt' => '2030-04-15T00:00:00Z' , 'help_search_lastSearched' => '2030-01-14' ] , $this->store->written[ Arango::BINDS ] ) ;

        $this->now = $this->now->modify( '+3 days' ) ;

        $this->searches->record( 'refaire facture' ) ;

        $row = array_values( $this->store->rows )[ 0 ] ;

        $this->assertSame( [ 2 , '2030-04-18T00:00:00Z' , '2030-01-17' ] , [ $row[ 'count' ] , $row[ 'expiresAt' ] , $row[ 'lastSearched' ] ] ) ;
    }

    /**
     * What may be an address, a telephone or the number of a document, and what holds no word.
     *
     * @return array<string, array{string, bool}>
     */
    public static function provideSearches() :array
    {
        return
        [
            'an address'              => [ 'paul@exemple.fr'   , false ] ,
            'a telephone'             => [ '06 00 00 00 00'    , false ] ,
            'the number of a quote'   => [ 'devis 2042'        , false ] ,
            'three digits'            => [ 'erreur 404'        , true  ] ,
            'nothing'                 => [ ''                  , false ] ,
            'small words only'        => [ 'comment faire ?'   , false ] ,
            'a word that has started' => [ 'comm'              , false ] ,
            'a word'                  => [ 'ristourne'         , true  ] ,
        ] ;
    }

    #[DataProvider( 'provideSearches' )]
    public function testSomeSearchesAreNotKept( string $search , bool $kept ) :void
    {
        $this->assertSame( $kept , $this->searches->record( $search ) ) ;
        $this->assertCount( $kept ? 1 : 0 , $this->store->rows ) ;
    }

    /**
     * A guide with all the words answers. The closest ones do not.
     */
    public function testASearchThatAGuideAnswersIsNotCounted() :void
    {
        $this->online->rows    = [ 'basket' => [ '_key' => 'basket' , 'status' => 'https://schema.oihana.xyz/HelpGuideStatus#Published' ] ] ;
        $this->online->closest = [ 1 => [ 'basket' ] ] ;

        $this->assertTrue( $this->searches->record( 'imprimer panier' , 'fr' ) ) ;
        $this->assertSame( [ null ] , $this->online->words ) ; // all the words, and nothing less

        $this->online->found = [ 'basket' ] ;

        $this->assertFalse( $this->searches->record( 'imprimer panier' , 'fr' ) ) ;
        $this->assertSame( 1 , array_values( $this->store->rows )[ 0 ][ 'count' ] ) ;
    }

    public function testTheMostSearchedComesFirstFromThreeSearchesOn() :void
    {
        $this->store->rows = [ 'a' => self::row( 'a' , 2 , '2030-01-14' ) , 'b' => self::row( 'b' , 3 , '2030-01-02' ) , 'c' => self::row( 'c' , 12 , '2030-01-01' ) , 'd' => self::row( 'd' , 3 , '2030-01-10' ) ] ;

        $all = $this->searches->all() ;

        $this->assertSame( [ 'c' , 'd' , 'b' ] , array_column( $all , '_key' ) ) ;
        $this->assertObjectNotHasProperty( 'expiresAt' , $all[ 0 ] ) ;
    }

    /**
     * Beyond the most lines kept, a new one takes the place of the least searched, the oldest first. One more search of a line that is
     * there removes nothing.
     */
    public function testTheLeastSearchedLeavesWhenThereIsNoRoomLeft() :void
    {
        for( $i = 1 ; $i < HelpUnansweredSearches::MAX_LINES ; $i++ )
        {
            $this->store->rows[ 'k' . $i ] = self::row( 'k' . $i , 5 , '2030-01-01' ) ;
        }

        $this->store->rows[ 'k7' ] = self::row( 'k7' , 1 , '2030-01-09' ) ;
        $this->store->rows[ 'k8' ] = self::row( 'k8' , 1 , '2030-01-08' ) ;

        $this->searches->record( 'ristourne' ) ;

        $this->assertCount( HelpUnansweredSearches::MAX_LINES , $this->store->rows ) ; // the last place

        $this->searches->record( 'livraison samedi' ) ;
        $this->searches->record( 'ristourne' ) ;

        $this->assertCount( HelpUnansweredSearches::MAX_LINES , $this->store->rows ) ;
        $this->assertSame( [ true , false ] , [ isset( $this->store->rows[ 'k7' ] ) , isset( $this->store->rows[ 'k8' ] ) ] ) ;
        $this->assertContains( 'livraison samedi' , array_column( $this->store->rows , 'search' ) ) ;
    }

    public function testASearchIsRemovedOnce() :void
    {
        $this->store->rows = [ 'a' => self::row( 'a' , 3 , '2030-01-14' ) ] ;

        $this->searches->remove( 'a' ) ;

        $this->assertSame( [] , $this->store->rows ) ;

        $this->expectException( Error404::class ) ;

        $this->searches->remove( 'a' ) ;
    }

    public function testASearchThatIsTooLongIsRefused() :void
    {
        $this->expectException( Error400::class ) ;

        $this->searches->record( str_repeat( 'a' , SearchQuestion::MAX_LENGTH + 1 ) ) ;
    }

    /**
     * Returns a search, as it is kept.
     *
     * @return array<string, mixed>
     */
    private static function row( string $key , int $count , string $day ) :array
    {
        return [ '_key' => $key , 'count' => $count , 'expiresAt' => '2030-04-15T00:00:00Z' , 'lastSearched' => $day , 'search' => $key ] ;
    }
}
