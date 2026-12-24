<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\exceptions\MediaShareRefusedException ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareGrant ;
use oihana\api\medias\MediaShareLinks ;
use oihana\signals\notices\Payload ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaShareLinks} : make, change, serve and open the share links.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareLinks::class )]
final class MediaShareLinksTest extends TestCase
{
    use MediaShareLinksFixtureTrait ;

    protected function setUp() :void
    {
        $this->openLinks() ;
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>, string}>
     */
    public static function refusals() :array
    {
        return
        [
            'a catalogue that lets nothing out' => [ 'folder' , '201'    , []                                               , 'notAllowed' ] ,
            'a closed folder'                   => [ 'folder' , '220'    , []                                               , 'closed'     ] ,
            'a personal link to what a closed folder holds' => [ 'folder' , '221' , [ 'email' => 'jane.doe@example.org' ] , 'closed'     ] ,
            'a media of the trash'              => [ 'media'  , '100043' , []                                               , 'trashed'    ] ,
            'a media without its file here'     => [ 'media'  , '100045' , []                                               , 'notAllowed' ] ,
            'an end gone by'                    => [ 'folder' , '200'    , [ 'expires'  => '2027-01-11T08:00:00Z' ]         , 'expires'    ] ,
            'an end too late'                   => [ 'folder' , '200'    , [ 'expires'  => '2027-04-13T08:00:00Z' ]         , 'expires'    ] ,
            'later than the catalogue lets'     => [ 'folder' , '202'    , [ 'expires'  => '2027-01-23T08:00:00Z' ]         , 'expires'    ] ,
            'an end that is no date'            => [ 'folder' , '200'    , [ 'expires'  => 'one day' ]                      , 'expires'    ] ,
            'a short password'                  => [ 'folder' , '200'    , [ 'password' => 'oak-pin' ]                      , 'password'   ] ,
            'an empty password'                 => [ 'folder' , '200'    , [ 'password' => '' ]                             , 'password'   ] ,
            'a password too long'               => [ 'folder' , '200'    , [ 'password' => 'éééééééééééééééééééééééééééééééééééée' ] , 'password'   ] ,
            'a cap of none'                     => [ 'folder' , '200'    , [ 'maxDownloads' => 0 ]                          , 'downloads'  ] ,
            'a cap that is no number'           => [ 'folder' , '200'    , [ 'maxDownloads' => '3' ]                        , 'downloads'  ] ,
            'a cap on a link that lets see'     => [ 'folder' , '200'    , [ 'maxDownloads' => 3 , 'canDownload' => false ] , 'downloads'  ] ,
            'downloads neither let nor not'     => [ 'folder' , '200'    , [ 'canDownload' => null ]                        , 'downloads'  ] ,
            'an address that is none'           => [ 'folder' , '200'    , [ 'email'    => 'jane.doe' ]                     , 'email'      ] ,
            'an address not a text'             => [ 'folder' , '200'    , [ 'email'    => [] ]                             , 'email'      ] ,
            'an address and a password'         => [ 'folder' , '200'    , [ 'email'    => 'jane.doe@example.org' , 'password' => 'oak-and-pine' ] , 'email' ] ,
            'no personal link in the catalogue' => [ 'folder' , '202'    , [ 'email'    => 'jane.doe@example.org' ]         , 'notAllowed' ] ,
            'a name not a text'                 => [ 'folder' , '200'    , [ 'name'     => 12 ]                             , 'name'       ] ,
        ] ;
    }

    /**
     * The reason a call is refused for.
     */
    private static function reason( callable $call ) :?string
    {
        try
        {
            $call() ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            return $refusal->reason ;
        }

        return null ;
    }

    public function testALinkIsMadeWithItsEndAndServedWithoutItsSecrets() :void
    {
        $link   = $this->link( fields : [ 'name' => ' Oak Street ' , 'password' => 'oak-and-pine' ] ) ;
        $served = $this->links->present( [ $link ] , '73005' )[ 0 ] ?? [] ;

        $this->assertSame( [ 'additionalType' => 'folder' , '_key' => '200' , 'name' => 'Decks' ] , $served[ 'object' ] ?? null ) ;
        $this->assertSame( 'Oak Street' , $served[ 'name' ] ?? null ) ;
        $this->assertSame( '2027-02-11T08:00:00Z' , $served[ 'expires' ] ?? null , 'thirty days by default' ) ;
        $this->assertTrue( $served[ 'hasPassword' ] ?? null ) ;
        $this->assertSame( 'active' , $served[ 'status' ] ?? null ) ;
        $this->assertStringStartsWith( 'https://app.example.org/l/9001-' , is_string( $served[ 'url' ] ?? null ) ? $served[ 'url' ] : '' ) ;
        $this->assertArrayNotHasKey( 'salt' , $served ) ;
        $this->assertArrayNotHasKey( 'password' , $served ) ;
        $this->assertNotSame( 'oak-and-pine' , $this->records->links[ '9001' ][ 'password' ] ?? null , 'the base keeps a hash' ) ;
        $this->assertNull( $this->links->present( [ $link ] , '73006' )[ 0 ][ 'url' ] ?? null , 'its author only gets the address' ) ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'refusals' )]
    public function testWhatALinkCannotDoIsRefused( string $type , string $key , array $fields , string $reason ) :void
    {
        $this->assertSame( $reason , self::reason( fn() :object => $this->link( $type , $key , $fields ) ) ) ;
        $this->assertSame( [] , $this->records->links ) ;
    }

    public function testTheEndIsBoundedByTheCatalogueAndByWhatOneSharesThrough() :void
    {
        $folder = $this->shares->object( 'folder' , '200' ) ;

        $this->assertNotNull( $folder ) ;
        $this->assertSame( '2027-01-22T08:00:00Z' , $this->link( key : '202' )->expires ?? null , 'the ten days of the catalogue come before the thirty by default' ) ;

        $soon  = new MediaShareGrant( 'view' , expires : '2027-01-15T08:00:00Z' ) ;
        $later = new MediaShareGrant( 'view' , expires : '2027-01-18T08:00:00Z' ) ;
        $free  = new MediaShareGrant( 'view' ) ;

        $this->assertSame( '2027-01-18T08:00:00Z' , $this->links->create( 'folder' , $folder , [] , '73005' , [ $soon , $later ] )->expires ?? null , 'the latest of his shares' ) ;
        $this->assertSame( '2027-02-11T08:00:00Z' , $this->links->create( 'folder' , $folder , [] , '73005' , [ $soon , $free ] )->expires ?? null , 'a share without an end' ) ;
        $this->assertSame( 'expires' , self::reason( fn() :object => $this->links->create( 'folder' , $folder , [ 'expires' => '2027-01-19T08:00:00Z' ] , '73005' , [ $soon , $later ] ) ) ) ;
    }

    public function testALinkOpensUntilItEnds() :void
    {
        $link  = $this->link() ;
        $token = $this->tokenOf( $link ) ;

        $this->assertSame( '200' , $this->links->visit( $token )[ 1 ]->_key ?? null ) ;
        $this->assertNull( $this->links->visit( '9001-' . str_repeat( 'A' , 43 ) ) , 'a token made up' ) ;
        $this->assertNull( $this->links->visit( '9999' . substr( $token , 4 ) ) , 'the signature of another link' ) ;
        $this->assertNull( $this->links->visit( '9001' ) ) ;

        $this->now = '2027-02-11T08:00:00Z' ;

        $this->assertNull( $this->links->visit( $token ) ) ;
        $this->assertSame( 'expired' , $this->links->present( [ $link ] , '73005' )[ 0 ][ 'status' ] ?? null ) ;
    }

    public function testALinkIsPausedByWhatHappensToItsObjectAndItsAuthor() :void
    {
        $folder = $this->tokenOf( $this->link() ) ;
        $media  = $this->tokenOf( $this->link( 'media' , '100042' ) ) ;

        $this->assertNotNull( $this->links->visit( $folder ) ) ;
        $this->assertNotNull( $this->links->visit( $media ) ) ;
        $this->assertNull( $this->pauseFor( '73005' ) , 'an active link has no reason' ) ;

        $this->ends[ 'folder' ]->documents[ '200' ][ 'closedIn' ] = '200' ;

        $this->assertNull( $this->links->visit( $folder ) , 'the folder is closed' ) ;
        $this->assertSame( 'closed' , $this->pauseFor( '73005' ) ) ;
        $this->assertSame( 'paused' , $this->links->present( $this->links->of( 'folder' , '200' ) , '73005' )[ 0 ][ 'status' ] ?? null ) ;
        $this->assertNull( $this->links->present( $this->links->of( 'folder' , '200' ) , '73005' , false )[ 0 ][ 'object' ][ 'name' ] ?? null , 'and no longer named' ) ;

        $this->ends[ 'folder' ]->documents[ '200' ][ 'closedIn' ] = null ;

        $this->assertNotNull( $this->links->visit( $folder ) , 'open again' ) ;

        $this->ends[ 'media' ]->documents[ '100042' ][ 'trashed' ] = '2027-01-12T09:00:00Z' ;

        $this->assertNull( $this->links->visit( $media ) , 'in the trash' ) ;
        $this->assertSame( 'trashed' , $this->pauseFor( '73005' , '9002' ) ) ;

        $this->ends[ 'media' ]->documents[ '100042' ][ 'catalogue' ] = 'invoices' ;

        $this->assertSame( 'trashed' , $this->pauseFor( '73005' , '9002' ) , 'the trash comes before the catalogue' ) ;

        $this->ends[ 'media' ]->documents[ '100042' ][ 'trashed'   ] = null ;
        $this->ends[ 'media' ]->documents[ '100042' ][ 'catalogue' ] = 'invoices' ;

        $this->assertNull( $this->links->visit( $media ) , 'a catalogue that lets nothing out' ) ;
        $this->assertSame( 'notAllowed' , $this->pauseFor( '73005' , '9002' ) ) ;

        $this->ends[ 'user' ]->documents[ '73005' ][ 'status' ] = 'disabled' ;

        $this->assertNull( $this->links->visit( $folder ) , 'its author is disabled' ) ;
        $this->assertSame( 'authorDisabled' , $this->pauseFor( '73006' ) ) ;
        $this->assertSame( 'notAllowed'     , $this->pauseFor( '73006' , '9002' ) , 'the catalogue comes before the author' ) ;

        unset( $this->ends[ 'user' ]->documents[ '73005' ] ) ;

        $this->assertNull( $this->links->visit( $folder ) , 'its author is gone' ) ;
        $this->assertSame( 'authorDisabled' , $this->pauseFor( '73006' ) ) ;
        $this->assertSame( 'authorDisabled' , $this->links->pauseOf( $this->links->get( '9001' ) ?? (object) [] , $this->links->objectOf( $this->links->get( '9001' ) ?? (object) [] ) ) ) ;
        $this->assertNull( $this->links->pauseOf( $this->links->get( '9001' ) ?? (object) [] , null ) , 'its object is gone : no reason' ) ;
    }

    public function testAnotherAddressCutsTheFormerOne() :void
    {
        $link    = $this->link() ;
        $former  = $this->tokenOf( $link ) ;
        $renewed = $this->links->renew( $link ) ;

        $this->assertNull( $this->links->visit( $former ) ) ;
        $this->assertNotNull( $this->links->visit( $this->tokenOf( $renewed ) ) ) ;
        $this->assertSame( $link->expires ?? null , $renewed->expires ?? null ) ;
    }

    public function testThePasswordOpensAndItsPassFallsWithIt() :void
    {
        $link = $this->link( fields : [ 'password' => 'oak-and-pine' ] ) ;
        $pass = $this->links->pass( $link ) ;

        $this->assertTrue ( $this->links->unlocks( $link , 'oak-and-pine' ) ) ;
        $this->assertFalse( $this->links->unlocks( $link , 'oak-and-pines' ) ) ;
        $this->assertFalse( $this->links->passes( $link , null ) ) ;
        $this->assertTrue ( $this->links->passes( $link , $pass ) ) ;

        $changed = $this->links->update( $link , [ 'password' => 'pine-and-oak' ] ) ;

        $this->assertFalse( $this->links->passes( $changed , $pass ) ) ;

        $open = $this->links->update( $changed , [ 'password' => null ] ) ;

        $this->assertTrue ( $this->links->passes( $open , null ) , 'no password any longer' ) ;
        $this->assertFalse( $this->links->unlocks( $open , '' ) ) ;
    }

    public function testOnlyWhatIsGivenChanges() :void
    {
        $link    = $this->link( fields : [ 'name' => 'Oak Street' , 'password' => 'oak-and-pine' ] ) ;
        $changed = $this->links->update( $link , [ 'expires' => '2027-01-20T08:00:00Z' ] ) ;

        $this->assertSame( [ 'Oak Street' , '2027-01-20T08:00:00Z' ] , [ $changed->name ?? null , $changed->expires ?? null ] ) ;
        $this->assertTrue( $this->links->unlocks( $changed , 'oak-and-pine' ) ) ;
        $this->assertSame( 'expires' , self::reason( fn() :object => $this->links->update( $link , [ 'expires' => null ] ) ) , 'a link always ends' ) ;
    }

    public function testCountsWithoutTouchingTheDateOfChange() :void
    {
        $this->links->opened( $this->link() ) ;
        $this->links->opened( $this->links->get( '9001' ) ?? (object) [] ) ;
        $this->links->takeDownload( $this->links->get( '9001' ) ?? (object) [] ) ;

        $served = $this->links->present( $this->links->by( '73005' ) , '73005' )[ 0 ] ?? [] ;

        $this->assertSame( [ 2 , '2027-01-12T08:00:00Z' , 1 ] , [ $served[ 'opened' ] ?? null , $served[ 'lastOpened' ] ?? null , $served[ 'downloads' ] ?? null ] ) ;
        $this->assertSame( [ false , false , false ] , $this->records->touches ) ;
    }

    public function testALinkGivesItsDownloadsAndNoMore() :void
    {
        $link  = $this->link( fields : [ 'maxDownloads' => 2 ] ) ;
        $token = $this->tokenOf( $link ) ;

        $this->assertSame( 2 , MediaShareLinks::downloadsLeft( $link ) ) ;
        $this->assertTrue ( $this->links->takeDownload( $link ) ) ;
        $this->assertTrue ( $this->links->takeDownload( $link ) , 'the link read before says two are left' ) ;
        $this->assertFalse( $this->links->takeDownload( $link ) , 'the base says none is' ) ;

        $this->assertNull( $this->links->visit( $token ) , 'it opens nothing any longer' ) ;

        $served = $this->links->present( $this->links->by( '73005' ) , '73005' )[ 0 ] ?? [] ;

        $this->assertSame( [ 'exhausted' , 2 , 2 ] , [ $served[ 'status' ] ?? null , $served[ 'downloads' ] ?? null , $served[ 'maxDownloads' ] ?? null ] ) ;

        $this->links->giveBackDownload( $link ) ;

        $this->assertNotNull( $this->links->visit( $token ) , 'nothing was sent' ) ;

        $this->links->takeDownload( $link ) ;
        $this->links->update( $this->links->get( '9001' ) ?? (object) [] , [ 'maxDownloads' => 3 ] ) ;

        $this->assertSame( 1 , MediaShareLinks::downloadsLeft( $this->links->visit( $token )[ 0 ] ?? (object) [] ) , 'a cap raised opens it again, what was given counted' ) ;
    }

    public function testALinkTakesItsFilesAndNoMore() :void
    {
        $this->takeDeposits() ;

        $link = $this->depositLink( [ 'maxFiles' => 2 , 'maxTotalBytes' => 1000 ] ) ;

        $this->assertTrue ( $this->links->takeFile( $link , 600 ) ) ;
        $this->assertFalse( $this->links->takeFile( $link , 401 ) , 'one byte too many' ) ;
        $this->assertTrue ( $this->links->takeFile( $link , 400 ) , 'the last byte is given' ) ;

        $read = $this->links->get( '9001' ) ?? (object) [] ;

        $this->assertSame( [ 0 , 0 ] , [ MediaShareLinks::filesLeft( $read ) , MediaShareLinks::bytesLeft( $read ) ] ) ;
        $this->assertNotNull( $this->links->visit( $this->tokenOf( $link ) ) , 'a full link still says that it is full' ) ;

        $this->links->giveBackFile( $link , 400 ) ;

        $this->assertSame( [ 1 , 600 ] , [ $this->records->links[ '9001' ][ 'files' ] ?? null , $this->records->links[ '9001' ][ 'bytes' ] ?? null ] ) ;

        $this->links->takeFile( $link , 1 ) ;

        $this->assertFalse( $this->links->takeFile( $link , 1 ) , 'one file too many' ) ;
        $this->assertFalse( $this->links->takeFile( (object) [ '_key' => '9999' ] , 1 ) , 'a link that is gone' ) ;
        $this->assertNotContains( true , $this->records->touches , 'the date of change stays' ) ;
    }

    public function testALinkThatLetsSeeTakesNoFile() :void
    {
        $link = $this->link() ;

        $this->assertFalse( $this->links->takeFile( $link , 1 ) ) ;

        $this->links->giveBackFile( $link , 1 ) ;

        $this->assertSame( [ null , null ] , [ $this->records->links[ '9001' ][ 'files' ] ?? null , $this->records->links[ '9001' ][ 'bytes' ] ?? null ] ) ;
    }

    public function testNothingIsGivenBackThatWasNotTaken() :void
    {
        $link = $this->link() ;

        $this->links->giveBackDownload( $link ) ;

        $this->assertSame( 0 , $this->records->links[ '9001' ][ 'downloads' ] ?? null ) ;
        $this->assertTrue( $this->links->takeDownload( $link ) ) ;
        $this->assertNull( MediaShareLinks::downloadsLeft( $link ) , 'without a cap' ) ;
        $this->assertFalse( $this->links->takeDownload( (object) [ '_key' => '9999' ] ) , 'a link that is gone' ) ;
    }

    public function testALinkLetsDownloadUnlessItSaysNot() :void
    {
        $this->assertTrue( MediaShareLinks::letsDownload( (object) [] ) , 'a link made before' ) ;

        $link = $this->link( fields : [ 'canDownload' => false ] ) ;

        $this->assertFalse( MediaShareLinks::letsDownload( $link ) ) ;
        $this->assertSame( 'downloads' , self::reason( fn() :object => $this->links->update( $link , [ 'maxDownloads' => 3 ] ) ) , 'it lets see only' ) ;

        $capped = $this->links->update( $link , [ 'canDownload' => true , 'maxDownloads' => 3 ] ) ;

        $this->assertSame( [ true , 3 ] , [ MediaShareLinks::letsDownload( $capped ) , MediaShareLinks::maxDownloads( $capped ) ] ) ;
        $this->assertSame( 'downloads' , self::reason( fn() :object => $this->links->update( $capped , [ 'canDownload' => false ] ) ) , 'its cap must go too' ) ;
        $this->assertNull( MediaShareLinks::maxDownloads( $this->links->update( $capped , [ 'canDownload' => false , 'maxDownloads' => null ] ) ) ) ;
    }

    public function testReadsTheLinksOfAnObjectAndThoseOfAnAuthor() :void
    {
        $this->link() ;
        $this->link( author : '73006' ) ;
        $this->link( 'media' , '100042' ) ;

        $keys = static fn( array $links ) :array => array_map( static fn( mixed $link ) :mixed => is_object( $link ) ? ( $link->_key ?? null ) : null , $links ) ;

        $this->assertSame( [ '9001' , '9002' ] , $keys( $this->links->of( 'folder' , '200' ) ) , 'the oldest first' ) ;
        $this->assertSame( [ '9003' , '9001' ] , $keys( $this->links->by( '73005' ) ) , 'the most recent first' ) ;
    }

    public function testWhatADeletedObjectOpenedIsForgotten() :void
    {
        $this->link() ;
        $this->link( key : '210' ) ;
        $this->link( 'media' , '100042' ) ;

        $this->assertSame( 1 , $this->links->forget( 'folder' , new Payload( 'afterDelete' , (object) [ '_key' => '200' ] ) ) ) ;
        $this->assertSame( 0 , $this->links->forget( 'folder' , new Payload( 'afterDelete' ) ) ) ;
        $this->assertSame( 1 , $this->links->forget( 'folder' , new Payload( 'afterDelete' , [ (object) [ '_key' => '210' ] , null ] ) ) , 'a list' ) ;
        $this->assertSame( [ 9003 ] , array_keys( $this->records->links ) , 'a media is no folder' ) ;
    }

    public function testFindsTheEndedOnesAndTheOrphans() :void
    {
        $this->link( fields : [ 'expires' => '2027-01-13T08:00:00Z' ] ) ;
        $this->link( author : '73006' ) ;
        $this->link( 'media' , '100042' ) ;

        unset( $this->ends[ 'user' ]->documents[ '73006' ] , $this->ends[ 'media' ]->documents[ '100042' ] ) ;

        $this->assertSame( [ '9002' , '9003' ] , array_map( static fn( object $link ) :mixed => $link->_key ?? null , $this->links->orphans() ) ) ;
        $this->assertSame( [] , $this->links->expired() ) ;

        $this->now = '2027-02-12T08:00:01Z' ;

        $this->assertSame( [ '9001' ] , array_map( static fn( object $link ) :mixed => $link->_key ?? null , $this->links->expired() ) , 'thirty days after its end' ) ;
    }

    public function testWithoutASecretNoLinkOpens() :void
    {
        $token = $this->tokenOf( $this->link() ) ;
        $links = $this->records->links ;

        $this->openLinks( '' ) ;

        $this->records->links = $links ;

        $this->assertFalse( $this->links->enabled() ) ;
        $this->assertNull( $this->links->visit( $token ) ) ;
    }

    public function testAPersonalLinkNamesItsRecipientAndNeverChangesHim() :void
    {
        $link   = $this->link( fields : [ 'email' => ' jane.doe@example.org ' ] ) ;
        $served = $this->links->present( [ $link ] , '73005' )[ 0 ] ?? [] ;

        $this->assertSame( 'jane.doe@example.org' , $served[ 'email' ] ?? null ) ;
        $this->assertFalse( $served[ 'hasPassword' ] ?? null ) ;
        $this->assertNull( $served[ 'mailStatus' ] ?? null ) ;
        $this->assertTrue( MediaShareLinks::isLocked( $link ) ) ;
        $this->assertSame( 'email' , self::reason( fn() :object => $this->links->update( $link , [ 'password' => 'oak-and-pine' ] ) ) ) ;
        $this->assertSame( 'jane.doe@example.org' , MediaShareLinks::recipientOf( $this->links->update( $link , [ 'name' => 'Oak Street' , 'password' => null ] ) ) ) ;
        $this->assertNull( MediaShareLinks::recipientOf( $this->link() ) ) ;
    }

    public function testACatalogueLetsOneKindOfLinkWithoutTheOther() :void
    {
        $personal = $this->tokenOf( $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ) ;
        $open     = $this->tokenOf( $this->link() ) ;

        $this->assertNotNull( $this->links->visit( $personal ) ) ;

        $this->ends[ 'folder' ]->documents[ '200' ][ 'catalogue' ] = 'flyers' ;

        $this->assertNull( $this->links->visit( $personal ) , 'paused' ) ;
        $this->assertNotNull( $this->links->visit( $open ) ) ;
    }

    public function testAnotherAddressCutsTheCodeAndForgetsTheMail() :void
    {
        $link = $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ;
        $pass = $this->links->pass( $link ) ;
        $seal = $this->links->sealOf( $link , '482913' ) ;

        $this->links->markMail( $link , 'sent' ) ;

        $this->assertSame( [ false ] , $this->records->touches , 'a mail is no change' ) ;
        $this->assertTrue( $this->links->passes( $link , $pass ) ) ;
        $this->assertSame( $seal , $this->links->sealOf( $link , '482913' ) ) ;

        $renewed = $this->links->renew( $link ) ;
        $served  = $this->links->present( [ $renewed ] , null )[ 0 ] ?? [] ;

        $this->assertFalse( $this->links->passes( $renewed , $pass ) ) ;
        $this->assertNotSame( $seal , $this->links->sealOf( $renewed , '482913' ) ) ;
        $this->assertSame( [ null , null ] , [ $served[ 'mailStatus' ] ?? null , $served[ 'notified' ] ?? null ] ) ;
        $this->assertSame( 'jane.doe@example.org' , $served[ 'email' ] ?? null ) ;
    }

    public function testAMailThatNeverLeftIsToldAsFailed() :void
    {
        $link = $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ;

        $this->links->markMail( $link , 'pending' ) ;

        $status = fn() :mixed => $this->links->present( [ $this->links->get( '9001' ) ?? $link ] , null )[ 0 ][ 'mailStatus' ] ?? null ;

        $this->assertSame( 'pending' , $status() ) ;

        $this->now = '2027-01-12T08:06:00Z' ;

        $this->assertSame( 'failed' , $status() ) ;
    }

    // ------------------------------------------------------------------ the closed folders

    /**
     * What a user is served of a link : its state, and whether he may resume it.
     *
     * @return array{mixed, mixed}
     */
    private function stateFor( string $user , string $key = '9001' ) :array
    {
        $served = $this->links->present( [ $this->links->get( $key ) ?? (object) [] ] , $user )[ 0 ] ?? [] ;

        return [ $served[ 'status' ] ?? null , $served[ 'canResume' ] ?? null ] ;
    }

    /**
     * Why a link is paused, as a user is served it.
     */
    private function pauseFor( string $user , string $key = '9001' ) :mixed
    {
        $served = $this->links->present( [ $this->links->get( $key ) ?? (object) [] ] , $user )[ 0 ] ?? [] ;

        $this->assertArrayHasKey( 'pauseReason' , $served ) ;

        return $served[ 'pauseReason' ] ;
    }

    public function testAPersonalLinkOpensTheClosedFolderItsAuthorManages() :void
    {
        $share = $this->enter( '73005' ) ;
        $token = $this->tokenOf( $this->linkToPrices() ) ;

        $this->assertNotNull( $this->links->visit( $token ) ) ;
        $this->assertSame( [ 'active' , false ] , $this->stateFor( '73005' ) ) ;
        $this->assertSame( [ '220' => 1 ] , $this->links->countActive( 'folder' , [ '200' , '220' ] ) ) ;
        $this->assertSame( [] , $this->links->countActive( 'folder' , [] ) ) ;

        $served = $this->links->present( [ $this->links->get( '9001' ) ?? (object) [] ] , '73005' )[ 0 ] ?? [] ;

        $this->assertSame( '73005' , $served[ 'vouchedBy' ] ?? null , 'who answers for it, joined by the model' ) ;
        $this->assertArrayNotHasKey( 'closedDate' , $served ) ;

        $this->edges->edges[ $share ][ 'role' ] = 'contribute' ;

        $this->assertNull( $this->links->visit( $token ) , 'she no longer manages the folder' ) ;
        $this->assertSame( [ 'paused' , false ] , $this->stateFor( '73005' ) ) ;
        $this->assertSame( 'notManager' , $this->pauseFor( '73005' ) ) ;
        $this->assertSame( [] , $this->links->countActive( 'folder' , [ '220' ] ) ) ;

        $this->edges->edges[ $share ] = [ ...$this->edges->edges[ $share ] , 'role' => 'manage' , 'expires' => '2027-01-12T07:00:00Z' ] ;

        $this->assertNull( $this->links->visit( $token ) , 'her share has ended' ) ;
    }

    public function testTheCatalogueLetsTheClosedFoldersOutApart() :void
    {
        $this->enter( '73005' ) ;

        $token = $this->tokenOf( $this->linkToPrices() ) ;

        $this->ends[ 'folder' ]->documents[ '220' ][ 'catalogue' ] = 'flyers' ;

        $this->assertNull( $this->links->visit( $token ) ) ;
        $this->assertSame( [ 'paused' , false ] , $this->stateFor( '73005' ) , 'nobody resumes what the catalogue pauses' ) ;
        $this->assertSame( 'notAllowed' , $this->pauseFor( '73005' ) ) ;
        $this->assertSame( 'paused' , self::reason( fn() :object => $this->links->resume( $this->links->get( '9001' ) ?? (object) [] , '73005' ) ) ) ;
        $this->assertSame( 'notAllowed' , self::reason( fn() :object => $this->linkToPrices() ) ) ;
    }

    public function testAnotherWhoManagesTheFolderAnswersForTheLink() :void
    {
        $lea   = $this->enter( '73005' ) ;
        $token = $this->tokenOf( $this->linkToPrices() ) ;

        $this->enter( '73006' ) ;

        unset( $this->edges->edges[ $lea ] ) ;

        $this->assertSame( [ 'paused' , true  ] , $this->stateFor( '73006' ) ) ;
        $this->assertSame( [ 'paused' , false ] , $this->stateFor( '73005' ) ) ;
        $this->assertSame( 'notManager' , $this->pauseFor( '73006' ) ) ;

        $link = $this->links->resume( $this->links->get( '9001' ) ?? (object) [] , '73006' ) ;

        $this->assertNull( $this->pauseFor( '73006' ) ) ;
        $this->assertSame( '73006' , $this->links->present( [ $link ] , '73006' )[ 0 ][ 'vouchedBy' ] ?? null , 'Paul answers for it now' ) ;

        $this->assertNotNull( $this->links->visit( $token ) , 'at the same address' ) ;
        $this->assertSame( '73005' , MediaShareLinks::authorOf( $link ) ) ;
        $this->assertNull( $this->links->present( [ $link ] , '73006' )[ 0 ][ 'url' ] ?? null , 'which stays that of its author' ) ;
        $this->assertSame( $link , $this->links->resume( $link , '73005' ) , 'one that opens is left as it is' ) ;

        unset( $this->ends[ 'user' ]->documents[ '73005' ] ) ;

        $this->assertNotNull( $this->links->visit( $token ) , 'its author is gone, another answers for it' ) ;
        $this->assertSame( [] , $this->links->orphans() ) ;

        $this->ends[ 'user' ]->documents[ '73006' ][ 'status' ] = 'disabled' ;

        $this->assertNull( $this->links->visit( $token ) ) ;
    }

    public function testEachClosingPausesEveryLinkOfTheFolder() :void
    {
        $this->enter( '73005' , folder : '200' ) ;

        $this->link() ;

        $token = $this->tokenOf( $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ) ;
        $close = function( ?string $date ) :void
        {
            $this->ends[ 'folder' ]->documents[ '200' ][ 'closedIn'   ]   = $date === null ? null : '200' ;
            $this->ends[ 'folder' ]->documents[ '200' ][ 'closedDate' ] ??= null ;
            $this->ends[ 'folder' ]->documents[ '200' ][ 'closedDate' ]   = $date ?? $this->ends[ 'folder' ]->documents[ '200' ][ 'closedDate' ] ;
        } ;

        $close( '2027-01-12T08:00:00.000Z' ) ;

        $this->assertSame( [ 'paused' , false ] , $this->stateFor( '73005' , '9001' ) , 'a link that is not personal' ) ;
        $this->assertSame( [ 'paused' , true  ] , $this->stateFor( '73005' , '9002' ) , 'even for its author, who manages the folder' ) ;
        $this->assertSame( 'closed'      , $this->pauseFor( '73005' , '9001' ) ) ;
        $this->assertSame( 'closedAgain' , $this->pauseFor( '73005' , '9002' ) , 'made while the folder was open' ) ;
        $served = $this->links->present( [ $this->links->get( '9002' ) ?? (object) [] ] , '73005' )[ 0 ] ?? [] ;

        $this->assertArrayHasKey( 'vouchedBy' , $served ) ;
        $this->assertNull( $served[ 'vouchedBy' ] , 'nobody answers for it yet' ) ;
        $this->assertSame( 'closed' , self::reason( fn() :object => $this->links->resume( $this->links->get( '9001' ) ?? (object) [] , '73005' ) ) ) ;

        $this->links->resume( $this->links->get( '9002' ) ?? (object) [] , '73005' ) ;

        $this->assertNotNull( $this->links->visit( $token ) ) ;

        $close( null ) ;

        $this->assertNotNull( $this->links->visit( $token ) , 'the folder is open again' ) ;
        $this->assertNull( $this->links->present( [ $this->links->get( '9002' ) ?? (object) [] ] , '73005' )[ 0 ][ 'vouchedBy' ] ?? null , 'nobody needs to answer for it' ) ;
        $this->assertNotNull( $this->records->links[ '9002' ][ 'vouchedBy' ] ?? null , 'though it is kept' ) ;

        $close( '2027-01-12T09:00:00.000Z' ) ;

        $this->assertNull( $this->links->visit( $token ) , 'closed once more : resumed before, paused again' ) ;
        $this->assertSame( [ 'paused' , true ] , $this->stateFor( '73005' , '9002' ) ) ;
        $this->assertSame( 'closedAgain' , $this->pauseFor( '73005' , '9002' ) ) ;

        $this->edges->edges = [] ;

        $this->assertSame( 'closedAgain' , $this->pauseFor( '73005' , '9002' ) , 'closed again comes before who answers' ) ;
        $this->assertSame( [ 'paused' , false ] , $this->stateFor( '73005' , '9002' ) , 'she manages it no longer' ) ;
    }

    public function testWhatHasEndedIsNotResumed() :void
    {
        $this->enter( '73005' ) ;

        $resume = fn() :object => $this->links->resume( $this->links->get( '9001' ) ?? (object) [] , '73005' ) ;

        $this->linkToPrices() ;

        $this->records->links[ '9001' ][ 'maxDownloads' ] = 1 ;
        $this->records->links[ '9001' ][ 'downloads'    ] = 1 ;

        $this->assertSame( 'exhausted' , self::reason( $resume ) ) ;
        $this->assertNull( $this->pauseFor( '73005' ) ) ;

        $this->now = '2027-03-12T08:00:00Z' ;

        $this->assertSame( 'expired' , self::reason( $resume ) ) ;
        $this->assertSame( [ 'expired' , false ] , $this->stateFor( '73005' ) ) ;
        $this->assertNull( $this->pauseFor( '73005' ) , 'an ended link is not paused' ) ;
    }

    public function testAClosedFolderIsNamedToItsAuthorWhileHeManagesIt() :void
    {
        $share = $this->enter( '73005' ) ;
        $name  = fn() :mixed => $this->links->present( $this->links->by( '73005' ) , '73005' , false )[ 0 ][ 'object' ][ 'name' ] ?? null ;

        $this->linkToPrices() ;

        $this->assertSame( 'Prices' , $name() ) ;

        unset( $this->edges->edges[ $share ] ) ;

        $this->assertNull( $name() ) ;
    }

    public function testWhoAdministersTheClosedFoldersIsToldTheirNamesAndNotWhatTheyHold() :void
    {
        $this->enter( '73005' ) ;
        $this->linkToPrices() ;
        $this->link( 'media' , '100042' ) ;

        $this->ends[ 'media' ]->documents[ '100042' ][ 'closedIn' ] = '220' ;

        $names = function( bool $told ) :array
        {
            $served = [] ;

            foreach ( $this->links->present( $this->links->by( '73005' ) , '73006' , false , $told ) as $link )
            {
                $served[ is_string( $link[ '_key' ] ) ? $link[ '_key' ] : '' ] = $link[ 'object' ][ 'name' ] ?? null ;
            }

            ksort( $served ) ;

            return array_values( $served ) ;
        } ;

        $this->assertSame( [ null , null ]     , $names( false ) ) ;
        $this->assertSame( [ 'Prices' , null ] , $names( true ) , 'the closed folder itself, not the media it holds' ) ;
    }

    public function testTellsAClosedFolderFromWhatItHolds() :void
    {
        $this->assertTrue ( MediaShareLinks::isClosedItself( 'folder' , (object) [ '_key' => '220'    , 'closedIn' => '220' ] ) ) ;
        $this->assertFalse( MediaShareLinks::isClosedItself( 'folder' , (object) [ '_key' => '221'    , 'closedIn' => '220' ] ) , 'a folder below' ) ;
        $this->assertFalse( MediaShareLinks::isClosedItself( 'media'  , (object) [ '_key' => '220'    , 'closedIn' => '220' ] ) , 'a media of the same key' ) ;
        $this->assertFalse( MediaShareLinks::isClosedItself( 'folder' , (object) [ '_key' => '200'    , 'closedIn' => null  ] ) , 'an open folder' ) ;
        $this->assertFalse( MediaShareLinks::isClosedItself( 'folder' , (object) [] ) ) ;
    }

    // ------------------------------------------------------------------ the security of the catalogue

    public function testACatalogueThatAsksAPasswordPausesTheLinksWithoutOne() :void
    {
        $open     = $this->link() ;
        $locked   = $this->link( fields : [ 'password' => 'oak-and-pine' ] ) ;
        $personal = $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ;

        $this->secure( new MediaSecurity( [ 'link' , 'code' ] , passwordRequired : true ) ) ;

        $key = static fn( object $link ) :string => is_string( $link->_key ?? null ) ? $link->_key : '' ;

        $this->assertSame( [ 'paused' , false ] , $this->stateFor( '73005' , $key( $open ) ) ) ;
        $this->assertSame( 'passwordMissing' , $this->pauseFor( '73005' , $key( $open ) ) ) ;
        $this->assertNull( $this->links->visit( $this->tokenOf( $open ) ) ) ;
        $this->assertSame( [ 'active' , false ] , $this->stateFor( '73005' , $key( $locked ) ) , 'it has one' ) ;
        $this->assertSame( [ 'active' , false ] , $this->stateFor( '73005' , $key( $personal ) ) , 'a code opens it' ) ;

        $this->links->update( $this->links->get( $key( $open ) ) ?? $open , [ 'password' => 'oak-and-pine' ] ) ;

        $this->assertSame( [ 'active' , false ] , $this->stateFor( '73005' , $key( $open ) ) , 'a password resumes it' ) ;
        $this->assertSame( 'passwordRequired' , self::reason( fn() :object => $this->links->update( $locked , [ 'password' => null ] ) ) , 'nor is it taken away' ) ;
        $this->assertSame( 'passwordRequired' , self::reason( fn() :object => $this->link() ) , 'nor is one made without it' ) ;
        $this->assertSame( 'password' , self::reason( fn() :object => $this->link( fields : [ 'password' => 'oak' ] ) ) , 'one too short is another refusal' ) ;
        $this->assertSame( 'active' , $this->links->statusOf( $this->link( fields : [ 'email' => 'john.doe@example.org' ] ) , $this->shares->object( 'folder' , '200' ) ) ) ;
    }

    public function testACataloguePausesNothingByItsPasswordWhileTheTrashComesFirst() :void
    {
        $link = $this->link( 'media' , '100042' ) ;

        $this->secure( new MediaSecurity( [ 'link' ] , passwordRequired : true ) ) ;
        $this->ends[ 'media' ]->documents[ '100042' ][ 'trashed' ] = '2027-01-11T08:00:00Z' ;

        $this->assertSame( 'trashed' , $this->links->pauseOf( $link , $this->links->objectOf( $link ) ) , 'a password would not open it' ) ;
    }

    public function testACatalogueThatLetsNoDownloadMakesItsLinksLetSee() :void
    {
        $made = $this->link( fields : [ 'maxDownloads' => 3 ] ) ;

        $this->secure( new MediaSecurity( [ 'link' , 'code' ] , canDownload : false ) ) ;

        $stored = $this->links->get( is_string( $made->_key ?? null ) ? $made->_key : '' ) ?? $made ;

        $this->assertTrue( MediaShareLinks::letsDownload( $stored ) , 'the link keeps what it says' ) ;
        $this->assertFalse( $this->links->canDownload( $stored ) ) ;
        $this->assertFalse( $this->links->present( [ $stored ] , '73005' )[ 0 ][ 'canDownload' ] ?? null ) ;
        $this->assertSame( 'active' , $this->links->statusOf( $stored , $this->links->objectOf( $stored ) ) , 'it is not paused' ) ;

        $seen = $this->link() ;

        $this->assertFalse( MediaShareLinks::letsDownload( $seen ) , 'a link that says nothing lets see' ) ;
        $this->assertSame( 'downloads' , self::reason( fn() :object => $this->link( fields : [ 'canDownload' => true ] ) ) ) ;
        $this->assertSame( 'downloads' , self::reason( fn() :object => $this->links->update( $seen , [ 'canDownload' => true ] ) ) ) ;
        $this->assertNull( MediaShareLinks::maxDownloads( $this->links->update( $stored , [ 'canDownload' => false , 'maxDownloads' => null ] ) ) , 'it may let see only' ) ;

        $this->secure( new MediaSecurity( [ 'link' , 'code' ] ) ) ;

        $this->assertTrue( $this->links->canDownload( $made ) , 'it lets download again with its catalogue' ) ;
    }

    // ------------------------------------------------------------------ the links that take files

    /**
     * @return array<string, array{array<string, mixed>, string, string, string}>
     */
    public static function depositRefusals() :array
    {
        return
        [
            'nobody named'                      => [ [ 'email'         => null           ] , '200'    , 'folder' , 'email'      ] ,
            'a password'                        => [ [ 'password'      => 'oak-and-pine' ] , '200'    , 'folder' , 'email'      ] ,
            'a media'                           => [ []                                    , '100042' , 'media'  , 'role'       ] ,
            'a role no link has'                => [ [ 'role'          => 'manage'       ] , '200'    , 'folder' , 'role'       ] ,
            'a role not a text'                 => [ [ 'role'          => 1              ] , '200'    , 'folder' , 'role'       ] ,
            'a catalogue that takes no file'    => [ []                                    , '202'    , 'folder' , 'notAllowed' ] ,
            'what a closed folder holds'        => [ []                                    , '221'    , 'folder' , 'closed'     ] ,
            'a download'                        => [ [ 'canDownload'   => true           ] , '200'    , 'folder' , 'downloads'  ] ,
            'a cap of downloads'                => [ [ 'maxDownloads'  => 3              ] , '200'    , 'folder' , 'downloads'  ] ,
            'no file'                           => [ [ 'maxFiles'      => 0              ] , '200'    , 'folder' , 'deposit'    ] ,
            'more files than the library lets'  => [ [ 'maxFiles'      => 21             ] , '200'    , 'folder' , 'deposit'    ] ,
            'files that are no number'          => [ [ 'maxFiles'      => '3'            ] , '200'    , 'folder' , 'deposit'    ] ,
            'more bytes than the library lets'  => [ [ 'maxTotalBytes' => 5242881        ] , '200'    , 'folder' , 'deposit'    ] ,
            'a cap of files on one to see'      => [ [ 'role'          => 'view' , 'maxFiles' => 3 ] , '200' , 'folder' , 'deposit' ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'depositRefusals' )]
    public function testWhatALinkThatTakesFilesCannotDoIsRefused( array $fields , string $key , string $type , string $reason ) :void
    {
        $this->takeDeposits() ;
        $this->enter( '73005' ) ;

        $this->assertSame( $reason , self::reason( fn() :object => $this->depositLink( $fields , $key , $type ) ) ) ;
        $this->assertSame( [] , $this->records->links ) ;
    }

    public function testALinkTakesFilesWithinTheCapsOfTheLibrary() :void
    {
        $this->takeDeposits() ;

        $served = $this->links->present( [ $this->depositLink() , $this->depositLink( [ 'maxFiles' => 3 , 'maxTotalBytes' => 1000 ] ) ] , '73005' ) ;
        $told   = static fn( array $link ) :array => array_map( static fn( string $name ) :mixed => $link[ $name ] ?? null , [ 'role' , 'status' , 'canDownload' , 'files' , 'bytes' , 'maxFiles' , 'maxTotalBytes' ] ) ;

        $this->assertSame( [ 'deposit' , 'active' , false , 0 , 0 , 20 , 5242880 ] , $told( $served[ 0 ] ?? [] ) ) ;
        $this->assertSame( [ 'deposit' , 'active' , false , 0 , 0 , 3  , 1000    ] , $told( $served[ 1 ] ?? [] ) , 'its author asks for less' ) ;
    }

    public function testALinkThatSaysNothingOfItsRoleLetsSee() :void
    {
        $link = $this->link() ;

        $this->assertSame( 'view' , $this->records->links[ '9001' ][ 'role' ] ?? null ) ;

        unset( $this->records->links[ '9001' ][ 'role' ] ) ;

        $former = $this->links->get( '9001' ) ?? $link ;
        $served = $this->links->present( [ $former ] , '73005' )[ 0 ] ?? [] ;

        $this->assertFalse( MediaShareLinks::isDeposit( $former ) ) ;
        $this->assertSame( [ 'view' , 'active' , null , null ] , [ $served[ 'role' ] ?? null , $served[ 'status' ] ?? null , $served[ 'files' ] ?? null , $served[ 'maxFiles' ] ?? null ] , 'a link made before' ) ;
        $this->assertNull( MediaShareLinks::filesLeft( $former ) ) ;
        $this->assertNull( MediaShareLinks::bytesLeft( $former ) ) ;
        $this->assertNull( $this->links->depositMaxBytes( $former ) ) ;
    }

    public function testNoLinkTakesFilesWithoutLimits() :void
    {
        $this->secure( new MediaSecurity( [ 'code' ] , deposit : true ) ) ;

        $this->assertFalse( $this->links->takesDeposits() ) ;
        $this->assertSame( 'unavailable' , self::reason( fn() :object => $this->depositLink() ) ) ;

        $this->takeDeposits() ;

        $this->assertTrue( $this->links->takesDeposits() ) ;
        $this->assertSame( 524288 , $this->links->depositMaxBytes( $this->depositLink() ) , 'the limit of the library comes before that of the catalogue' ) ;
    }

    public function testACatalogueThatTakesNoFileAnyLongerPausesTheLink() :void
    {
        $this->takeDeposits() ;

        $token = $this->tokenOf( $this->depositLink() ) ;

        $this->assertNotNull( $this->links->visit( $token ) , 'no way out is needed' ) ;

        $this->secure( new MediaSecurity( [ 'link' , 'code' , 'closed' ] ) ) ;

        $this->assertNull( $this->links->visit( $token ) , 'what lets see lets no file in' ) ;
        $this->assertSame( 'notAllowed' , $this->pauseFor( '73005' ) ) ;

        $this->secure( new MediaSecurity( deposit : true ) , false ) ;

        $this->assertNull( $this->links->visit( $token ) ) ;
        $this->assertSame( 'notAllowed' , $this->pauseFor( '73005' ) , 'an archived catalogue takes nothing new' ) ;

        $this->secure( new MediaSecurity( deposit : true ) ) ;

        $this->assertNotNull( $this->links->visit( $token ) ) ;
    }

    public function testAClosedFolderTakesFilesWhenItsCatalogueLetsBoth() :void
    {
        $this->takeDeposits() ;
        $this->enter( '73005' ) ;

        $token = $this->tokenOf( $this->depositLink( key : '220' ) ) ;

        $this->assertNotNull( $this->links->visit( $token ) ) ;

        $this->secure( new MediaSecurity( deposit : true ) ) ;

        $this->assertNull( $this->links->visit( $token ) , 'the closed folders are not let out' ) ;

        $this->secure( new MediaSecurity( [ 'closed' ] ) ) ;

        $this->assertNull( $this->links->visit( $token ) , 'nor files in' ) ;
        $this->assertSame( 'notAllowed' , $this->pauseFor( '73005' ) ) ;
    }

    public function testAFullLinkStaysOpenWithNothingLeft() :void
    {
        $this->takeDeposits() ;

        $token = $this->tokenOf( $this->depositLink( [ 'maxFiles' => 2 , 'maxTotalBytes' => 1000 ] ) ) ;

        $this->records->links[ '9001' ] = [ ...$this->records->links[ '9001' ] ?? [] , 'files' => 2 , 'bytes' => 1200 ] ;

        $link = $this->links->visit( $token )[ 0 ] ?? null ;

        $this->assertNotNull( $link , 'its recipient reads why he sends no more' ) ;
        $this->assertSame( [ 0 , 0 ] , [ MediaShareLinks::filesLeft( $link ) , MediaShareLinks::bytesLeft( $link ) ] ) ;
    }

    public function testTheCapsChangeAndNothingElseOfTheFiles() :void
    {
        $this->takeDeposits() ;

        $link    = $this->depositLink() ;
        $changed = $this->links->update( $link , [ 'maxFiles' => 5 ] ) ;

        $this->assertSame( [ 5 , 5242880 ] , [ MediaShareLinks::filesLeft( $changed ) , MediaShareLinks::bytesLeft( $changed ) ] , 'what is not given is kept' ) ;
        $this->assertSame( 20 , MediaShareLinks::filesLeft( $this->links->update( $changed , [ 'maxFiles' => null ] ) ) , 'null is the cap of the library' ) ;
        $this->assertSame( 'deposit'   , self::reason( fn() :object => $this->links->update( $link , [ 'maxFiles'     => 21   ] ) ) ) ;
        $this->assertSame( 'downloads' , self::reason( fn() :object => $this->links->update( $link , [ 'canDownload'  => true ] ) ) ) ;
        $this->assertSame( 'downloads' , self::reason( fn() :object => $this->links->update( $link , [ 'maxDownloads' => 3    ] ) ) ) ;

        $this->secure( new MediaSecurity( [ 'link' ] ) ) ;

        $this->assertSame( 'deposit' , self::reason( fn() :object => $this->links->update( $this->link() , [ 'maxFiles' => 3 ] ) ) , 'a link that lets see has none' ) ;
    }
}
