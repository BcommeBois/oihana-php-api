<?php

namespace tests\oihana\api\legal ;

use DateTimeImmutable ;
use LogicException ;

use oihana\api\legal\LegalReader ;
use oihana\api\legal\LegalRecipients ;
use oihana\api\legal\LegalReminderLog ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Edges ;
use oihana\exceptions\http\Error404 ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\constants\LegalStrategy ;
use xyz\oihana\schema\legal\LegalAgreement ;
use xyz\oihana\schema\legal\LegalRecipient ;
use xyz\oihana\schema\legal\LegalReminder ;

/**
 * Who a text is for, and who has not answered yet.
 *
 * The first version is in force since January 5th. The second one, on March 1st, is to be read again. The third one, on March 16th,
 * corrects a mistake : who answered to the second or to the third one is up to date.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalReader::class )]
#[CoversClass( LegalRecipients::class )]
final class LegalRecipientsTest extends TestCase
{
    protected function setUp() :void
    {
        $this->agreements = new LegalPersonsModel( 'legal_agreements' ) ;
        $this->documents  = new LegalModel() ;
        $this->users      = new LegalPersonsModel( 'users' ) ;
        $this->versions   = new LegalModel() ;

        $this->documents->rows[ 'personal-data' ] = [ '_key' => 'personal-data' , 'name' => 'personal-data' ] ;

        foreach( [ 1 => [ '2030-01-05' , true ] , 2 => [ '2030-03-01' , true ] , 3 => [ '2030-03-16' , false ] ] as $number => [ $day , $review ] )
        {
            $this->versions->rows[ 'personal-data-' . $number ] =
            [
                '_key' => 'personal-data-' . $number , 'isPartOf' => 'personal-data' , 'version' => $number , 'strategy' => LegalStrategy::REMINDER ,
                'reviewRequired' => $review , 'datePublished' => $day . 'T00:00:00Z' , 'validFrom' => $day . 'T00:00:00Z' ,
            ] ;
        }
    }

    /**
     * The active accounts.
     */
    private const string ACTIVE = 'doc.status == @legalActive' ;

    /**
     * How many times a person answered to one of the versions that suffice.
     */
    private const string ANSWERED = 'LENGTH(FOR answer IN @@legalAnswers FILTER answer.agent == doc._key && answer.document == @legalName && answer.version IN @legalVersions RETURN 1)' ;

    /**
     * How many of the roles of the text a person holds.
     */
    private const string HELD = 'LENGTH(FOR bond IN @@legalBonds FILTER bond._from == doc._id && bond._to IN @legalRoles RETURN 1)' ;

    /**
     * What people answered.
     */
    private LegalPersonsModel $agreements ;

    /**
     * The texts, in memory.
     */
    private LegalModel $documents ;

    /**
     * The accounts.
     */
    private LegalPersonsModel $users ;

    /**
     * The versions of the texts, in memory.
     */
    private LegalModel $versions ;

    // =========================================================================
    // Who is read
    // =========================================================================

    /**
     * Nobody is filtered but the disabled accounts, and no variable is given for nothing : the base refuses one it does not read.
     */
    public function testATextWithoutARoleIsForEveryActiveAccount() :void
    {
        $this->recipients()->list( 'personal-data' ) ;

        $asked = $this->users->listed[ 0 ] ;

        $this->assertSame( [ self::ACTIVE ] , $asked[ Arango::CONDITIONS ] ) ;
        $this->assertSame( [ 'legalActive' => 'active' ] , $asked[ Arango::BINDS ] ) ;
    }

    public function testATextForSomeRolesIsForWhoHoldsOneOfThem() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'roles' ] = [ '12' , '13' ] ;

        $this->recipients()->list( 'personal-data' ) ;

        $asked = $this->users->listed[ 0 ] ;

        $this->assertSame( [ self::ACTIVE , self::HELD . ' > 0' ] , $asked[ Arango::CONDITIONS ] ) ;
        $this->assertSame
        (
            [ 'legalActive' => 'active' , '@legalBonds' => 'user_has_roles' , 'legalRoles' => [ 'roles/12' , 'roles/13' ] ] ,
            $asked[ Arango::BINDS ]
        ) ;
    }

    public function testATextThatNamesPeopleIsForThemAlone() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'users' ] = [ '4242' , '4243' ] ;

        $this->recipients( roles : null )->list( 'personal-data' ) ;

        $asked = $this->users->listed[ 0 ] ;

        $this->assertSame( [ self::ACTIVE , 'doc._key IN @legalUsers' ] , $asked[ Arango::CONDITIONS ] ) ;
        $this->assertSame( [ 'legalActive' => 'active' , 'legalUsers' => [ '4242' , '4243' ] ] , $asked[ Arango::BINDS ] ) ;
    }

    /**
     * Both are one condition on the account : who is named and holds a role is read once.
     */
    public function testATextThatNamesRolesAndPeopleIsForBoth() :void
    {
        $this->documents->rows[ 'personal-data' ] += [ 'roles' => [ '12' ] , 'users' => [ '4242' ] , 'restricted' => true ] ;

        $this->recipients()->list( 'personal-data' ) ;

        $this->assertSame( [ self::ACTIVE , '(doc._key IN @legalUsers || ' . self::HELD . ' > 0)' ] , $this->users->listed[ 0 ][ Arango::CONDITIONS ] ) ;
    }

    public function testATextWhoseLastReaderIsGoneIsForNobody() :void
    {
        $this->documents->rows[ 'personal-data' ] += [ 'roles' => [] , 'users' => [] , 'restricted' => true ] ;

        $this->assertSame( [] , $this->recipients()->list( 'personal-data' ) ) ;
        $this->assertSame( [ 'notActivated' => 0 , 'pending' => 0 , 'total' => 0 , 'upToDate' => 0 ] , $this->recipients()->summary( 'personal-data' ) ) ;
        $this->assertSame( [ [] , [] ] , [ $this->users->listed , $this->users->counted ] ) ; // the accounts are not even read
    }

    public function testABondThatDoesNotTellWhereTheRolesAreIsNotSilent() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'roles' ] = [ '12' ] ;

        $this->expectException( LogicException::class ) ;

        $this->recipients( roles : null )->list( 'personal-data' ) ;
    }

    /**
     * @param list<string> $conditions
     */
    #[DataProvider( 'filters' )]
    public function testThePersonsAreFilteredInTheBase( ?bool $pending , ?bool $activated , array $conditions ) :void
    {
        $service = $this->recipients() ;

        $service->list ( 'personal-data' , $pending , $activated ) ;
        $service->count( 'personal-data' , $pending , $activated ) ;

        $listed  = $this->users->listed [ 0 ] ;
        $counted = $this->users->counted[ 0 ] ;

        $this->assertSame( [ self::ACTIVE , ...$conditions ] , $listed[ Arango::CONDITIONS ] ) ;

        // A count and a list never look at different persons.
        $this->assertSame( $counted , array_intersect_key( $listed , $counted ) ) ;

        if( $pending !== null )
        {
            $this->assertSame( [ 2 , 3 ]          , $listed[ Arango::BINDS ][ 'legalVersions' ] ) ;
            $this->assertSame( 'personal-data'    , $listed[ Arango::BINDS ][ 'legalName'     ] ) ;
            $this->assertSame( 'legal_agreements' , $listed[ Arango::BINDS ][ '@legalAnswers' ] ) ;
        }

        if( $activated !== null )
        {
            $this->assertTrue( $listed[ Arango::BINDS ][ 'legalActivated' ] ) ;
        }
    }

    /**
     * @return array<string, array{bool|null, bool|null, list<string>}>
     */
    public static function filters() :array
    {
        $came  = 'doc.activated == @legalActivated' ;
        $never = 'doc.activated != @legalActivated' ; // also an account that tells nothing

        return
        [
            'everybody'              => [ null  , null  , [] ] ,
            'those who came'         => [ null  , true  , [ $came  ] ] ,
            'those who never did'    => [ null  , false , [ $never ] ] ,
            'those it waits for'     => [ true  , null  , [ self::ANSWERED . ' == 0' ] ] ,
            'those it does not'      => [ false , null  , [ self::ANSWERED . ' > 0'  ] ] ,
            'those that are reminded' => [ true , true  , [ $came , self::ANSWERED . ' == 0' ] ] ,
        ] ;
    }

    public function testAPageIsBoundedAndItsOrderIsWhole() :void
    {
        $service = $this->recipients() ;

        $service->list( 'personal-data' , search : 'ada' , limit : 20 , offset : 40 ) ;
        $service->list( 'personal-data' , limit : 0 , offset : -1 ) ;
        $service->list( 'personal-data' ) ;

        [ $page , $wrong , $default ] = $this->users->listed ;

        $this->assertSame( [ 20 , 40 , 'ada' ] , [ $page[ Arango::LIMIT ] , $page[ Arango::OFFSET ] , $page[ Arango::SEARCH ] ] ) ;
        $this->assertSame( [ 1 , 0 ] , [ $wrong[ Arango::LIMIT ] , $wrong[ Arango::OFFSET ] ] ) ; // never the whole base
        $this->assertSame( [ 50 , 0 , null ] , [ $default[ Arango::LIMIT ] , $default[ Arango::OFFSET ] , $default[ Arango::SEARCH ] ] ) ;
        $this->assertSame( [ 'doc.familyName ASC' , 'doc.givenName ASC' , 'doc._key ASC' ] , $page[ Arango::SORT ] ) ;
        $this->assertEqualsCanonicalizing( [ '_key' , 'activated' , 'familyName' , 'givenName' ] , array_keys( $page[ Arango::QUERY_FIELDS ] ) ) ;
    }

    // =========================================================================
    // Where each person is
    // =========================================================================

    public function testEachPersonTellsWhereTheyAre() :void
    {
        $this->users->rows =
        [
            (object) [ '_key' => '1' , 'givenName' => 'Ada'   , 'familyName' => 'Byron'  , 'activated' => true  ] , // read the correction
            (object) [ '_key' => '2' , 'givenName' => 'Alan'  , 'familyName' => 'Mathis' , 'activated' => true  ] , // read the first one only
            (object) [ '_key' => '3' , 'givenName' => 'Grace' , 'familyName' => 'Murray' , 'activated' => false ] , // never came
            (object) [ '_key' => '4' , 'givenName' => 'Kay'   , 'familyName' => 'Noor'   , 'activated' => null  ] , // tells nothing
        ] ;

        $this->agreements->rows =
        [
            (object) [ 'agent' => '1' , 'version' => 1 , 'startTime' => '2030-01-06T08:00:00Z' ] ,
            (object) [ 'agent' => '1' , 'version' => 3 , 'startTime' => '2030-03-17T08:00:00Z' ] ,
            (object) [ 'agent' => '1' , 'version' => 2 , 'startTime' => '2030-03-02T08:00:00Z' ] ,
            (object) [ 'agent' => '2' , 'version' => 1 , 'startTime' => '2030-01-07T08:00:00Z' ] ,
        ] ;

        $persons = $this->recipients()->list( 'personal-data' ) ;

        $this->assertContainsOnlyInstancesOf( LegalRecipient::class , $persons ) ;
        $this->assertSame( [ '1' , '2' , '3' , '4' ]             , array_column( $persons , '_key'      ) ) ;
        $this->assertSame( [ 'Ada' , 'Alan' , 'Grace' , 'Kay' ]  , array_column( $persons , 'givenName' ) ) ;
        $this->assertSame( [ true , true , false , false ]       , array_column( $persons , 'activated' ) ) ;
        $this->assertSame( [ false , true , true , true ]        , array_column( $persons , 'pending'   ) ) ;

        $this->assertInstanceOf( LegalAgreement::class , $persons[ 0 ]->agreement ) ;
        $this->assertSame( 3 , $persons[ 0 ]->agreement->version ) ; // the last one, whatever their order
        $this->assertSame( '2030-03-17T08:00:00Z' , $persons[ 0 ]->agreement->startTime ) ;
        $this->assertSame( 1 , $persons[ 1 ]->agreement->version ) ;
        $this->assertFalse( isset( $persons[ 2 ]->agreement ) ) ;
        $this->assertFalse( isset( $persons[ 0 ]->agreement->agent ) ) ; // they are told once
    }

    public function testOnlyTheAnswersOfThePersonsShownAreRead() :void
    {
        $this->users->rows = [ (object) [ '_key' => '1' ] , (object) [ '_key' => '2' ] ] ;

        $this->recipients()->list( 'personal-data' ) ;

        $asked = $this->agreements->listed[ 0 ] ;

        $this->assertSame( [ 'doc.agent IN @legalPersons' , 'doc.document == @legalName' ] , $asked[ Arango::CONDITIONS ] ) ;
        $this->assertSame( [ 'legalPersons' => [ '1' , '2' ] , 'legalName' => 'personal-data' ] , $asked[ Arango::BINDS ] ) ;
    }

    public function testNoAnswerIsReadForNobody() :void
    {
        $this->assertSame( [] , $this->recipients()->list( 'personal-data' ) ) ;
        $this->assertSame( [] , $this->agreements->listed ) ;
    }

    // =========================================================================
    // Who is reminded
    // =========================================================================

    /**
     * Another reminder may be sent to who came, who has not answered, and who was not reminded a short time ago.
     */
    public function testEachPersonTellsTheirLastReminder() :void
    {
        $this->users->rows = array_map
        (
            static fn( int $key ) :object => (object) [ '_key' => (string) $key , 'activated' => $key !== 5 ] ,
            range( 1 , 6 )
        ) ;

        $this->agreements->rows = [ (object) [ 'agent' => '6' , 'version' => 3 , 'startTime' => '2030-03-17T08:00:00Z' ] ] ;

        $reminders = new LegalModel() ;

        $reminders->rows =
        [
            '2' => [ '_key' => '2' , 'agent' => '42' , 'actionStatus' => 'sent'    , 'startTime' => '2030-03-31T00:00:00Z' ] ,
            '3' => [ '_key' => '3' , 'agent' => '42' , 'actionStatus' => 'sent'    , 'startTime' => '2030-03-20T00:00:00Z' ] ,
            '4' => [ '_key' => '4' , 'agent' => '42' , 'actionStatus' => 'pending' , 'startTime' => '2030-03-31T00:00:00Z' ] ,
        ] ;

        $log     = new LegalReminderLog( $reminders , clock : static fn() => new DateTimeImmutable( '2030-04-01T00:00:00Z' ) ) ;
        $persons = $this->recipients( log : $log )->list( 'personal-data' ) ;

        $this->assertSame( [ true , false , true , true , false , false ] , array_column( $persons , 'remindable' ) ) ;
        $this->assertFalse( isset( $persons[ 0 ]->reminder ) ) ;
        $this->assertInstanceOf( LegalReminder::class , $persons[ 1 ]->reminder ) ;
        $this->assertSame( [ 'sent' , '2030-03-31T00:00:00Z' ] , [ $persons[ 1 ]->reminder->actionStatus , $persons[ 1 ]->reminder->startTime ] ) ;
        $this->assertSame( 'failed' , $persons[ 3 ]->reminder->actionStatus ) ; // it has been about to leave for a day
        $this->assertFalse( isset( $persons[ 1 ]->reminder->agent ) ) ; // who asked is not told
    }

    public function testNothingIsToldOfTheRemindersThatAreNotKept() :void
    {
        $this->users->rows = [ (object) [ '_key' => '1' , 'activated' => true ] ] ;

        $this->assertFalse( isset( $this->recipients()->list( 'personal-data' )[ 0 ]->remindable ) ) ;
    }

    public function testSomePersonsAreReadAmongThoseATextIsFor() :void
    {
        $this->users->rows = [ (object) [ '_key' => '12' , 'activated' => true ] ] ;

        $service  = $this->recipients() ;
        $audience = new LegalReader( $this->documents , $this->versions , 'fr' )->audience( 'personal-data' ) ;
        $persons  = $service->among( $audience , [ '12' , '13' ] ) ;

        $this->assertSame( [ 12 ] , array_keys( $persons ) ) ;
        $this->assertSame( '12' , $persons[ '12' ]->_key ) ;

        $asked = $this->users->listed[ 0 ] ;

        $this->assertSame( [ self::ACTIVE , 'doc._key IN @legalPersons' ] , $asked[ Arango::CONDITIONS ] ) ;
        $this->assertSame( [ 'legalActive' => 'active' , 'legalPersons' => [ '12' , '13' ] ] , $asked[ Arango::BINDS ] ) ;
        $this->assertSame( 2 , $asked[ Arango::LIMIT ] ) ;

        $this->assertSame( [] , $service->among( $audience , [] ) ) ;
        $this->assertCount( 1 , $this->users->listed ) ;
    }

    public function testTheRolesOfAnAccountAreThoseItWasGiven() :void
    {
        $asked = null ;
        $bonds = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'list' ])->getStub() ;

        $bonds->method( 'list' )->willReturnCallback( function( array $init ) use ( &$asked ) :array
        {
            $asked = $init ;

            return [ (object) [ '_to' => 'roles/12' ] , (object) [ '_to' => 'roles/13' ] ] ;
        }) ;

        $this->assertSame( [ '12' , '13' ] , $this->recipients( bonds : $bonds )->rolesOf( '4242' ) ) ;
        $this->assertSame( [ 'doc._from == @legalPerson' ] , $asked[ Arango::CONDITIONS ] ) ;
        $this->assertSame( [ 'legalPerson' => 'users/4242' ] , $asked[ Arango::BINDS ] ) ;
    }

    // =========================================================================
    // How many they are
    // =========================================================================

    public function testASummaryHoldsEverybodyOnce() :void
    {
        $this->users->counts = [ 1 , 3 , 11 ] ;

        $this->assertSame
        (
            [ 'notActivated' => 1 , 'pending' => 3 , 'total' => 15 , 'upToDate' => 11 ] ,
            $this->recipients()->summary( 'personal-data' )
        ) ;

        $this->assertSame
        (
            [
                [ self::ACTIVE , 'doc.activated != @legalActivated' ] ,
                [ self::ACTIVE , 'doc.activated == @legalActivated' , self::ANSWERED . ' == 0' ] ,
                [ self::ACTIVE , 'doc.activated == @legalActivated' , self::ANSWERED . ' > 0'  ] ,
            ] ,
            array_column( $this->users->counted , Arango::CONDITIONS )
        ) ;
    }

    /**
     * A text that waits for nobody : the base is not asked who it waits for, and everybody is up to date.
     *
     * @param array<string, mixed> $document
     */
    #[DataProvider( 'silent' )]
    public function testATextThatWaitsForNobody( array $document , string $strategy ) :void
    {
        $this->documents->rows[ 'personal-data' ] += $document ;
        $this->versions->rows[ 'personal-data-3' ][ 'strategy' ] = $strategy ;
        $this->users->counts = [ 1 , 14 ] ;

        $service = $this->recipients() ;

        $this->assertSame( [ 'notActivated' => 1 , 'pending' => 0 , 'total' => 15 , 'upToDate' => 14 ] , $service->summary( 'personal-data' ) ) ;
        $this->assertSame( [ self::ACTIVE , 'doc.activated == @legalActivated' ] , $this->users->counted[ 1 ][ Arango::CONDITIONS ] ) ;
        $this->assertSame( [] , $service->list( 'personal-data' , pending : true ) ) ;
        $this->assertSame( [] , $this->users->listed ) ;

        $this->users->rows = [ (object) [ '_key' => '1' ] ] ;

        $this->assertFalse( $service->list( 'personal-data' )[ 0 ]->pending ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function silent() :array
    {
        return
        [
            'it is retired'         => [ [ 'retiredAt' => '2030-03-20T00:00:00Z' ] , LegalStrategy::REMINDER ] ,
            'it is only available'  => [ []                                        , LegalStrategy::AVAILABLE ] ,
        ] ;
    }

    #[DataProvider( 'reads' )]
    public function testAnUnknownTextIsNotFound( string $method ) :void
    {
        $this->expectException( Error404::class ) ;

        $this->recipients()->{ $method }( 'terms' ) ;
    }

    /**
     * @return list<array{string}>
     */
    public static function reads() :array
    {
        return [ [ 'count' ] , [ 'list' ] , [ 'summary' ] ] ;
    }

    /**
     * Returns the service, on April 1st.
     *
     * @param string|null           $roles The collection of the roles, as the bond tells it.
     * @param LegalReminderLog|null $log   The last reminder of each person.
     * @param Edges|null            $bonds The bond between the accounts and their roles.
     */
    private function recipients( ?string $roles = 'roles' , ?LegalReminderLog $log = null , ?Edges $bonds = null ) :LegalRecipients
    {
        $bonds ??= static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $bonds->collection = 'user_has_roles' ;
        $bonds->to         = $roles === null ? null : new LegalPersonsModel( $roles ) ;

        $reader = new LegalReader( $this->documents , $this->versions , 'fr' , static fn() => new DateTimeImmutable( '2030-04-01T00:00:00Z' ) ) ;

        return new LegalRecipients( $this->users , $bonds , $this->agreements , $reader , $log ) ;
    }
}
