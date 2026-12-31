<?php

namespace tests\oihana\api\help ;

use DateTimeImmutable ;

use oihana\api\audience\AudienceRegister ;
use oihana\api\enums\ApiReason ;
use oihana\api\exceptions\HelpRefusedException ;
use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\help\HelpRegister ;
use oihana\api\help\HelpSearch ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\exceptions\http\Error404 ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;

/**
 * The life of a help guide.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpRegister::class )]
final class HelpRegisterTest extends TestCase
{
    /**
     * The guide.
     */
    private const string GUIDE = 'from-basket-to-quote' ;

    /**
     * What a guide needs to be published.
     */
    private const array SAYS =
    [
        'alternateName' => [ 'fr' => 'Du panier au devis' ] ,
        'description'   => [ 'fr' => 'Transformer un panier' ] ,
        'text'          => [ 'fr' => 'Ouvrez le panier' ] ,
    ] ;

    protected function setUp() :void
    {
        $this->guides    = new HelpModel() ;
        $this->revisions = new HelpModel() ;
        $this->register  = new HelpRegister
        (
            $this->guides ,
            $this->revisions ,
            new HelpModel( [ 'selling' => [ '_key' => 'selling' ] , 'media' => [ '_key' => 'media' ] ] ) ,
            [ 'fr' , 'en' ] ,
            fn() :DateTimeImmutable => new DateTimeImmutable( $this->now )
        ) ;
    }

    /**
     * The guides, in memory.
     */
    private HelpModel $guides ;

    /**
     * The current date.
     */
    private string $now = '2030-01-05T10:00:00.120+01:00' ;

    /**
     * The register.
     */
    private HelpRegister $register ;

    /**
     * The contents published, in memory.
     */
    private HelpModel $revisions ;

    // =========================================================================
    // The readers
    // =========================================================================

    public function testAGuideIsForEverybodyUntilSomebodyChoosesItsReaders() :void
    {
        $register = $this->registerWithReaders() ;

        $register->create( 'open' , [ 'about' => 'selling' ] , 'marie' ) ;
        $register->create( self::GUIDE , [ 'about' => 'selling' , 'roles' => [ '7' ] , 'users' => [] ] , 'marie' ) ;

        $readers = fn( string $name ) :array => array_intersect_key( $this->guides->rows[ $name ] , array_flip( [ 'roles' , 'users' , 'restricted' ] ) ) ;

        $this->assertSame( [] , $readers( 'open' ) ) ;
        $this->assertEquals( [ 'roles' => [ '7' ] , 'users' => [] , 'restricted' => true ] , $readers( self::GUIDE ) ) ;

        $register->change( self::GUIDE , [ 'roles' => [] , 'users' => [ '42' ] ] , 'luc' ) ;

        $this->assertEquals( [ 'roles' => [] , 'users' => [ '42' ] , 'restricted' => true ] , $readers( self::GUIDE ) ) ;
        $this->assertSame( 'luc' , $this->guides->rows[ self::GUIDE ][ 'modifiedBy' ] ) ;

        $register->change( self::GUIDE , [ 'color' => '#000000' ] , 'luc' ) ;
        $this->assertTrue( $readers( self::GUIDE )[ 'restricted' ] ) ;

        $register->change( self::GUIDE , [ 'roles' => [] , 'users' => [] ] , 'luc' ) ;
        $this->assertFalse( $readers( self::GUIDE )[ 'restricted' ] ) ;
    }

    public function testAnUnknownReaderWritesNothing() :void
    {
        $register = $this->registerWithReaders() ;

        $this->assertInvalid( [ 'users' ] , fn() => $register->create( self::GUIDE , [ 'about' => 'selling' , 'roles' => [ '7' ] , 'users' => [ '999' ] ] , 'marie' ) ) ;
        $this->assertSame( [] , $this->guides->rows ) ;

        $register->create( self::GUIDE , [ 'about' => 'selling' , 'roles' => [ '7' ] , 'users' => [] ] , 'marie' ) ;

        $before = $this->guides->rows ;

        $this->assertInvalid( [ 'roles' ] , fn() => $register->change( self::GUIDE , [ 'roles' => [ '999' ] , 'users' => [] , 'color' => '#000000' ] , 'marie' ) ) ;
        $this->assertSame( $before , $this->guides->rows ) ;
    }

    public function testAReaderThatIsGoneDoesNotKeepFromChangingTheOthers() :void
    {
        $register = $this->registerWithReaders() ;

        $register->create( self::GUIDE , [ 'about' => 'selling' ] , 'marie' ) ;

        $this->guides->rows[ self::GUIDE ] = [ ...$this->guides->rows[ self::GUIDE ] , 'roles' => [ '999' ] , 'users' => [] , 'restricted' => true ] ;

        $register->change( self::GUIDE , [ 'roles' => [ '999' ] , 'users' => [ '42' ] ] , 'marie' ) ;

        $this->assertSame( [ '42' ] , $this->guides->rows[ self::GUIDE ][ 'users' ] ) ;
    }

    public function testAGuideMayBeCreatedClosedUntilItsReadersAreChosen() :void
    {
        $register = $this->registerWithReaders() ;

        $register->create( 'closed' , [ 'about' => 'selling' ] , 'marie' , closed : true ) ;
        $register->create( 'empty'  , [ 'about' => 'selling' , 'roles' => []      , 'users' => [] ] , 'marie' , closed : true ) ;
        $register->create( 'kept'   , [ 'about' => 'selling' , 'roles' => [ '7' ] , 'users' => [] ] , 'marie' , closed : true ) ;

        foreach( [ 'closed' => [] , 'empty' => [] , 'kept' => [ '7' ] ] as $name => $roles )
        {
            $guide = $this->guides->rows[ $name ] ;

            $this->assertSame( [ $roles , [] , true ] , [ $guide[ 'roles' ] , $guide[ 'users' ] , $guide[ 'restricted' ] ] , $name ) ;
        }

        $this->expectException( InvalidFieldsException::class ) ;

        $this->register->create( 'open' , [ 'about' => 'selling' ] , 'marie' , closed : true ) ; // every guide is for everybody there
    }

    public function testWithoutTheirRegisterTheReadersAreRefused() :void
    {
        $this->assertInvalid( [ 'roles' , 'users' ] , fn() => $this->register->create( self::GUIDE , [ 'about' => 'selling' , 'roles' => [] , 'users' => [] ] , 'marie' ) ) ;
        $this->assertSame( [] , $this->guides->rows ) ;
    }

    // =========================================================================
    // The text to search
    // =========================================================================

    public function testTheTextToSearchFollowsWhatTheGuideSays() :void
    {
        $online   = [ 'fr' => [ 'alternateName' => 'Du panier au devis' , 'description' => 'Transformer un panier' , 'text' => 'Ouvrez le panier' ] ] ;
        $online  += [ 'fallback' => [ 'en' => $online[ 'fr' ] ] ] ;
        $said     = [ 'fr' => $online[ 'fr' ] ] ;
        $register = new HelpRegister
        (
            $this->guides ,
            $this->revisions ,
            new HelpModel( [ 'selling' => [ '_key' => 'selling' ] ] ) ,
            [ 'fr' , 'en' ] ,
            search : new HelpSearch( HelpSearchTest::ANALYZERS , 'parts' )
        ) ;

        $register->create( 'empty' , [ 'about' => 'selling' ] , 'marie' ) ;
        $this->assertArrayNotHasKey( HelpSearch::DRAFT , $this->guides->rows[ 'empty' ] ) ;

        $register->create( self::GUIDE , [ 'about' => 'selling' , ...self::SAYS ] , 'marie' ) ;
        $this->assertSame( [ null , null , $said ] , $this->searched() ) ;

        $register->publish( self::GUIDE , $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'modified' ] , 'marie' ) ;
        $this->assertSame( [ $online , $said , null ] , $this->searched() ) ;

        $register->write( self::GUIDE , [ 'text' => [ 'fr' => '**Secret**' ] ] , null , 'marie' ) ;
        $this->assertSame( [ $online , $said ] , array_slice( $this->searched() , 0 , 2 ) ) ;
        $this->assertSame( 'Secret' , $this->searched()[ 2 ][ 'fr' ][ 'text' ] ) ;

        $register->discard( self::GUIDE , $this->draftDate() , 'marie' ) ;
        $this->assertSame( [ $online , $said , null ] , $this->searched() ) ;

        $register->unpublish( self::GUIDE , 'marie' ) ;
        $this->assertSame( [ null , $said , null ] , $this->searched() ) ;

        $register->publish( self::GUIDE , null , 'marie' ) ;
        $this->assertSame( [ $online , $said , null ] , $this->searched() ) ;

        $this->assertArrayNotHasKey( HelpSearch::ONLINE , array_values( $this->revisions->rows )[ 0 ] ) ;
    }

    /**
     * Returns the texts the guide keeps to be searched : what is online, what was published, the draft.
     *
     * @return list<mixed>
     */
    private function searched() :array
    {
        $guide = $this->guides->rows[ self::GUIDE ] ;

        return array_map( static fn( string $field ) :mixed => $guide[ $field ] ?? null , [ HelpSearch::ONLINE , HelpSearch::PUBLISHED , HelpSearch::DRAFT ] ) ;
    }

    // =========================================================================
    // Creating and changing
    // =========================================================================

    public function testANewGuideIsLastInItsSubjectAndWaits() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'selling' , 'unknown' => 1 ] , 'marie' ) ;
        $this->register->create( 'second'    , [ 'about' => 'selling' ] , 'marie' ) ;
        $this->register->create( 'other'     , [ 'about' => 'media' , 'position' => 7 , 'places' => null ] , 'marie' ) ;
        $this->register->create( 'last'      , [ 'about' => 'media' ] , 'marie' ) ;

        $guide = $this->guides->rows[ self::GUIDE ] ;

        unset( $guide[ 'modified' ] ) ;

        $this->assertEquals
        (
            [
                '_key'       => self::GUIDE ,
                'about'      => 'selling' ,
                'buttons'    => [] ,
                'modifiedBy' => 'marie' ,
                'name'       => self::GUIDE ,
                'places'     => [] ,
                'position'   => 1 ,
                'status'     => HelpGuideStatus::DRAFT ,
            ] ,
            $guide
        ) ;

        $this->assertSame( [ 1 , 2 , 7 , 8 ] , array_column( $this->guides->rows , 'position' ) ) ;
        $this->assertSame( [] , $this->guides->rows[ 'other' ][ 'places' ] ) ;
        $this->assertTrue( $this->guides->options->exclusive ) ;
    }

    public function testWhatANewGuideSaysIsItsFirstDraft() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'selling' , ...self::SAYS ] , 'marie' ) ;

        $guide = $this->guides->rows[ self::GUIDE ] ;

        $this->assertSame( [ ...self::SAYS , 'author' => 'marie' , 'modified' => '2030-01-05T09:00:00.120Z' ] , $guide[ 'draft' ] ) ;
        $this->assertArrayNotHasKey( 'text' , $guide ) ;
    }

    public function testANameIsTakenOnce() :void
    {
        $this->create() ;

        $this->assertRefused( ApiReason::HELP_GUIDE_EXISTS , fn() => $this->create() ) ;

        $this->guides->error = ErrorCode::ARANGO_CONFLICT ;

        $this->expectException( ArangoException::class ) ;

        $this->register->create( 'second' , [ 'about' => 'selling' ] , null ) ;
    }

    public function testASubjectHasToExist() :void
    {
        $this->create() ;

        $this->assertInvalid( [ 'about' ] , fn() => $this->register->create( 'second' , [ 'about' => 'unknown' ] , null ) ) ;
        $this->assertInvalid( [ 'about' ] , fn() => $this->register->create( 'second' , [] , null ) ) ;
        $this->assertInvalid( [ 'about' ] , fn() => $this->register->change( self::GUIDE , [ 'about' => 'unknown' ] , null ) ) ;
        $this->assertCount( 1 , $this->guides->rows ) ;
    }

    public function testWhatBelongsToAGuideChangesAtOnce() :void
    {
        $this->publish() ;
        $this->register->create( 'other' , [ 'about' => 'media' ] , 'marie' ) ;

        $this->register->change( self::GUIDE , [ 'places' => [ 'basket' ] , 'color' => '#22C55E' , 'text' => 'no' ] , 'paul' ) ;

        $guide = $this->guides->rows[ self::GUIDE ] ;

        $this->assertSame( [ [ 'basket' ] , '#22C55E' , 'paul' , 1 ] , [ $guide[ 'places' ] , $guide[ 'color' ] , $guide[ 'modifiedBy' ] , $guide[ 'position' ] ] ) ;
        $this->assertSame( self::SAYS[ 'text' ] , $guide[ 'text' ] ) ;

        $this->register->change( self::GUIDE , [ 'places' => null ] , 'paul' ) ;

        $this->assertSame( [] , $this->guides->rows[ self::GUIDE ][ 'places' ] ) ;

        $this->register->change( self::GUIDE , [ 'about' => 'selling' ] , 'paul' ) ;

        $this->assertSame( 1 , $this->guides->rows[ self::GUIDE ][ 'position' ] ) ; // the same subject : it does not move

        $this->register->change( self::GUIDE , [ 'about' => 'media' ] , 'paul' ) ;

        $this->assertSame( 2 , $this->guides->rows[ self::GUIDE ][ 'position' ] ) ;

        $this->register->change( self::GUIDE , [ 'about' => 'selling' , 'position' => 5 ] , 'paul' ) ;

        $this->assertSame( 5 , $this->guides->rows[ self::GUIDE ][ 'position' ] ) ;
    }

    public function testNothingToChangeWritesNothingUnlessSomethingElseDoes() :void
    {
        $this->create() ;

        $before = $this->guides->rows ;

        $this->register->change( self::GUIDE , [ 'unknown' => 1 ] , 'paul' ) ;

        $this->assertSame( $before , $this->guides->rows ) ;

        $this->register->change( self::GUIDE , [] , 'paul' , touched : true ) ;

        $this->assertSame( 'paul' , $this->guides->rows[ self::GUIDE ][ 'modifiedBy' ] ) ;
        $this->assertNotSame( $before[ self::GUIDE ][ 'modified' ] , $this->guides->rows[ self::GUIDE ][ 'modified' ] ) ;
    }

    // =========================================================================
    // The draft
    // =========================================================================

    public function testADraftStartsWithWhatIsOnline() :void
    {
        $this->publish() ;

        $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => 'Corrigé' ] , 'about' => 'media' ] , null , 'paul' ) ;

        $guide = $this->guides->rows[ self::GUIDE ] ;

        $this->assertSame( [ ...self::SAYS , 'text' => [ 'fr' => 'Corrigé' ] , 'author' => 'paul' , 'modified' => '2030-01-05T09:00:00.120Z' ] , $guide[ 'draft' ] ) ;
        $this->assertSame( [ self::SAYS[ 'text' ] , 'selling' , HelpGuideStatus::PUBLISHED ] , [ $guide[ 'text' ] , $guide[ 'about' ] , $guide[ 'status' ] ] ) ;
        $this->assertSame( 'paul' , $guide[ 'modifiedBy' ] ) ;
        $this->assertFalse( $this->guides->options->mergeObjects ) ; // a language left out leaves
        $this->assertTrue( $this->guides->options->exclusive ) ;
    }

    public function testADraftThatChangedIsNotOverwritten() :void
    {
        $this->create() ;
        $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => 'Un' ] ] , null , 'marie' ) ;

        $first = $this->draftDate() ;

        $this->assertRefused( ApiReason::HELP_DRAFT_CHANGED , fn() => $this->register->write( self::GUIDE , [] , null , 'paul' ) ) ;

        $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => 'Deux' ] ] , $first , 'marie' ) ;

        $this->assertNotSame( $first , $this->draftDate() ) ; // even in the same millisecond
        $this->assertRefused( ApiReason::HELP_DRAFT_CHANGED , fn() => $this->register->write( self::GUIDE , [] , $first , 'paul' ) ) ;
        $this->assertSame( [ 'fr' => 'Deux' ] , $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'text' ] ) ;
    }

    public function testOfTwoWhoWriteAtOnceTheSecondIsTold() :void
    {
        $this->create() ;

        $this->guides->before = fn() => $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => 'Marie' ] ] , null , 'marie' ) ;

        $this->assertRefused( ApiReason::HELP_DRAFT_CHANGED , fn() => $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => 'Paul' ] ] , null , 'paul' ) ) ;
        $this->assertSame( [ 'fr' => 'Marie' ] , $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'text' ] ) ;
    }

    public function testADraftIsGivenUp() :void
    {
        $this->publish() ;

        $this->assertNotFound( fn() => $this->register->discard( self::GUIDE , null , 'paul' ) ) ;

        $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => 'Corrigé' ] ] , null , 'paul' ) ;
        $this->register->discard( self::GUIDE , $this->draftDate() , 'paul' ) ;

        $guide = $this->guides->rows[ self::GUIDE ] ;

        $this->assertNull( $guide[ 'draft' ] ) ;
        $this->assertSame( [ self::SAYS[ 'text' ] , HelpGuideStatus::PUBLISHED ] , [ $guide[ 'text' ] , $guide[ 'status' ] ] ) ;
    }

    public function testADraftThatChangedIsNotGivenUp() :void
    {
        $this->create() ;
        $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => 'Un' ] ] , null , 'marie' ) ;

        $first = $this->draftDate() ;

        $this->assertRefused( ApiReason::HELP_DRAFT_CHANGED , fn() => $this->register->discard( self::GUIDE , null , 'paul' ) ) ;

        // Marie writes between the moment the draft is read and the moment it is erased.
        $this->guides->before = fn() => $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => 'Deux' ] ] , $first , 'marie' ) ;

        $this->assertRefused( ApiReason::HELP_DRAFT_CHANGED , fn() => $this->register->discard( self::GUIDE , $first , 'paul' ) ) ;
        $this->assertRefused( ApiReason::HELP_DRAFT_CHANGED , fn() => $this->register->discard( self::GUIDE , $first , 'paul' ) ) ;
        $this->assertSame( [ 'fr' => 'Deux' ] , $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'text' ] ) ;
    }

    // =========================================================================
    // Publishing
    // =========================================================================

    public function testPublishingReplacesWhatIsOnline() :void
    {
        $this->publish( [ 'keywords' => [ 'fr' => [ 'offre' ] , 'en' => null ] ] ) ;

        $guide    = $this->guides->rows[ self::GUIDE ] ;
        $revision = array_values( $this->revisions->rows )[ 0 ] ;
        $online   = [ ...self::SAYS , 'keywords' => [ 'fr' => [ 'offre' ] ] , 'inLanguage' => [ 'fr' ] , 'publishedBy' => 'marie' , 'datePublished' => '2030-01-05T09:00:00.120Z' ] ;

        $this->assertEquals( $online , array_intersect_key( $guide , $online ) ) ;
        $this->assertEquals( [ ...$online , 'isPartOf' => self::GUIDE ] , array_diff_key( $revision , [ '_key' => 1 , 'modified' => 1 ] ) ) ;
        $this->assertNull( $guide[ 'draft' ] ) ;
        $this->assertSame( HelpGuideStatus::PUBLISHED , $guide[ 'status' ] ) ;

        // The words left out leave, those of the guide online too.
        $this->publish( [ 'keywords' => null ] ) ;

        $this->assertNull( $this->guides->rows[ self::GUIDE ][ 'keywords' ] ) ;
        $this->assertCount( 2 , $this->revisions->rows ) ;
    }

    /**
     * 🔑 They are those of what is online : a draft changes nothing until it is published, and a former content does not hold them.
     */
    public function testTheButtonsAreThoseOfWhatIsOnline() :void
    {
        $buttons = fn() :array => $this->guides->rows[ self::GUIDE ][ 'buttons' ] ;

        $this->register->create( self::GUIDE , [ 'about' => 'selling' , 'text' => [ 'fr' => '[Ajouter](#button-basket.add)' ] ] , 'marie' ) ;

        $this->assertSame( [] , $buttons() ) ; // never published

        // English is sent first, and French stays the first language of the application.
        $both = array_map( static fn( array $text ) :array => [ 'en' => 'English' , ...$text ] , self::SAYS ) ;
        $text =
        [
            'en' => '[Send](#button-quote.send), [Add](#button-basket.add)' ,
            'fr' => '[Devis](#button-basket.quote), [Ajouter](#button-basket.add), [Devis](#button-basket.quote)' ,
        ] ;

        $this->publish( [ ...$both , 'text' => $text ] ) ;

        $online = [ 'basket.quote' , 'basket.add' , 'quote.send' ] ;

        $this->assertSame( $online , $buttons() ) ;
        $this->assertArrayNotHasKey( 'buttons' , array_values( $this->revisions->rows )[ 0 ] ) ;

        $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => '[Partager](#button-basket.share)' , 'en' => 'None' ] ] , null , 'marie' ) ;

        $this->assertSame( $online , $buttons() ) ;

        $this->register->discard( self::GUIDE , $this->draftDate() , 'marie' ) ;
        $this->register->unpublish( self::GUIDE , 'marie' ) ;

        $this->assertSame( $online , $buttons() ) ;

        $this->register->publish( self::GUIDE , null , 'marie' ) ; // put online again, as it was

        $this->assertSame( $online , $buttons() ) ;

        $this->publish() ;

        $this->assertSame( [] , $buttons() ) ;
    }

    public function testATranslationIsWholeOrMissing() :void
    {
        $this->create() ;
        $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => ' ' ] , 'keywords' => [ 'en' => [ 'quote' ] ] ] , null , 'marie' ) ;

        $missing = [ 'alternateName.fr' , 'description.fr' , 'text.fr' , 'alternateName.en' , 'description.en' , 'text.en' ] ;

        $this->assertInvalid( $missing , fn() => $this->register->publish( self::GUIDE , $this->draftDate() , 'marie' ) ) ;

        $this->register->write( self::GUIDE , [ ...self::SAYS , 'keywords' => null , 'text' => [ 'fr' => 'Un' , 'en' => 'One' ] ] , $this->draftDate() , 'marie' ) ;

        $this->assertInvalid( [ 'alternateName.en' , 'description.en' ] , fn() => $this->register->publish( self::GUIDE , $this->draftDate() , 'marie' ) ) ;
        $this->assertSame( [] , $this->revisions->rows ) ;

        $both = array_map( static fn( array $text ) :array => [ ...$text , 'en' => 'English' ] , self::SAYS ) ;

        $this->publish( $both ) ;

        $this->assertSame( [ 'fr' , 'en' ] , $this->guides->rows[ self::GUIDE ][ 'inLanguage' ] ) ;
    }

    public function testATranslationThatDoesNotFollowIsToldUntilItDoes() :void
    {
        $title = static fn( string $french , string $english ) :array => [ 'alternateName' => [ 'fr' => $french , 'en' => $english ] ] ;
        $both  = array_map( static fn( array $text ) :array => [ ...$text , 'en' => 'English' ] , self::SAYS ) ;

        $this->publish() ;
        $this->assertSame( [] , $this->outdated() ) ; // one language

        $this->publish( $both ) ;
        $this->assertSame( [] , $this->outdated() ) ; // a new language is not behind

        $this->publish( [ ...$both , 'keywords' => [ 'fr' => [ 'offre' ] ] ] ) ;
        $this->assertSame( [] , $this->outdated() ) ; // no reader sees the other words

        $this->publish( [ ...$both , ...$title( 'Un' , 'One' ) ] ) ;
        $this->assertSame( [] , $this->outdated() ) ; // both were corrected

        $this->publish( [ ...$both , ...$title( 'Deux' , 'One' ) ] ) ;
        $this->assertSame( [ 'en' ] , $this->outdated() ) ;

        $this->publish( [ ...$both , ...$title( 'Deux' , 'One' ) ] ) ;
        $this->assertSame( [ 'en' ] , $this->outdated() ) ; // nothing changed since then

        $this->register->unpublish( self::GUIDE , 'marie' ) ;
        $this->register->publish( self::GUIDE , null , 'marie' ) ;
        $this->assertSame( [ 'en' ] , $this->outdated() ) ;

        $this->publish( [ ...$both , ...$title( 'Deux' , 'Two' ) ] ) ;
        $this->assertSame( [] , $this->outdated() ) ;

        $this->publish( [ ...$both , ...$title( 'Trois' , 'Two' ) ] ) ;
        $this->publish() ;
        $this->assertSame( [] , $this->outdated() ) ; // the translation is gone
    }

    public function testATranslationIsToldToBeRight() :void
    {
        $both = array_map( static fn( array $text ) :array => [ ...$text , 'en' => 'English' ] , self::SAYS ) ;

        $this->publish( $both ) ;
        $this->register->change( self::GUIDE , [ 'outdated' => [ 'en' , 'en' ] ] , 'paul' ) ;
        $this->assertSame( [ 'en' ] , $this->outdated() ) ;

        foreach( [ [ 'fr' ] , [ 'de' ] , [ 'en' , 'de' ] ] as $languages )
        {
            $this->assertInvalid( [ 'outdated' ] , fn() => $this->register->change( self::GUIDE , [ 'outdated' => $languages ] , 'paul' ) ) ;
        }

        $this->register->change( self::GUIDE , [ 'color' => '#22C55E' ] , 'paul' ) ;
        $this->assertSame( [ 'en' ] , $this->outdated() ) ;

        $this->register->change( self::GUIDE , [ 'outdated' => [] ] , 'paul' ) ;
        $this->assertSame( [] , $this->outdated() ) ;

        $this->register->change( self::GUIDE , [ 'outdated' => [ 'en' ] ] , 'paul' ) ;
        $this->register->change( self::GUIDE , [ 'outdated' => null ] , 'paul' ) ;
        $this->assertSame( [] , $this->outdated() ) ;
        $this->assertCount( 1 , $this->revisions->rows ) ;
    }

    public function testADraftThatChangedIsNotPublished() :void
    {
        $this->create() ;
        $this->register->write( self::GUIDE , self::SAYS , null , 'marie' ) ;

        $date = $this->draftDate() ;

        $this->assertRefused( ApiReason::HELP_DRAFT_CHANGED , fn() => $this->register->publish( self::GUIDE , null , 'paul' ) ) ;

        $this->guides->before = fn() => $this->register->write( self::GUIDE , [ 'text' => [ 'fr' => 'Autre' ] ] , $date , 'marie' ) ;

        $this->assertRefused( ApiReason::HELP_DRAFT_CHANGED , fn() => $this->register->publish( self::GUIDE , $date , 'paul' ) ) ;
        $this->assertSame( [] , $this->revisions->rows ) ; // what was not published is not kept
        $this->assertSame( HelpGuideStatus::DRAFT , $this->guides->rows[ self::GUIDE ][ 'status' ] ) ;
    }

    public function testTheLastContentsAreKept() :void
    {
        for( $day = 1 ; $day <= 12 ; $day++ )
        {
            $this->now = sprintf( '2030-01-%02dT00:00:00Z' , $day ) ;

            $this->publish() ;
        }

        $dates = array_column( $this->revisions->rows , 'datePublished' ) ;

        $this->assertCount( HelpRegister::MAX_REVISIONS , $dates ) ;
        $this->assertSame( [ '2030-01-03T00:00:00.000Z' , '2030-01-12T00:00:00.000Z' ] , [ min( $dates ) , max( $dates ) ] ) ;

        $this->revisions->conflict = true ; // somebody is removing the same ones

        $this->publish() ;

        $this->assertCount( 11 , $this->revisions->rows ) ;
    }

    public function testAGuideIsTakenOfflineThenPutBackAsItWas() :void
    {
        $this->create() ;

        $this->assertRefused( ApiReason::HELP_GUIDE_NOT_ONLINE , fn() => $this->register->unpublish( self::GUIDE , 'paul' ) ) ;
        $this->assertRefused( ApiReason::HELP_DRAFT_MISSING , fn() => $this->register->publish( self::GUIDE , null , 'paul' ) ) ;

        $this->publish() ;

        $this->assertRefused( ApiReason::HELP_DRAFT_MISSING , fn() => $this->register->publish( self::GUIDE , null , 'paul' ) ) ;

        $this->register->unpublish( self::GUIDE , 'paul' ) ;

        $offline = $this->guides->rows[ self::GUIDE ] ;

        $this->assertSame( [ HelpGuideStatus::UNPUBLISHED , 'paul' , self::SAYS[ 'text' ] ] , [ $offline[ 'status' ] , $offline[ 'modifiedBy' ] , $offline[ 'text' ] ] ) ;
        $this->assertRefused( ApiReason::HELP_DRAFT_MISSING , fn() => $this->register->publish( self::GUIDE , 'a date' , 'paul' ) ) ;

        $this->now = '2030-02-01T00:00:00Z' ;
        $this->register->publish( self::GUIDE , null , 'paul' ) ;

        $back = $this->guides->rows[ self::GUIDE ] ;

        $this->assertSame( [ HelpGuideStatus::PUBLISHED , $offline[ 'datePublished' ] , 'marie' ] , [ $back[ 'status' ] , $back[ 'datePublished' ] , $back[ 'publishedBy' ] ] ) ;
        $this->assertCount( 1 , $this->revisions->rows ) ;
    }

    // =========================================================================
    // Sorting and removing
    // =========================================================================

    public function testTheGuidesOfASubjectAreSorted() :void
    {
        foreach( [ 'a' , 'b' , 'c' ] as $name )
        {
            $this->register->create( $name , [ 'about' => 'selling' ] , 'marie' ) ;
        }

        $this->register->create( 'other' , [ 'about' => 'media' ] , 'marie' ) ;
        $this->register->order( 'selling' , [ 'c' , 'a' , 'b' ] ) ;

        $this->assertSame( [ 'a' => 2 , 'b' => 3 , 'c' => 1 , 'other' => 1 ] , array_column( $this->guides->rows , 'position' , '_key' ) ) ;
        $this->assertTrue( $this->guides->untouched ) ;

        $before = $this->guides->rows ;

        foreach( [ [ 'a' , 'b' ] , [ 'a' , 'b' , 'other' ] , [ 'a' , 'b' , 'c' , 'other' ] , [ 'a' , 'a' , 'b' ] ] as $names )
        {
            $this->assertRefused( ApiReason::HELP_ORDER_MISMATCH , fn() => $this->register->order( 'selling' , $names ) ) ;
        }

        $this->assertSame( $before , $this->guides->rows ) ;

        $this->guides->before = fn() => $this->register->remove( 'b' ) ;

        $this->assertRefused( ApiReason::HELP_ORDER_MISMATCH , fn() => $this->register->order( 'selling' , [ 'a' , 'b' , 'c' ] ) ) ;

        $this->guides->error = ErrorCode::ARANGO_CONFLICT ;

        $this->expectException( ArangoException::class ) ;

        $this->register->order( 'selling' , [ 'a' , 'c' ] ) ;
    }

    public function testAGuideIsRemovedWithWhatItSaid() :void
    {
        $this->publish() ;
        $this->revisions->insert( [ 'doc' => [ '_key' => 'kept' , 'isPartOf' => 'other' , 'datePublished' => 'x' ] ] ) ;

        $this->register->remove( self::GUIDE ) ;

        $this->assertSame( [] , $this->guides->rows ) ;
        $this->assertSame( [ 'kept' ] , array_keys( $this->revisions->rows ) ) ;
    }

    public function testAnUnknownGuideIsNotFound() :void
    {
        $this->assertNotFound( fn() => $this->register->change   ( 'unknown' , [] , null ) ) ;
        $this->assertNotFound( fn() => $this->register->discard  ( 'unknown' , null , null ) ) ;
        $this->assertNotFound( fn() => $this->register->publish  ( 'unknown' , null , null ) ) ;
        $this->assertNotFound( fn() => $this->register->remove   ( 'unknown' ) ) ;
        $this->assertNotFound( fn() => $this->register->unpublish( 'unknown' , null ) ) ;
        $this->assertNotFound( fn() => $this->register->write    ( 'unknown' , [] , null , null ) ) ;
    }

    public function testTheDateIsThatOfTheSystemByDefault() :void
    {
        $register = new HelpRegister( $this->guides , $this->revisions , new HelpModel( [ 'selling' => [ '_key' => 'selling' ] ] ) , [ 'fr' ] ) ;

        $register->create( self::GUIDE , [ 'about' => 'selling' , ...self::SAYS ] , null ) ;

        $this->assertEqualsWithDelta( time() , strtotime( $this->draftDate() ) , 5 ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Asserts that some fields are refused, and no other.
     *
     * @param list<string> $fields
     */
    private function assertInvalid( array $fields , callable $write ) :void
    {
        try
        {
            $write() ;
        }
        catch( InvalidFieldsException $exception )
        {
            $this->assertSame( $fields , array_keys( $exception->errors ) ) ;
            return ;
        }

        $this->fail( implode( ', ' , $fields ) . ' was taken.' ) ;
    }

    /**
     * Asserts that nothing is found.
     */
    private function assertNotFound( callable $write ) :void
    {
        try
        {
            $write() ;
        }
        catch( Error404 $exception )
        {
            $this->assertSame( 404 , $exception->getCode() ) ;
            return ;
        }

        $this->fail( 'It was found.' ) ;
    }

    /**
     * Asserts that a write is refused, and why.
     */
    private function assertRefused( string $reason , callable $write ) :void
    {
        try
        {
            $write() ;
        }
        catch( HelpRefusedException $exception )
        {
            $this->assertSame( $reason , $exception->reason ) ;
            return ;
        }

        $this->fail( $reason . ' was not told.' ) ;
    }

    /**
     * Creates the guide.
     */
    private function create() :void
    {
        $this->register->create( self::GUIDE , [ 'about' => 'selling' ] , 'marie' ) ;
    }

    /**
     * Returns the date of the draft of the guide.
     */
    private function draftDate() :?string
    {
        return $this->guides->rows[ self::GUIDE ][ 'draft' ][ 'modified' ] ?? null ;
    }

    /**
     * Returns the translations of the guide that are behind.
     *
     * @return list<string>
     */
    private function outdated() :array
    {
        return $this->guides->rows[ self::GUIDE ][ 'outdated' ] ;
    }

    /**
     * Writes the guide and publishes it. It is created first when it does not exist.
     *
     * @param array<string, mixed> $says
     */
    private function publish( array $says = [] ) :void
    {
        if( !isset( $this->guides->rows[ self::GUIDE ] ) )
        {
            $this->create() ;
        }

        $this->register->write( self::GUIDE , [ ...self::SAYS , ...$says ] , $this->draftDate() , 'marie' ) ;
        $this->register->publish( self::GUIDE , $this->draftDate() , 'marie' ) ;
    }

    /**
     * Returns the register of guides that may have readers : the role 7 and the account 42 exist.
     */
    private function registerWithReaders() :HelpRegister
    {
        return new HelpRegister
        (
            $this->guides ,
            $this->revisions ,
            new HelpModel( [ 'selling' => [ '_key' => 'selling' ] ] ) ,
            [ 'fr' , 'en' ] ,
            audience : new AudienceRegister( $this->guides , new HelpModel( [ '7' => [ '_key' => '7' ] ] ) , new HelpModel( [ '42' => [ '_key' => '42' ] ] ) )
        ) ;
    }
}
