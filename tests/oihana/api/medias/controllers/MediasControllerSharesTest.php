<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;
use ReflectionProperty ;
use stdClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaLinks ;
use oihana\api\medias\MediaShareEvents ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\Storages ;
use oihana\arango\enums\Arango ;
use oihana\files\enums\FileMimeType ;
use oihana\files\enums\ImageFit ;
use oihana\files\enums\ImageFormat ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\medias\MediaCopiesModel ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaShareEventsModel ;
use tests\oihana\api\medias\MediaSharesModel ;

use xyz\oihana\schema\medias\ImageObject ;

/**
 * Tests of what the shares open in {@see MediasController} : the rule of reading, the path cut, `can`, the links a
 * share bounds, and the journal of what is read through a share.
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

    private MediaShareEventsModel $journal ;

    private int $end ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->end     = time() + 2 * 86400 ;
        $this->edges   = new MediaSharesModel() ;
        $this->journal = new MediaShareEventsModel() ;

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

        new ReflectionProperty( MediasController::class , 'events'     )->setValue( $controller , new MediaShareEvents( $this->journal ) ) ;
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
     * Reads the file of a media.
     *
     * @param array<string, string> $headers
     * @param list<string>          $granted
     */
    private function read( string $key , array $headers = [] , array $granted = self::READER , ?string $size = null , ?string $subtitle = null ) :Response
    {
        $request = $this->request( 'GET' , '/medias/' . $key . '/content' )->withQueryParams( array_filter( [ MediaQuery::SIZE => $size , MediaQuery::SUBTITLE => $subtitle ] , is_string( ... ) ) ) ;

        foreach ( $headers as $name => $value )
        {
            $request = $request->withHeader( $name , $value ) ;
        }

        $controller = $this->sharing( $granted ) ;

        new ReflectionProperty( MediasController::class , 'copier' )->setValue( $controller , new MediaCopier( $this->catalogues , $this->storages , new MediaCopiesModel() , temporary : $this->work ) ) ;

        $response = $controller->content( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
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
     * Gives the catalogue `posters` copies of these sizes, made in a cache of their own.
     *
     * @param MediaSize ...$sizes The sizes.
     *
     * @return void
     */
    private function copies( MediaSize ...$sizes ) :void
    {
        $cache = dirname( $this->root ) . '/copies' ;

        mkdir( $cache , 0700 , true ) ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue
            (
                'posters' ,
                'Posters' ,
                [ 'image/*' ] ,
                1048576 ,
                maxPixels : 1000000 ,
                sizes     : array_values( $sizes ) ,
                formats   : [ ImageFormat::JPEG ]
            ) ,
        ]) ;

        $this->storages = new Storages( [ 'disk' => new DiskStorage( $this->root ) ] , [ 'disk' => new DiskStorage( $cache ) ] ) ;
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

    public function testAMediaOfItsClassIsPreparedAsAPlainOneIs() :void
    {
        $fields = [ Schema::_KEY => '1' , MediaProp::CATALOGUE => 'posters' , MediaProp::NATURE => 'hosted' , MediaProp::ANCESTORS => [ '10' , '20' , '30' ] ] ;
        $plain  = (object) $fields ;
        $media  = new ImageObject( $fields ) ;

        $this->present( $this->sharing() , [ $plain , $media ] ) ;

        $added = array_diff_key( get_object_vars( $plain ) , $fields ) ;

        $this->assertArrayHasKey( MediaProp::ANCESTORS_TRUNCATED , $added ) ;
        $this->assertArrayHasKey( MediaProp::CAN                 , $added ) ;
        $this->assertArrayHasKey( MediaProp::IN_CATALOGUE        , $added ) ;
        $this->assertEquals( get_object_vars( $plain ) , array_intersect_key( $media->jsonSerialize() , get_object_vars( $plain ) ) , 'all that is added is served' ) ;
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

    // ------------------------------------------------------------------ the journal

    public function testTheJournalKeepsWhatIsReadThroughAShareOnly() :void
    {
        $key   = $this->photo() ;
        $whole = $this->read( $key ) ;
        $etag  = $whole->getHeaderLine( 'ETag' ) ;
        $bytes = (int) $whole->getHeaderLine( 'Content-Length' ) ;

        $this->assertSame( 206 , $this->read( $key , [ 'Range' => 'bytes=0-3' ] )->getStatusCode() , 'the start of the file' ) ;
        $this->assertSame( 206 , $this->read( $key , [ 'Range' => 'bytes=4-9' ] )->getStatusCode() , 'further in it' ) ;
        $this->assertSame( 304 , $this->read( $key , [ 'If-None-Match' => $etag ] )->getStatusCode() , 'already held' ) ;
        $this->assertSame( 201 , $this->link( $key )->getStatusCode() ) ;

        $this->assertSame( 200 , $this->read( $key , granted : [ 'catalogue.posters' ] )->getStatusCode() , 'read by its catalogue' ) ;
        $this->assertSame( 201 , $this->link( $key , granted : [ 'catalogue.posters' ] )->getStatusCode() ) ;

        $lines = array_map
        (
            static fn( array $line ) :array => [ $line[ 'additionalType' ] ?? null , $line[ 'user' ] ?? null , $line[ 'media' ] ?? null , $line[ 'folder' ] ?? null , $line[ 'bytes' ] ?? null , $line[ 'link' ] ?? null ] ,
            array_values( $this->journal->lines )
        ) ;

        $this->assertGreaterThan( 0 , $bytes ) ;
        $this->assertSame
        (
            [
                [ 'fileRead'   , self::USER , $key , '30' , $bytes , null ] ,
                [ 'fileRead'   , self::USER , $key , '30' , $bytes , null ] ,
                [ 'linkSigned' , self::USER , $key , '30' , null   , null ] ,
            ] ,
            $lines
        ) ;
    }

    public function testEveryReadingInAClosedFolderIsKept() :void
    {
        $key = $this->photo() ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::CLOSED_IN => '20' , Schema::OWNER => self::USER ] ] ) ;

        $this->assertSame( 200 , $this->read( $key )->getStatusCode() ) ;
        $this->assertSame( [ 'fileRead' ] , array_column( array_values( $this->journal->lines ) , 'additionalType' ) , 'its owner too' ) ;
    }

    public function testTheSubtitlesOfAVideoAreNotAReadingOfIt() :void
    {
        $key       = $this->photo() ;
        $file      = $this->work . '/french.vtt' ;
        $subtitles = "WEBVTT\n\n00:01.000 --> 00:04.000\nBonjour\n" ;
        $sha256    = hash( 'sha256' , $subtitles ) ;

        file_put_contents( $file , $subtitles ) ;

        new DiskStorage( $this->root )->put( $sha256 , $file ) ;

        $companion = new MediaCompanion( MediaCompanionRole::SUBTITLE , $sha256 , FileMimeType::VTT , inLanguage : 'fr' , name : 'Français' ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::COMPANIONS => [ $companion->toArray() ] ] ] ) ;

        $this->assertSame( $subtitles , (string) $this->read( $key , subtitle : 'fr' )->getBody() , 'who reads the video through a share reads them' ) ;
        $this->assertCount( 0 , $this->journal->lines ) ;
    }

    public function testACatalogueOfOneSizeKeepsNoCopy() :void
    {
        $this->copies( new MediaSize( 'thumb' , 2 , 2 , ImageFit::COVER ) ) ;

        $key = $this->photo() ;

        $this->assertSame( 200 , $this->read( $key , size : 'thumb' )->getStatusCode() ) ;
        $this->assertCount( 0 , $this->journal->lines , 'its only copy is the thumbnail of a grid' ) ;
    }

    public function testNoCopyOfThePictureOfADocumentIsAReadingOfIt() :void
    {
        $this->copies( new MediaSize( 'thumb' , 2 , 2 , ImageFit::COVER ) , new MediaSize( 'large' , 80 ) ) ;

        $key   = $this->photo() ;
        $photo = (array) $this->records->find( $key ) ;

        $this->records->update
        ([
            Arango::VALUE => $key ,
            Arango::DOC   =>
            [
                Schema::ENCODING_FORMAT => 'application/pdf' ,
                MediaProp::COMPANIONS   => [ [ 'role' => 'thumbnail' , 'sha256' => $photo[ Schema::SHA256 ] ?? null , 'encodingFormat' => 'image/png' , 'width' => 20 , 'height' => 10 ] ] ,
            ] ,
        ]) ;

        $this->assertSame( 200 , $this->read( $key , size : 'large' )->getStatusCode() ) ;
        $this->assertCount( 0 , $this->journal->lines , 'the document was seen, not opened' ) ;

        $this->assertSame( 200 , $this->read( $key )->getStatusCode() ) ;
        $this->assertCount( 1 , $this->journal->lines ) ;
    }

    public function testOfAsLargeCopiesTheLargestSizeDeclaredAloneIsKept() :void
    {
        $this->copies( new MediaSize( 'thumb' , 2 , 2 , ImageFit::COVER ) , new MediaSize( 'large' , 80 ) , new MediaSize( 'medium' , 40 ) ) ;

        $key = $this->photo() ;

        $this->assertSame( 200 , $this->read( $key , size : 'medium' )->getStatusCode() ) ;
        $this->assertCount( 0 , $this->journal->lines , 'medium keeps the 20 × 10 of the image, as large does' ) ;

        $this->assertSame( 200 , $this->read( $key , size : 'large' )->getStatusCode() ) ;

        $this->assertSame( [ [ 'fileRead' , $key ] ] , array_map( static fn( array $line ) :array => [ $line[ 'additionalType' ] ?? null , $line[ 'media' ] ?? null ] , array_values( $this->journal->lines ) ) ) ;
    }

    public function testOfTheCopiesOfAnImageTheLargestOneAloneIsKept() :void
    {
        $this->copies( new MediaSize( 'thumb' , 2 , 2 , ImageFit::COVER ) , new MediaSize( 'medium' , 10 ) ) ;

        $key = $this->photo() ;

        $this->assertSame( 200 , $this->read( $key , size : 'thumb' )->getStatusCode() ) ;
        $this->assertCount( 0 , $this->journal->lines , 'a thumbnail' ) ;

        $this->assertSame( 200 , $this->read( $key , size : 'medium' )->getStatusCode() ) ;

        $this->assertSame( [ [ 'fileRead' , $key ] ] , array_map( static fn( array $line ) :array => [ $line[ 'additionalType' ] ?? null , $line[ 'media' ] ?? null ] , array_values( $this->journal->lines ) ) ) ;
    }
}
