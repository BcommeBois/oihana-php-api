<?php

namespace tests\oihana\api\legal ;

use Closure ;
use DateTimeImmutable ;

use oihana\api\enums\ApiReason ;
use oihana\api\exceptions\LegalInvalidException ;
use oihana\api\exceptions\LegalRefusedException ;
use oihana\api\legal\LegalAgreements ;
use oihana\api\legal\LegalAnswer ;
use oihana\api\legal\LegalReader ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\models\Documents ;
use oihana\exceptions\http\Error404 ;
use oihana\models\notices\AfterDelete ;
use oihana\signals\Signal ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\constants\LegalStrategy ;
use xyz\oihana\schema\enumerations\LegalDocumentStatus ;

/**
 * What people answered to the texts they read or accept.
 *
 * The first version is in force since January 5th. The second one, on March 1st, corrects a mistake. The third one changes
 * something, on March 16th, and is cancelled on March 18th.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalAgreements::class )]
#[CoversClass( LegalAnswer::class )]
#[CoversClass( LegalReader::class )]
final class LegalAgreementsTest extends TestCase
{
    protected function setUp() :void
    {
        $this->answers   = new LegalModel() ;
        $this->documents = new LegalModel() ;
        $this->versions  = new LegalModel() ;

        $this->documents->rows[ 'personal-data' ] =
        [
            '_key' => 'personal-data' , 'name' => 'personal-data' , 'agreementType' => 'read' ,
            'alternateName' => [ 'fr' => 'Vos données' , 'en' => 'Your data' ] ,
        ] ;

        $this->version( 1 , '2030-01-05T00:00:00Z' ) ;
        $this->version( 2 , '2030-03-01T00:00:00Z' , [ 'reviewRequired' => false ] ) ;
        $this->version( 3 , '2030-03-16T00:00:00Z' ,
        [
            'cancelledAt' => '2030-03-18T10:00:00Z' , 'cancelledBy' => '7' , 'cancelledReason' => 'A period is wrong' ,
        ] ) ;
    }

    /**
     * The answers, in memory.
     */
    private LegalModel $answers ;

    /**
     * The texts, in memory.
     */
    private LegalModel $documents ;

    /**
     * The current date.
     */
    private string $now = '2030-01-06T08:12:00Z' ;

    /**
     * The versions of the texts, in memory.
     */
    private LegalModel $versions ;

    // =========================================================================
    // What waits for a person
    // =========================================================================

    /**
     * The story of a person, day after day.
     */
    public function testATextWaitsUntilItIsReadAndAgainWhenItChanges() :void
    {
        $this->assertSame( [ 'personal-data' ] , $this->waiting() ) ;

        $this->agree( 1 ) ;

        $this->assertSame( [] , $this->waiting() ) ;

        $this->now = '2030-03-02T09:00:00Z' ; // a mistake was corrected

        $this->assertSame( [] , $this->waiting() ) ;

        $this->now = '2030-03-16T09:00:00Z' ; // something changed

        $this->assertSame( [ 'personal-data' ] , $this->waiting() ) ;
        $this->assertSame( 1 , $this->text()->agreement->version ) ; // what they read last

        $this->now = '2030-03-17T09:00:00Z' ;

        $this->agree( 3 ) ;

        $this->assertSame( [] , $this->waiting() ) ;
        $this->assertSame( 3 , $this->text()->agreement->version ) ;

        $this->now = '2030-03-19T09:00:00Z' ; // it was cancelled

        $this->assertSame( [] , $this->waiting() ) ;
        $this->assertSame( 2 , $this->text()->currentVersion->version ) ;
        $this->assertSame( 1 , $this->text()->agreement->version ) ;
        $this->assertSame( [ 3 , 1 ] , array_column( $this->agreements()->answers( '42' ) , 'version' ) ) ;
    }

    public function testThePersonsDoNotAnswerForOneAnother() :void
    {
        $this->agree( 1 ) ;

        $this->assertSame( [] , $this->waiting( '42' ) ) ;
        $this->assertSame( [ 'personal-data' ] , $this->waiting( '77' ) ) ;
        $this->assertNull( $this->text( '77' )->agreement ) ;
    }

    public function testATextTellsWhetherItWaitsAndWhetherItBlocks() :void
    {
        $this->versions->rows[ 'personal-data-1' ][ 'strategy' ] = LegalStrategy::IMMEDIATE ;

        $text = $this->text() ;

        $this->assertTrue( $text->pending ) ;
        $this->assertTrue( $text->blocking ) ;
        $this->assertNull( $text->agreement ) ;
        $this->assertSame( 'Your data' , $text->alternateName ) ;
        $this->assertSame( 1 , $text->currentVersion->version ) ;
        $this->assertObjectNotHasProperty( 'roles' , $text ) ;

        $exempt = $this->agreements()->pending( '42' , $this->roles() , 'en' , true )[ 0 ] ;

        $this->assertTrue( $exempt->pending ) ;
        $this->assertFalse( $exempt->blocking ) ;

        $this->agree( 1 ) ;

        $text = $this->text() ;

        $this->assertFalse( $text->pending ) ;
        $this->assertFalse( $text->blocking ) ;
        $this->assertSame( '2030-01-06T08:12:00Z' , $text->agreement->startTime ) ;
    }

    public function testATextThatIsNotInForceYetDoesNotWait() :void
    {
        $this->now = '2030-01-04T23:59:59Z' ;

        $this->assertSame( [] , $this->waiting() ) ;
    }

    public function testATextOfAnotherRoleNeverWaits() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'roles' ] = [ '12' ] ;

        $this->assertSame( [] , $this->waiting() ) ;
        $this->assertCount( 1 , $this->agreements()->pending( '42' , $this->roles( '12' ) ) ) ;
    }

    /**
     * Their name is enough, whatever their roles : the text waits for them, and they answer to it. Once they are taken out it waits no
     * more, and what they answered stays.
     */
    public function testATextThatNamesSomebodyWaitsForThem() :void
    {
        $text = &$this->documents->rows[ 'personal-data' ] ;
        $text = [ ...$text , 'roles' => [ '12' ] , 'users' => [ '42' ] , 'restricted' => true ] ;

        $this->assertSame( [ 'personal-data' ] , $this->waiting() ) ;
        $this->assertSame( [] , $this->waiting( '43' ) ) ;

        $answer = $this->agreements()->agree( '42' , 'personal-data' , 1 , 'fr' , $this->roles() )->agreement ;

        $text[ 'users' ] = [] ;

        $this->assertSame( [] , $this->agreements()->documents( '42' , $this->roles() ) ) ;
        $this->assertSame( 1 , $this->agreements()->answer( '42' , $answer->_key )->object->version ) ;
    }

    // =========================================================================
    // Answering
    // =========================================================================

    public function testAnAnswerKeepsWhoWhenAndWhat() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'agreementType' ] = 'accept' ;

        $answer = $this->agreements()->agree( '42' , 'personal-data' , 1 , 'en' , $this->roles() , 'example-app' ) ;

        $this->assertTrue( $answer->created ) ;

        $row = $this->answers->rows[ 'personal-data-1_42' ] ;

        unset( $row[ Schema::MODIFIED ] ) ;
        ksort( $row ) ;

        $kept =
        [
            '_key'           => 'personal-data-1_42' ,
            'additionalType' => 'accept' ,
            'agent'          => '42' ,
            'document'       => 'personal-data' ,
            'inLanguage'     => 'en' ,
            'instrument'     => 'example-app' ,
            'object'         => 'personal-data-1' ,
            'sha256'         => 'sha-1' ,
            'startTime'      => '2030-01-06T08:12:00Z' ,
            'version'        => 1 ,
        ] ;

        $this->assertSame( $kept , $row ) ;
        $this->assertTrue( $this->answers->options->exclusive ) ;

        unset( $kept[ 'agent' ] ) ;

        $told = (array) $answer->agreement ;

        ksort( $told ) ;

        $this->assertSame( $kept , $told ) ; // the answer, without the key of the account
    }

    public function testARequestSentTwiceReceivesTheFirstAnswer() :void
    {
        $first = $this->agree( 1 ) ;

        $this->now = '2030-01-06T08:12:05Z' ;

        $second = $this->agreements()->agree( '42' , 'personal-data' , 1 , 'fr' , $this->roles() , 'another-app' ) ;

        $this->assertTrue( $first->created ) ;
        $this->assertFalse( $second->created ) ;
        $this->assertEquals( $first->agreement , $second->agreement ) ;
        $this->assertCount( 1 , $this->answers->rows ) ;
    }

    public function testTheDateIsKeptInUniversalTime() :void
    {
        $this->now = '2030-01-06T09:12:00+01:00' ;

        $this->assertSame( '2030-01-06T08:12:00Z' , $this->agree( 1 )->agreement->startTime ) ;
    }

    public function testOnlyTheVersionInForceIsAnswered() :void
    {
        $this->now = '2030-03-16T00:00:00Z' ; // the third version just replaced the one that was shown

        foreach( [ 1 , 2 , 4 , 0 ] as $number )
        {
            try
            {
                $this->agree( $number ) ;
                $this->fail( 'It was accepted.' ) ;
            }
            catch( LegalRefusedException $exception )
            {
                $this->assertSame( ApiReason::LEGAL_VERSION_NOT_CURRENT , $exception->reason ) ;
            }
        }

        $this->assertSame( [] , $this->answers->rows ) ;
        $this->assertTrue( $this->agree( 3 )->created ) ;
    }

    public function testATextThatIsNotForThemIsNotFound() :void
    {
        $this->assertNotFound( fn() => $this->agreements()->agree( '42' , 'unknown' , 1 , 'fr' , $this->roles() ) ) ;

        $this->documents->rows[ 'personal-data' ][ 'roles' ] = [ '12' ] ;

        $this->assertNotFound( fn() => $this->agree( 1 ) ) ;

        $this->documents->rows[ 'personal-data' ][ 'roles' ]     = null ;
        $this->documents->rows[ 'personal-data' ][ 'retiredAt' ] = '2030-01-06T00:00:00Z' ;

        $this->assertNotFound( fn() => $this->agree( 1 ) ) ;

        $this->documents->rows[ 'personal-data' ][ 'retiredAt' ] = null ;

        $this->now = '2030-01-04T00:00:00Z' ; // nothing is in force yet

        $this->assertNotFound( fn() => $this->agree( 1 ) ) ;
        $this->assertSame( [] , $this->answers->rows ) ;
    }

    public function testTheLanguageIsOneOfTheVersion() :void
    {
        try
        {
            $this->agreements()->agree( '42' , 'personal-data' , 1 , 'de' , $this->roles() ) ;
            $this->fail( 'It was accepted.' ) ;
        }
        catch( LegalInvalidException $exception )
        {
            $this->assertSame( [ 'inLanguage' ] , array_keys( $exception->errors ) ) ;
        }

        $this->assertSame( [] , $this->answers->rows ) ;
    }

    public function testAnErrorOfTheBaseIsNotAnAnswer() :void
    {
        $this->answers->error = ErrorCode::ARANGO_CONFLICT ;

        $this->expectException( ArangoException::class ) ;

        $this->agree( 1 ) ;
    }

    // =========================================================================
    // Reading the answers again
    // =========================================================================

    public function testTheAnswersComeWithTheirTextTheLastOneFirst() :void
    {
        $this->assertSame( [] , $this->agreements()->answers( '42' ) ) ;

        $this->agree( 1 ) ;

        $this->now = '2030-03-17T09:00:00Z' ;

        $this->agree( 3 ) ;
        $this->agreements()->agree( '77' , 'personal-data' , 3 , 'fr' , $this->roles() ) ;

        $this->now = '2030-03-19T09:00:00Z' ;

        [ $last , $first ] = $this->agreements()->answers( '42' , 'fr' ) ;

        $this->assertSame( 'personal-data-3_42' , $last->_key ) ;
        $this->assertSame( 'Vos données' , $last->document->alternateName ) ;
        $this->assertSame( 'Titre 3' , $last->object->headline ) ;
        $this->assertSame( LegalDocumentStatus::CANCELLED , $last->object->creativeWorkStatus ) ;
        $this->assertSame( LegalDocumentStatus::REPLACED , $first->object->creativeWorkStatus ) ;
        $this->assertObjectNotHasProperty( 'text' , $last->object ) ;
        $this->assertObjectNotHasProperty( 'agent' , $last ) ;
    }

    public function testTwoAnswersOfTheSameSecondKeepTheSameOrder() :void
    {
        foreach( [ 'terms' , 'cookies' ] as $name )
        {
            $this->answers->rows[ $name . '-1_42' ] =
            [
                '_key' => $name . '-1_42' , 'agent' => '42' , 'document' => $name , 'object' => $name . '-1' , 'startTime' => '2030-01-06T08:12:00Z' ,
            ] ;
        }

        $answers = $this->agreements()->answers( '42' ) ;

        $this->assertSame( [ 'cookies-1_42' , 'terms-1_42' ] , array_column( $answers , '_key' ) ) ;
        $this->assertSame( 'cookies'   , $answers[ 0 ]->document ) ; // a text that is not found stays a key
        $this->assertSame( 'cookies-1' , $answers[ 0 ]->object ) ;
        $this->assertSame( 'cookies-1' , $this->agreements()->answer( '42' , 'cookies-1_42' )->object ) ;
    }

    /**
     * Who answered finds what they read, in their language, even when nobody else sees it any more.
     */
    public function testWhatWasReadIsFoundAgainOnceCancelledAndRetired() :void
    {
        $this->now = '2030-03-17T09:00:00Z' ;

        $this->agree( 3 ) ;

        $this->now = '2030-03-19T09:00:00Z' ;

        $this->documents->rows[ 'personal-data' ][ 'retiredAt' ] = '2030-03-18T12:00:00Z' ;
        $this->documents->rows[ 'personal-data' ][ 'retiredBy' ] = '7' ;
        $this->documents->rows[ 'personal-data' ][ 'roles' ]     = [ '12' ] ;

        $answer = $this->agreements()->answer( '42' , 'personal-data-3_42' ) ;

        $this->assertSame( 'Content 3' , $answer->object->text ) ;
        $this->assertSame( 'Your data' , $answer->document->alternateName ) ;
        $this->assertSame( LegalDocumentStatus::CANCELLED , $answer->object->creativeWorkStatus ) ;
        $this->assertSame( LegalDocumentStatus::RETIRED   , $answer->document->creativeWorkStatus ) ;

        foreach( [ 'author' , 'cancelledAt' , 'cancelledBy' , 'cancelledReason' , 'publishedBy' ] as $field )
        {
            $this->assertObjectNotHasProperty( $field , $answer->object ) ;
        }

        foreach( [ 'retiredAt' , 'retiredBy' , 'roles' ] as $field )
        {
            $this->assertObjectNotHasProperty( $field , $answer->document ) ;
        }
    }

    public function testTheAnswerOfSomebodyElseIsNotFound() :void
    {
        $this->agree( 1 ) ;

        $this->assertSame( 1 , $this->agreements()->answer( '42' , 'personal-data-1_42' )->version ) ;
        $this->assertNotFound( fn() => $this->agreements()->answer( '77' , 'personal-data-1_42' ) ) ;
        $this->assertNotFound( fn() => $this->agreements()->answer( '42' , 'unknown' ) ) ;
    }

    // =========================================================================
    // The end of an account
    // =========================================================================

    public function testTheAnswersGoWithTheirAccount() :void
    {
        $users = $this->users() ;

        $this->agreements()->register( $users ) ;

        foreach( [ '42' , '77' , '91' , '105' ] as $userKey )
        {
            $this->agreements()->agree( $userKey , 'personal-data' , 1 , 'fr' , $this->roles() ) ;
        }

        $users->afterDelete?->emit( new AfterDelete( data : (object) [ Schema::_KEY => '42' ] , target : $users ) ) ;

        $this->assertSame( [ '77' , '91' , '105' ] , array_column( $this->answers->rows , 'agent' ) ) ;

        $users->afterDelete?->emit( new AfterDelete( data : [ (object) [ Schema::_KEY => '77' ] , (object) [ Schema::_KEY => '91' ] ] , target : $users ) ) ;

        $this->assertSame( [ '105' ] , array_column( $this->answers->rows , 'agent' ) ) ;

        $this->answers->rows[ 'nobody' ] = [ '_key' => 'nobody' , 'agent' => '' ] ;

        foreach( [ null , [] , (object) [] , (object) [ Schema::_KEY => '' ] ] as $data )
        {
            $users->afterDelete?->emit( new AfterDelete( data : $data , target : $users ) ) ;
        }

        $this->assertCount( 2 , $this->answers->rows ) ; // a removal of nobody removes nothing
    }

    public function testAFailureIsToldAndTheAccountGoes() :void
    {
        $logger = $this->createMock( LoggerInterface::class ) ;
        $users  = $this->users() ;

        $logger->expects( $this->once() )->method( 'error' )->with( $this->stringContains( 'the user 42' ) ) ;

        $this->agreements( $logger )->register( $users ) ;
        $this->answers->conflict = true ;

        $users->afterDelete?->emit( new AfterDelete( data : (object) [ Schema::_KEY => '42' ] , target : $users ) ) ;
    }

    /**
     * The person 42 answers to a version, in English.
     */
    private function agree( int $number ) :LegalAnswer
    {
        return $this->agreements()->agree( '42' , 'personal-data' , $number , 'en' , $this->roles() ) ;
    }

    /**
     * Creates the service, today.
     */
    private function agreements( ?LoggerInterface $logger = null ) :LegalAgreements
    {
        $clock = fn() :DateTimeImmutable => new DateTimeImmutable( $this->now ) ;

        return new LegalAgreements( $this->answers , new LegalReader( $this->documents , $this->versions , 'fr' , $clock ) , $logger , $clock ) ;
    }

    /**
     * Asserts that a call finds nothing.
     */
    private function assertNotFound( Closure $call ) :void
    {
        try
        {
            $call() ;
        }
        catch( Error404 )
        {
            $this->addToAssertionCount( 1 ) ;

            return ;
        }

        $this->fail( 'It was found.' ) ;
    }

    /**
     * Returns what gives the roles of a person.
     */
    private function roles( string ...$keys ) :Closure
    {
        return static fn() :array => $keys ;
    }

    /**
     * Returns the text, as a person reads it.
     */
    private function text( string $userKey = '42' ) :object
    {
        return $this->agreements()->documents( $userKey , $this->roles() , 'en' )[ 0 ] ;
    }

    /**
     * Returns a model of the accounts, which tells when it removes one.
     */
    private function users() :Documents
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [] )->getStub() ;

        $users->afterDelete = new Signal() ;

        return $users ;
    }

    /**
     * Adds a version of the text.
     *
     * @param array<string, mixed> $fields
     */
    private function version( int $number , string $from , array $fields = [] ) :void
    {
        $key = 'personal-data-' . $number ;

        $this->versions->rows[ $key ] =
        [
            '_key' => $key , 'isPartOf' => 'personal-data' , 'version' => $number , 'author' => '42' , 'publishedBy' => '7' ,
            'headline' => [ 'fr' => 'Titre ' . $number , 'en' => 'Title ' . $number ] , 'inLanguage' => [ 'fr' , 'en' ] ,
            'text' => [ 'fr' => 'Contenu ' . $number , 'en' => 'Content ' . $number ] , 'reviewRequired' => true ,
            'strategy' => LegalStrategy::REMINDER , 'sha256' => 'sha-' . $number , 'datePublished' => $from , 'validFrom' => $from ,
            ...$fields ,
        ] ;
    }

    /**
     * Returns the names of the texts that wait for a person.
     *
     * @return list<string>
     */
    private function waiting( string $userKey = '42' ) :array
    {
        return array_column( $this->agreements()->pending( $userKey , $this->roles() ) , 'name' ) ;
    }
}
