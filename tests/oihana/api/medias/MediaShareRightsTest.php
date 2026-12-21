<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaShareGrant ;
use oihana\api\medias\MediaShareRights ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaShareRights} : what the shares a user receives open to him.
 *
 * The fixture : the path `Clients` (10) › `Dupont` (20) › `Photos` (30) ; `Dupont` is shared until the end of March,
 * and once more without an end, `contribute` ; the media 100042 is shared until the end of January.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareRights::class )]
final class MediaShareRightsTest extends TestCase
{
    private function rights() :MediaShareRights
    {
        return new MediaShareRights
        (
            [ '20' => [ new MediaShareGrant( 'view' , expires : '2027-03-31T23:59:59Z' ) , new MediaShareGrant( 'contribute' ) ] ] ,
            [ '100042' => [ new MediaShareGrant( 'manage' , expires : '2027-01-31T23:59:59Z' ) ] ]
        ) ;
    }

    public function testNothingSharedIsEmpty() :void
    {
        $rights = new MediaShareRights() ;

        $this->assertTrue( $rights->isEmpty() ) ;
        $this->assertSame( [] , $rights->folders() ) ;
        $this->assertSame( [] , $rights->media() ) ;
        $this->assertFalse( $this->rights()->isEmpty() ) ;
    }

    public function testTheKeysSharedAreTexts() :void
    {
        $rights = $this->rights() ;

        $this->assertSame( [ '20' ]     , $rights->folders() ) ;
        $this->assertSame( [ '100042' ] , $rights->media() ) ;
    }

    public function testThePathIsCutFromTheFirstFolderShared() :void
    {
        $rights = $this->rights() ;

        $this->assertSame( [ '20' , '30' ] , $rights->cut( [ '10' , '20' , '30' ] ) ) ;
        $this->assertSame( []              , $rights->cut( [ '10' ] ) , 'no folder of the path is shared' ) ;
        $this->assertSame( []              , $rights->cut( [] ) ) ;
    }

    public function testThePathServedAsFoldersIsCutAsItCame() :void
    {
        $clients = (object) [ '_key' => '10' , 'name' => 'Clients' ] ;
        $dupont  = (object) [ '_key' => '20' , 'name' => 'Dupont'  ] ;
        $photos  = [ '_key' => '30' , 'name' => 'Photos' ] ;

        $this->assertSame( [ $dupont , $photos ] , $this->rights()->cut( [ $clients , $dupont , $photos ] ) ) ;
    }

    public function testTheEndsOfARecordAreThoseOfItsSharesAndOfItsFolders() :void
    {
        $rights = $this->rights() ;

        $this->assertSame( [ '2027-01-31T23:59:59Z' , '2027-03-31T23:59:59Z' , null ] , $rights->ends( 'media' , '100042' , [ '10' , '20' ] ) ) ;
        $this->assertSame( [ '2027-03-31T23:59:59Z' , null ] , $rights->ends( 'folder' , '20' ) , 'the folder shared itself' ) ;
        $this->assertSame( [] , $rights->ends( 'media' , '100099' , [ '10' ] ) , 'no share covers it' ) ;
        $this->assertSame( [] , $rights->ends( 'folder' , '100042' ) , 'a media key is no folder' ) ;
    }

    public function testWhatCoversARecordIsWhatItsSharesAndThoseOfItsFoldersGive() :void
    {
        $roles = static fn( array $grants ) :array => array_map( static fn( MediaShareGrant $grant ) :string => $grant->role , $grants ) ;

        $rights = $this->rights() ;

        $this->assertSame( [ 'manage' , 'view' , 'contribute' ] , $roles( $rights->covering( 'media' , '100042' , [ '10' , '20' ] ) ) , 'its own first' ) ;
        $this->assertSame( [ 'view' , 'contribute' ]            , $roles( $rights->covering( 'folder' , '20' , [ '10' ] ) ) ) ;
        $this->assertSame( []                                   , $rights->above( [ '10' ] ) , 'the folder shared itself is not above itself' ) ;
        $this->assertSame( [ 'view' , 'contribute' ]            , $roles( $rights->above( [ '10' , (object) [ '_key' => '20' ] ] ) ) ) ;
    }

    public function testSomethingIsOfferedWhenAShareLetsItsRecipientShare() :void
    {
        $this->assertTrue( $this->rights()->offers() , 'the media is managed' ) ;
        $this->assertFalse( new MediaShareRights( [ '20' => [ new MediaShareGrant( 'contribute' ) ] ] )->offers() ) ;
        $this->assertFalse( new MediaShareRights()->offers() ) ;
    }

    public function testAKeyIsReadFromAKeyOrADocument() :void
    {
        $this->assertSame( '20' , MediaShareRights::keyOf( '20' ) ) ;
        $this->assertSame( '20' , MediaShareRights::keyOf( 20 ) ) ;
        $this->assertSame( '20' , MediaShareRights::keyOf( (object) [ '_key' => '20' ] ) ) ;
        $this->assertSame( '20' , MediaShareRights::keyOf( [ '_key' => '20' ] ) ) ;
        $this->assertSame( ''   , MediaShareRights::keyOf( null ) ) ;
    }
}
