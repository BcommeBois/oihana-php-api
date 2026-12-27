<?php

namespace tests\oihana\api\medias ;

use Closure ;
use InvalidArgumentException ;

use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\exceptions\MediaShareRefusedException ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\MediaShareGrant ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\Storages ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\MediaCatalogue ;

/**
 * Tests of {@see MediaShares} : make, change, read and remove the shares of the media library.
 *
 * The fixture : in `posters`, the folder « Decks » (200) and the media `deck.jpg` (100042, owned by 73005) — `old.jpg`
 * (100043) lies in the trash ; in `invoices`, the folder « Paid » (201). The users Lea (73005), Paul (4711, of the role
 * `sellers`, with an address), Hugo (4712, disabled, with an address) and Zoe (4713, without one). The clock stands on
 * 2027-01-12 at 08:00.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShares::class )]
final class MediaSharesTest extends TestCase
{
    private const string NOW = '2027-01-12T08:00:00.000Z' ;

    private MediaSharesModel $edges ;

    private MediaShareEndsModel $folders ;

    private MediaShareEndsModel $medias ;

    private MediaShareEndsModel $roles ;

    private MediaShareEndsModel $users ;

    protected function setUp() :void
    {
        $this->edges = new MediaSharesModel() ;

        $this->folders = new MediaShareEndsModel
        ([
            '200' => [ 'name' => 'Decks' , 'catalogue' => 'posters'  ] ,
            '201' => [ 'name' => 'Paid'  , 'catalogue' => 'invoices' ] ,
        ]) ;

        $this->medias = new MediaShareEndsModel
        ([
            '100042' => [ 'name' => 'deck.jpg' , 'catalogue' => 'posters' , 'owner' => '73005' , 'trashed' => null ] ,
            '100043' => [ 'name' => 'old.jpg'  , 'catalogue' => 'posters' , 'owner' => '73005' , 'trashed' => '2027-01-10T08:00:00.000Z' ] ,
        ]) ;

        $this->users = new MediaShareEndsModel
        ([
            '73005' => [ 'givenName' => 'Lea'  , 'familyName' => 'Dubois' , 'status' => 'active'   ] ,
            '4711'  => [ 'givenName' => 'Paul' , 'familyName' => 'Martin' , 'status' => 'active'   , 'email' => 'paul@example.org' ] ,
            '4712'  => [ 'givenName' => 'Hugo' , 'familyName' => 'Petit'  , 'status' => 'disabled' , 'email' => 'hugo@example.org' ] ,
            '4713'  => [ 'givenName' => 'Zoe'  , 'familyName' => 'Roux'   , 'status' => 'active'   ] ,
        ]) ;

        $this->roles = new MediaShareEndsModel( [ 'sellers' => [ 'name' => 'Sellers' ] ] ) ;
    }

    /**
     * Asserts that a call is refused, for a reason.
     *
     * @param Closure():mixed $call
     */
    private function assertRefused( string $reason , Closure $call ) :MediaShareRefusedException
    {
        try
        {
            $call() ;
        }
        catch ( MediaShareRefusedException $refusal )
        {
            $this->assertSame( $reason , $refusal->reason ) ;
            return $refusal ;
        }

        $this->fail( sprintf( 'The call is not refused : %s expected.' , $reason ) ) ;
    }

    /**
     * Shares the folder « Decks » with a recipient, as Lea, a manager.
     *
     * @param array<string, mixed> $rights
     */
    private function shareDecks( MediaShares $shares , string $recipientType , string $recipient , array $rights = [ 'role' => 'view' ] ) :object
    {
        return $shares->create( 'folder' , $this->object( $shares , 'folder' , '200' ) , $recipientType , $recipient , $rights , '73005' ) ;
    }

    private function object( MediaShares $shares , string $type , string $key ) :object
    {
        $object = $shares->object( $type , $key ) ;

        $this->assertIsObject( $object ) ;

        return $object ;
    }

    /**
     * The shares, on the clock of the test.
     */
    private function shares( ?int $internalExpires = null ) :MediaShares
    {
        $memberships = new MediaShareEndsModel( edges : [ [ '_from' => 'users/4711' , '_to' => 'roles/sellers' ] ] ) ;

        return new MediaShares
        (
            $this->edges ,
            [ 'folder' => $this->folders , 'media' => $this->medias , 'user' => $this->users , 'role' => $this->roles ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            $memberships ,
            static fn() :string => self::NOW ,
            $internalExpires
        ) ;
    }

    public function testEveryTypeOfEndNeedsItsModelAndItsCollection() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaShares
        (
            $this->edges ,
            [ 'folder' => $this->folders , 'media' => $this->medias , 'user' => $this->users ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            $this->roles
        ) ;
    }

    public function testAFolderIsSharedWithAUser() :void
    {
        $share = $this->shareDecks( $this->shares() , 'user' , '4711' ) ;

        $this->assertSame( 'medias_folders/200' , $share->_from ) ;
        $this->assertSame( 'users/4711'         , $share->_to ) ;
        $this->assertSame( 'posters'            , $share->catalogue , 'the catalogue of the object' ) ;
        $this->assertSame( 'view'               , $share->role ) ;
        $this->assertFalse( $share->allFiles ) ;
        $this->assertFalse( $share->canShare ) ;
        $this->assertNull( $share->expires , 'no end by default' ) ;
        $this->assertSame( '73005' , $share->author ) ;
    }

    public function testAMediaIsSharedWithARole() :void
    {
        $shares = $this->shares() ;
        $share  = $shares->create( 'media' , $this->object( $shares , 'media' , '100042' ) , 'role' , 'sellers' , [ 'role' => 'contribute' , 'allFiles' => true , 'canShare' => true ] , '73005' ) ;

        $this->assertSame( 'medias/100042' , $share->_from ) ;
        $this->assertSame( 'roles/sellers' , $share->_to ) ;
        $this->assertTrue( $share->allFiles ) ;
        $this->assertTrue( $share->canShare ) ;
    }

    public function testAnObjectIsSharedOnceWithARecipient() :void
    {
        $shares = $this->shares() ;
        $first  = $this->shareDecks( $shares , 'user' , '4711' ) ;

        $refusal = $this->assertRefused( MediaShareRefusal::ALREADY_SHARED , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'manage' ] ) ) ;

        $this->assertSame( $first->_key , $refusal->share , 'it names the share already there' ) ;
        $this->assertCount( 1 , $this->edges->edges ) ;
    }

    public function testTheRecipientIsAKnownUserNotDisabledNotTheAuthorOrARole() :void
    {
        $shares = $this->shares() ;

        $this->assertRefused( MediaShareRefusal::RECIPIENT , fn() => $this->shareDecks( $shares , 'user'    , '9999'    ) ) ;
        $this->assertRefused( MediaShareRefusal::RECIPIENT , fn() => $this->shareDecks( $shares , 'user'    , '4712'    ) ) ;
        $this->assertRefused( MediaShareRefusal::RECIPIENT , fn() => $this->shareDecks( $shares , 'user'    , '73005'   ) ) ;
        $this->assertRefused( MediaShareRefusal::RECIPIENT , fn() => $this->shareDecks( $shares , 'role'    , 'unknown' ) ) ;
        $this->assertRefused( MediaShareRefusal::RECIPIENT , fn() => $this->shareDecks( $shares , 'service' , '72002'   ) ) ;

        $this->assertSame( [] , $this->edges->edges ) ;
    }

    public function testTheRightsAreRead() :void
    {
        $shares = $this->shares() ;

        $this->assertRefused( MediaShareRefusal::RIGHTS , fn() => $this->shareDecks( $shares , 'user' , '4711' , [] ) ) ;
        $this->assertRefused( MediaShareRefusal::RIGHTS , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'owner' ] ) ) ;
        $this->assertRefused( MediaShareRefusal::RIGHTS , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'deposit' ] ) ) ;
        $this->assertRefused( MediaShareRefusal::RIGHTS , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'view' , 'allFiles' => true ] ) ) ;
        $this->assertRefused( MediaShareRefusal::RIGHTS , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'manage' , 'canShare' => true ] ) ) ;
        $this->assertRefused( MediaShareRefusal::RIGHTS , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'contribute' , 'canShare' => 'yes' ] ) ) ;
        $this->assertRefused( MediaShareRefusal::RIGHTS , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'view' , 'download' => false ] ) ) ;
    }

    public function testNobodyGivesARoleAboveHisOwn() :void
    {
        $shares = $this->shares() ;
        $media  = $this->object( $shares , 'media' , '100042' ) ;

        $this->assertRefused( MediaShareRefusal::TOO_MUCH , fn() => $shares->create( 'media' , $media , 'user' , '4711' , [ 'role' => 'contribute' ] , '73005' , 'view' ) ) ;

        $this->assertSame( 'view' , $shares->create( 'media' , $media , 'user' , '4711' , [ 'role' => 'view' ] , '73005' , 'view' )->role ) ;
    }

    public function testAMediaOfTheTrashIsNotShared() :void
    {
        $shares = $this->shares() ;

        $this->assertRefused( MediaShareRefusal::TRASHED , fn() => $shares->create( 'media' , $this->object( $shares , 'media' , '100043' ) , 'user' , '4711' , [ 'role' => 'view' ] , '73005' ) ) ;
    }

    public function testTheEndIsADateToComeWrittenInUtc() :void
    {
        $shares = $this->shares() ;

        $this->assertRefused( MediaShareRefusal::EXPIRES , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'view' , 'expires' => 'soon' ] ) ) ;
        $this->assertRefused( MediaShareRefusal::EXPIRES , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'view' , 'expires' => '2027-01-12T07:00:00Z' ] ) ) ;
        $this->assertRefused( MediaShareRefusal::EXPIRES , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'view' , 'expires' => 1800000000 ] ) ) ;

        $share = $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'view' , 'expires' => '2027-02-01T10:30:00+02:00' ] ) ;

        $this->assertSame( '2027-02-01T08:30:00Z' , $share->expires ) ;
    }

    public function testTheLongestAShareLastsIsItsDefaultAndItsLimit() :void
    {
        $shares = $this->shares( 30 ) ;

        $this->assertRefused( MediaShareRefusal::EXPIRES , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'view' , 'expires' => null ] ) ) ;
        $this->assertRefused( MediaShareRefusal::EXPIRES , fn() => $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'view' , 'expires' => '2027-03-01T00:00:00Z' ] ) ) ;

        $this->assertSame( '2027-02-11T08:00:00Z' , $this->shareDecks( $shares , 'user' , '4711' )->expires , 'thirty days by default' ) ;
        $this->assertSame( '2027-02-10T00:00:00Z' , $this->shareDecks( $shares , 'role' , 'sellers' , [ 'role' => 'view' , 'expires' => '2027-02-10T00:00:00Z' ] )->expires ) ;
    }

    public function testAChangeKeepsWhatItDoesNotName() :void
    {
        $shares = $this->shares() ;
        $share  = $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'contribute' , 'canShare' => true , 'expires' => '2027-02-01T00:00:00Z' ] ) ;

        $changed = $shares->update( $share , [ 'allFiles' => true ] ) ;

        $this->assertSame( 'contribute' , $changed->role ) ;
        $this->assertTrue( $changed->allFiles ) ;
        $this->assertTrue( $changed->canShare , 'kept' ) ;
        $this->assertSame( '2027-02-01T00:00:00Z' , $changed->expires , 'kept' ) ;

        $changed = $shares->update( $changed , [ 'role' => 'view' , 'expires' => null ] ) ;

        $this->assertSame( 'view' , $changed->role ) ;
        $this->assertFalse( $changed->allFiles , 'contribute only' ) ;
        $this->assertFalse( $changed->canShare , 'contribute only' ) ;
        $this->assertNull( $changed->expires ) ;
    }

    public function testAChangeIsReadAsAShareIs() :void
    {
        $shares = $this->shares() ;
        $share  = $this->shareDecks( $shares , 'user' , '4711' ) ;

        $this->assertRefused( MediaShareRefusal::RIGHTS   , fn() => $shares->update( $share , [ 'canShare' => true ] ) ) ;
        $this->assertRefused( MediaShareRefusal::RIGHTS   , fn() => $shares->update( $share , [ 'recipient' => '4712' ] ) ) ;
        $this->assertRefused( MediaShareRefusal::EXPIRES  , fn() => $shares->update( $share , [ 'expires' => '2026-01-01T00:00:00Z' ] ) ) ;
        $this->assertRefused( MediaShareRefusal::TOO_MUCH , fn() => $shares->update( $share , [ 'role' => 'manage' ] , 'contribute' ) ) ;
    }

    public function testAnEndedShareIsProlonged() :void
    {
        $shares = $this->shares() ;
        $share  = $this->shareDecks( $shares , 'user' , '4711' ) ;

        $this->edges->edges[ $share->_key ][ 'expires' ] = '2027-01-01T00:00:00Z' ;

        $ended = $shares->get( $share->_key ) ;

        $this->assertIsObject( $ended ) ;
        $this->assertSame( 'expired' , $shares->statusOf( $ended ) ) ;

        $changed = $shares->update( $ended , [ 'expires' => '2027-03-01T00:00:00Z' ] ) ;

        $this->assertSame( 'active' , $shares->statusOf( $changed ) ) ;
    }

    public function testTheSharesOfAnObjectAreReadTheOldestFirst() :void
    {
        $shares = $this->shares() ;

        $paul    = $this->shareDecks( $shares , 'user' , '4711' ) ;
        $sellers = $this->shareDecks( $shares , 'role' , 'sellers' ) ;

        $shares->create( 'folder' , $this->object( $shares , 'folder' , '201' ) , 'user' , '4711' , [ 'role' => 'view' ] , '73005' ) ;

        $this->assertSame( [ $paul->_key , $sellers->_key ] , array_map( static fn( object $share ) :string => $share->_key , $shares->of( 'folder' , '200' ) ) ) ;
    }

    public function testAUserReceivesHisSharesAndThoseOfHisRolesThatStillHold() :void
    {
        $shares = $this->shares() ;

        $toPaul    = $this->shareDecks( $shares , 'user' , '4711' ) ;
        $toSellers = $shares->create( 'media' , $this->object( $shares , 'media' , '100042' ) , 'role' , 'sellers' , [ 'role' => 'view' ] , '73005' ) ;
        $ended     = $shares->create( 'folder' , $this->object( $shares , 'folder' , '201' ) , 'user' , '4711' , [ 'role' => 'view' ] , '73005' ) ;

        $this->shareDecks( $shares , 'user' , '4713' ) ;

        $this->edges->edges[ $ended->_key ][ 'expires' ] = '2027-01-11T00:00:00Z' ;

        $keys = static fn( array $list ) :array => array_map( static fn( object $share ) :string => $share->_key , $list ) ;

        $this->assertSame( [ $toSellers->_key , $toPaul->_key ] , $keys( $shares->received( '4711' ) ) , 'the most recent first' ) ;
        $this->assertSame( [ $toPaul->_key ]    , $keys( $shares->received( '4711' , 'folder' ) ) ) ;
        $this->assertSame( [ $toSellers->_key ] , $keys( $shares->received( '4711' , 'media' ) ) ) ;
        $this->assertSame( []                   , $keys( $shares->received( '4711' , null , 'invoices' ) ) , 'the ended one is not read' ) ;
        $this->assertSame( []                   , $keys( $shares->received( '73005' ) ) ) ;
    }

    public function testTheRightsOfAUserGatherTheFoldersAndTheMediaSharedWithHimWithTheirEnds() :void
    {
        $shares = $this->shares() ;

        $this->assertTrue( $shares->grants( '4711' )->isEmpty() ) ;

        $toPaul    = $this->shareDecks( $shares , 'user' , '4711' ) ;
        $shares->create( 'media' , $this->object( $shares , 'media' , '100042' ) , 'role' , 'sellers' , [ 'role' => 'view' ] , '73005' ) ;

        $this->edges->edges[ $toPaul->_key ][ 'expires' ] = '2027-03-31T23:59:59Z' ;

        $rights = $shares->grants( '4711' ) ;

        $this->assertSame( [ '200' ]    , $rights->folders() ) ;
        $this->assertSame( [ '100042' ] , $rights->media() ) ;
        $this->assertSame( [ null , '2027-03-31T23:59:59Z' ] , $rights->ends( 'media' , '100042' , [ '200' ] ) , 'its own share, then that of its folder' ) ;
        $this->assertSame( [] , $shares->grants( '4713' )->folders() ) ;
    }

    public function testTheSharesEndedLongerThanTheyAreKeptArePurged() :void
    {
        $shares = $this->shares() ;

        $old    = $this->shareDecks( $shares , 'user' , '4711' ) ;
        $recent = $this->shareDecks( $shares , 'role' , 'sellers' ) ;
        $older  = $this->shareDecks( $shares , 'user' , '4713' ) ;

        $this->edges->edges[ $old->_key    ][ 'expires' ] = '2026-12-01T00:00:00Z' ;
        $this->edges->edges[ $recent->_key ][ 'expires' ] = '2027-01-01T00:00:00Z' ;
        $this->edges->edges[ $older->_key  ][ 'expires' ] = '2026-11-01T00:00:00Z' ;

        $keys = static fn( array $list ) :array => array_map( static fn( object $share ) :string => $share->_key , $list ) ;

        $this->assertSame( [ $old->_key , $older->_key ] , $keys( $shares->expired() ) , 'ended more than thirty days ago' ) ;
        $this->assertSame( [ $old->_key ] , $keys( $shares->expired( 1 ) ) ) ;
        $this->assertSame( 2 , $shares->remove( $keys( $shares->expired() ) ) ) ;
        $this->assertSame( [ $recent->_key ] , array_map( strval( ... ) , array_keys( $this->edges->edges ) ) ) ;
    }

    public function testRemovingTheSharesOfAnObject() :void
    {
        $shares = $this->shares() ;

        $this->shareDecks( $shares , 'user' , '4711' ) ;
        $this->shareDecks( $shares , 'role' , 'sellers' ) ;

        $kept = $shares->create( 'folder' , $this->object( $shares , 'folder' , '201' ) , 'user' , '4711' , [ 'role' => 'view' ] , '73005' ) ;

        $this->assertSame( 2 , $shares->removeOf( 'folder' , '200' ) ) ;
        $this->assertSame( [ $kept->_key ] , array_map( strval( ... ) , array_keys( $this->edges->edges ) ) ) ;
        $this->assertSame( 0 , $shares->removeOf( 'folder' , '200' ) ) ;
        $this->assertSame( 0 , $shares->remove( [] ) ) ;
    }

    public function testAShareIsServedWithItsEndsNamed() :void
    {
        $shares = $this->shares() ;

        $toPaul    = $this->shareDecks( $shares , 'user' , '4711' ) ;
        $toSellers = $shares->create( 'media' , $this->object( $shares , 'media' , '100042' ) , 'role' , 'sellers' , [ 'role' => 'view' ] , '73005' ) ;

        unset( $this->users->documents[ '4711' ] ) ;

        [ $paul , $sellers ] = $shares->present( [ $toPaul , $toSellers ] ) ;

        $this->assertSame( [ 'additionalType' => 'folder' , '_key' => '200' , 'name' => 'Decks' , 'color' => null ] , $paul[ 'object' ] ) ;
        $this->assertSame( [ 'additionalType' => 'user' , '_key' => '4711' , 'givenName' => null , 'familyName' => null ] , $paul[ 'recipient' ] , 'a user gone : his key only' ) ;
        $this->assertSame( 'active' , $paul[ 'status' ] ) ;
        $this->assertArrayNotHasKey( '_from' , $paul ) ;
        $this->assertArrayNotHasKey( '_to' , $paul ) ;

        $this->assertSame( [ 'additionalType' => 'media' , '_key' => '100042' , 'name' => 'deck.jpg' ] , $sellers[ 'object' ] ) ;
        $this->assertSame( [ 'additionalType' => 'role' , '_key' => 'sellers' , 'name' => 'Sellers' , 'alternateName' => null , 'color' => null ] , $sellers[ 'recipient' ] ) ;
        $this->assertSame( [ '_key' => 'posters' ] , $sellers[ 'catalogue' ] , 'without the register of the catalogues : its key only' ) ;
    }

    public function testAFolderSharedIsServedWithItsColor() :void
    {
        $shares = $this->shares() ;
        $share  = $this->shareDecks( $shares , 'user' , '4711' ) ;
        $object = static fn() :mixed => $shares->present( [ $share ] )[ 0 ][ 'object' ] ?? null ;

        $this->folders->documents[ '200' ][ 'color' ] = '#1565C0' ;

        $this->assertArrayHasKey( MediaProp::COLOR , MediaShares::END_FIELDS[ 'folder' ] , 'asked of the model' ) ;

        $this->assertSame( [ 'additionalType' => 'folder' , '_key' => '200' , 'name' => 'Decks' , 'color' => '#1565C0' ] , $object() , 'read when the share is served' ) ;

        unset( $this->folders->documents[ '200' ] ) ;

        $this->assertSame( [ 'additionalType' => 'folder' , '_key' => '200' , 'name' => null , 'color' => null ] , $object() , 'a folder gone' ) ;
    }

    public function testAShareIsServedWithItsCatalogueAndTheLabelsOfItsRoleNamed() :void
    {
        $catalogues = new MediaCatalogues( new MediaPropertiesModel( MediaCatalogue::class ) , new MediaCatalogueRecordsModel() , new Storages( [ 'disk' => new DiskStorage( sys_get_temp_dir() ) ] ) ) ;

        $catalogues->create( 'posters' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , MediaCatalogue::COLOR => '#2E7D32' , Schema::ALTERNATE_NAME => [ 'fr' => 'Affiches' , 'en' => 'Posters' ] ] ) ;

        $this->roles->documents[ 'sellers' ][ 'alternateName' ] = [ 'fr' => 'Vendeurs' , 'en' => 'Sellers' ] ;
        $this->roles->documents[ 'sellers' ][ 'color'         ] = '#F97316' ;

        $shares = new MediaShares
        (
            $this->edges ,
            [ 'folder' => $this->folders , 'media' => $this->medias , 'user' => $this->users , 'role' => $this->roles ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel( edges : [] ) ,
            static fn() :string => self::NOW ,
            catalogues : $catalogues
        ) ;

        $toSellers = $this->shareDecks( $shares , 'role' , 'sellers' ) ;
        $toPaid    = $shares->create( 'folder' , $this->object( $shares , 'folder' , '201' ) , 'user' , '4711' , [ 'role' => 'view' ] , '73005' ) ;

        [ $sellers , $paid ] = $shares->present( [ $toSellers , $toPaid ] ) ;

        $this->assertSame( [ '_key' => 'posters' , 'name' => 'posters' , 'alternateName' => [ 'fr' => 'Affiches' , 'en' => 'Posters' ] , 'color' => '#2E7D32' , 'mimeTypes' => [ 'text/plain' ] , 'maxBytes' => 100 , 'photoData' => [ 'location' => 'ask' ] , 'captures' => [] , 'embeds' => [] , 'autoPublish' => false ] , $sellers[ 'catalogue' ] , 'the position follows the default rule' ) ;
        $this->assertSame( [ 'additionalType' => 'role' , '_key' => 'sellers' , 'name' => 'Sellers' , 'alternateName' => [ 'fr' => 'Vendeurs' , 'en' => 'Sellers' ] , 'color' => '#F97316' ] , $sellers[ 'recipient' ] ) ;
        $this->assertArrayHasKey( MediaProp::COLOR , MediaShares::END_FIELDS[ 'role' ] , 'asked of the model' ) ;
        $this->assertSame( [ '_key' => 'invoices' ] , $paid[ 'catalogue' ] , 'a catalogue gone : its key only' ) ;

        $catalogues->update( 'posters' , [ MediaCatalogue::PHOTO_DATA => [ 'location' => 'drop' , 'camera' => 'drop' ] , MediaCatalogue::CAPTURES => [ [ 'additionalType' => 'photo' ] , [ 'additionalType' => 'voice' ] ] , MediaCatalogue::EMBEDS => [ YouTube::NAME ] ] , rules : true ) ;

        $this->assertSame( [ [ 'additionalType' => 'photo' ] , [ 'additionalType' => 'voice' , 'maxDuration' => 300 ] ] , $shares->present( [ $toSellers ] )[ 0 ][ 'catalogue' ][ 'captures' ] ?? null ) ;
        $this->assertSame( [ YouTube::NAME ] , $shares->present( [ $toSellers ] )[ 0 ][ MediaProp::CATALOGUE ][ MediaCatalogue::EMBEDS ] ?? null , 'whoever sends into it reads its sites' ) ;

        $this->assertSame( [ 'location' => 'drop' ] , $shares->present( [ $toSellers ] )[ 0 ][ 'catalogue' ][ 'photoData' ] ?? null , 'its own rule, and that of the position only' ) ;
    }

    public function testAShareSaysWhetherItsCataloguePublishesAFileAsSoonAsItEnters() :void
    {
        $records    = new MediaPropertiesModel( MediaCatalogue::class ) ;
        $catalogues = new MediaCatalogues( $records , new MediaCatalogueRecordsModel() , new Storages( [ 'disk' => new DiskStorage( sys_get_temp_dir() ) ] ) ) ;

        $catalogues->create( 'posters' , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , MediaCatalogue::PUBLIC => true ] ) ;

        $shares = new MediaShares
        (
            $this->edges ,
            [ 'folder' => $this->folders , 'media' => $this->medias , 'user' => $this->users , 'role' => $this->roles ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel( edges : [] ) ,
            static fn() :string => self::NOW ,
            catalogues : $catalogues
        ) ;

        $share = $this->shareDecks( $shares , 'role' , 'sellers' ) ;
        $says  = static fn() :mixed => $shares->present( [ $share ] )[ 0 ][ MediaProp::CATALOGUE ][ MediaCatalogue::AUTO_PUBLISH ] ?? null ;

        $this->assertFalse( $says() , 'a public catalogue does not publish by itself' ) ;

        $catalogues->update( 'posters' , [ MediaCatalogue::AUTO_PUBLISH => true ] , rules : true ) ;

        $this->assertTrue( $says() ) ;

        unset( $records->documents[ 'posters' ][ MediaCatalogue::AUTO_PUBLISH ] ) ;

        $this->assertFalse( $says() , 'a catalogue older than the rule' ) ;
    }

    public function testTheAddressOfTheRecipientIsThatOfAUserStillActive() :void
    {
        $shares = $this->shares() ;

        $toPaul    = $this->shareDecks( $shares , 'user' , '4711' ) ;
        $toZoe     = $this->shareDecks( $shares , 'user' , '4713' ) ;
        $toSellers = $this->shareDecks( $shares , 'role' , 'sellers' ) ;

        $this->assertSame( 'paul@example.org' , $shares->emailOf( $toPaul ) ) ;
        $this->assertNull( $shares->emailOf( $toZoe ) , 'a user without an address' ) ;
        $this->assertNull( $shares->emailOf( $toSellers ) , 'a role has no address' ) ;

        $this->users->documents[ '4711' ][ 'status' ] = 'disabled' ;

        $this->assertNull( $shares->emailOf( $toPaul ) , 'a user disabled since' ) ;
    }

    public function testAShareIsForItsUserAndForTheMembersOfItsRole() :void
    {
        $shares = $this->shares() ;

        $toZoe     = $this->shareDecks( $shares , 'user' , '4713' ) ;
        $toSellers = $this->shareDecks( $shares , 'role' , 'sellers' ) ;

        $this->assertTrue ( $shares->isFor( $toZoe , '4713' ) ) ;
        $this->assertFalse( $shares->isFor( $toZoe , '4711' ) ) ;
        $this->assertTrue ( $shares->isFor( $toSellers , '4711' ) , 'Paul is a seller' ) ;
        $this->assertFalse( $shares->isFor( $toSellers , '4713' ) ) ;
    }

    public function testTheRecipientOfAShareIsReadFromItsEdge() :void
    {
        $shares = $this->shares() ;

        $this->assertSame( [ 'user' , '4711' ] , $shares->recipientOf( $this->shareDecks( $shares , 'user' , '4711' ) ) ) ;
        $this->assertSame( [ 'role' , 'sellers' ] , $shares->recipientOf( $this->shareDecks( $shares , 'role' , 'sellers' ) ) ) ;
        $this->assertNull( $shares->recipientOf( (object) [ '_to' => 'medias/100042' ] ) , 'no recipient at this end' ) ;
    }

    public function testAShareKeepsWhatBecameOfItsMail() :void
    {
        $shares = $this->shares() ;
        $share  = $this->shareDecks( $shares , 'user' , '4711' ) ;
        $served = static fn( ?object $share ) :array => array_intersect_key( $shares->present( [ $share ?? (object) [] ] )[ 0 ] , [ 'mailStatus' => 0 , 'notified' => 0 , 'mailAsked' => 0 ] ) ;

        $this->assertSame( [ 'mailStatus' => null , 'notified' => null ] , $served( $share ) , 'no mail asked' ) ;
        $this->assertSame( [ 'mailStatus' => 'pending' , 'notified' => null ] , $served( $shares->markMail( $share->_key , 'pending' ) ) ) ;
        $this->assertSame( [ 'mailStatus' => 'sent' , 'notified' => '2027-01-12T08:00:00Z' ] , $served( $shares->markMail( $share->_key , 'sent' ) ) ) ;
        $this->assertSame( [ 'mailStatus' => 'failed' , 'notified' => '2027-01-12T08:00:00Z' ] , $served( $shares->markMail( $share->_key , 'failed' ) ) , 'the date of the last mail that left stays' ) ;
        $this->assertNull( $shares->markMail( '404' , 'sent' ) , 'no share has the key' ) ;
    }

    public function testAMailThatWaitsTooLongDidNotLeave() :void
    {
        $shares = $this->shares() ;

        $status = static fn( ?string $asked ) :?string => $shares->mailStatusOf( (object) [ 'mailStatus' => 'pending' , 'mailAsked' => $asked ] ) ;

        $this->assertSame( 'pending' , $status( '2027-01-12T07:55:01Z' ) , 'four minutes and fifty-nine seconds' ) ;
        $this->assertSame( 'failed'  , $status( '2027-01-12T07:55:00Z' ) , 'five minutes' ) ;
        $this->assertSame( 'failed'  , $status( null ) , 'no date' ) ;
    }

    public function testAShareToldBeforeTheStateWasKeptSaysItsMailLeft() :void
    {
        $this->assertSame( 'sent' , $this->shares()->mailStatusOf( (object) [ 'notified' => '2026-12-20T09:12:00Z' ] ) ) ;
    }

    public function testTheRightsOfAUserSayWhatEachShareGives() :void
    {
        $shares = $this->shares() ;

        $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'contribute' , 'allFiles' => true , 'canShare' => true , 'expires' => '2027-03-31T23:59:59Z' ] ) ;

        $this->assertEquals
        (
            [ new MediaShareGrant( 'contribute' , true , true , '2027-03-31T23:59:59Z' ) ] ,
            $shares->grants( '4711' )->covering( 'folder' , '200' )
        ) ;
    }

    public function testNobodyGivesMoreThanTheShareThatLetsHim() :void
    {
        $shares = $this->shares() ;
        $offers = [ new MediaShareGrant( 'contribute' , canShare : true , expires : '2027-03-31T23:59:59Z' ) ] ;
        $give   = fn( array $rights ) :object => $shares->create( 'folder' , $this->object( $shares , 'folder' , '200' ) , 'user' , '4713' , $rights , '4711' , 'contribute' , $offers ) ;

        $this->assertRefused( MediaShareRefusal::TOO_MUCH , fn() => $give( [ 'role' => 'manage' ] ) ) ;
        $this->assertRefused( MediaShareRefusal::TOO_MUCH , fn() => $give( [ 'role' => 'contribute' , 'allFiles' => true ] ) ) ;
        $this->assertRefused( MediaShareRefusal::EXPIRES  , fn() => $give( [ 'role' => 'view' , 'expires' => '2027-04-01T00:00:00Z' ] ) ) ;
        $this->assertRefused( MediaShareRefusal::EXPIRES  , fn() => $give( [ 'role' => 'view' , 'expires' => null ] ) ) ;

        $share = $give( [ 'role' => 'contribute' , 'canShare' => true ] ) ;

        $this->assertSame( '2027-03-31T23:59:59Z' , $share->expires , 'no end given : the one of the share that lets him' ) ;

        $this->assertRefused( MediaShareRefusal::EXPIRES , fn() => $shares->update( $share , [ 'expires' => null ] , 'contribute' , $offers ) ) ;
        $this->assertSame( '2027-02-01T00:00:00Z' , $shares->update( $share , [ 'expires' => '2027-02-01T00:00:00Z' ] , 'contribute' , $offers )->expires ) ;
    }

    public function testOneOfferHoldsTheRightsAndTheEndTogether() :void
    {
        $shares = $this->shares() ;
        $offers = [ new MediaShareGrant( 'manage' , expires : '2027-01-31T00:00:00Z' ) , new MediaShareGrant( 'view' ) ] ;
        $give   = fn( array $rights ) :object => $shares->create( 'folder' , $this->object( $shares , 'folder' , '200' ) , 'user' , '4713' , $rights , '4711' , 'manage' , $offers ) ;

        $this->assertRefused( MediaShareRefusal::EXPIRES , fn() => $give( [ 'role' => 'manage' , 'expires' => '2027-02-15T00:00:00Z' ] ) ) ;
        $this->assertNull( $give( [ 'role' => 'view' ] )->expires , 'the offer without an end' ) ;
    }

    public function testTheLongestAShareLastsHoldsForWhoSharesThroughAShareToo() :void
    {
        $shares = $this->shares( 10 ) ;
        $offers = [ new MediaShareGrant( 'manage' , expires : '2027-03-31T23:59:59Z' ) ] ;
        $share  = $shares->create( 'folder' , $this->object( $shares , 'folder' , '200' ) , 'user' , '4713' , [ 'role' => 'view' ] , '4711' , 'manage' , $offers ) ;

        $this->assertSame( '2027-01-22T08:00:00Z' , $share->expires ) ;
    }

    public function testAUserOwnsAMediaOrNone() :void
    {
        $this->assertTrue( $this->shares()->owns( '73005' ) ) ;
        $this->assertFalse( $this->shares()->owns( '4711' ) ) ;
        $this->assertFalse( $this->shares()->owns( '' ) ) ;
    }

    // ------------------------------------------------------------------ the closed folders

    public function testAClosedFolderIsSharedWithUsersOnlyAndWhatItHoldsIsNot() :void
    {
        $shares = $this->shares() ;

        $this->folders->documents[ '200' ][ 'closedIn' ] = '200' ;
        $this->folders->documents[ '202' ] = [ 'name' => 'Old' , 'catalogue' => 'posters' , 'closedIn' => '200' ] ;
        $this->medias->documents[ '100042' ][ 'closedIn' ] = '200' ;

        $this->assertRefused( MediaShareRefusal::RECIPIENT , fn() => $this->shareDecks( $shares , 'role' , 'sellers' ) ) ;
        $this->assertRefused( MediaShareRefusal::CLOSED , fn() => $shares->create( 'folder' , $this->object( $shares , 'folder' , '202' ) , 'user' , '4711' , [ 'role' => 'view' ] , '73005' ) ) ;
        $this->assertRefused( MediaShareRefusal::CLOSED , fn() => $shares->create( 'media' , $this->object( $shares , 'media' , '100042' ) , 'user' , '4711' , [ 'role' => 'view' ] , '73005' ) ) ;

        $this->assertSame( 'medias_folders/200' , $this->shareDecks( $shares , 'user' , '4711' )->_from ) ;
    }

    public function testClosingPausesTheSharesBelowAndThoseOfARole() :void
    {
        $shares = $this->shares() ;
        $user   = $this->shareDecks( $shares , 'user' , '4711' ) ;
        $role   = $this->shareDecks( $shares , 'role' , 'sellers' ) ;
        $media  = $shares->create( 'media' , $this->object( $shares , 'media' , '100042' ) , 'user' , '4711' , [ 'role' => 'view' ] , '73005' ) ;

        $this->assertSame( 2 , $shares->countPaused( '200' , [] , [ '100042' ] ) , 'told before' ) ;
        $this->assertSame( 1 , $shares->countPaused( '200' , [] , [] ) ) ;

        $this->folders->documents[ '200' ][ 'closedIn' ] = '200' ;
        $this->medias->documents[ '100042' ][ 'closedIn' ] = '200' ;

        $this->assertSame( [ 'active' , 'paused' , 'paused' ] , array_column( $shares->present( [ $user , $role , $media ] ) , 'status' ) ) ;
        $this->assertFalse( $shares->isPaused( $user ) ) ;
        $this->assertTrue( $shares->isPaused( $role ) ) ;
        $this->assertTrue( $shares->isPaused( $media ) ) ;
        $this->assertCount( 3 , $this->edges->edges , 'none is removed' ) ;

        $this->folders->documents[ '200' ][ 'closedIn' ] = null ;

        $this->assertFalse( $shares->isPaused( $role ) , 'the folder opened again' ) ;
    }

    public function testTheGrantsTellTheSharesMadeToTheUserHimself() :void
    {
        $shares = $this->shares() ;

        $this->shareDecks( $shares , 'role' , 'sellers' , [ 'role' => 'manage' ] ) ;

        $this->assertSame( [] , $shares->grants( '4711' )->closed( '200' ) , 'through his role' ) ;

        $this->shareDecks( $shares , 'user' , '4711' ) ;

        $this->assertCount( 1 , $shares->grants( '4711' )->closed( '200' ) ) ;
        $this->assertSame( [ '200' ] , $shares->grants( '4711' )->personal() ) ;
    }

    public function testWhoClosesAFolderHoldsItWithoutAnEnd() :void
    {
        $shares = $this->shares( 30 ) ;
        $folder = $this->object( $shares , 'folder' , '200' ) ;

        $shares->hold( $folder , '73005' ) ;

        $edge = array_values( $this->edges->edges )[ 0 ] ;

        $this->assertSame( [ 'medias_folders/200' , 'users/73005' , 'manage' , null ] , [ $edge[ '_from' ] , $edge[ '_to' ] , $edge[ 'role' ] , $edge[ 'expires' ] ] , 'even when the shares always end' ) ;

        $shares->hold( $folder , '73005' ) ;

        $this->assertCount( 1 , $this->edges->edges , 'once' ) ;

        $this->shareDecks( $shares , 'user' , '4711' ) ;
        $shares->hold( $folder , '4711' ) ;

        $edge = array_values( $this->edges->edges )[ 1 ] ;

        $this->assertCount( 2 , $this->edges->edges ) ;
        $this->assertSame( [ 'manage' , null ] , [ $edge[ 'role' ] , $edge[ 'expires' ] ] , 'his share is raised' ) ;
    }

    public function testTheLastOneWhoManagesAClosedFolderStays() :void
    {
        $shares = $this->shares() ;
        $folder = $this->object( $shares , 'folder' , '200' ) ;

        $shares->hold( $folder , '73005' ) ;

        $last = $shares->of( 'folder' , '200' )[ 0 ] ;

        $shares->assertManaged( $last ) ; // an open folder needs nobody

        $this->folders->documents[ '200' ][ 'closedIn' ] = '200' ;

        $this->assertRefused( MediaShareRefusal::LAST_MANAGER , fn() => $shares->assertManaged( $last ) ) ;
        $this->assertRefused( MediaShareRefusal::LAST_MANAGER , fn() => $shares->assertManaged( $last , [ 'role' => 'view' ] ) ) ;
        $this->assertRefused( MediaShareRefusal::LAST_MANAGER , fn() => $shares->assertManaged( $last , [ 'expires' => '2027-03-31T23:59:59Z' ] ) ) ;

        $shares->assertManaged( $last , [ 'role' => 'manage' ] ) ;

        $bounded = $this->shareDecks( $shares , 'user' , '4711' , [ 'role' => 'manage' , 'expires' => '2027-03-31' ] ) ;

        $this->assertRefused( MediaShareRefusal::LAST_MANAGER , fn() => $shares->assertManaged( $last ) ) ;

        $shares->assertManaged( $bounded ) ; // it kept nothing for good

        $shares->hold( $folder , '4712' ) ;

        $this->assertRefused( MediaShareRefusal::LAST_MANAGER , fn() => $shares->assertManaged( $last ) ) ; // Hugo is disabled

        $shares->hold( $folder , '4713' ) ;
        $shares->assertManaged( $last ) ;

        $this->assertCount( 4 , $this->edges->edges ) ;
    }
}
