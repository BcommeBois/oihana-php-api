<?php

namespace tests\oihana\api\medias\controllers ;

use GuzzleHttp\Client ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Psr7\Response as SiteResponse ;

use ReflectionProperty ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\embeds\MediaEmbedReader ;
use oihana\api\medias\embeds\MediaEmbedRecorder ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\MediaShares ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\GuzzleOption ;
use oihana\enums\http\HttpStatusCode ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaSharesModel ;

/**
 * Tests of what a share, or the ownership of a media, lets a caller write with {@see MediasController}.
 *
 * The fixture, in `posters` : the path `Clients` (100) › `Dupont` (101) › `Photos` (102), and `Others` (103) at the root ;
 * in `invoices`, `Paid` (104). The caller (`u42`, the user 73005) holds no capability, and receives `Dupont`.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerWriteTest extends MediasControllerTestCase
{
    private MediaSharesModel $edges ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->edges = new MediaSharesModel() ;

        $clients = $this->folderRecords->add( 'Clients' , 'posters' ) ;
        $dupont  = $this->folderRecords->add( 'Dupont'  , 'posters' , $clients ) ;

        $this->folderRecords->add( 'Photos' , 'posters' , $dupont ) ;
        $this->folderRecords->add( 'Others' , 'posters'  ) ;
        $this->folderRecords->add( 'Paid'   , 'invoices' ) ;

        $this->receive( 'contribute' ) ;
    }

    /**
     * Asks a method of the controller, and returns its response.
     *
     * @param array<string, mixed>|null $body
     * @param list<string>              $granted
     */
    private function ask( string $method , ?string $key = null , ?array $body = null , array $granted = [] , ?string $file = null ) :Response
    {
        $request = $this->request( 'POST' , '/medias' )->withParsedBody( $body ) ;

        if ( $file !== null )
        {
            $request = $request->withUploadedFiles( [ 'file' => new UploadedFile( $file , basename( $file ) , 'image/png' , (int) filesize( $file ) ) ] ) ;
        }

        $controller = $this->controller( $granted ) ;

        new ReflectionProperty( MediasController::class , 'readShares' )->setValue( $controller , $this->shares() ) ;

        $response = $controller->{ $method }( $request , $this->response() , $key === null ? [] : [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Records an image of `posters` in a folder, owned by a user, and returns its key.
     */
    private function photo( string $owner = self::OTHER_USER , string $folder = '102' , string $color = 'white' ) :string
    {
        $path   = [ '100' => [ '100' ] , '101' => [ '100' , '101' ] , '102' => [ '100' , '101' , '102' ] , '103' => [ '103' ] ][ $folder ] ?? [] ;
        $record = $this->recorder()->record( 'posters' , $this->png( $color ) , 'uploaded' ) ;
        $key    = is_object( $record ) ? ( $record->{ Schema::_KEY } ?? null ) : null ;

        $this->assertIsString( $key ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ Schema::IS_PART_OF => $folder , MediaProp::ANCESTORS => $path , Schema::OWNER => $owner , Schema::AUTHOR => $owner ] ] ) ;

        return $key ;
    }

    /**
     * Gives the caller the folder `Dupont`, with a role.
     *
     * @param array<string, mixed> $options
     */
    private function receive( string $role , array $options = [] ) :void
    {
        $this->edges->edges[ '9001' ] = [ Schema::_KEY => '9001' , Schema::_FROM => 'medias_folders/101' , Schema::_TO => 'users/' . self::USER , 'role' => $role , 'catalogue' => 'posters' , ...$options ] ;
    }

    /**
     * The result of a response.
     *
     * @return array<mixed>
     */
    private static function served( Response $response ) :array
    {
        $result = self::json( $response )[ 'result' ] ?? null ;

        return is_array( $result ) ? $result : [] ;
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
                'folder' => new MediaShareEndsModel() ,
                'media'  => new MediaShareEndsModel() ,
                'user'   => new MediaShareEndsModel( [ self::USER => [ 'givenName' => 'Lea' , 'familyName' => 'Dubois' , 'status' => 'active' ] ] ) ,
                'role'   => new MediaShareEndsModel() ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => gmdate( 'Y-m-d\TH:i:s.000\Z' )
        ) ;
    }

    private function answer( string $method , string $key , ?array $body = null , array $granted = [] ) :int
    {
        return $this->ask( $method , $key , $body , $granted )->getStatusCode() ;
    }

    // ------------------------------------------------------------------ the sending

    public function testAFileIsSentIntoAFolderSharedToContribute() :void
    {
        $response = $this->ask( 'post' , body : [ 'catalogue' => 'posters' , 'isPartOf' => '102' ] , file : $this->png() ) ;
        $media    = self::served( $response ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertSame( self::USER , $media[ 'owner' ] ?? null ) ;
        $this->assertSame( [ '101' , '102' ] , $media[ 'ancestors' ] ?? null , 'the folder above the share is not told' ) ;
        $this->assertTrue( $media[ 'ancestorsTruncated' ] ?? null ) ;
        $this->assertSame( [ 'update' => true , 'trash' => true , 'restore' => false , 'purge' => false , 'share' => true , 'shareCode' => false , 'shareLink' => false , 'link' => true ] , $media[ 'can' ] ?? null ) ;
        $this->assertSame( [ '100' , '101' , '102' ] , $this->records->records[ 0 ][ 'ancestors' ] , 'the whole path is kept' ) ;
    }

    public function testAFileIsSentNowhereElse() :void
    {
        $send = fn( array $form ) :Response => $this->ask( 'post' , body : [ 'catalogue' => 'posters' , ...$form ] , file : $this->png() ) ;

        $this->assertRefused( 403 , 'upload' , $send( [] ) , 'the root of the catalogue' ) ;
        $this->assertSame( 404 , $send( [ 'isPartOf' => '100' ] )->getStatusCode() , 'above the share' ) ;
        $this->assertSame( 404 , $send( [ 'isPartOf' => '103' ] )->getStatusCode() , 'beside the share' ) ;
        $this->assertSame( 404 , $send( [ 'isPartOf' => '999' ] )->getStatusCode() , 'no such folder' ) ;
        $this->assertRefused( 422 , 'foreignFolder' , $send( [ 'catalogue' => 'invoices' , 'isPartOf' => '102' ] ) , 'a folder of another catalogue' ) ;

        $this->receive( 'view' ) ;
        $this->assertRefused( 403 , 'place' , $send( [ 'isPartOf' => '102' ] ) , 'a share to see' ) ;

        $this->receive( 'manage' , [ 'expires' => '2020-01-01T00:00:00Z' ] ) ;
        $this->assertSame( 404 , $send( [ 'isPartOf' => '102' ] )->getStatusCode() , 'a share that ended' ) ;

        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testAFileHeldByARecordHeDoesNotReadGetsANewOne() :void
    {
        $file   = $this->png() ;
        $hidden = $this->recorder()->record( 'posters' , $file , 'uploaded' ) ;

        $this->assertIsObject( $hidden ) ;

        $this->records->update( [ Arango::VALUE => $hidden->_key , Arango::DOC => [ Schema::IS_PART_OF => '100' , MediaProp::ANCESTORS => [ '100' ] , Schema::OWNER => self::OTHER_USER ] ] ) ;

        $first  = $this->ask( 'post' , body : [ 'catalogue' => 'posters' , 'isPartOf' => '102' ] , file : $this->copyOf( $file ) ) ;
        $second = $this->ask( 'post' , body : [ 'catalogue' => 'posters' , 'isPartOf' => '102' ] , file : $this->copyOf( $file ) ) ;

        $this->assertSame( 201 , $first->getStatusCode() , 'nothing is told of the record of Clients' ) ;
        $this->assertNotSame( $hidden->_key , self::served( $first )[ '_key' ] ?? null ) ;
        $this->assertSame( 200 , $second->getStatusCode() , 'the one he reads is reused' ) ;
        $this->assertSame( self::served( $first )[ '_key' ] ?? null , self::served( $second )[ '_key' ] ?? null ) ;
    }

    public function testTheCapabilityReusesAnyRecordAsBefore() :void
    {
        $file   = $this->png() ;
        $hidden = $this->recorder()->record( 'posters' , $file , 'uploaded' ) ;

        $this->assertIsObject( $hidden ) ;

        $response = $this->ask( 'post' , body : [ 'catalogue' => 'posters' ] , granted : [ 'upload.posters' ] , file : $this->copyOf( $file ) ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( $hidden->_key , self::served( $response )[ '_key' ] ?? null ) ;
    }

    /**
     * The same rule for a media of another site : nothing is told of the record he does not read.
     */
    public function testAVideoHeldByARecordHeDoesNotReadGetsANewOne() :void
    {
        $answer = static fn() :SiteResponse => new SiteResponse( HttpStatusCode::OK , [] , '{"title":"Me at the zoo"}' ) ;
        $page   = 'https://www.youtube.com/watch?v=jNQXAC9IVRw' ;

        $this->embedRecorder = new MediaEmbedRecorder
        (
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'video/*' ] , 1048576 , duplicates : MediaDuplicates::REUSE , embeds : [ YouTube::NAME ] ) ] ) ,
            $this->records ,
            reader : new MediaEmbedReader( new Client( [ GuzzleOption::HANDLER => HandlerStack::create( new MockHandler( [ $answer() , $answer() ] ) ) ] ) )
        ) ;

        $hidden = $this->embedRecorder->record( 'posters' , $page , MediaProvenance::UPLOADED , [ Schema::IS_PART_OF => '100' , MediaProp::ANCESTORS => [ '100' ] , Schema::OWNER => self::OTHER_USER ] ) ;

        $this->assertIsObject( $hidden ) ;

        $form = [ MediaUploadField::CATALOGUE => 'posters' , Schema::IS_PART_OF => '102' , MediaUploadField::EMBED_URL => $page ] ;

        $this->assertSame( HttpStatusCode::CREATED , $this->ask( 'post' , body : $form )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::OK      , $this->ask( 'post' , body : $form )->getStatusCode() , 'the one he reads is reused' ) ;
        $this->assertCount( 2 , $this->records->records ) ;
    }

    /**
     * Copies a file : the sending moves the one it is given.
     */
    private function copyOf( string $file ) :string
    {
        $copy = $this->work . '/' . bin2hex( random_bytes( 4 ) ) . '.png' ;

        copy( $file , $copy ) ;

        return $copy ;
    }

    // ------------------------------------------------------------------ the record

    public function testAContributorChangesHisFilesOnly() :void
    {
        $mine = $this->photo( self::USER ) ;
        $his  = $this->photo( color : 'red' ) ;

        $this->assertSame( 200 , $this->answer( 'patch'   , $mine , [ 'name' => 'Front' ] ) ) ;
        $this->assertSame( 403 , $this->answer( 'patch'   , $his  , [ 'name' => 'Front' ] ) ) ;
        $this->assertSame( 403 , $this->answer( 'delete'  , $his  ) ) ;
        $this->assertSame( 204 , $this->answer( 'delete'  , $mine ) ) ;
        $this->assertSame( 200 , $this->answer( 'restore' , $mine ) ) ;

        $this->receive( 'contribute' , [ 'allFiles' => true ] ) ;

        $this->assertSame( 200 , $this->answer( 'patch'   , $his , [ 'name' => 'Front' ] ) , 'with allFiles, every file' ) ;
        $this->assertSame( 204 , $this->answer( 'delete'  , $his ) ) ;
        $this->assertSame( 403 , $this->answer( 'purge'   , $his ) , 'never erased' ) ;
        $this->assertSame( 200 , $this->answer( 'restore' , $his ) ) ;
    }

    public function testAShareToManageErasesAndTransfers() :void
    {
        $key = $this->photo() ;

        $this->receive( 'manage' ) ;

        $this->assertSame( 200 , $this->answer( 'patch'  , $key , [ 'owner' => self::USER , 'contributor' => [ self::OTHER_USER ] ] ) ) ;
        $this->assertSame( 204 , $this->answer( 'delete' , $key ) ) ;
        $this->assertSame( 204 , $this->answer( 'purge'  , $key ) ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testTheOwnerDoesAllButGiveHisMediaAway() :void
    {
        $this->edges->edges = [] ;

        $key = $this->photo( self::USER , '103' ) ;

        $this->assertSame( 200 , $this->answer( 'patch'  , $key , [ 'name' => 'Mine' , 'contributor' => [ self::OTHER_USER ] ] ) , 'without a share nor a capability' ) ;
        $this->assertRefused( 403 , 'accounts' , $this->ask( 'patch'  , $key , [ 'owner' => self::OTHER_USER ] ) ) ;
        $this->assertSame( 204 , $this->answer( 'delete' , $key ) ) ;
        $this->assertSame( 204 , $this->answer( 'purge'  , $key ) ) ;
    }

    public function testTheAuthorAndTheContributorsWriteTheRecordOnly() :void
    {
        $this->edges->edges = [] ;

        $key = $this->photo( folder : '103' ) ;

        foreach ( [ [ Schema::AUTHOR => self::USER ] , [ Schema::AUTHOR => null , Schema::CONTRIBUTOR => [ self::USER ] ] ] as $accounts )
        {
            $this->records->update( [ Arango::VALUE => $key , Arango::DOC => $accounts ] ) ;

            $this->assertSame( 200 , $this->answer( 'patch'  , $key , [ 'caption' => 'The front' , 'isPartOf' => '103' ] ) , 'the folder it is already in changes nothing' ) ;
            $this->assertRefused( 403 , 'place' , $this->ask( 'patch'  , $key , [ 'isPartOf' => null ] ) ) ;
            $this->assertRefused( 403 , 'accounts' , $this->ask( 'patch'  , $key , [ 'contributor' => [] ] ) ) ;
            $this->assertSame( 403 , $this->answer( 'delete' , $key ) ) ;
        }
    }

    public function testAMediaIsFiledWhereTheCallerSends() :void
    {
        $key = $this->photo( self::USER ) ;

        $this->assertSame( 200 , $this->answer( 'patch' , $key , [ 'isPartOf' => '101' ] ) ) ;
        $this->assertSame( [ '100' , '101' ] , $this->records->records[ 0 ][ 'ancestors' ] ) ;
        $this->assertRefused( 403 , 'place' , $this->ask( 'patch' , $key , [ 'isPartOf' => null  ] ) , 'the root' ) ;
        $this->assertSame( 404 , $this->answer( 'patch' , $key , [ 'isPartOf' => '103' ] ) , 'a folder he does not read' ) ;
        $this->assertRefused( 403 , 'place' , $this->ask( 'patch' , $key , [ 'isPartOf' => '103' ] , [ 'catalogue.posters' ] ) , 'a folder he only reads' ) ;
        $this->assertSame( 200 , $this->answer( 'patch' , $key , [ 'isPartOf' => null  ] , [ 'upload.posters' ] ) , 'the owner, who sends into the catalogue' ) ;
    }

    public function testWhatBelongsToTheCatalogueStaysWithItsCapabilities() :void
    {
        $key = $this->photo( self::USER ) ;

        $this->receive( 'manage' ) ;

        $this->assertRefused( 403 , 'publish' , $this->ask( 'patch' , $key , [ 'published' => true ] , [ 'publish.posters' ] ) ) ;
        $this->assertRefused( 403 , 'rightsOfUse' , $this->ask( 'patch' , $key , [ 'license' => 'CC0' ] , [ 'FIELDS:rights.update' ] ) ) ;
    }

    public function testARemovedShareClosesEverything() :void
    {
        $key = $this->photo() ;

        $this->edges->edges = [] ;

        $this->assertSame( 404 , $this->answer( 'patch'  , $key , [ 'name' => 'Front' ] ) ) ;
        $this->assertSame( 404 , $this->answer( 'delete' , $key ) ) ;
    }

    public function testAManagerOfTheCatalogueFilesWithoutTheCapabilityToSend() :void
    {
        $key = $this->photo() ;

        $this->assertSame( 200 , $this->answer( 'patch' , $key , [ 'isPartOf' => null ] , [ 'catalogue.posters' , 'manage.posters' ] ) , 'as before' ) ;
    }
}
