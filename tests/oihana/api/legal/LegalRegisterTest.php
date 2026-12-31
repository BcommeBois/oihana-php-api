<?php

namespace tests\oihana\api\legal ;

use Closure ;
use DateTimeImmutable ;

use oihana\api\audience\AudienceRegister ;
use oihana\api\enums\ApiReason ;
use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\exceptions\LegalInvalidException ;
use oihana\api\exceptions\LegalRefusedException ;
use oihana\api\legal\LegalRegister ;
use oihana\api\legal\LegalTimeline ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\exceptions\http\Error404 ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\help\HelpModel ;

use xyz\oihana\schema\constants\LegalAgreementType ;
use xyz\oihana\schema\constants\LegalStrategy ;
use xyz\oihana\schema\enumerations\LegalDocumentStatus ;
use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

use function oihana\api\helpers\legal\legalFingerprint ;

/**
 * The life of a text people read or accept : its draft, its versions, and what its state refuses.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalRegister::class )]
final class LegalRegisterTest extends TestCase
{
    /**
     * The person who writes.
     */
    private const string LEA = '42' ;

    /**
     * The person who publishes.
     */
    private const string MARIE = '7' ;

    /**
     * The text.
     */
    private const string NAME = 'personal-data' ;

    protected function setUp() :void
    {
        $this->documents = new LegalModel() ;
        $this->versions  = new LegalModel() ;
        $this->register  = $this->register( [ 'fr' , 'en' ] ) ;

        $this->register->create( self::NAME , [ LegalDocument::AGREEMENT_TYPE => LegalAgreementType::READ ] ) ;
    }

    /**
     * The texts, in memory.
     */
    private LegalModel $documents ;

    /**
     * The current date.
     */
    private string $now = '2030-01-05T09:00:00Z' ;

    /**
     * The register.
     */
    private LegalRegister $register ;

    /**
     * The versions, in memory.
     */
    private LegalModel $versions ;

    /**
     * What a draft needs to be published, from the second version on too.
     *
     * @param array<string, mixed> $fields What is told otherwise.
     *
     * @return array<string, mixed>
     */
    private static function fields( array $fields = [] ) :array
    {
        return
        [
            LegalDocumentVersion::CHANGE_SUMMARY => [ 'fr' => 'Une durée change' ] ,
            LegalDocumentVersion::STRATEGY       => LegalStrategy::REMINDER ,
            Schema::HEADLINE                     => [ 'fr' => 'Vos données' ] ,
            Schema::TEXT                         => [ 'fr' => 'Le texte' ] ,
            ...$fields ,
        ] ;
    }

    /**
     * Runs a write that is not complete, and returns the fields it names.
     *
     * @return list<string>
     */
    private function invalid( callable $write ) :array
    {
        try
        {
            $write() ;
        }
        catch( LegalInvalidException $exception )
        {
            return array_keys( $exception->errors ) ;
        }

        return [] ;
    }

    /**
     * The date of the draft, as the person who writes or publishes it was shown ; `null` when there is none.
     */
    private function modified() :?string
    {
        return $this->versions->rows[ self::NAME . '-draft' ][ Schema::MODIFIED ] ?? null ;
    }

    /**
     * Writes a draft and publishes it.
     *
     * @param array<string, mixed> $fields What the draft tells otherwise.
     */
    private function publish( array $fields = [] , ?string $from = null , ?string $through = null ) :int
    {
        $this->register->write( self::NAME , self::fields( $fields ) , $this->modified() , self::LEA ) ;

        return $this->register->publish( self::NAME , $this->modified() , self::MARIE , $from , $through ) ;
    }

    /**
     * Runs a write that is refused, and returns the reason.
     */
    private function refusal( callable $write ) :?string
    {
        try
        {
            $write() ;
        }
        catch( LegalRefusedException $exception )
        {
            $this->assertSame( 409 , $exception->getCode() ) ;

            return $exception->reason ;
        }

        return null ;
    }

    /**
     * Returns the register of an application, on the clock of the test.
     *
     * @param list<string> $languages
     */
    private function register( array $languages ) :LegalRegister
    {
        return new LegalRegister( $this->documents , $this->versions , $languages , fn() :DateTimeImmutable => new DateTimeImmutable( $this->now ) ) ;
    }

    /**
     * The state of each version today, by the end of its key.
     *
     * @return array<string, string>
     */
    private function states() :array
    {
        $states   = [] ;
        $timeline = new LegalTimeline( $this->versions->rows , new DateTimeImmutable( $this->now ) ) ;

        foreach( $this->versions->rows as $key => $version )
        {
            $states[ substr( $key , strlen( self::NAME ) + 1 ) ] = $timeline->statusOf( $version ) ;
        }

        ksort( $states ) ;

        return $states ;
    }

    /**
     * Returns a version as it is kept.
     *
     * @return array<string, mixed>
     */
    private function version( int|string $number ) :array
    {
        return $this->versions->rows[ self::NAME . '-' . $number ] ;
    }

    /**
     * The first version, one published on the 3rd of March for the 16th, and cancelled on the 18th.
     */
    public function testAVersionCancelledGivesItsPlaceBack() :void
    {
        $this->assertSame( 1 , $this->publish() ) ;
        $this->assertSame( [ 1 => LegalDocumentStatus::PUBLISHED ] , $this->states() ) ;

        $this->now = '2030-03-03T09:00:00Z' ;

        $this->assertSame( 2 , $this->publish( from : '2030-03-16T00:00:00+01:00' ) ) ;
        $this->assertSame( '2030-03-15T23:00:00Z' , $this->version( 2 )[ LegalDocumentVersion::VALID_FROM ] ) ;
        $this->assertSame( LegalDocumentStatus::PUBLISHED , $this->states()[ 1 ] ) ;

        $this->now = '2030-03-18T09:00:00Z' ;

        $this->assertSame( LegalDocumentStatus::REPLACED , $this->states()[ 1 ] ) ;

        $this->register->cancel( self::NAME , 2 , ' La durée est fausse ' , self::MARIE ) ;

        $this->assertSame( [ 1 => LegalDocumentStatus::PUBLISHED , 2 => LegalDocumentStatus::CANCELLED ] , $this->states() ) ;
        $this->assertSame( '2030-03-18T09:00:00Z' , $this->version( 2 )[ LegalDocumentVersion::CANCELLED_AT ] ) ;
        $this->assertSame( self::MARIE , $this->version( 2 )[ LegalDocumentVersion::CANCELLED_BY ] ) ;
        $this->assertSame( 'La durée est fausse' , $this->version( 2 )[ LegalDocumentVersion::CANCELLED_REASON ] ) ;

        // Its number is not given again.
        $this->assertSame( 3 , $this->publish() ) ;
    }

    /**
     * A version tells who wrote it, who published it, when, in which languages, and has its fingerprint. The draft is gone.
     */
    public function testAVersionKeepsWhatWasPublished() :void
    {
        $this->publish( [ Schema::HEADLINE => [ 'en' => 'Your data' , 'fr' => 'Vos données' ] , Schema::TEXT => [ 'en' => 'The text' , 'fr' => 'Le texte' ] ] ) ;

        $version = $this->version( 1 ) ;

        $this->assertSame( [ self::NAME . '-1' ] , array_keys( $this->versions->rows ) ) ;
        $this->assertSame( 1 , $version[ Schema::VERSION ] ) ;
        $this->assertSame( self::LEA , $version[ Schema::AUTHOR ] ) ;
        $this->assertSame( self::MARIE , $version[ LegalDocumentVersion::PUBLISHED_BY ] ) ;
        $this->assertSame( self::NAME , $version[ Schema::IS_PART_OF ] ) ;
        $this->assertSame( '2030-01-05T09:00:00Z' , $version[ Schema::DATE_PUBLISHED ] ) ;
        $this->assertSame( '2030-01-05T09:00:00Z' , $version[ LegalDocumentVersion::VALID_FROM ] ) ;
        $this->assertSame( [ 'fr' , 'en' ] , $version[ Schema::IN_LANGUAGE ] ) ;
        $this->assertTrue( $version[ LegalDocumentVersion::REVIEW_REQUIRED ] ) ;
        $this->assertArrayNotHasKey( LegalDocumentVersion::CHANGE_SUMMARY , $version ) ; // the first one changes nothing
        $this->assertArrayNotHasKey( LegalDocumentVersion::VALID_THROUGH , $version ) ;
        $this->assertSame
        (
            legalFingerprint( self::NAME , 1 , [ 'fr' => 'Vos données' , 'en' => 'Your data' ] , [ 'fr' => 'Le texte' , 'en' => 'The text' ] ) ,
            $version[ LegalDocumentVersion::SHA256 ]
        ) ;
    }

    /**
     * A correction that asks nobody to read again is kept so.
     */
    public function testACorrectionAsksNobodyToReadAgain() :void
    {
        $this->publish() ;
        $this->publish( [ LegalDocumentVersion::REVIEW_REQUIRED => false ] ) ;

        $this->assertFalse( $this->version( 2 )[ LegalDocumentVersion::REVIEW_REQUIRED ] ) ;

        $this->register->write( self::NAME , [] , $this->modified() , self::LEA ) ;

        $this->assertTrue( $this->version( 'draft' )[ LegalDocumentVersion::REVIEW_REQUIRED ] ) ; // told anew each time
    }

    /**
     * Whether a text is read in full is kept with its version, and the next draft starts with it. Nothing told is false, and it
     * never keeps a draft from being published.
     */
    public function testWhetherATextIsReadInFullIsKeptFromAVersionToTheNext() :void
    {
        $kept = fn( int|string $number ) :mixed => $this->version( $number )[ LegalDocumentVersion::FULL_READ_REQUIRED ] ;

        $this->register->write( self::NAME , [] , $this->modified() , self::LEA ) ;
        $this->assertFalse( $kept( 'draft' ) ) ;

        $this->publish() ;
        $this->assertFalse( $kept( 1 ) ) ;

        $this->publish( [ LegalDocumentVersion::FULL_READ_REQUIRED => true ] ) ;
        $this->assertTrue( $kept( 2 ) ) ;

        $this->register->write( self::NAME , [] , $this->modified() , self::LEA ) ;
        $this->assertTrue( $kept( 'draft' ) ) ;

        $this->publish( [ LegalDocumentVersion::FULL_READ_REQUIRED => null ] ) ;
        $this->assertFalse( $kept( 3 ) ) ;
        $this->assertTrue( $kept( 2 ) ) ; // what was published does not change
    }

    /**
     * A draft and a version written before it could be told are not to be read in full.
     */
    public function testWhatWasWrittenBeforeIsNotToBeReadInFull() :void
    {
        $this->publish() ;

        unset( $this->versions->rows[ self::NAME . '-1' ][ LegalDocumentVersion::FULL_READ_REQUIRED ] ) ;

        $this->register->write( self::NAME , self::fields( [] ) , $this->modified() , self::LEA ) ;
        $this->assertFalse( $this->version( 'draft' )[ LegalDocumentVersion::FULL_READ_REQUIRED ] ) ;

        unset( $this->versions->rows[ self::NAME . '-draft' ][ LegalDocumentVersion::FULL_READ_REQUIRED ] ) ;

        $this->register->publish( self::NAME , $this->modified() , self::MARIE ) ;
        $this->assertFalse( $this->version( 2 )[ LegalDocumentVersion::FULL_READ_REQUIRED ] ) ;
    }

    /**
     * What is missing is named, language by language ; a language left out whole is not missing.
     *
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function drafts() :array
    {
        return
        [
            'complete'                  => [ [] , [] ] ,
            'no title'                  => [ [ Schema::HEADLINE => null ] , [ 'headline.fr' ] ] ,
            'an empty text'             => [ [ Schema::TEXT => [ 'fr' => " \n" ] ] , [ 'text.fr' ] ] ,
            'not in the first language' => [ [ Schema::HEADLINE => [ 'en' => 'Title' ] , Schema::TEXT => [ 'en' => 'Text' ] ] , [ 'headline.fr' , 'text.fr' , 'changeSummary.en' ] ] ,
            'a translation begun'       => [ [ Schema::HEADLINE => [ 'fr' => 'Titre' , 'en' => 'Title' ] ] , [ 'text.en' , 'changeSummary.en' ] ] ,
            'no summary of the changes' => [ [ LegalDocumentVersion::CHANGE_SUMMARY => null ] , [ 'changeSummary.fr' ] ] ,
            'no strategy'               => [ [ LegalDocumentVersion::STRATEGY => null ] , [ LegalDocumentVersion::STRATEGY ] ] ,
            'an unknown strategy'       => [ [ LegalDocumentVersion::STRATEGY => 'unknown' ] , [ LegalDocumentVersion::STRATEGY ] ] ,
            'no date limit'             => [ [ LegalDocumentVersion::STRATEGY => LegalStrategy::DEADLINE ] , [ LegalDocumentVersion::DEADLINE ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields   What the draft tells.
     * @param list<string>         $expected The fields named.
     */
    #[DataProvider( 'drafts' )]
    public function testADraftIsCompleteToBePublished( array $fields , array $expected ) :void
    {
        $this->publish() ;

        $this->assertSame( $expected , $this->invalid( fn() => $this->publish( $fields ) ) ) ;
        $this->assertArrayHasKey( self::NAME . ( $expected === [] ? '-2' : '-draft' ) , $this->versions->rows ) ;
    }

    /**
     * A language of the application is added without a line of code ; one it does not have is not published.
     */
    public function testTheLanguagesAreThoseOfTheApplication() :void
    {
        $this->register = $this->register( [ 'es' , 'fr' ] ) ;

        $this->assertSame( [ 'headline.es' , 'text.es' ] , $this->invalid( fn() => $this->publish() ) ) ;

        $texts = [ 'es' => 'Hola' , 'fr' => 'Bonjour' , 'de' => 'Hallo' ] ;

        $this->publish( [ Schema::HEADLINE => $texts , Schema::TEXT => $texts ] ) ;

        $this->assertSame( [ 'es' , 'fr' ] , $this->version( 1 )[ Schema::IN_LANGUAGE ] ) ;
        $this->assertSame( [ 'es' => 'Hola' , 'fr' => 'Bonjour' ] , $this->version( 1 )[ Schema::TEXT ] ) ;
    }

    /**
     * The dates given when a version is published, and what is refused of them.
     *
     * @return array<string, array{0: string|null, 1: string|null, 2: string|null, 3: list<string>}>
     */
    public static function dates() :array
    {
        return
        [
            'now'                            => [ null , null , '2030-01-06' , [] ] ,
            'this very second'               => [ '2030-01-05T09:00:00Z' , null , '2030-01-06' , [] ] ,
            'a second ago'                   => [ '2030-01-05T08:59:59Z' , null , '2030-01-06' , [ LegalDocumentVersion::VALID_FROM ] ] ,
            'not a date'                     => [ 'soon enough' , null , '2030-01-06' , [ LegalDocumentVersion::VALID_FROM ] ] ,
            'ends after it starts'           => [ '2030-02-01' , '2030-02-02' , '2030-02-02' , [] ] ,
            'ends when it starts'            => [ '2030-02-01' , '2030-02-01' , '2030-02-02' , [ LegalDocumentVersion::VALID_THROUGH ] ] ,
            'an end that is not a date'      => [ null , 'later on' , '2030-02-02' , [ LegalDocumentVersion::VALID_THROUGH ] ] ,
            'a limit before it is in force'  => [ '2030-02-01' , null , '2030-01-20' , [ LegalDocumentVersion::DEADLINE ] ] ,
            'a start and an end both passed' => [ '2029-02-01' , '2029-03-01' , '2030-02-02' , [ LegalDocumentVersion::VALID_FROM , LegalDocumentVersion::VALID_THROUGH ] ] ,
        ] ;
    }

    /**
     * @param string|null  $from     When it comes into force.
     * @param string|null  $through  When it ends.
     * @param string|null  $deadline Until when it is read.
     * @param list<string> $expected The fields named.
     */
    #[DataProvider( 'dates' )]
    public function testTheDatesOfAVersionFollowOneAnother( ?string $from , ?string $through , ?string $deadline , array $expected ) :void
    {
        $fields = [ LegalDocumentVersion::DEADLINE => $deadline , LegalDocumentVersion::STRATEGY => LegalStrategy::DEADLINE ] ;

        $this->now = '2030-01-05T09:00:00.750Z' ; // a date is written to the second

        $this->assertSame( $expected , $this->invalid( fn() => $this->publish( $fields , $from , $through ) ) ) ;

        if( $expected === [] )
        {
            $this->assertSame( $deadline . 'T00:00:00Z' , $this->version( 1 )[ LegalDocumentVersion::DEADLINE ] ) ;
            $this->assertSame( $through === null ? null : $through . 'T00:00:00Z' , $this->version( 1 )[ LegalDocumentVersion::VALID_THROUGH ] ?? null ) ;
        }
    }

    /**
     * A date limit belongs to its strategy : one left in the draft of another strategy is not published.
     */
    public function testTheDateLimitBelongsToItsStrategy() :void
    {
        $this->publish( [ LegalDocumentVersion::DEADLINE => '2020-01-01' ] ) ;

        $this->assertArrayNotHasKey( LegalDocumentVersion::DEADLINE , $this->version( 1 ) ) ;
    }

    /**
     * The clock of the system is read when none is given, and a date is written to the second.
     */
    public function testTheClockOfTheSystemIsReadByDefault() :void
    {
        $this->register = new LegalRegister( $this->documents , $this->versions , [ 'fr' ] ) ;
        $before         = time() ;

        $this->publish() ;

        $published = strtotime( $this->version( 1 )[ Schema::DATE_PUBLISHED ] ) ;

        $this->assertGreaterThanOrEqual( $before , $published ) ;
        $this->assertLessThanOrEqual( time() , $published ) ;
    }

    /**
     * What is published is what was read.
     */
    public function testADraftChangedSinceItWasReadIsNotPublished() :void
    {
        $this->register->write( self::NAME , self::fields() , $this->modified() , self::LEA ) ;

        $read = $this->modified() ;

        $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Autre' ] ] , $this->modified() , self::LEA ) ;

        $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( fn() => $this->register->publish( self::NAME , $read , self::MARIE ) ) ) ;
        $this->assertSame( [ 'draft' => LegalDocumentStatus::DRAFT ] , $this->states() ) ;

        // It is told first : what is missing is not what the person sees.
        $this->register->write( self::NAME , [ Schema::TEXT => null ] , $this->modified() , self::LEA ) ;

        $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( fn() => $this->register->publish( self::NAME , $read , self::MARIE ) ) ) ;
    }

    /**
     * The draft changes between the moment it is read and the one it is taken.
     */
    public function testADraftChangedAtTheSameMomentIsNotPublished() :void
    {
        $this->register->write( self::NAME , self::fields() , $this->modified() , self::LEA ) ;

        $this->versions->before = fn() => $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Autre' ] ] , $this->modified() , self::LEA ) ;

        $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( fn() => $this->register->publish( self::NAME , $this->modified() , self::MARIE ) ) ) ;
        $this->assertSame( [ 'draft' ] , array_keys( $this->states() ) ) ;
        $this->assertSame( [ 'fr' => 'Autre' ] , $this->version( 'draft' )[ Schema::TEXT ] ) ;
    }

    /**
     * The same request sent twice publishes one version.
     */
    public function testTheSameRequestTwicePublishesOneVersion() :void
    {
        $this->publish() ;
        $this->register->write( self::NAME , self::fields() , $this->modified() , self::LEA ) ;

        $read = $this->modified() ;

        $this->versions->before = fn() => $this->register->publish( self::NAME , $read , self::MARIE ) ;

        $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( fn() => $this->register->publish( self::NAME , $read , self::MARIE ) ) ) ;
        $this->assertSame( [ 1 , 2 ] , array_keys( $this->states() ) ) ;
    }

    /**
     * A number taken at the same moment is not given twice, and the draft stays.
     */
    public function testANumberTakenAtTheSameMomentIsNotGivenTwice() :void
    {
        $this->register->write( self::NAME , self::fields() , $this->modified() , self::LEA ) ;

        // The first write takes the draft, the second one inserts the version.
        $this->versions->before = fn() => $this->versions->before = fn() => $this->versions->rows[ self::NAME . '-1' ] = [ Schema::VERSION => 1 ] ;

        $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( fn() => $this->register->publish( self::NAME , $this->modified() , self::MARIE ) ) ) ;
        $this->assertArrayHasKey( self::NAME . '-draft' , $this->versions->rows ) ;
        $this->assertSame( [ Schema::VERSION => 1 ] , $this->version( 1 ) ) ;
    }

    /**
     * What somebody writes in the draft while it is published is kept for the next version.
     */
    public function testWhatIsWrittenWhileADraftIsPublishedIsKept() :void
    {
        $this->register->write( self::NAME , self::fields() , $this->modified() , self::LEA ) ;

        $this->versions->before = fn() => $this->versions->before = fn() => $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Suite' ] ] , $this->modified() , self::LEA ) ;

        $this->register->publish( self::NAME , $this->modified() , self::MARIE ) ;

        $this->assertSame( [ 'fr' => 'Le texte' ] , $this->version( 1 )[ Schema::TEXT ] ) ;
        $this->assertSame( [ 'fr' => 'Suite' ] , $this->version( 'draft' )[ Schema::TEXT ] ) ;
    }

    /**
     * A version is published even when its draft is being written, and cannot be removed.
     */
    public function testADraftBeingWrittenIsLeftThere() :void
    {
        $this->versions->conflict = true ;

        $this->assertSame( 1 , $this->publish() ) ;
        $this->assertArrayHasKey( self::NAME . '-draft' , $this->versions->rows ) ;
    }

    /**
     * There is nothing to publish without a draft.
     */
    public function testThereIsNothingToPublishWithoutADraft() :void
    {
        $this->assertSame( ApiReason::LEGAL_DRAFT_MISSING , $this->refusal( fn() => $this->register->publish( self::NAME , 'x' , self::MARIE ) ) ) ;
    }

    /**
     * One version at most waits for its date. Its next draft starts from it, not from the one it replaces.
     */
    public function testOneVersionAtMostWaitsForItsDate() :void
    {
        $this->publish() ;
        $this->publish( [ Schema::TEXT => [ 'fr' => 'À venir' ] ] , '2030-02-01' ) ;

        $this->register->write( self::NAME , [ LegalDocumentVersion::CHANGE_SUMMARY => [ 'fr' => 'Suite' ] ] , $this->modified() , self::LEA ) ;

        $this->assertSame( [ 'fr' => 'À venir' ] , $this->version( 'draft' )[ Schema::TEXT ] ) ;
        $this->assertSame( ApiReason::LEGAL_VERSION_UPCOMING , $this->refusal( fn() => $this->register->publish( self::NAME , $this->modified() , self::MARIE ) ) ) ;

        $this->now = '2030-02-01T00:00:00Z' ;

        $this->assertSame( 3 , $this->register->publish( self::NAME , $this->modified() , self::MARIE ) ) ;
    }

    /**
     * A version to come is cancelled too, and another one is published in its place.
     */
    public function testAVersionToComeIsCancelled() :void
    {
        $this->publish() ;
        $this->publish( from : '2030-02-01' ) ;
        $this->register->cancel( self::NAME , 2 , 'Trop tôt' , self::MARIE ) ;

        $this->assertSame( 3 , $this->publish( from : '2030-03-01' ) ) ;
        $this->assertSame( LegalDocumentStatus::PUBLISHED , $this->states()[ 1 ] ) ;
    }

    /**
     * A version replaced, or already cancelled, is not cancelled ; nor is one that does not exist, nor the draft.
     */
    public function testAnotherVersionIsNotCancelled() :void
    {
        $this->publish() ;
        $this->publish() ;

        $this->assertSame( ApiReason::LEGAL_VERSION_NOT_CANCELLABLE , $this->refusal( fn() => $this->register->cancel( self::NAME , 1 , 'Non' , self::MARIE ) ) ) ;

        $this->register->cancel( self::NAME , 2 , 'Oui' , self::MARIE ) ;

        $this->assertSame( ApiReason::LEGAL_VERSION_NOT_CANCELLABLE , $this->refusal( fn() => $this->register->cancel( self::NAME , 2 , 'Encore' , self::MARIE ) ) ) ;
        $this->assertSame( 'Oui' , $this->version( 2 )[ LegalDocumentVersion::CANCELLED_REASON ] ) ;

        $this->expectException( Error404::class ) ;
        $this->register->cancel( self::NAME , 3 , 'Non' , self::MARIE ) ;
    }

    /**
     * Two people cancel at once : the first reason stays.
     */
    public function testAVersionCancelledAtTheSameMomentKeepsItsFirstReason() :void
    {
        $this->publish() ;

        $this->versions->before = fn() => $this->register->cancel( self::NAME , 1 , 'La première' , self::LEA ) ;

        $this->assertSame( ApiReason::LEGAL_VERSION_NOT_CANCELLABLE , $this->refusal( fn() => $this->register->cancel( self::NAME , 1 , 'La seconde' , self::MARIE ) ) ) ;
        $this->assertSame( 'La première' , $this->version( 1 )[ LegalDocumentVersion::CANCELLED_REASON ] ) ;
    }

    /**
     * A version is not cancelled without a reason.
     */
    public function testAVersionIsNotCancelledWithoutAReason() :void
    {
        $this->publish() ;

        $this->assertSame( [ LegalDocumentVersion::CANCELLED_REASON ] , $this->invalid( fn() => $this->register->cancel( self::NAME , 1 , "\t " , self::MARIE ) ) ) ;
        $this->assertSame( LegalDocumentStatus::PUBLISHED , $this->states()[ 1 ] ) ;
    }

    /**
     * The only version is cancelled for a mistake : nothing is in force, and the draft starts with what is to correct.
     */
    public function testTheDraftOfATextCancelledIsNotWrittenAgain() :void
    {
        $this->publish() ;
        $this->register->cancel( self::NAME , 1 , 'Une faute' , self::MARIE ) ;
        $this->register->write( self::NAME , [] , $this->modified() , self::LEA ) ;

        $this->assertSame( [ 'fr' => 'Le texte' ] , $this->version( 'draft' )[ Schema::TEXT ] ) ;
        $this->assertSame( [ 'fr' => 'Vos données' ] , $this->version( 'draft' )[ Schema::HEADLINE ] ) ;
        $this->assertSame( LegalStrategy::REMINDER , $this->version( 'draft' )[ LegalDocumentVersion::STRATEGY ] ) ;
        $this->assertArrayNotHasKey( LegalDocumentVersion::CHANGE_SUMMARY , $this->version( 'draft' ) ) ;
    }

    /**
     * Every version is cancelled : the draft starts with the last one, whatever the order the base gives them in.
     */
    public function testTheDraftStartsWithTheLastVersionWhenNoneIsInForce() :void
    {
        $this->publish() ;
        $this->publish( [ Schema::TEXT => [ 'fr' => 'Le deuxième' ] ] ) ;
        $this->register->cancel( self::NAME , 2 , 'Une faute' , self::MARIE ) ;
        $this->register->cancel( self::NAME , 1 , 'Une faute' , self::MARIE ) ;

        $this->versions->rows = array_reverse( $this->versions->rows , true ) ;

        $this->register->write( self::NAME , [] , $this->modified() , self::LEA ) ;

        $this->assertSame( [ 'fr' => 'Le deuxième' ] , $this->version( 'draft' )[ Schema::TEXT ] ) ;
    }

    /**
     * A version cancelled does not come back in the next draft while another one is in force.
     */
    public function testTheDraftStartsWithTheVersionInForce() :void
    {
        $this->publish() ;
        $this->publish( [ Schema::TEXT => [ 'fr' => 'Une erreur' ] ] ) ;
        $this->register->cancel( self::NAME , 2 , 'Une erreur' , self::MARIE ) ;
        $this->register->write( self::NAME , [] , $this->modified() , self::LEA ) ;

        $this->assertSame( [ 'fr' => 'Le texte' ] , $this->version( 'draft' )[ Schema::TEXT ] ) ;
    }

    /**
     * A draft keeps what is not told again, forgets a language left out, and does not take what is not its caller's to tell.
     */
    public function testADraftIsWrittenLittleByLittle() :void
    {
        $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Un' , 'en' => 'One' ] , Schema::VERSION => 9 , LegalDocumentVersion::SHA256 => 'x' ] , $this->modified() , self::LEA ) ;
        $this->register->write( self::NAME , [ Schema::HEADLINE => [ 'fr' => 'Titre' ] ] , $this->modified() , self::MARIE ) ;

        $draft = $this->version( 'draft' ) ;

        $this->assertSame( [ 'fr' => 'Un' , 'en' => 'One' ] , $draft[ Schema::TEXT ] ) ;
        $this->assertSame( self::MARIE , $draft[ Schema::AUTHOR ] ) ;
        $this->assertArrayNotHasKey( Schema::VERSION , $draft ) ;
        $this->assertArrayNotHasKey( LegalDocumentVersion::SHA256 , $draft ) ;

        $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Un' ] , Schema::HEADLINE => [] ] , $this->modified() , self::LEA ) ;

        $this->assertSame( [ 'fr' => 'Un' ] , $this->version( 'draft' )[ Schema::TEXT ] ) ;
        $this->assertNull( $this->version( 'draft' )[ Schema::HEADLINE ] ) ;
        $this->assertFalse( $this->versions->options->mergeObjects ) ; // or the base would keep the language left out
        $this->assertTrue ( $this->versions->options->exclusive ) ;
    }

    /**
     * Two people read the same draft : the French of the first one does not go back to what the second one read.
     */
    public function testADraftChangedSinceItWasReadIsNotOverwritten() :void
    {
        $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Ancien' , 'en' => 'Old' ] ] , null , self::LEA ) ;

        $read = $this->modified() ;

        $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Nouveau' , 'en' => 'Old' ] ] , $read , self::LEA ) ;

        $kept = $this->versions->rows ;

        foreach( [ $read , null , '' ] as $modified )
        {
            $write = fn() => $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Ancien' , 'en' => 'New' ] ] , $modified , self::MARIE ) ;

            $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( $write ) ) ;
        }

        $this->assertSame( $kept , $this->versions->rows ) ;
    }

    /**
     * The draft changes between the moment the request comes and the one it is written.
     */
    public function testADraftChangedAtTheSameMomentIsNotOverwritten() :void
    {
        $this->register->write( self::NAME , self::fields() , null , self::LEA ) ;

        $read = $this->modified() ;

        $this->versions->before = fn() => $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Autre' ] ] , $read , self::LEA ) ;

        $write = fn() => $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Encore' ] ] , $read , self::MARIE ) ;

        $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( $write ) ) ;
        $this->assertSame( [ 'fr' => 'Autre' ] , $this->version( 'draft' )[ Schema::TEXT ] ) ;
        $this->assertSame( self::LEA , $this->version( 'draft' )[ Schema::AUTHOR ] ) ;
    }

    /**
     * A draft published while somebody writes it is not begun again with what they read before.
     */
    public function testADraftPublishedMeanwhileIsNotBegunAgain() :void
    {
        $this->register->write( self::NAME , self::fields() , null , self::LEA ) ;

        $read = $this->modified() ;

        $this->register->publish( self::NAME , $read , self::MARIE ) ;

        $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( fn() => $this->register->write( self::NAME , self::fields() , $read , self::LEA ) ) ) ;
        $this->assertSame( [ 1 ] , array_keys( $this->states() ) ) ;
    }

    /**
     * Two people begin the draft at once : the first one has it, the second one is told.
     */
    public function testADraftBegunAtTheSameMomentIsTheOneOfTheFirst() :void
    {
        $this->versions->before = fn() => $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Un' ] ] , null , self::LEA ) ;

        $write = fn() => $this->register->write( self::NAME , [ Schema::HEADLINE => [ 'fr' => 'Titre' ] ] , null , self::MARIE ) ;

        $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( $write ) ) ;
        $this->assertCount( 1 , $this->versions->rows ) ;
        $this->assertSame( [ 'fr' => 'Un' ] , $this->version( 'draft' )[ Schema::TEXT ] ) ;
        $this->assertNull( $this->version( 'draft' )[ Schema::HEADLINE ] ?? null ) ;
    }

    /**
     * A draft somebody changed since it was read, or is writing right now, is not thrown away.
     */
    public function testADraftChangedSinceItWasReadIsNotThrownAway() :void
    {
        $this->register->write( self::NAME , self::fields() , null , self::LEA ) ;

        $read = $this->modified() ;

        $this->register->write( self::NAME , [ Schema::TEXT => [ 'fr' => 'Deux heures de travail' ] ] , $read , self::MARIE ) ;

        foreach( [ $read , null ] as $modified )
        {
            $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( fn() => $this->register->discard( self::NAME , $modified ) ) ) ;
        }

        $this->versions->conflict = true ;

        $this->assertSame( ApiReason::LEGAL_DRAFT_CHANGED , $this->refusal( fn() => $this->register->discard( self::NAME , $this->modified() ) ) ) ;
        $this->assertSame( [ 'fr' => 'Deux heures de travail' ] , $this->version( 'draft' )[ Schema::TEXT ] ) ;
    }

    /**
     * A draft is thrown away, its versions stay ; there is nothing to throw away twice.
     */
    public function testADraftIsThrownAway() :void
    {
        $this->publish() ;
        $this->register->write( self::NAME , [] , $this->modified() , self::LEA ) ;
        $this->register->discard( self::NAME , $this->modified() ) ;

        $this->assertSame( [ self::NAME . '-1' ] , array_keys( $this->versions->rows ) ) ;

        $this->expectException( Error404::class ) ;
        $this->register->discard( self::NAME , $this->modified() ) ;
    }

    /**
     * A name is given once, and what is not the caller's to tell is left out.
     */
    public function testANameIsGivenOnce() :void
    {
        $this->assertSame( ApiReason::LEGAL_DOCUMENT_EXISTS , $this->refusal( fn() => $this->register->create( self::NAME , [] ) ) ) ;

        $this->register->create( 'terms' , [ LegalDocument::RETIRED_AT => 'x' , LegalDocument::ROLES => [ '3' ] , Schema::NAME => 'other' ] ) ;

        $this->assertSame( [ LegalDocument::ROLES => [ '3' ] , Schema::_KEY => 'terms' , Schema::NAME => 'terms' ] , array_slice( $this->documents->rows[ 'terms' ] , 0 , 3 ) ) ;
        $this->assertTrue( $this->documents->options->exclusive ) ;
    }

    /**
     * A failure of the base is not a name already given.
     */
    public function testAFailureOfTheBaseIsNotHidden() :void
    {
        $this->documents->error = ErrorCode::ARANGO_CONFLICT ;

        $this->expectException( ArangoException::class ) ;
        $this->register->create( 'terms' , [] ) ;
    }

    /**
     * What a text asks no longer changes once it was published, even if its version is cancelled. The rest does.
     */
    public function testWhatATextAsksNoLongerChanges() :void
    {
        $accept = [ LegalDocument::AGREEMENT_TYPE => LegalAgreementType::ACCEPT ] ;
        $read   = [ LegalDocument::AGREEMENT_TYPE => LegalAgreementType::READ ] ;

        $this->register->change( self::NAME , $accept ) ;
        $this->register->change( self::NAME , $read ) ;
        $this->publish() ;
        $this->register->cancel( self::NAME , 1 , 'Une faute' , self::MARIE ) ;

        $this->assertSame( ApiReason::LEGAL_DOCUMENT_PUBLISHED , $this->refusal( fn() => $this->register->change( self::NAME , $accept ) ) ) ;

        $this->register->change( self::NAME , [ ...$read , Schema::ALTERNATE_NAME => [ 'fr' => 'Autre titre' ] ] ) ;

        $this->assertSame( LegalAgreementType::READ , $this->documents->rows[ self::NAME ][ LegalDocument::AGREEMENT_TYPE ] ) ;
        $this->assertSame( [ 'fr' => 'Autre titre' ] , $this->documents->rows[ self::NAME ][ Schema::ALTERNATE_NAME ] ) ;
    }

    /**
     * A change that tells nothing the caller may tell writes nothing.
     */
    public function testAChangeThatTellsNothingWritesNothing() :void
    {
        $rows = $this->documents->rows ;

        $this->register->change( self::NAME , [ Schema::NAME => 'other' , LegalDocument::RETIRED_AT => 'x' ] ) ;

        $this->assertSame( $rows , $this->documents->rows ) ;
    }

    /**
     * A text never published is removed with its draft ; one that was, even cancelled, is not.
     */
    public function testATextPublishedIsNotRemoved() :void
    {
        $this->publish() ;
        $this->register->cancel( self::NAME , 1 , 'Une faute' , self::MARIE ) ;

        $this->assertSame( ApiReason::LEGAL_DOCUMENT_PUBLISHED , $this->refusal( fn() => $this->register->remove( self::NAME ) ) ) ;

        $this->register->create( 'terms' , [] ) ;
        $this->register->write ( 'terms' , [] , null , self::LEA ) ;
        $this->register->remove( 'terms' ) ;

        $this->assertSame( [ self::NAME ] , array_keys( $this->documents->rows ) ) ;
        $this->assertSame( [ self::NAME . '-1' ] , array_keys( $this->versions->rows ) ) ;
    }

    /**
     * A retired text takes nothing until it is restored, as it was.
     */
    public function testARetiredTextTakesNothing() :void
    {
        $this->publish() ;
        $this->register->write ( self::NAME , [] , $this->modified() , self::LEA ) ;
        $this->register->retire( self::NAME , self::MARIE ) ;

        $this->assertSame( '2030-01-05T09:00:00Z' , $this->documents->rows[ self::NAME ][ LegalDocument::RETIRED_AT ] ) ;
        $this->assertSame( self::MARIE , $this->documents->rows[ self::NAME ][ LegalDocument::RETIRED_BY ] ) ;

        $writes =
        [
            fn() => $this->register->cancel ( self::NAME , 1 , 'Non' , self::MARIE ) ,
            fn() => $this->register->change ( self::NAME , [] ) ,
            fn() => $this->register->discard( self::NAME , $this->modified() ) ,
            fn() => $this->register->publish( self::NAME , $this->modified() , self::MARIE ) ,
            fn() => $this->register->retire ( self::NAME , self::LEA ) ,
            fn() => $this->register->write  ( self::NAME , [] , $this->modified() , self::LEA ) ,
        ] ;

        foreach( $writes as $write )
        {
            $this->assertSame( ApiReason::LEGAL_DOCUMENT_RETIRED , $this->refusal( $write ) ) ;
        }

        $this->register->restore( self::NAME ) ;

        $this->assertNull( $this->documents->rows[ self::NAME ][ LegalDocument::RETIRED_AT ] ) ;
        $this->assertNull( $this->documents->rows[ self::NAME ][ LegalDocument::RETIRED_BY ] ) ;

        $rows = $this->documents->rows ;

        $this->register->restore( self::NAME ) ; // nothing changes twice

        $this->assertSame( $rows , $this->documents->rows ) ;
        $this->assertSame( [ 1 => LegalDocumentStatus::PUBLISHED , 'draft' => LegalDocumentStatus::DRAFT ] , $this->states() ) ;
    }

    // =========================================================================
    // Who it is for
    // =========================================================================

    public function testATextIsForSomeRolesAndSomePeople() :void
    {
        $register = $this->withPeople() ;

        $register->change( self::NAME , [ 'roles' => [ '12' ] , 'users' => [ '42' ] ] ) ;
        $this->assertSame( [ [ '12' ] , [ '42' ] , true ] , $this->audience() ) ;

        $register->change( self::NAME , [ 'color' => '#22C55E' ] ) ;
        $this->assertSame( [ [ '12' ] , [ '42' ] , true ] , $this->audience() ) ;

        $register->change( self::NAME , [ 'roles' => [] , 'users' => [] ] ) ;
        $this->assertSame( [ [] , [] , false ] , $this->audience() ) ;

        $register->create( 'terms' , [ 'agreementType' => 'read' , 'roles' => [] , 'users' => [ '42' ] ] ) ;
        $this->assertSame( [ [] , [ '42' ] , true ] , $this->audience( 'terms' ) ) ;
    }

    public function testAnUnknownRoleOrPersonWritesNothing() :void
    {
        $rows = $this->documents->rows ;

        $this->assertRefusedFields( [ 'roles' ]           , fn() => $this->withPeople()->change( self::NAME , [ 'color' => '#22C55E' , 'roles' => [ '999' ] ] ) ) ;
        $this->assertRefusedFields( [ 'roles' , 'users' ] , fn() => $this->withPeople()->change( self::NAME , [ 'roles' => [ '999' ] , 'users' => [ '888' ] ] ) ) ;
        $this->assertRefusedFields( [ 'users' ]           , fn() => $this->withPeople()->create( 'terms' , [ 'roles' => [] , 'users' => [ '888' ] ] ) ) ;

        $this->assertSame( $rows , $this->documents->rows ) ;
    }

    /**
     * A role that was removed since keeps nobody from changing the rest : the keys that are added are the only ones checked.
     */
    public function testARoleThatIsGoneDoesNotKeepFromChangingTheRest() :void
    {
        $this->documents->rows[ self::NAME ][ 'roles' ] = [ '999' ] ;

        $this->withPeople()->change( self::NAME , [ 'color' => '#22C55E' , 'roles' => [ '999' ] ] ) ;

        $this->assertSame( [ [ '999' ] , null , null ] , $this->audience() ) ;
        $this->assertSame( '#22C55E' , $this->documents->rows[ self::NAME ][ 'color' ] ) ;

        $this->withPeople()->change( self::NAME , [ 'roles' => [ '999' , '12' ] ] ) ;

        $this->assertSame( [ [ '999' , '12' ] , [] , true ] , $this->audience() ) ;
    }

    /**
     * An application that does not know the people sends the roles back with the rest.
     */
    public function testTheRolesComeAloneWhileATextNamesNobody() :void
    {
        $register = $this->withPeople() ;

        $register->change( self::NAME , [ 'roles' => [ '12' ] ] ) ;
        $this->assertSame( [ [ '12' ] , [] , true ] , $this->audience() ) ;

        $register->change( self::NAME , [ 'roles' => [] ] ) ;
        $this->assertSame( [ [] , [] , false ] , $this->audience() ) ;

        $this->documents->rows[ self::NAME ][ 'users' ] = [ '42' ] ;

        $this->assertRefusedFields( [ 'users' ] , fn() => $register->change( self::NAME , [ 'roles' => [ '12' ] ] ) ) ;
        $this->assertSame( [ '42' ] , $this->documents->rows[ self::NAME ][ 'users' ] ) ;
    }

    public function testATextWhoseLastPersonIsGoneIsNotOpenedByTheRolesSentBack() :void
    {
        $this->documents->rows[ self::NAME ] = [ ...$this->documents->rows[ self::NAME ] , 'roles' => [] , 'users' => [] , 'restricted' => true ] ;

        $this->withPeople()->change( self::NAME , [ 'color' => '#22C55E' , 'roles' => [] ] ) ;

        $this->assertSame( [ [] , [] , true ] , $this->audience() ) ;
    }

    public function testWithoutTheirRegisterThePeopleAreRefusedAndTheRolesStayAsBefore() :void
    {
        $this->assertRefusedFields( [ 'users' ] , fn() => $this->register->change( self::NAME , [ 'roles' => [] , 'users' => [ '42' ] ] ) ) ;

        $this->register->change( self::NAME , [ 'roles' => [ '999' ] ] ) ;
        $this->assertSame( [ [ '999' ] , null , null ] , $this->audience() ) ;

        $this->register->change( self::NAME , [ 'roles' => [] ] ) ;
        $this->assertSame( [ null , null , null ] , $this->audience() ) ;
    }

    /**
     * Checks that some fields are refused.
     *
     * @param list<string> $fields
     */
    private function assertRefusedFields( array $fields , Closure $write ) :void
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

        $this->fail( 'It was written.' ) ;
    }

    /**
     * Returns who a text is for, as it is stored : its roles, its people, and whether it is kept for them.
     *
     * @return array<int, mixed>
     */
    private function audience( string $name = self::NAME ) :array
    {
        $text = $this->documents->rows[ $name ] ;

        return [ $text[ 'roles' ] ?? null , $text[ 'users' ] ?? null , $text[ 'restricted' ] ?? null ] ;
    }

    /**
     * Returns the register of texts that may name people : the role 12 and the account 42 exist.
     */
    private function withPeople() :LegalRegister
    {
        $audience = new AudienceRegister( $this->documents , new HelpModel( [ '12' => [ '_key' => '12' ] ] ) , new HelpModel( [ '42' => [ '_key' => '42' ] ] ) ) ;

        return new LegalRegister( $this->documents , $this->versions , [ 'fr' , 'en' ] , audience : $audience ) ;
    }

    /**
     * A text that does not exist is not found, whatever is asked of it.
     */
    public function testAnUnknownTextIsNotFound() :void
    {
        $writes =
        [
            fn() => $this->register->cancel ( 'unknown' , 1 , 'Non' , self::MARIE ) ,
            fn() => $this->register->change ( 'unknown' , [] ) ,
            fn() => $this->register->discard( 'unknown' , null ) ,
            fn() => $this->register->publish( 'unknown' , 'x' , self::MARIE ) ,
            fn() => $this->register->remove ( 'unknown' ) ,
            fn() => $this->register->restore( 'unknown' ) ,
            fn() => $this->register->retire ( 'unknown' , self::MARIE ) ,
            fn() => $this->register->write  ( 'unknown' , [] , null , self::LEA ) ,
        ] ;

        $found = 0 ;

        foreach( $writes as $write )
        {
            try
            {
                $write() ;
                $found++ ;
            }
            catch( Error404 ) {}
        }

        $this->assertSame( 0 , $found ) ;
    }
}
