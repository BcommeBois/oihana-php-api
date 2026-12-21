<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;
use ReflectionProperty ;
use stdClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaLinks ;
use oihana\api\medias\MediaShares ;
use oihana\arango\enums\Arango ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaSharesModel ;

/**
 * Tests of what the shares open in {@see MediasController} : the rule of reading, the path cut, `can`, and the links a
 * share bounds.
 *
 * The fixture : the path `Clients` (10) › `Dupont` (20) › `Photos` (30), in `posters` ; the caller (`u42`, the user
 * 73005) receives `Dupont`, until two days from now. Of the three catalogues, he reads `datasheets` only.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerSharesTest extends MediasControllerTestCase
{
    /**
     * The rule of today, as {@see MediasControllerTest} reads it.
     */
    private const string CONDITION = 'doc.catalogue IN @mediasCatalogues' ;

    /**
     * The capability the caller holds by default : to read `datasheets`.
     */
    private const array READER = [ 'catalogue.datasheets' ] ;

    private MediaSharesModel $edges ;

    private int $end ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->end   = time() + 2 * 86400 ;
        $this->edges = new MediaSharesModel() ;

        $this->edges->edges[ '9001' ] =
        [
            Schema::_KEY  => '9001' ,
            Schema::_FROM => 'medias_folders/20' ,
            Schema::_TO   => 'users/' . self::USER ,
            'role'        => 'view' ,
            'expires'     => gmdate( 'Y-m-d\TH:i:s\Z' , $this->end ) ,
            'catalogue'   => 'posters' ,
        ] ;
    }

    /**
     * The controller, reading the shares, with the links.
     *
     * @param list<string> $granted
     */
    private function sharing( array $granted = self::READER , bool $shares = true ) :MediasController
    {
        $controller = $this->controller( $granted ) ;

        new ReflectionProperty( MediasController::class , 'links'      )->setValue( $controller , new MediaLinks( 'a-fictitious-secret' ) ) ;
        new ReflectionProperty( MediasController::class , 'publicUrl'  )->setValue( $controller , 'https://api.example.org/files' ) ;
        new ReflectionProperty( MediasController::class , 'readShares' )->setValue( $controller , $shares ? $this->shares() : null ) ;

        return $controller ;
    }

    /**
     * Returns what the controller adds to a query of the model.
     *
     * @return array<string, mixed>
     */
    private function prepare( MediasController $controller ) :array
    {
        $init = [] ;

        new ReflectionClass( MediasController::class )->getMethod( 'beforeModelCall' )->invokeArgs( $controller , [ $this->request( 'GET' , '/medias' ) , &$init ] ) ;

        return $init ;
    }

    /**
     * Gives records to the controller, as a model returns them.
     */
    private function present( MediasController $controller , mixed $result ) :mixed
    {
        $init = [] ;

        new ReflectionClass( MediasController::class )->getMethod( 'afterModelCall' )->invokeArgs( $controller , [ $this->request( 'GET' , '/medias' ) , &$init , &$result ] ) ;

        return $result ;
    }

    /**
     * Records an image of `posters` in `Photos`, owned by another user, and returns its key.
     */
    private function photo() :string
    {
        $record = $this->recorder()->record( 'posters' , $this->png() , 'uploaded' ) ;
        $key    = is_object( $record ) ? ( $record->{ Schema::_KEY } ?? null ) : null ;

        $this->assertIsString( $key ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::ANCESTORS => [ '10' , '20' , '30' ] , Schema::OWNER => self::OTHER_USER , Schema::AUTHOR => self::OTHER_USER ] ] ) ;

        return $key ;
    }

    /**
     * The shares, on the clock of now.
     */
    private function shares() :MediaShares
    {
        return new MediaShares
        (
            $this->edges ,
            [
                'folder' => new MediaShareEndsModel( [ '20' => [ 'name' => 'Dupont' , 'catalogue' => 'posters' ] ] ) ,
                'media'  => new MediaShareEndsModel() ,
                'user'   => new MediaShareEndsModel( [ self::USER => [ 'givenName' => 'Lea' , 'familyName' => 'Dubois' , 'status' => 'active' ] ] ) ,
                'role'   => new MediaShareEndsModel() ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => gmdate( 'Y-m-d\TH:i:s.000\Z' )
        ) ;
    }

    /**
     * Makes a link.
     *
     * @param array<string, mixed>|null $body
     */
    private function link( string $key , ?array $body = null , array $granted = self::READER ) :Response
    {
        $request = $this->request( 'POST' , '/medias/' . $key . '/links' ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->sharing( $granted )->link( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    // ------------------------------------------------------------------ the rule

    public function testACallerWhoReadsEveryCatalogueReadsTheClosedFoldersSharedWithHimOnly() :void
    {
        $init = $this->prepare( $this->sharing( [ 'catalogue.posters' , 'catalogue.datasheets' , 'catalogue.invoices' ] ) ) ;

        $this->assertSame( '((doc.closedIn == null && doc.catalogue IN @mediasCatalogues) || doc.closedIn IN @mediasCataloguesClosed)' , $init[ Arango::CONDITIONS ][ 0 ] ) ;
        $this->assertSame( [ 'mediasCatalogues' , 'mediasCataloguesClosed' ] , array_keys( $init[ Arango::BINDS ] ) ) ;
    }

    public function testWithoutTheSharesTheRuleReadsTheCataloguesOnly() :void
    {
        $init = $this->prepare( $this->sharing( shares : false ) ) ;

        $this->assertSame( self::CONDITION , $init[ Arango::CONDITIONS ][ 0 ] ) ;
        $this->assertSame( [ 'mediasCatalogues' => [ 'datasheets' ] ] , $init[ Arango::BINDS ] ) ;
    }

    public function testTheSharesAddABranchPerFolderAndTheAccountsOfTheCaller() :void
    {
        $init = $this->prepare( $this->sharing() ) ;

        $this->assertSame
        (
            '((doc.closedIn == null && (doc.catalogue IN @mediasCatalogues || @mediasCataloguesFolder0 IN doc.ancestors[*] || doc.owner == @mediasCataloguesMe || doc.author == @mediasCataloguesMe || @mediasCataloguesMe IN doc.contributor[*])) || doc.closedIn IN @mediasCataloguesClosed)' ,
            $init[ Arango::CONDITIONS ][ 0 ]
        ) ;

        $this->assertSame
        (
            [ 'mediasCatalogues' => [ 'datasheets' ] , 'mediasCataloguesFolder0' => '20' , 'mediasCataloguesMe' => self::USER , 'mediasCataloguesClosed' => [ '20' ] ] ,
            $init[ Arango::BINDS ]
        ) ;
    }

    public function testAShareEndedOpensNothing() :void
    {
        $this->edges->edges[ '9001' ][ 'expires' ] = gmdate( 'Y-m-d\TH:i:s\Z' , time() - 60 ) ;

        $this->assertArrayNotHasKey( 'mediasCataloguesFolder0' , $this->prepare( $this->sharing() )[ Arango::BINDS ] ) ;
    }

    // ------------------------------------------------------------------ the path, can

    public function testThePathOfARecordReadThroughAShareIsCut() :void
    {
        $shared   = (object) [ Schema::_KEY => '1' , MediaProp::CATALOGUE => 'posters'    , MediaProp::ANCESTORS => [ '10' , '20' , '30' ] ] ;
        $readable = (object) [ Schema::_KEY => '2' , MediaProp::CATALOGUE => 'datasheets' , MediaProp::ANCESTORS => [ '40' , '50' ] ] ;
        $root     = (object) [ Schema::_KEY => '3' , MediaProp::CATALOGUE => 'posters'    , MediaProp::ANCESTORS => [ '20' ] ] ;

        $this->present( $this->sharing() , [ $shared , $readable , $root ] ) ;

        $this->assertSame( [ '20' , '30' ] , $shared->ancestors ) ;
        $this->assertTrue( $shared->ancestorsTruncated ) ;
        $this->assertSame( [ '40' , '50' ] , $readable->ancestors , 'read by its catalogue : the whole path' ) ;
        $this->assertObjectNotHasProperty( 'ancestorsTruncated' , $readable ) ;
        $this->assertObjectNotHasProperty( 'ancestorsTruncated' , $root , 'nothing hidden' ) ;
    }

    public function testEveryRecordSaysWhatTheCallerMayDoWithIt() :void
    {
        $mine    = (object) [ Schema::_KEY => '1' , MediaProp::CATALOGUE => 'datasheets' , MediaProp::NATURE => 'hosted' , Schema::OWNER => self::USER ] ;
        $managed = (object) [ Schema::_KEY => '2' , MediaProp::CATALOGUE => 'invoices'   , MediaProp::NATURE => 'hosted' , MediaProp::TRASHED => '2027-01-10T08:00:00Z' ] ;
        $shared  = (object) [ Schema::_KEY => '3' , MediaProp::CATALOGUE => 'posters'    , MediaProp::NATURE => 'linked' ] ;

        $this->present( $this->sharing( [ 'catalogue.datasheets' , 'catalogue.invoices' , 'manage.invoices' ] ) , [ $mine , $managed , $shared ] ) ;

        $this->assertSame( [ 'update' => true  , 'trash' => true  , 'restore' => false , 'purge' => false , 'share' => true  , 'shareCode' => false , 'shareLink' => false , 'link' => true  ] , $mine->can    , 'its owner, without managing' ) ;
        $this->assertSame( [ 'update' => false , 'trash' => false , 'restore' => true  , 'purge' => true  , 'share' => false , 'shareCode' => false , 'shareLink' => false , 'link' => false ] , $managed->can , 'in the trash' ) ;
        $this->assertSame( [ 'update' => false , 'trash' => false , 'restore' => false , 'purge' => false , 'share' => false , 'shareCode' => false , 'shareLink' => false , 'link' => false ] , $shared->can  , 'neither his nor covered by a share that writes' ) ;
    }

    public function testTheAccountsServedAsDocumentsAreRead() :void
    {
        $lea   = (object) [ Schema::_KEY => self::USER , 'givenName' => 'Lea' ] ;
        $paul  = (object) [ Schema::_KEY => self::OTHER_USER , 'givenName' => 'Paul' ] ;
        $owned = (object) [ Schema::_KEY => '1' , MediaProp::CATALOGUE => 'datasheets' , MediaProp::NATURE => 'hosted' , Schema::OWNER => $lea  ] ;
        $aided = (object) [ Schema::_KEY => '2' , MediaProp::CATALOGUE => 'datasheets' , MediaProp::NATURE => 'hosted' , Schema::OWNER => $paul , Schema::AUTHOR => $paul , Schema::CONTRIBUTOR => [ $paul , $lea ] ] ;

        $this->present( $this->sharing() , [ $owned , $aided ] ) ;

        $this->assertSame( [ 'update' => true , 'trash' => true  , 'restore' => false , 'purge' => false , 'share' => true  , 'shareCode' => false , 'shareLink' => false , 'link' => true ] , $owned->can ) ;
        $this->assertSame( [ 'update' => true , 'trash' => false , 'restore' => false , 'purge' => false , 'share' => false , 'shareCode' => false , 'shareLink' => false , 'link' => true ] , $aided->can , 'a contributor writes the record, no more' ) ;
    }

    /**
     * The caller owns a media of `posters`, a catalogue he does not read : its key stays, its name goes with it.
     */
    public function testTheCatalogueIsNamedToWhoDoesNotReadIt() :void
    {
        $served = $this->present( $this->sharing() , [ (object) [ '_key' => '1' , 'catalogue' => 'posters' , 'ancestors' => [] , 'owner' => self::USER ] ] ) ;

        $this->assertIsArray( $served ) ;
        $this->assertInstanceOf( stdClass::class , $served[ 0 ] ) ;
        $this->assertSame( 'posters' , $served[ 0 ]->catalogue ) ;
        $this->assertSame( [ '_key' => 'posters' , 'name' => 'Posters' , 'alternateName' => null , 'color' => null ] , $served[ 0 ]->inCatalogue ?? null ) ;
    }

    public function testACountIsLeftAsItIs() :void
    {
        $this->assertSame( 3 , $this->present( $this->sharing() , 3 ) ) ;
    }

    // ------------------------------------------------------------------ the links

    public function testAMediaOfAFolderSharedIsRead() :void
    {
        $key = $this->photo() ;

        $this->assertSame( 201 , $this->link( $key )->getStatusCode() ) ;
        $this->assertSame( 201 , $this->link( $key , granted : [] )->getStatusCode() , 'without reading any catalogue' ) ;
    }

    public function testALinkMadeThroughAShareExpiresWithIt() :void
    {
        $key = $this->photo() ;

        $tooLong = $this->link( $key , [ 'expires' => gmdate( 'c' , $this->end + 3600 ) ] ) ;

        $this->assertSame( 422 , $tooLong->getStatusCode() ) ;
        $this->assertSame( 'tooLong' , self::json( $tooLong )[ 'reason' ] ?? null ) ;

        $this->assertSame( 201 , $this->link( $key , [ 'expires' => gmdate( 'c' , $this->end - 3600 ) ] )->getStatusCode() ) ;
    }

    public function testWithoutADateALinkLivesUntilTheShareEndsAtMost() :void
    {
        $key = $this->photo() ;
        $end = time() + 600 ;

        $this->edges->edges[ '9001' ][ 'expires' ] = gmdate( 'Y-m-d\TH:i:s\Z' , $end ) ;

        $expires = self::json( $this->link( $key ) )[ 'result' ][ 'expires' ] ?? null ;

        $this->assertIsString( $expires ) ;
        $this->assertLessThanOrEqual( $end , strtotime( $expires ) , 'ten minutes, not the hour of a link' ) ;
    }

    public function testALinkMadeByWhoReadsTheCatalogueIsNotBoundByAShare() :void
    {
        $key = $this->photo() ;

        $this->assertSame( 201 , $this->link( $key , [ 'expires' => gmdate( 'c' , $this->end + 3600 ) ] , [ 'catalogue.posters' ] )->getStatusCode() ) ;
    }

    public function testAMediaNotSharedIsNotRead() :void
    {
        $key = $this->photo() ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::ANCESTORS => [ '10' ] ] ] ) ;

        $this->assertSame( 404 , $this->link( $key )->getStatusCode() ) ;
    }

    public function testAMediaIsSharedByALinkWhenItsFileIsHereAndItsCatalogueLetsIt() :void
    {
        $this->catalogues = new Catalogues( [ new Catalogue( 'datasheets' , 'Datasheets' , [ 'application/pdf' ] , 1048576 , security : new MediaSecurity( [ 'link' ] ) ) ] ) ;

        $sheet    = [ MediaProp::CATALOGUE => 'datasheets' , MediaProp::NATURE => 'hosted' , Schema::OWNER => self::USER ] ;
        $hosted   = (object) [ Schema::_KEY => '1' , ...$sheet ] ;
        $trashed  = (object) [ Schema::_KEY => '2' , ...$sheet , MediaProp::TRASHED => '2027-01-10T08:00:00Z' ] ;
        $embedded = (object) [ Schema::_KEY => '3' , ...$sheet , MediaProp::NATURE => 'embedded' ] ;
        $other    = (object) [ Schema::_KEY => '4' , ...$sheet , Schema::OWNER => self::OTHER_USER ] ;

        $this->present( $this->sharing( [ 'catalogue.datasheets' ] ) , [ $hosted , $trashed , $embedded , $other ] ) ;

        $this->assertSame( [ true , false , false , false ] , array_map( static fn( object $media ) :mixed => ( (array) ( $media->can ?? [] ) )[ 'shareLink' ] ?? null , [ $hosted , $trashed , $embedded , $other ] ) ) ;
    }
}
