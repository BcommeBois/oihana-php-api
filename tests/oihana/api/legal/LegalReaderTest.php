<?php

namespace tests\oihana\api\legal ;

use Closure ;
use DateTimeImmutable ;

use oihana\api\audience\AudienceMember ;
use oihana\api\legal\LegalReader ;
use oihana\exceptions\http\Error404 ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\enumerations\LegalDocumentStatus ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

/**
 * What a reader sees of the texts people read or accept, and what only those who write see.
 *
 * The first version of the text is in force since January, the second one comes into force on March 16th.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalReader::class )]
final class LegalReaderTest extends TestCase
{
    protected function setUp() :void
    {
        $this->documents = new LegalModel() ;
        $this->versions  = new LegalModel() ;
        $this->reader    = new LegalReader( $this->documents , $this->versions , 'fr' , fn() => new DateTimeImmutable( $this->now ) ) ;

        $this->text( 'personal-data' , [ 'alternateName' => [ 'fr' => 'Vos données' , 'en' => 'Your data' ] ] ) ;

        $this->versions->rows =
        [
            'personal-data-1' =>
            [
                '_key' => 'personal-data-1' , 'isPartOf' => 'personal-data' , 'version' => 1 , 'author' => '42' , 'publishedBy' => '7' ,
                'headline' => [ 'fr' => 'Titre 1' ] , 'text' => [ 'fr' => 'Contenu 1' ] , 'inLanguage' => [ 'fr' ] ,
                'validFrom' => '2030-01-05T00:00:00Z' , 'datePublished' => '2030-01-04T00:00:00Z' , 'created' => 'c' , 'modified' => 'm' ,
            ] ,
            'personal-data-2' =>
            [
                '_key' => 'personal-data-2' , 'isPartOf' => 'personal-data' , 'version' => 2 , 'author' => '42' , 'publishedBy' => '7' ,
                'headline' => [ 'fr' => 'Titre 2' , 'en' => 'Title 2' ] , 'text' => [ 'fr' => 'Contenu 2' , 'en' => 'Content 2' ] ,
                'changeSummary' => [ 'fr' => 'Une durée' , 'en' => 'A period' ] , 'inLanguage' => [ 'fr' , 'en' ] ,
                'validFrom' => '2030-03-16T00:00:00Z' , 'datePublished' => '2030-01-04T00:00:00Z' , 'created' => 'c' , 'modified' => 'm' ,
            ] ,
            'personal-data-draft' =>
            [
                '_key' => 'personal-data-draft' , 'isPartOf' => 'personal-data' , 'author' => '42' , 'modified' => '2030-02-01T09:00:00.123Z' ,
                'headline' => [ 'fr' => 'Titre 3' ] , 'text' => [ 'fr' => 'Contenu 3' ] ,
            ] ,
        ] ;
    }

    /**
     * The texts, in memory.
     */
    private LegalModel $documents ;

    /**
     * The current date.
     */
    private string $now = '2030-03-01T09:00:00Z' ;

    /**
     * What reads the texts.
     */
    private LegalReader $reader ;

    /**
     * Their versions, in memory.
     */
    private LegalModel $versions ;

    // =========================================================================
    // A reader
    // =========================================================================

    public function testAReaderSeesTheVersionInForceWithWhatItSays() :void
    {
        $text = $this->reader->document( 'personal-data' , $this->roles() ) ;

        $this->assertSame( [ 'fr' => 'Vos données' , 'en' => 'Your data' ] , $text->alternateName ) ;
        $this->assertSame( 1 , $text->currentVersion->version ) ;
        $this->assertSame( [ 'fr' => 'Contenu 1' ] , $text->currentVersion->text ) ;
        $this->assertSame( LegalDocumentStatus::PUBLISHED , $text->currentVersion->creativeWorkStatus ) ;
    }

    public function testNothingTellsAReaderWhatIsNotTheirs() :void
    {
        $text = $this->reader->document( 'personal-data' , $this->roles() ) ;

        foreach( [ 'draft' , 'upcomingVersion' , 'roles' , 'retiredAt' , 'retiredBy' , 'created' , 'modified' , 'creativeWorkStatus' ] as $field )
        {
            $this->assertObjectNotHasProperty( $field , $text ) ;
        }

        $version = $this->reader->version( 'personal-data' , 1 , $this->roles() ) ;

        foreach( [ $text->currentVersion , $version , $this->reader->versions( 'personal-data' , $this->roles() )[ 0 ] ] as $shown )
        {
            foreach( [ 'author' , 'publishedBy' , 'cancelledAt' , 'cancelledBy' , 'cancelledReason' , 'created' , 'modified' ] as $field )
            {
                $this->assertObjectNotHasProperty( $field , $shown ) ;
            }

            $this->assertNull( $shown->validThrough ) ; // the end would tell that another one comes
        }
    }

    public function testTheListGivesTheTextsByNameWithoutWhatTheySay() :void
    {
        $this->text( 'cookies' ) ;
        $this->text( 'terms' ) ;

        $this->versions->rows[ 'cookies-1' ] = [ '_key' => 'cookies-1' , 'isPartOf' => 'cookies' , 'version' => 1 , 'datePublished' => '2030-01-01T00:00:00Z' , 'headline' => [ 'fr' => 'Cookies' ] , 'validFrom' => '2030-01-01T00:00:00Z' ] ;

        $texts = $this->reader->documents( $this->roles() ) ;

        $this->assertSame( [ 'cookies' , 'personal-data' ] , array_column( $texts , 'name' ) ) ; // the terms have no version
        $this->assertSame( [ 'fr' => 'Cookies' ] , $texts[ 0 ]->currentVersion->headline ) ;
        $this->assertSame( [ 'fr' => 'Titre 1' ] , $texts[ 1 ]->currentVersion->headline ) ;
        $this->assertObjectNotHasProperty( 'text' , $texts[ 1 ]->currentVersion ) ;
        $this->assertObjectNotHasProperty( 'roles' , $texts[ 1 ] ) ;
    }

    public function testAVersionToComeOrCancelledIsNotFound() :void
    {
        $numbers = fn() :array => array_column( $this->reader->versions( 'personal-data' , $this->roles() ) , 'version' ) ;

        $this->assertSame( [ 1 ] , $numbers() ) ;
        $this->assertNotFound( fn() => $this->reader->version( 'personal-data' , 2 , $this->roles() ) ) ;

        $this->now = '2030-03-18T09:00:00Z' ;

        $versions = $this->reader->versions( 'personal-data' , $this->roles() ) ;

        $this->assertSame( [ 2 , 1 ] , $numbers() ) ;
        $this->assertSame( [ LegalDocumentStatus::PUBLISHED , LegalDocumentStatus::REPLACED ] , array_column( $versions , 'creativeWorkStatus' ) ) ;
        $this->assertSame( '2030-03-16T00:00:00Z' , $versions[ 1 ]->validThrough ) ;
        $this->assertObjectNotHasProperty( 'text' , $versions[ 0 ] ) ;
        $this->assertSame( [ 'fr' => 'Contenu 1' ] , $this->reader->version( 'personal-data' , 1 , $this->roles() )->text ) ;

        $this->versions->rows[ 'personal-data-2' ][ 'cancelledAt' ] = '2030-03-17T09:00:00Z' ;

        $this->assertSame( [ 1 ] , $numbers() ) ;
        $this->assertNotFound( fn() => $this->reader->version( 'personal-data' , 2 , $this->roles() ) ) ;
        $this->assertSame( 1 , $this->reader->document( 'personal-data' , $this->roles() )->currentVersion->version ) ;
    }

    public function testATextWithoutAVersionInForceIsNotFound() :void
    {
        $this->versions->rows[ 'personal-data-1' ][ 'cancelledAt' ] = '2030-02-01T09:00:00Z' ;

        $this->assertHidden() ;

        unset( $this->versions->rows[ 'personal-data-1' ][ 'cancelledAt' ] ) ;

        $this->versions->rows[ 'personal-data-1' ][ 'validThrough' ] = '2030-02-01T09:00:00Z' ;

        $this->assertHidden() ;
    }

    public function testARetiredTextIsNotFound() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'retiredAt' ] = '2030-02-01T09:00:00Z' ;

        $this->assertHidden() ;
    }

    public function testATextForSomeRolesIsForThemAlone() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'roles' ] = [ '12' , '13' ] ;

        $this->assertHidden() ;
        $this->assertHidden( '14' ) ;

        $this->assertCount( 1 , $this->reader->documents( $this->roles( '13' , '14' ) ) ) ;
        $this->assertSame( 'personal-data' , $this->reader->document( 'personal-data' , $this->roles( '13' , '14' ) )->name ) ;
    }

    public function testTheRolesAreNotAskedForATextForEverybody() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'roles' ] = [] ;

        $this->assertCount( 1 , $this->reader->documents( fn() => $this->fail( 'The roles were asked.' ) ) ) ;
    }

    public function testAnUnknownTextIsNotFound() :void
    {
        foreach( [ $this->roles() , null ] as $roles )
        {
            $this->assertNotFound( fn() => $this->reader->document( 'terms' , $roles ) ) ;
            $this->assertNotFound( fn() => $this->reader->versions( 'terms' , $roles ) ) ;
        }

        $this->assertNotFound( fn() => $this->reader->draft( 'terms' ) ) ;
    }

    // =========================================================================
    // The search
    // =========================================================================

    public function testASearchFindsATextByItselfOrByWhatItsVersionSays() :void
    {
        $this->searchable() ;
        $this->text( 'cookies' , [ 'alternateName' => [ 'fr' => 'Les cookies' ] , 'description' => [ 'fr' => 'Une page' ] ] ) ;
        $this->version( 'cookies' , 1 , [ 'text' => [ 'fr' => 'Treize mois' , 'en' => 'Thirteen months' ] , 'validFrom' => '2030-01-01T00:00:00Z' ] ) ;

        $this->assertFound( [ 'cookies' ]                   , 'cookies' ) ;     // the short name
        $this->assertFound( [ 'cookies' ]                   , 'Une page' ) ;    // the description
        $this->assertFound( [ 'personal-data' ]             , 'Vos données' ) ; // the title
        $this->assertFound( [ 'cookies' ]                   , 'Treize' ) ;      // what it says
        $this->assertFound( [ 'cookies' ]                   , 'Thirteen' ) ;    // in every language
        $this->assertFound( [ 'personal-data' ]             , 'Titre 1' ) ;     // the title of the version
        $this->assertFound( [ 'cookies' , 'personal-data' ] , 'o' ) ;
        $this->assertFound( []                              , 'nowhere' ) ;
    }

    public function testASearchTellsNothingOfWhatAReaderDoesNotSee() :void
    {
        $this->searchable() ;

        $this->assertFound( [ 'personal-data' ] , 'Contenu 1' ) ;

        foreach( [ 'Contenu 2' , 'Une durée' , 'Contenu 3' ] as $hidden )
        {
            $this->assertFound( [] , $hidden ) ; // to come, or being written
            $this->assertSame( [ 'personal-data' ] , $this->names( null , $hidden ) ) ;
        }

        $this->assertNotContains( 'personal-data-2' , array_column( array_filter( $this->versions->searches , fn( array $search ) :bool => $search[ 1 ] === 'Contenu 1' ) , 0 ) ) ;

        $this->now = '2030-03-18T09:00:00Z' ;

        $this->assertFound( [ 'personal-data' ] , 'Contenu 2' ) ;
        $this->assertFound( []                  , 'Contenu 1' ) ; // replaced : the text no longer says it
        $this->assertSame( [] , $this->names( null , 'Contenu 1' ) ) ;

        $this->versions->rows[ 'personal-data-2' ][ 'cancelledAt' ] = '2030-03-17T09:00:00Z' ;

        $this->assertFound( [] , 'Contenu 2' ) ;
        $this->assertSame( [] , $this->names( null , 'Contenu 2' ) ) ; // cancelled : no longer shown with the text
    }

    public function testASearchTellsNothingOfATextForSomebodyElse() :void
    {
        $this->searchable() ;

        $this->documents->rows[ 'personal-data' ][ 'roles' ] = [ '12' ] ;

        foreach( [ 'Vos données' , 'Contenu 1' ] as $search )
        {
            $this->assertFound( [] , $search , '14' ) ;
            $this->assertFound( [ 'personal-data' ] , $search , '12' ) ;
        }

        $this->documents->rows[ 'personal-data' ][ 'retiredAt' ] = '2030-02-01T09:00:00Z' ;

        $this->assertFound( [] , 'Vos données' , '12' ) ;
        $this->assertSame( [ 'personal-data' ] , $this->names( null , 'Vos données' ) ) ;
    }

    public function testASearchWithoutWordsGivesEveryText() :void
    {
        $this->searchable() ;

        foreach( [ null , '' , '  ' , ' , ' ] as $search )
        {
            $this->assertFound( [ 'personal-data' ] , $search ) ;
        }

        $this->assertSame( [] , [ ...$this->documents->searches , ...$this->versions->searches ] ) ;
    }

    /**
     * A model that tells no field to search in gives everything to who searches it : it is left aside.
     */
    public function testAModelWithoutAFieldToSearchInFindsNothing() :void
    {
        $this->documents->searchable = [ 'name' ] ;

        $this->assertFound( [ 'personal-data' ] , 'personal' ) ;
        $this->assertFound( []                  , 'Contenu 1' ) ;

        $this->documents->searchable = [] ;
        $this->versions->searchable  = [ 'text.fr' ] ;

        $this->assertFound( []                  , 'personal' ) ;
        $this->assertFound( [ 'personal-data' ] , 'Contenu 1' ) ;

        $this->versions->searchable = [] ;

        $this->assertFound( [ 'personal-data' ] , 'nowhere' ) ; // nothing is searched
    }

    public function testASearchAmongNoTextFindsNothing() :void
    {
        $this->searchable() ;

        $this->documents->rows = [] ;

        $this->assertFound( [] , 'personal' ) ;
        $this->assertSame( [] , $this->names( null , 'personal' ) ) ;

        $this->text( 'terms' ) ; // it has no version yet

        $this->assertSame( [ 'terms' ] , $this->names( null , 'terms' ) ) ;
    }

    // =========================================================================
    // The languages
    // =========================================================================

    public function testATextIsReadInTheLanguageAskedOrInTheFirstOne() :void
    {
        $text = $this->reader->document( 'personal-data' , $this->roles() , 'en' ) ;

        $this->assertSame( 'Your data' , $text->alternateName ) ;
        $this->assertSame( 'Titre 1'   , $text->currentVersion->headline ) ; // not translated
        $this->assertSame( 'Contenu 1' , $text->currentVersion->text ) ;
        $this->assertSame( [ 'fr' ]    , $text->currentVersion->inLanguage ) ;

        $this->now = '2030-03-18T09:00:00Z' ;

        $version = $this->reader->version( 'personal-data' , 2 , $this->roles() , 'en' ) ;

        $this->assertSame( [ 'Title 2' , 'Content 2' , 'A period' ] , [ $version->headline , $version->text , $version->changeSummary ] ) ;
        $this->assertSame( [ 'Title 2' , 'Titre 1' ] , array_column( $this->reader->versions( 'personal-data' , $this->roles() , 'en' ) , 'headline' ) ) ;
        $this->assertSame( 'Your data' , $this->reader->documents( $this->roles() , 'en' )[ 0 ]->alternateName ) ;
    }

    public function testAnEmptyTranslationIsNoTranslation() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'alternateName' ] = [ 'fr' => 'Vos données' , 'en' => '' ] ;
        $this->documents->rows[ 'personal-data' ][ 'description' ]   = [ 'fr' => 'Une page'    , 'en' => null ] ;

        $text = $this->reader->document( 'personal-data' , $this->roles() , 'en' ) ;

        $this->assertSame( [ 'Vos données' , 'Une page' ] , [ $text->alternateName , $text->description ] ) ;
    }

    /**
     * Wherever a version is shown, it tells whether it has to be read in full : never nothing, even when it was published before
     * that could be told.
     */
    public function testAVersionAlwaysTellsWhetherItIsReadInFull() :void
    {
        $told = function() :array
        {
            $listed = $this->reader->documents( null )[ 0 ] ;
            $text   = $this->reader->document( 'personal-data' , null ) ;
            $answer = (object) [ 'document' => 'personal-data' , 'object' => 'personal-data-1' , 'inLanguage' => 'fr' ] ;

            return array_column
            (
                [
                    $listed->currentVersion , $listed->draft , $listed->upcomingVersion ,
                    $text->currentVersion , $text->draft , $text->upcomingVersion ,
                    $this->reader->document( 'personal-data' , $this->roles() )->currentVersion ,
                    $this->reader->documents( $this->roles() )[ 0 ]->currentVersion ,
                    $this->reader->draft( 'personal-data' ) ,
                    $this->reader->version( 'personal-data' , 1 , $this->roles() ) ,
                    $this->reader->answer( $answer )->object ,
                    $this->reader->answers( [ $answer ] )[ 0 ]->object ,
                ] ,
                LegalDocumentVersion::FULL_READ_REQUIRED
            ) ;
        } ;

        $this->assertSame( array_fill( 0 , 12 , false ) , $told() ) ;

        foreach( array_keys( $this->versions->rows ) as $key )
        {
            $this->versions->rows[ $key ][ LegalDocumentVersion::FULL_READ_REQUIRED ] = true ;
        }

        $this->assertSame( array_fill( 0 , 12 , true ) , $told() ) ;
    }

    // =========================================================================
    // Who writes
    // =========================================================================

    public function testWhoWritesSeesEverything() :void
    {
        $text = $this->reader->document( 'personal-data' , null , 'en' ) ;

        $this->assertSame( [ 1 , 2 , null ] , [ $text->currentVersion->version , $text->upcomingVersion->version , $text->draft->version ] ) ;
        $this->assertSame( 'Contenu 1' , $text->currentVersion->text ) ;
        $this->assertSame( LegalDocumentStatus::DRAFT , $text->draft->creativeWorkStatus ) ;
        $this->assertObjectNotHasProperty( 'text' , $text->draft ) ;
        $this->assertSame( [ '42' , '7' ] , [ $text->currentVersion->author , $text->currentVersion->publishedBy ] ) ;
        $this->assertObjectNotHasProperty( 'creativeWorkStatus' , $text ) ;

        $this->assertSame( [ 2 , 1 ] , array_column( $this->reader->versions( 'personal-data' , null ) , 'version' ) ) ; // a draft has no number
        $this->assertSame( 'Content 2' , $this->reader->version( 'personal-data' , 2 , null , 'en' )->text ) ;
    }

    public function testWhoWritesSeesATextNobodyReads() :void
    {
        $this->text( 'terms' , [ 'roles' => [ '12' ] ] ) ;

        $this->documents->rows[ 'personal-data' ][ 'retiredAt' ] = '2030-02-01T09:00:00Z' ;

        [ $retired , $new ] = $this->reader->documents( null ) ;

        $this->assertSame( LegalDocumentStatus::RETIRED , $retired->creativeWorkStatus ) ;
        $this->assertSame( [ 'terms' , [ '12' ] ] , [ $new->name , $new->roles ] ) ;
        $this->assertNull( $new->currentVersion ) ;
        $this->assertNull( $this->reader->document( 'terms' , null )->currentVersion ) ;
        $this->assertSame( [] , $this->reader->versions( 'terms' , null ) ) ;
        $this->assertNotFound( fn() => $this->reader->draft( 'terms' ) ) ;
    }

    /**
     * Nobody is told whom a text names, not even those it does.
     */
    public function testATextNamesPeopleBesidesItsRoles() :void
    {
        $text = &$this->documents->rows[ 'personal-data' ] ;
        $text = [ ...$text , 'roles' => [ '12' ] , 'users' => [ '43' ] , 'restricted' => true ] ;

        $this->assertHidden( '13' ) ;

        $text[ 'users' ][] = '42' ;

        $read = $this->reader->document( 'personal-data' , $this->roles( '13' ) ) ;

        $this->assertCount( 1 , $this->reader->documents( $this->roles( '13' ) ) ) ;
        $this->assertCount( 1 , $this->reader->versions( 'personal-data' , $this->roles() ) ) ;
        $this->assertObjectNotHasProperty( 'users' , $read ) ;
        $this->assertObjectNotHasProperty( 'restricted' , $read ) ;
    }

    public function testATextWhoseLastReaderIsGoneIsForNobody() :void
    {
        $this->documents->rows[ 'personal-data' ] = [ ...$this->documents->rows[ 'personal-data' ] , 'roles' => [] , 'users' => [] , 'restricted' => true ] ;

        $this->assertHidden( '12' ) ;
        $this->assertTrue( $this->reader->document( 'personal-data' , null )->restricted ) ;
        $this->assertTrue( $this->reader->audience( 'personal-data' )->restricted ) ;
    }

    public function testWhoWritesSeesWhoATextIsForEvenAnOlderOne() :void
    {
        $this->text( 'cookies' , [ 'roles' => [ '12' ] , 'users' => [ '42' ] , 'restricted' => true ] ) ;
        $this->text( 'terms'   , [ 'roles' => [ '12' ] ] ) ; // before a text could name people

        $told = array_map( static fn( object $text ) :array => [ $text->roles , $text->users , $text->restricted ] , $this->reader->documents( null ) ) ;

        $this->assertSame( [ [ [ '12' ] , [ '42' ] , true ] , [ null , [] , false ] , [ [ '12' ] , [] , true ] ] , $told ) ;
        $this->assertSame( [ [ '12' ] , [ '42' ] ] , [ $this->reader->audience( 'cookies' )->roles , $this->reader->audience( 'cookies' )->users ] ) ;
    }

    public function testWhoWritesSeesAVersionCancelled() :void
    {
        $this->versions->rows[ 'personal-data-2' ] = [ ...$this->versions->rows[ 'personal-data-2' ] , 'cancelledAt' => '2030-02-20T09:00:00Z' , 'cancelledBy' => '7' , 'cancelledReason' => 'La durée est fausse' ] ;

        $version = $this->reader->version( 'personal-data' , 2 , null ) ;

        $this->assertSame( [ LegalDocumentStatus::CANCELLED , '7' , 'La durée est fausse' ] , [ $version->creativeWorkStatus , $version->cancelledBy , $version->cancelledReason ] ) ;
        $this->assertNull( $this->reader->document( 'personal-data' , null )->upcomingVersion ) ;
    }

    public function testADraftIsReadWithItsDateAsItIsStored() :void
    {
        $draft = $this->reader->draft( 'personal-data' ) ;

        $this->assertSame( [ '2030-02-01T09:00:00.123Z' , [ 'fr' => 'Contenu 3' ] ] , [ $draft->modified , $draft->text ] ) ;
        $this->assertSame( 'Contenu 3' , $this->reader->draft( 'personal-data' , 'en' )->text ) ;
    }

    /**
     * Who follows a text learns who it is for, and which versions suffice, even once it is retired or before it is published.
     */
    public function testWhoATextIsFor() :void
    {
        $audience = $this->reader->audience( 'personal-data' ) ;

        $this->assertSame( 'personal-data' , $audience->name ) ;
        $this->assertSame( [] , $audience->roles ) ;
        $this->assertFalse( $audience->retired ) ;
        $this->assertSame( [ 1 ] , $audience->sufficient() ) ; // the second one is to come

        $this->text( 'terms' , [ 'roles' => [ '12' ] , 'retiredAt' => '2030-02-01T09:00:00Z' ] ) ;

        $terms = $this->reader->audience( 'terms' ) ;

        $this->assertSame( [ '12' ] , $terms->roles ) ;
        $this->assertTrue( $terms->retired ) ;
        $this->assertSame( [] , $terms->sufficient() ) ;

        $this->assertNotFound( fn() => $this->reader->audience( 'cookies' ) ) ;
    }

    public function testTheClockOfTheSystemIsReadByDefault() :void
    {
        foreach( [ 'personal-data-1' => '2001-01-05T00:00:00Z' , 'personal-data-2' => '2002-01-05T00:00:00Z' ] as $key => $date )
        {
            $this->versions->rows[ $key ] = [ ...$this->versions->rows[ $key ] , 'datePublished' => $date , 'validFrom' => $date ] ;
        }

        $reader = new LegalReader( $this->documents , $this->versions , 'fr' ) ;

        $this->assertSame( 2 , $reader->document( 'personal-data' , $this->roles() )->currentVersion->version ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Asserts which texts a reader finds, by a search.
     *
     * @param list<string> $names
     */
    private function assertFound( array $names , ?string $search , string ...$roles ) :void
    {
        $this->assertSame( $names , $this->names( $this->roles( ...$roles ) , $search ) , sprintf( 'Searching "%s".' , $search ) ) ;
    }

    /**
     * Asserts that a reader finds nothing of the text.
     */
    private function assertHidden( string ...$roles ) :void
    {
        $this->assertSame( [] , $this->reader->documents( $this->roles( ...$roles ) ) ) ;
        $this->assertNotFound( fn() => $this->reader->document( 'personal-data' , $this->roles( ...$roles ) ) ) ;
        $this->assertNotFound( fn() => $this->reader->versions( 'personal-data' , $this->roles( ...$roles ) ) ) ;
        $this->assertNotFound( fn() => $this->reader->version( 'personal-data' , 1 , $this->roles( ...$roles ) ) ) ;
    }

    /**
     * Asserts that a read finds nothing.
     */
    private function assertNotFound( Closure $read ) :void
    {
        try
        {
            $read() ;
        }
        catch( Error404 )
        {
            $this->addToAssertionCount( 1 ) ;

            return ;
        }

        $this->fail( 'It was found.' ) ;
    }

    /**
     * Returns the names of the texts a search finds.
     *
     * @return list<string>
     */
    private function names( ?Closure $roles , ?string $search ) :array
    {
        return array_column( $this->reader->documents( $roles , search : $search ) , 'name' ) ;
    }

    /**
     * Returns what gives a reader, the account 42, with their roles.
     */
    private function roles( string ...$keys ) :Closure
    {
        return static fn() :AudienceMember => new AudienceMember( '42' , array_values( $keys ) ) ;
    }

    /**
     * Tells the fields a search is made in.
     */
    private function searchable() :void
    {
        $this->documents->searchable = [ 'name' , 'alternateName.fr' , 'description.fr' ] ;
        $this->versions->searchable  = [ 'headline.fr' , 'changeSummary.fr' , 'text.fr' , 'text.en' ] ;
    }

    /**
     * Adds a text.
     *
     * @param array<string, mixed> $fields
     */
    private function text( string $name , array $fields = [] ) :void
    {
        $this->documents->rows[ $name ] = [ '_key' => $name , 'name' => $name , 'agreementType' => 'read' , ...$fields ] ;
    }

    /**
     * Adds a version, published.
     *
     * @param array<string, mixed> $fields
     */
    private function version( string $name , int $number , array $fields ) :void
    {
        $this->versions->rows[ "$name-$number" ] = [ '_key' => "$name-$number" , 'isPartOf' => $name , 'version' => $number , 'datePublished' => '2030-01-01T00:00:00Z' , ...$fields ] ;
    }
}
