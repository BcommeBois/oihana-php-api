<?php

namespace tests\oihana\api\privacy ;

use oihana\api\enums\PrivacyField ;
use oihana\api\exceptions\PrivacyInvalidException ;
use oihana\api\privacy\PrivacyKind ;
use oihana\api\privacy\PrivacyPlace ;
use oihana\api\privacy\PrivacyReader ;
use oihana\api\privacy\PrivacyRegistry ;
use oihana\api\privacy\PrivacySubject ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Finding a person, and telling what is kept about them : never the data of somebody else.
 *
 * @package tests\oihana\api\privacy
 * @author  Marc Alcaraz
 */
#[CoversClass( PrivacyInvalidException::class )]
#[CoversClass( PrivacyReader::class )]
final class PrivacyReaderTest extends TestCase
{
    public function testAKindThatCannotBeSearchedGivesNobody() :void
    {
        $model  = new PrivacyModel( 'users' , static fn() :array => [ (object) [ '_key' => '42' ] ] ) ;
        $reader = self::reader( [] , [ 'users' => new PrivacyKind( $model ) ] ) ;
        $nobody = [ 'users' => [ PrivacyField::ROWS => [] , PrivacyField::MORE => false ] ] ;

        $this->assertSame( $nobody , $reader->searchByEmail( 'nadia@example.com' ) ) ;
        $this->assertSame( $nobody , $reader->searchByName( 'Nadia' ) ) ;
        $this->assertSame( [] , $model->listed ) ; // nothing was even read
    }

    public function testAnAddressIsLookedForWholeWhateverItsCase() :void
    {
        $nadia  = (object) [ '_key' => '901' ] ;
        $model  = new PrivacyModel( 'people' , static fn() :array => [ $nadia ] ) ;
        $fields = [ 'jobTitle' => Filter::DEFAULT ] ;
        $reader = self::reader( [] , [ 'people' => new PrivacyKind( $model , $fields , [ 'email' , 'contactPoint[*].email' ] , conditions : [ 'doc.active' ] , sort : [ 'name' ] ) ] ) ;

        $this->assertSame( [ 'people' => [ PrivacyField::ROWS => [ $nadia ] , PrivacyField::MORE => false ] ] , $reader->searchByEmail( ' Nadia@Example.com' ) ) ;

        $this->assertSame
        (
            [ '(LOWER(doc.email) == "nadia@example.com" || LENGTH(doc.contactPoint[* FILTER LOWER(CURRENT.email) == "nadia@example.com"]) > 0)' , 'doc.active' ] ,
            $model->conditions()
        ) ;
        $this->assertSame( $fields , $model->listed[ 0 ][ Arango::QUERY_FIELDS ] ) ;
        $this->assertSame( [ 'doc.name ASC' , 'doc._key ASC' ] , $model->listed[ 0 ][ Arango::SORT ] ) ;
    }

    public function testANameIsLookedForInTheFieldsOfItsKind() :void
    {
        $model  = new PrivacyModel( 'people' ) ;
        $reader = self::reader( [] , [ 'people' => new PrivacyKind( $model , searchable : [ 'familyName' ] ) ] ) ;

        $reader->searchByName( 'Exemple' ) ;

        $this->assertStringContainsString( 'doc.familyName' , $model->conditions()[ 0 ] ) ;
        $this->assertSame( [ '%Exemple%' ] , array_values( $model->listed[ 0 ][ Arango::BINDS ] ) ) ;
    }

    public function testASearchTellsThereAreOthers() :void
    {
        $model = new PrivacyModel( 'users' , static fn( array $init ) :array => array_slice( [ (object) [ '_key' => '1' ] , (object) [ '_key' => '2' ] , (object) [ '_key' => '3' ] ] , 0 , $init[ Arango::LIMIT ] ) ) ;
        $kinds = [ 'users' => new PrivacyKind( $model , emails : [ 'email' ] ) ] ;

        $two   = self::reader( [] , $kinds , maxMatches : 2 )->searchByEmail( 'nadia@example.com' )[ 'users' ] ;
        $three = self::reader( [] , $kinds , maxMatches : 3 )->searchByEmail( 'nadia@example.com' )[ 'users' ] ;

        $this->assertCount( 2 , $two[ PrivacyField::ROWS ] ) ;
        $this->assertTrue( $two[ PrivacyField::MORE ] ) ;
        $this->assertCount( 3 , $three[ PrivacyField::ROWS ] ) ;
        $this->assertFalse( $three[ PrivacyField::MORE ] ) ;
    }

    public function testThePersonIsLookedForWhereThePlaceSays() :void
    {
        $model = new PrivacyModel( 'audit' ) ;
        $place = new PrivacyPlace
        (
            'acts' ,
            $model ,
            [ 'attendee[*].id' => [ 'users' , 'people' ] , 'identifier' => 'users.identifier' , 'email' => PrivacyPlace::EMAIL ] ,
            except     : [ 'agent' => 'users' ] ,
            conditions : [ 'doc.resource == "users"' ]
        ) ;

        self::reader( [ $place ] )->report( new PrivacySubject( [ 'users' => [ '42' ] , 'people' => [ '901' , '902' ] ] , 'Nadia@example.com' ) ) ;

        $this->assertSame
        (
            [
                '(LENGTH(doc.attendee[* FILTER CURRENT.id IN ["42"]]) > 0 || LENGTH(doc.attendee[* FILTER CURRENT.id IN ["901","902"]]) > 0'
                . ' || doc.identifier IN ["z42"] || LOWER(doc.email) == "nadia@example.com")' ,
                '!(doc.agent IN ["42"])' ,
                'doc.resource == "users"' ,
            ] ,
            $model->conditions()
        ) ;
    }

    /**
     * 🚨 An invitation sent to `Nadia@Example.com` would be missed in silence, as `nadia@example.com` is the address of the account.
     */
    public function testTheAddressOfSomebodyChosenIsLookedForWhateverItsCase() :void
    {
        $answer = static fn() :array => [ (object) [ '_key' => '42' , 'email' => ' Nadia@Example.com ' , 'login' => 'Nadia' ] , (object) [ '_key' => '43' , 'email' => null , 'login' => null ] ] ;
        $model  = new PrivacyModel( 'invitations' ) ;
        $places = [ new PrivacyPlace( 'invitations' , $model , [ 'to[*].email' => 'users.email' , 'login' => 'users.login' ] , except : [ 'email' => 'users.email' ] ) ] ;

        self::reader( $places , [ 'users' => new PrivacyKind( new PrivacyModel( 'users' , $answer ) , emails : [ 'email' ] ) ] )
            ->report( new PrivacySubject( [ 'users' => [ '42' , '43' ] ] ) ) ;

        $this->assertSame
        (
            [
                '(LENGTH(doc.to[* FILTER LOWER(CURRENT.email) IN ["nadia@example.com"]]) > 0 || doc.login IN ["Nadia"])' ,
                '!(LOWER(doc.email) IN ["nadia@example.com"])' ,
            ] ,
            $model->conditions()
        ) ;
    }

    public function testAPlaceThatCannotSpeakOfThePersonIsNotRead() :void
    {
        $model  = new PrivacyModel( 'sessions' , static fn() :array => [ (object) [ PrivacyField::TOTAL => 9 ] ] ) ;
        $places = self::reader( [ new PrivacyPlace( 'sessions' , $model , [ 'userId' => 'users' ] , [ '_key' => Filter::DEFAULT ] , except : [ 'agent' => 'people' ] ) ] )
                ->export( new PrivacySubject( [ 'people' => [ '901' ] ] ) ) ;

        $this->assertSame( [] , $model->listed ) ; // without a condition, it would give the rows of everybody
        $this->assertSame( 0  , $places[ 0 ][ PrivacyField::TOTAL ] ) ;
        $this->assertSame( [] , $places[ 0 ][ PrivacyField::ROWS  ] ) ;
    }

    public function testTheReportCountsAndDatesWithoutShowing() :void
    {
        $model = new PrivacyModel( 'appointments' , static fn() :array => [ (object) [ 'total' => 3 , 'from' => '2026-01-01' , 'to' => '2026-03-01' , 'review' => 2 ] ] ) ;
        $place = new PrivacyPlace( 'appointments' , $model , [ 'organizer' => 'users' ] , [ 'name' => Filter::DEFAULT ] , date : 'startDate' , review : [ 'report' , 'notes[*].text' ] , title : [ 'en' => 'Appointments' ] , retention : [ 'en' => 'Three years.' ] ) ;

        $expected =
        [
            PrivacyField::NAME      => 'appointments' ,
            PrivacyField::TITLE     => [ 'en' => 'Appointments' ] ,
            PrivacyField::RETENTION => [ 'en' => 'Three years.' ] ,
            PrivacyField::LISTED    => true ,
            PrivacyField::TOTAL     => 3 ,
            PrivacyField::FROM      => '2026-01-01' ,
            PrivacyField::TO        => '2026-03-01' ,
            PrivacyField::REVIEW    => 2 ,
        ] ;

        $this->assertSame( [ $expected ] , self::reader( [ $place ] )->report( self::nadia() ) ) ;
        $this->assertCount( 1 , $model->listed ) ;

        $aggregate = $model->listed[ 0 ][ Arango::COLLECT ][ AQL::AGGREGATE ] ;

        $this->assertSame( 'MIN(doc.startDate)' , $aggregate[ PrivacyField::FROM ] ) ;
        $this->assertSame( 'MAX(doc.startDate)' , $aggregate[ PrivacyField::TO   ] ) ;
        $this->assertSame
        (
            "SUM((LENGTH(TRIM(TO_STRING(doc.report))) > 0 || LENGTH(doc.notes[* FILTER LENGTH(TRIM(TO_STRING(CURRENT.text))) > 0]) > 0) ? 1 : 0)" ,
            $aggregate[ PrivacyField::REVIEW ]
        ) ;
    }

    public function testAPlaceMayBeDatedByAYear() :void
    {
        $model = new PrivacyModel( 'figures' , static fn() :array => [ (object) [ 'total' => 24 , 'from' => 2024 , 'to' => 2026 ] ] ) ;
        $entry = self::reader( [ new PrivacyPlace( 'figures' , $model , [ 'about' => 'users' ] , date : 'year' ) ] )->report( self::nadia() )[ 0 ] ;

        $this->assertSame( [ '2024' , '2026' ] , [ $entry[ PrivacyField::FROM ] , $entry[ PrivacyField::TO ] ] ) ;
    }

    public function testAPlaceNothingDatesHasNoDates() :void
    {
        $model = new PrivacyModel( 'accounts' , static fn() :array => [ (object) [ 'total' => 1 ] ] ) ;
        $entry = self::reader( [ new PrivacyPlace( 'accounts' , $model , [ '_key' => 'users' ] , [ '_key' => Filter::DEFAULT ] , date : null ) ] )->export( self::nadia() )[ 0 ] ;

        $this->assertNull( $entry[ PrivacyField::FROM ] ) ;
        $this->assertSame( [ PrivacyField::TOTAL ] , array_keys( $model->listed[ 0 ][ Arango::COLLECT ][ AQL::AGGREGATE ] ) ) ;
        $this->assertSame( [ 'doc._key DESC' ] , $model->listed[ 1 ][ Arango::SORT ] ) ;
    }

    public function testTheExportGivesTheLastRowsAndTheKeysToRead() :void
    {
        $answer = static fn( array $init ) :array => match( true )
        {
            isset( $init[ Arango::COLLECT ] )                                => [ (object) [ 'total' => 9 , 'review' => 1 ] ] ,
            array_key_exists( 'startDate' , $init[ Arango::QUERY_FIELDS ] )  => [ (object) [ 'startDate' => '2026-01-01' ] ] ,
            default                                                          => [ (object) [ '_key' => 'a1' ] ] ,
        } ;

        $model  = new PrivacyModel( 'appointments' , $answer ) ;
        $fields = [ 'startDate' => Filter::DEFAULT ] ;
        $entry  = self::reader( [ new PrivacyPlace( 'appointments' , $model , [ 'organizer' => 'users' ] , $fields , date : 'startDate' , review : [ 'report' ] ) ] , maxRows : 7 )->export( self::nadia() )[ 0 ] ;

        $this->assertSame( 9 , $entry[ PrivacyField::TOTAL ] ) ;
        $this->assertEquals( [ (object) [ 'startDate' => '2026-01-01' ] ] , $entry[ PrivacyField::ROWS ] ) ;
        $this->assertSame( [ 'a1' ] , $entry[ PrivacyField::REVIEW_KEYS ] ) ;

        foreach( [ 1 , 2 ] as $index )
        {
            $this->assertSame( 7 , $model->listed[ $index ][ Arango::LIMIT ] ) ;
            $this->assertSame( [ 'doc.startDate DESC' , 'doc._key DESC' ] , $model->listed[ $index ][ Arango::SORT ] ) ;
            $this->assertSame( '(doc.organizer IN ["42"])' , $model->conditions( $index )[ 0 ] ) ;
        }

        $this->assertSame( $fields , $model->listed[ 1 ][ Arango::QUERY_FIELDS ] ) ;
        $this->assertSame( '(LENGTH(TRIM(TO_STRING(doc.report))) > 0)' , $model->conditions( 2 )[ 1 ] ) ;
    }

    public function testTheOtherPeopleAreTakenOutOfARow() :void
    {
        $answer = static fn( array $init ) :array => isset( $init[ Arango::COLLECT ] ) ? [ (object) [ 'total' => 1 ] ] : [ (object) [ 'attendee' => [ '42' , '43' ] ] ] ;
        $shape  = static fn( object $row , array $values ) :array => [ 'attendee' => array_values( array_intersect( $row->attendee , $values[ 'users' ] ) ) ] ;
        $place  = new PrivacyPlace( 'appointments' , new PrivacyModel( 'appointments' , $answer ) , [ 'attendee[*]' => 'users' ] , [ 'attendee' => Filter::DEFAULT ] , shape : $shape ) ;

        $this->assertSame( [ [ 'attendee' => [ '42' ] ] ] , self::reader( [ $place ] )->export( self::nadia() )[ 0 ][ PrivacyField::ROWS ] ) ;
    }

    public function testAPlaceOnlyCountedGivesNoRow() :void
    {
        $model = new PrivacyModel( 'quotes' , static fn() :array => [ (object) [ 'total' => 3200 , 'from' => '2019-01-01' , 'to' => '2026-01-01' ] ] ) ;
        $entry = self::reader( [ new PrivacyPlace( 'quotes' , $model , [ 'seller' => 'users' ] ) ] )->export( self::nadia() )[ 0 ] ;

        $this->assertFalse( $entry[ PrivacyField::LISTED ] ) ;
        $this->assertSame( 3200 , $entry[ PrivacyField::TOTAL ] ) ;
        $this->assertSame( []   , $entry[ PrivacyField::ROWS  ] ) ;
        $this->assertCount( 1 , $model->listed ) ;
    }

    public function testSomebodyUnknownIsRefusedBeforeAnythingIsRead() :void
    {
        $model  = new PrivacyModel( 'sessions' ) ;
        $reader = self::reader( [ new PrivacyPlace( 'sessions' , $model , [ 'userId' => 'users' ] ) ] ) ;

        foreach( [ 'report' , 'export' ] as $method )
        {
            try
            {
                $reader->{ $method }( new PrivacySubject( [ 'users' => [ '42' , '999' ] , 'robots' => [ '1' ] ] ) ) ;

                $this->fail( 'Somebody unknown was accepted.' ) ;
            }
            catch( PrivacyInvalidException $exception )
            {
                $this->assertSame( [ 'users.999' => 'users.999 is unknown' , 'robots' => 'robots is unknown' ] , $exception->errors ) ;
            }
        }

        $this->assertSame( [] , $model->listed ) ;
    }

    private static function nadia() :PrivacySubject
    {
        return new PrivacySubject( [ 'users' => [ '42' ] ] ) ;
    }

    /**
     * @param list<PrivacyPlace>              $places
     * @param array<string, PrivacyKind>|null $kinds
     */
    private static function reader( array $places , ?array $kinds = null , int $maxRows = PrivacyReader::MAX_ROWS , int $maxMatches = PrivacyReader::MAX_MATCHES ) :PrivacyReader
    {
        $kinds ??=
        [
            'users'  => new PrivacyKind( new PrivacyModel( 'users'  , static fn() :array => [ (object) [ '_key' => '42' , 'identifier' => 'z42' ] ] ) ) ,
            'people' => new PrivacyKind( new PrivacyModel( 'people' , static fn() :array => [ (object) [ '_key' => '901' ] , (object) [ '_key' => '902' ] ] ) ) ,
        ] ;

        return new PrivacyReader( new PrivacyRegistry( $kinds , $places ) , $maxRows , $maxMatches ) ;
    }
}
