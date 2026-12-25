<?php

namespace tests\oihana\api\medias\controllers ;

use Imagick ;
use ImagickPixel ;
use InvalidArgumentException ;
use ZipArchive ;

use DI\Container ;

use oihana\api\init\AfterResponse ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaSharePublicController ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareRefusal ;
use oihana\api\medias\MediaArchiver ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaDepositExaminer ;
use oihana\api\medias\MediaDeposits ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareEvents ;
use oihana\api\medias\MediaShareLinkAttempts ;
use oihana\api\medias\MediaShareLinkCodes ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\Storages ;
use oihana\api\middlewares\ClientIp ;
use oihana\arango\clients\cursor\enums\CursorField ;
use oihana\arango\db\ArangoDB ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Search ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\files\enums\FileMimeType ;
use oihana\files\enums\ImageFit ;
use oihana\files\storage\DiskStorage ;
use oihana\models\interfaces\StreamModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Log\LoggerInterface ;
use Psr\Log\NullLogger ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;
use Slim\Psr7\UploadedFile ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\FakeMediaScanner ;
use tests\oihana\api\medias\MediaCountersTrait ;
use tests\oihana\api\medias\MediaDepositsModel ;
use tests\oihana\api\medias\MediaFoldersModel ;
use tests\oihana\api\medias\MediaPublicModel ;
use tests\oihana\api\medias\MediaRecordsModel ;
use tests\oihana\api\medias\MediaShareEventsModel ;
use tests\oihana\api\medias\MediaShareLinkMailsTrait ;
use tests\oihana\api\medias\MediaShareLinksFixtureTrait ;
use tests\oihana\api\medias\RoomStorage ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaSharePublicController} : what a visitor without an account reads with a share link.
 *
 * {@see MediaShareLinksFixtureTrait} says what there is. « Decks » (200) holds the drawing `plan.svg` (100047), the image
 * `deck.png` (100042), `old.png` in the trash (100043) and « Oak » (210), which holds `oak.png` (100046) ; the closed
 * « Prices » (220) holds `price.png` (100048) ; `other.png` (100049) lies elsewhere.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaSharePublicController::class )]
final class MediaSharePublicControllerTest extends TestCase
{
    use MediaCountersTrait ,
        MediaShareLinkMailsTrait ,
        MediaShareLinksFixtureTrait ;

    /**
     * The subtitles of a video.
     */
    private const string SUBTITLES = "WEBVTT\n\n00:01.000 --> 00:04.000\nBonjour\n" ;

    /**
     * The options of the controller that receive the files of the visitors.
     *
     * @var array<string, mixed>
     */
    private array $reception = [] ;

    /**
     * Whether the controller sends and checks codes.
     */
    private bool $codes = true ;

    /**
     * The files of the test : the storage and the work.
     */
    private string $directory ;

    private MediaPublicModel $folders ;

    /**
     * The journal of the shares.
     */
    private MediaShareEventsModel $journal ;

    private MediaPublicModel $medias ;

    private Storages $storages ;

    protected function setUp() :void
    {
        $this->openLinks() ;

        $this->journal = new MediaShareEventsModel() ;

        $this->directory = sys_get_temp_dir() . '/medias-public-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;
        mkdir( $this->directory . '/copies'  , 0700 , true ) ;

        $disk = new DiskStorage( $this->directory . '/storage' ) ;

        $this->storages = new Storages( [ 'disk' => $disk ] , [ 'disk' => new DiskStorage( $this->directory . '/copies' ) ] ) ;

        $image = $this->directory . '/deck.png' ;
        $drawn = $this->directory . '/plan.svg' ;

        $png = new Imagick() ;
        $png->newImage( 40 , 20 , new ImagickPixel( 'white' ) ) ;
        $png->setImageFormat( 'png' ) ;
        $png->writeImage( $image ) ;

        file_put_contents( $drawn , '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"/>' ) ;

        $keep = static function( string $file ) use ( $disk ) :string
        {
            $sha256 = (string) hash_file( 'sha256' , $file ) ;

            $disk->put( $sha256 , $file ) ;

            return $sha256 ;
        } ;

        $size    = filesize( $image ) ;
        $picture =
        [
            'additionalType' => 'https://schema.oihana.xyz/ImageObject' ,
            'catalogue'      => 'posters' ,
            'contentSize'    => $size ,
            'encodingFormat' => 'image/png' ,
            'height'         => 20 ,
            'nature'         => 'hosted' ,
            'sha256'         => $keep( $image ) ,
            'storage'        => 'disk' ,
            'width'          => 40 ,
            'author'         => '73005' ,
            'keywords'       => [ 'secret' ] ,
        ] ;

        $drawing = [ ...$picture , 'encodingFormat' => 'image/svg+xml' , 'sha256' => $keep( $drawn ) , 'width' => null , 'height' => null ] ;

        $this->medias = new MediaPublicModel
        ([
            '100042' => [ ...$picture , 'name' => 'deck.png'  , 'isPartOf' => '200' , 'ancestors' => [ '200' ]         ] ,
            '100043' => [ ...$picture , 'name' => 'old.png'   , 'isPartOf' => '200' , 'ancestors' => [ '200' ]         , 'trashed'  => '2027-01-10T08:00:00Z' ] ,
            '100046' => [ ...$picture , 'name' => 'oak.png'   , 'isPartOf' => '210' , 'ancestors' => [ '200' , '210' ] ] ,
            '100047' => [ ...$drawing , 'name' => 'plan.svg'  , 'isPartOf' => '200' , 'ancestors' => [ '200' ]         ] ,
            '100048' => [ ...$picture , 'name' => 'price.png' , 'isPartOf' => '220' , 'ancestors' => [ '200' , '220' ] , 'closedIn' => '220' ] ,
            '100049' => [ ...$picture , 'name' => 'other.png' , 'isPartOf' => '230' , 'ancestors' => [ '230' ]         ] ,
        ]) ;

        $this->folders = new MediaPublicModel
        ([
            '200' => [ 'name' => 'Decks'  , 'isPartOf' => '100' , 'ancestors' => [ '100' ]         ] ,
            '210' => [ 'name' => 'Oak'    , 'isPartOf' => '200' , 'ancestors' => [ '100' , '200' ] ] ,
            '220' => [ 'name' => 'Prices' , 'isPartOf' => '200' , 'ancestors' => [ '100' , '200' ] , 'closedIn' => '220' ] ,
            '230' => [ 'name' => 'Others' , 'isPartOf' => '100' , 'ancestors' => [ '100' ]         ] ,
            '100' => [ 'name' => 'Secret' , 'isPartOf' => null  , 'ancestors' => []                ] ,
        ]) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Asks a method of the controller, without a user.
     *
     * @param array<string, string>     $args    The arguments of the route.
     * @param array<string, mixed>      $query   The query of the request.
     * @param array<string, mixed>|null $body    Its body.
     * @param array<string, string>     $headers Its headers.
     */
    private function ask( string $method , array $args , array $query = [] , ?array $body = null , array $headers = [] , bool $copies = false , int $maxFiles = 1000 ) :Response
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/links/x' )->withQueryParams( $query )->withAttribute( ClientIp::ATTRIBUTE , '203.0.113.7' ) ;

        foreach ( $headers as $name => $value )
        {
            $request = $request->withHeader( $name , $value ) ;
        }

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->controller( $copies , $maxFiles )->{ $method }( $request , new SlimResponse() , $args ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 'noindex, nofollow' , $response->getHeaderLine( 'X-Robots-Tag' ) ) ;
        $this->assertSame( 'no-referrer' , $response->getHeaderLine( 'Referrer-Policy' ) ) ;
        $this->assertStringContainsString( 'no-cache' , $response->getHeaderLine( 'Cache-Control' ) ) ;

        return $response ;
    }

    /**
     * Builds the controller ; with `$copies`, the catalogue of the posters makes copies.
     */
    private function controller( bool $copies , int $maxFiles = 1000 ) :MediaSharePublicController
    {
        $catalogues = !$copies ? $this->catalogues : new Catalogues
        ([
            new Catalogue
            (
                'posters' ,
                'Posters' ,
                [ 'image/*' , 'image/svg+xml' ] ,
                1048576 ,
                maxPixels : 1000000 ,
                sizes     : [ new MediaSize( 'thumb' , 10 ) , new MediaSize( 'large' , 30 ) , new MediaSize( 'medium' , 20 ) ] ,
                security  : new MediaSecurity( [ 'link' ] )
            ) ,
        ]) ;

        $copier = new MediaCopier( $catalogues , $this->storages , $this->createStub( StreamModel::class ) , $this->directory ) ;

        return new MediaSharePublicController
        (
            ControllerContainer::create() ,
            [
                MediaSharePublicController::ARCHIVER   => new MediaArchiver( $catalogues , $this->storages , $copier , maxFiles : $maxFiles ) ,
                MediaSharePublicController::ATTEMPTS   => new MediaShareLinkAttempts( $this->memcached() , 3 , 86400 ) ,
                MediaSharePublicController::CATALOGUES => $catalogues ,
                MediaSharePublicController::CODES      => $this->codes ? new MediaShareLinkCodes( $this->memcached() ) : null ,
                MediaSharePublicController::COPIER     => $copier ,
                MediaSharePublicController::EVENTS     => new MediaShareEvents( $this->journal ) ,
                MediaSharePublicController::FOLDERS    => $this->folders ,
                MediaSharePublicController::LINKS      => $this->links ,
                MediaSharePublicController::MEDIAS     => $this->medias ,
                MediaSharePublicController::NOTIFIER   => $this->linkNotifier( $this->links ) ,
                MediaSharePublicController::STORAGES   => $this->storages ,
                MediaSharePublicController::URL        => 'https://api.example.org/links/' ,
                ...$this->reception ,
            ]
        ) ;
    }

    /**
     * How many files an archive would hold, and whether it is given.
     *
     * @return array{mixed, mixed}
     */
    private static function measured( Response $response ) :array
    {
        $archive = self::json( $response )[ 'archive' ] ?? null ;

        return is_array( $archive ) ? [ $archive[ 'files' ] ?? null , $archive[ 'allowed' ] ?? null ] : [ null , null ] ;
    }

    /**
     * The names in an archive, sorted ; `$files` is set to what they hold.
     *
     * @param array<string, string>|null $files
     *
     * @return list<string>
     */
    private function namesIn( string $body , ?array &$files = null ) :array
    {
        $path = $this->directory . '/' . bin2hex( random_bytes( 6 ) ) . '.zip' ;

        file_put_contents( $path , $body ) ;

        $zip   = new ZipArchive() ;
        $files = [] ;

        $this->assertTrue( $zip->open( $path , ZipArchive::CHECKCONS ) ) ;

        for ( $index = 0 ; $index < $zip->numFiles ; $index++ )
        {
            $files[ (string) $zip->getNameIndex( $index ) ] = (string) $zip->getFromIndex( $index ) ;
        }

        $zip->close() ;
        ksort( $files ) ;

        return array_keys( $files ) ;
    }

    /**
     * Decodes the body of a response.
     *
     * @return array<mixed>
     */
    private static function json( Response $response ) :array
    {
        $json = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $json ) ? $json : [] ;
    }

    /**
     * The record of a response.
     *
     * @return array<mixed>
     */
    private static function served( Response $response ) :array
    {
        $result = self::json( $response )[ 'result' ] ?? null ;

        return is_array( $result ) ? $result : [] ;
    }

    public function testTheControllerNeedsItsServices() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaSharePublicController( ControllerContainer::create() , [ MediaSharePublicController::LINKS => $this->links , MediaSharePublicController::CATALOGUES => $this->catalogues ] ) ;
    }

    public function testALinkToAFolderSaysItsNameAndItsEnd() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'name' => 'Oak Street' ] ) ) ;
        $read  = $this->ask( 'get' , [ 'token' => $token ] ) ;

        $this->assertSame( 200 , $read->getStatusCode() ) ;
        $this->assertSame
        (
            [ 'passwordRequired' => false , 'codeRequired' => false , 'expires' => '2027-02-11T08:00:00Z' , 'role' => 'view' , 'canDownload' => true , 'downloadsLeft' => null , 'additionalType' => 'folder' , 'folder' => [ '_key' => '200' , 'name' => 'Decks' ] ] ,
            self::served( $read ) ,
            'neither the name of the link, nor its author, nor the catalogue'
        ) ;
        $this->assertSame( 1 , $this->records->links[ '9001' ][ 'opened' ] ?? null ) ;
    }

    public function testWhatIsServedOfAMediaHoldsNothingMore() :void
    {
        $token = $this->tokenOf( $this->link( 'media' , '100042' ) ) ;
        $media = self::served( $this->ask( 'get' , [ 'token' => $token ] , copies : true ) )[ 'media' ] ?? null ;

        $this->assertIsArray( $media ) ;
        $this->assertSame( [ '_key' , 'name' , 'additionalType' , 'encodingFormat' , 'contentSize' , 'width' , 'height' , 'duration' , 'numberOfPages' , 'peaks' , 'contentUrl' , 'subtitles' , 'thumbnail' , 'viewable' ] , array_keys( $media ) ) ;
        $this->assertSame( [] , $media[ MediaProp::SUBTITLES ] ) ;
        $this->assertSame( 'https://api.example.org/links/' . $token . '/medias/100042/content' , $media[ 'contentUrl' ] ) ;
        $this->assertSame( [ 'thumb' , 'large' , 'medium' ] , array_column( (array) $media[ 'thumbnail' ] , 'name' ) ) ;
    }

    /**
     * The length of a sound, its waveform and the pages of a PDF : in a folder, in a search and for a link to a file.
     */
    public function testTheVisitorIsToldWhatTheSenderToldOfAFile() :void
    {
        $told =
        [
            '100042' => [ 'encodingFormat' => 'audio/mpeg'      , 'duration' => 192.4 , 'peaks' => [ 0.06 , 0.42 , 1.0 ] ] ,
            '100047' => [ 'encodingFormat' => 'application/pdf' , 'numberOfPages' => 4 ] ,
        ] ;

        foreach ( $told as $key => $facts )
        {
            $this->medias->documents[ $key ] = [ ...$this->medias->documents[ $key ] , ...$facts ] ;
        }

        $sound  = [ 192.4 , null , [ 0.06 , 0.42 , 1 ] ] ;
        $pages  = [ null  , 4    , null                ] ;
        $facts  = static fn( mixed $media ) :array => is_array( $media ) ? [ $media[ 'duration' ] ?? null , $media[ 'numberOfPages' ] ?? null , $media[ 'peaks' ] ?? null ] : [] ;
        $listed = static fn( Response $response ) :array => array_map( $facts , array_column( (array) ( self::json( $response )[ 'result' ] ?? [] ) , null , '_key' ) ) ;
        $folder = $this->tokenOf( $this->link() ) ;

        $this->assertSame( [ '100042' => $sound , '100047' => $pages ] , array_intersect_key( $listed( $this->ask( 'list' , [ 'token' => $folder ] ) ) , $told ) ) ;
        $this->assertSame( [ '100042' => $sound ] , $listed( $this->ask( 'list' , [ 'token' => $folder ] , [ 'search' => 'deck' ] ) ) ) ;
        $this->assertSame( $sound , $facts( self::served( $this->ask( 'get' , [ 'token' => $this->tokenOf( $this->link( 'media' , '100042' ) ) ] ) )[ 'media' ] ?? null ) ) ;

        $seen = $this->tokenOf( $this->link( fields : [ 'canDownload' => false ] ) ) ;

        $this->assertSame( $sound , $listed( $this->ask( 'list' , [ 'token' => $seen ] ) )[ '100042' ] ?? null , 'a link that lets see only plays the sound' ) ;

        $capped = $this->tokenOf( $this->link( fields : [ 'maxDownloads' => 2 ] ) ) ;

        $this->assertSame( [ 192.4 , null , null ] , $listed( $this->ask( 'list' , [ 'token' => $capped ] ) )[ '100042' ] ?? null , 'no waveform of a sound the page does not play' ) ;
    }

    /**
     * To weigh an archive, the media under a folder are read by the thousand : without their waveforms.
     */
    public function testTheWaveformsAreOnlyReadForTheMediaShown() :void
    {
        $token = $this->tokenOf( $this->link() ) ;

        $this->medias->forget() ;
        $this->ask( 'list' , [ 'token' => $token ] ) ;

        $read = array_map( static fn( array $init ) :bool => array_key_exists( 'peaks' , (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ) , $this->medias->asked() ) ;

        $this->assertSame( [ true , false ] , $read , 'the page, then the archive' ) ;
    }

    /**
     * Whoever shares a file may not have read what is written of it : the camera writes the caption of a photo.
     */
    public function testTheTextsOfARecordAreNeitherReadNorServed() :void
    {
        $texts =
        [
            'alternateName'   => 'secret' ,
            'author'          => 'secret' ,
            'caption'         => 'secret' ,
            'contentLocation' => [ 'name' => 'secret' ] ,
            'copyrightHolder' => 'secret' ,
            'creditText'      => 'secret' ,
            'description'     => 'secret' ,
            'exifData'        => [ [ 'name' => 'model' , 'value' => 'secret' ] ] ,
            'keywords'        => [ 'secret' ] ,
            'owner'           => 'secret' ,
            'source'          => [ 'name' => 'secret' ] ,
        ] ;

        $this->medias->documents[ '100042' ] = [ ...$this->medias->documents[ '100042' ] , ...$texts ] ;

        $folder = $this->tokenOf( $this->link() ) ;
        $file   = $this->tokenOf( $this->link( 'media' , '100042' ) ) ;

        $this->assertSame( [] , array_intersect_key( MediaSharePublicController::SHOWN_FIELDS , $texts ) ) ;

        foreach ( [ $this->ask( 'list' , [ 'token' => $folder ] ) , $this->ask( 'list' , [ 'token' => $folder ] , [ 'search' => 'deck' ] ) , $this->ask( 'get' , [ 'token' => $file ] ) ] as $response )
        {
            $this->assertStringContainsString( 'deck.png' , (string) $response->getBody() ) ;
            $this->assertStringNotContainsString( 'secret' , (string) $response->getBody() ) ;
        }
    }

    public function testEveryDeadLinkAnswersTheSame() :void
    {
        $gone  = $this->tokenOf( $this->link() ) ;
        $ended = $this->tokenOf( $this->link( fields : [ 'expires' => '2027-01-13T08:00:00Z' ] ) ) ;

        $this->links->remove( [ '9001' ] ) ;
        $this->now = '2027-01-14T08:00:00Z' ;

        $bodies = [] ;

        foreach ( [ $gone , $ended , '9002-' . str_repeat( 'A' , 43 ) , 'nothing' ] as $token )
        {
            foreach ( [ 'get' , 'open' , 'list' , 'content' , 'archive' ] as $method )
            {
                $response = $this->ask( $method , [ 'token' => $token , 'id' => '100042' ] ) ;

                $this->assertSame( 404 , $response->getStatusCode() ) ;

                $bodies[ (string) $response->getBody() ] = true ;
            }
        }

        $this->assertCount( 1 , $bodies , 'nothing tells which' ) ;
    }

    public function testAFolderIsReadByPagesWithoutWhatIsClosedOrThrownAway() :void
    {
        $token = $this->tokenOf( $this->link() ) ;
        $first = self::json( $this->ask( 'list' , [ 'token' => $token ] , [ 'limit' => '1' ] ) ) ;
        $next  = self::json( $this->ask( 'list' , [ 'token' => $token ] , [ 'limit' => '1' , 'offset' => '1' ] ) ) ;

        $this->assertSame( [ 1 , 2 ] , [ $first[ 'count' ] ?? null , $first[ 'total' ] ?? null ] ) ;
        $this->assertSame( [ 'deck.png' ] , array_column( (array) ( $first[ 'result' ] ?? [] ) , 'name' ) ) ;
        $this->assertSame( [ 'plan.svg' => false ] , array_column( (array) ( $next[ 'result' ] ?? [] ) , 'viewable' , 'name' ) , 'a drawing is saved, never shown' ) ;
        $this->assertSame( [ [ '_key' => '210' , 'name' => 'Oak' ] ] , $first[ 'folders' ] ?? null , 'the closed one is not there' ) ;
        $this->assertSame( [ '_key' => '200' , 'name' => 'Decks' , 'path' => [ [ '_key' => '200' , 'name' => 'Decks' ] ] ] , $first[ 'folder' ] ?? null ) ;
    }

    public function testAPageIsNeverWithoutALimit() :void
    {
        $token = $this->tokenOf( $this->link() ) ;

        foreach ( [ [ '0' , 50 ] , [ '-1' , 50 ] , [ 'all' , 50 ] , [ '5000' , 100 ] ] as [ $asked , $given ] )
        {
            $this->assertSame( $given , self::json( $this->ask( 'list' , [ 'token' => $token ] , [ 'limit' => $asked ] ) )[ 'limit' ] ?? null ) ;
        }
    }

    public function testAFolderBelowIsReadWithItsPathFromTheOneShared() :void
    {
        $token = $this->tokenOf( $this->link() ) ;
        $oak   = self::json( $this->ask( 'list' , [ 'token' => $token ] , [ 'folder' => '210' ] ) ) ;

        $this->assertSame( [ 'oak.png' ] , array_column( (array) ( $oak[ 'result' ] ?? [] ) , 'name' ) ) ;
        $this->assertSame( [ 'Decks' , 'Oak' ] , array_column( (array) ( ( (array) ( $oak[ 'folder' ] ?? [] ) )[ 'path' ] ?? [] ) , 'name' ) , 'never the folder above' ) ;

        foreach ( [ '100' , '230' , '220' , '999' , '' , [ '210' ] ] as $folder )
        {
            $this->assertSame( 404 , $this->ask( 'list' , [ 'token' => $token ] , [ 'folder' => $folder ] )->getStatusCode() ) ;
        }

        $this->assertSame( 404 , $this->ask( 'list' , [ 'token' => $this->tokenOf( $this->link( 'media' , '100042' ) ) ] )->getStatusCode() , 'a link to a file' ) ;
    }

    /**
     * A search looks under the folder too, and each file says the folder it lies in.
     */
    public function testASearchLooksInTheFoldersBelowAndSaysWhere() :void
    {
        $token = $this->tokenOf( $this->link() ) ;
        $found = self::json( $this->ask( 'list' , [ 'token' => $token ] , [ 'search' => 'k.png' ] ) ) ;

        $this->assertSame( [ 2 , 2 ] , [ $found[ 'count' ] ?? null , $found[ 'total' ] ?? null ] ) ;
        $this->assertSame
        (
            [ 'deck.png' => [ '_key' => '200' , 'name' => 'Decks' ] , 'oak.png' => [ '_key' => '210' , 'name' => 'Oak' ] ] ,
            array_column( (array) ( $found[ 'result' ] ?? [] ) , 'folder' , 'name' )
        ) ;
        $this->assertSame( [ [ '_key' => '210' , 'name' => 'Oak' ] ] , $found[ 'folders' ] ?? null , 'those of the folder shown' ) ;
        $this->assertSame( '200' , ( (array) ( $found[ 'folder' ] ?? [] ) )[ '_key' ] ?? null ) ;

        foreach ( [ 'price' , 'other' , 'old' , 'nothing' ] as $name )
        {
            $none = self::json( $this->ask( 'list' , [ 'token' => $token ] , [ 'search' => $name ] ) ) ;

            $this->assertSame( [ 0 , [] ] , [ $none[ 'total' ] ?? null , $none[ 'result' ] ?? null ] , 'closed, elsewhere, thrown away, or not there : ' . $name ) ;
        }

        $below = self::json( $this->ask( 'list' , [ 'token' => $token ] , [ 'search' => 'png' , 'folder' => '210' ] ) ) ;

        $this->assertSame( [ 'oak.png' ] , array_column( (array) ( $below[ 'result' ] ?? [] ) , 'name' ) , 'never above the folder shown' ) ;
    }

    public function testAnEmptySearchIsNone() :void
    {
        $token = $this->tokenOf( $this->link() ) ;

        foreach ( [ '' , '   ' ] as $search )
        {
            $read = self::json( $this->ask( 'list' , [ 'token' => $token ] , [ 'search' => $search , 'sort' => '' ] ) ) ;

            $this->assertSame( [ 'deck.png' , 'plan.svg' ] , array_column( (array) ( $read[ 'result' ] ?? [] ) , 'name' ) ) ;
            $this->assertArrayNotHasKey( 'folder' , (array) ( (array) ( $read[ 'result' ] ?? [] ) )[ 0 ] , 'only a search says it' ) ;
        }
    }

    /**
     * 🚨 A visitor holds no right : a caption, or a keyword, that holds the word must not bring its file out. The real model
     * is asked what the controller asks.
     */
    public function testASearchReadsTheNamesOnly() :void
    {
        $token = $this->tokenOf( $this->link() ) ;

        $this->medias->forget() ;
        $this->ask( 'list' , [ 'token' => $token ] , [ 'search' => 'secret' ] ) ;

        $init = $this->medias->firstAsked() ;

        $this->assertSame( 'secret' , $init[ Arango::SEARCH ] ?? null ) ;

        $query = $this->queryOf( $init ) ;

        $this->assertStringContainsString( 'doc.name IN TOKENS(' , $query ) ;
        $this->assertStringNotContainsString( 'doc.caption' , $query ) ;

        unset( $init[ Arango::AUTHORIZER ] ) ;

        $this->assertStringContainsString( 'doc.caption' , $this->queryOf( $init ) , 'what the model does when nobody tells the rights' ) ;
    }

    /**
     * The query a real model of the media makes of what it is asked : its caption asks for a right.
     *
     * @param array<string, mixed> $init
     */
    private function queryOf( array $init ) :string
    {
        $database = $this->createStub( ArangoDB::class ) ;
        $query    = '' ;

        $database->method( 'execute' )->willReturnSelf() ;
        $database->method( 'prepare' )->willReturnCallback( function( array $data ) use ( $database , &$query ) :ArangoDB
        {
            $asked = $data[ CursorField::QUERY ] ?? null ;
            $query = is_string( $asked ) ? $asked : '' ;

            return $database ;
        } ) ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        new Documents( $container ,
        [
            Arango::DATABASE => $database ,
            AQL::COLLECTION  => 'medias' ,
            AQL::LAZY        => false ,
            AQL::SORTABLE    => [ 'name' , '_key' ] ,
            AQL::VIEW        => [ Search::NAME => 'mediasView' , Search::FIELDS => [ 'name' => [] , 'caption' => [ Search::REQUIRES => 'medias:list' ] ] ] ,
        ])->list( $init ) ;

        return $query ;
    }

    public function testAVisitorSortsTheMedia() :void
    {
        $token = $this->tokenOf( $this->link() ) ;

        $orders =
        [
            [ []                                           , 'name,_key'            ] ,
            [ [ 'sort' => '-name' ]                        , '-name,_key'           ] ,
            [ [ 'sort' => 'created' ]                      , 'created,_key'         ] ,
            [ [ 'sort' => '-additionalType' ]              , '-additionalType,_key' ] ,
            [ [ 'search' => 'png' ]                        , null                   ] , // by relevance
            [ [ 'search' => 'png' , 'sort' => '-created' ] , '-created,_key'        ] ,
        ] ;

        foreach ( $orders as [ $query , $order ] )
        {
            $this->medias->forget() ;

            $this->assertSame( 200 , $this->ask( 'list' , [ 'token' => $token ] , $query )->getStatusCode() ) ;
            $this->assertSame( $order , $this->medias->firstAsked()[ Arango::SORT ] ?? null ) ;
        }
    }

    public function testASearchOrASortThatCannotBeReadIsRefused() :void
    {
        $token = $this->tokenOf( $this->link() ) ;

        $refused =
        [
            [ 'search' , str_repeat( 'é' , 101 )  ] ,
            [ 'search' , "\xFF"                   ] ,
            [ 'search' , [ 'deck' ]               ] ,
            [ 'sort'   , 'contentSize'            ] ,
            [ 'sort'   , 'type'                   ] ,
            [ 'sort'   , '--name'                 ] ,
            [ 'sort'   , 'name,created'           ] ,
            [ 'sort'   , [ 'name' ]               ] ,
        ] ;

        foreach ( $refused as [ $name , $value ] )
        {
            $response = $this->ask( 'list' , [ 'token' => $token ] , [ $name => $value ] ) ;

            $this->assertSame( [ 422 , $name ] , [ $response->getStatusCode() , self::json( $response )[ 'reason' ] ?? null ] ) ;
        }

        $this->assertSame( 200 , $this->ask( 'list' , [ 'token' => $token ] , [ 'search' => str_repeat( 'é' , 100 ) ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'list' , [ 'token' => 'unknown' ] , [ 'sort' => 'contentSize' ] )->getStatusCode() , 'a dead link tells nothing more' ) ;
    }

    public function testASearchIsNotKeptInTheJournal() :void
    {
        $token = $this->tokenOf( $this->link() ) ;
        $lines = count( $this->journal->lines ) ;

        $this->ask( 'list' , [ 'token' => $token ] , [ 'search' => 'deck' ] ) ;

        $this->assertCount( $lines , $this->journal->lines ) ;
    }

    public function testAFileOfTheFolderIsReadAndNoOther() :void
    {
        $token = $this->tokenOf( $this->link() ) ;

        $this->assertSame( 200 , $this->ask( 'content' , [ 'token' => $token , 'id' => '100042' ] )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->ask( 'content' , [ 'token' => $token , 'id' => '100046' ] )->getStatusCode() , 'in a folder below' ) ;

        foreach ( [ '100043' , '100048' , '100049' , '999' , '' ] as $key )
        {
            $this->assertSame( 404 , $this->ask( 'content' , [ 'token' => $token , 'id' => $key ] )->getStatusCode() , $key ) ;
        }

        $media = $this->tokenOf( $this->link( 'media' , '100042' ) ) ;

        $this->assertSame( 200 , $this->ask( 'content' , [ 'token' => $media , 'id' => '100042' ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'content' , [ 'token' => $media , 'id' => '100046' ] )->getStatusCode() , 'a link to a file opens that file' ) ;
    }

    public function testAnImageIsReadThroughItsLargestCopy() :void
    {
        $token = $this->tokenOf( $this->link() ) ;
        $args  = [ 'token' => $token , 'id' => '100042' ] ;
        $size  = static function( Response $response ) :array
        {
            $image = new Imagick() ;
            $image->readImageBlob( (string) $response->getBody() ) ;

            return [ $image->getImageWidth() , $image->getImageHeight() ] ;
        } ;

        $this->assertSame( [ 30 , 15 ] , $size( $this->ask( 'content' , $args , copies : true ) ) , 'never the original' ) ;
        $this->assertSame( [ 10 , 5  ] , $size( $this->ask( 'content' , $args , [ 'size' => 'thumb' ] , copies : true ) ) ) ;
        $this->assertSame( [ 40 , 20 ] , $size( $this->ask( 'content' , $args ) ) , 'a catalogue that makes none' ) ;
        $this->assertSame( 422 , $this->ask( 'content' , $args , [ 'size' => 'huge' ] , copies : true )->getStatusCode() ) ;
    }

    public function testTheSizeOfAnImageIsThatOfTheCopySent() :void
    {
        $token = $this->tokenOf( $this->link() ) ;
        $sizes = function( bool $copies ) use ( $token ) :array
        {
            $page = self::json( $this->ask( 'list' , [ 'token' => $token ] , copies : $copies ) )[ 'result' ] ?? [] ;

            return array_column( is_array( $page ) ? $page : [] , 'contentSize' , '_key' ) ;
        } ;

        $original = filesize( $this->directory . '/deck.png' ) ;
        $before   = $sizes( true ) ;

        $this->assertSame( [ '100042' => null , '100047' => $original ] , $before , 'no copy made yet ; a drawing keeps its recorded size' ) ;
        $this->assertSame( [] , glob( $this->directory . '/copies/*' ) , 'nothing made to be weighed' ) ;

        $sent = strlen( (string) $this->ask( 'content' , [ 'token' => $token , 'id' => '100042' ] , copies : true )->getBody() ) ;

        $after = $sizes( true ) ;

        $this->assertGreaterThan( 0 , $sent ) ;
        $this->assertSame( $sent , $after[ '100042' ] ?? null , 'the copy sent, once made' ) ;
        $this->assertSame( $original , $sizes( false )[ '100042' ] ?? null , 'a catalogue that makes none sends its original' ) ;

        $media  = $this->tokenOf( $this->link( 'media' , '100042' ) ) ;
        $served = self::served( $this->ask( 'get' , [ 'token' => $media ] , copies : true ) )[ 'media' ] ?? null ;

        $this->assertIsArray( $served ) ;
        $this->assertSame( $sent , $served[ 'contentSize' ] ?? null , 'a link to the image itself' ) ;
    }

    public function testADownloadIsCountedOnceAndSaved() :void
    {
        $token = $this->tokenOf( $this->link() ) ;
        $args  = [ 'token' => $token , 'id' => '100042' ] ;

        $this->assertStringStartsWith( 'inline' , $this->ask( 'content' , $args )->getHeaderLine( 'Content-Disposition' ) ) ;
        $this->assertSame( 0 , $this->records->links[ '9001' ][ 'downloads' ] ?? null , 'seen, not downloaded' ) ;

        $this->assertStringStartsWith( 'attachment' , $this->ask( 'content' , $args , [ 'download' => '1' ] )->getHeaderLine( 'Content-Disposition' ) ) ;
        $this->assertSame( 206 , $this->ask( 'content' , $args , [ 'download' => '1' ] , headers : [ 'Range' => 'bytes=10-20' ] )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->records->links[ '9001' ][ 'downloads' ] ?? null , 'the piece that follows does not count' ) ;

        $this->assertStringStartsWith( 'attachment' , $this->ask( 'content' , [ 'token' => $token , 'id' => '100047' ] )->getHeaderLine( 'Content-Disposition' ) , 'a drawing is always saved' ) ;
    }

    public function testADownloadIsSentAgainToWhoHoldsItAndTellsTheBytesOfTheWholeFile() :void
    {
        $args  = [ 'token' => $this->tokenOf( $this->link() ) , 'id' => '100042' ] ;
        $whole = $this->ask( 'content' , $args , [ 'download' => '1' ] ) ;
        $bytes = (int) $whole->getHeaderLine( 'Content-Length' ) ;
        $held  = [ 'If-None-Match' => $whole->getHeaderLine( 'ETag' ) ] ;

        $this->assertSame( 304 , $this->ask( 'content' , $args , headers : $held )->getStatusCode() , 'seen : the cache is kept' ) ;
        $again = $this->ask( 'content' , $args , [ 'download' => '1' ] , headers : $held ) ;

        $this->assertSame( [ 200 , '' ] , [ $again->getStatusCode() , $again->getHeaderLine( 'ETag' ) ] , 'downloaded : sent again, without the ETag a cache would answer 304 with' ) ;
        $this->assertNotSame( '' , $held[ 'If-None-Match' ] , 'a download asked without it keeps its ETag, to go on after a cut' ) ;

        $first = $this->ask( 'content' , $args , [ 'download' => '1' ] , headers : [ 'Range' => 'bytes=0-4' ] ) ;

        $this->assertSame( [ 206 , '5' , 'bytes 0-4/' . $bytes ] , [ $first->getStatusCode() , $first->getHeaderLine( 'Content-Length' ) , $first->getHeaderLine( 'Content-Range' ) ] ) ;
        $this->assertSame( 206 , $this->ask( 'content' , $args , [ 'download' => '1' ] , headers : [ 'Range' => 'bytes=5-' ] )->getStatusCode() ) ;

        $lines = array_values( array_filter( $this->journal->lines , static fn( array $line ) :bool => $line[ 'additionalType' ] === 'fileDownloaded' ) ) ;

        $this->assertGreaterThan( 5 , $bytes ) ;
        $this->assertSame( [ $bytes , $bytes , $bytes ] , array_column( $lines , 'bytes' ) , 'the whole file, the first piece too ; the one that follows writes nothing' ) ;
        $this->assertSame( 3 , $this->records->links[ '9001' ][ 'downloads' ] ?? null ) ;
    }

    public function testALinkThatLetsSeeOnlyGivesNoFileToSave() :void
    {
        $token  = $this->tokenOf( $this->link( fields : [ 'canDownload' => false ] ) ) ;
        $image  = [ 'token' => $token , 'id' => '100042' ] ;
        $page   = self::json( $this->ask( 'list' , [ 'token' => $token ] , copies : true ) ) ;
        $denied =
        [
            $this->ask( 'content' , $image , [ 'download' => '1' ] ) ,
            $this->ask( 'content' , $image , [ 'download' => '1' , 'size' => 'thumb' ] , copies : true ) ,
            $this->ask( 'content' , [ 'token' => $token , 'id' => '100047' ] ) ,
            $this->ask( 'archive' , [ 'token' => $token ] ) ,
        ] ;

        foreach ( $denied as $response )
        {
            $this->assertSame( [ 403 , 'viewOnly' ] , [ $response->getStatusCode() , self::json( $response )[ 'reason' ] ?? null ] ) ;
        }

        $this->assertStringStartsWith( 'inline' , $this->ask( 'content' , $image )->getHeaderLine( 'Content-Disposition' ) ) ;
        $this->assertSame( [ 'deck.png' => true , 'plan.svg' => false ] , array_column( (array) ( $page[ 'result' ] ?? [] ) , 'viewable' , 'name' ) , 'a drawing can only be saved' ) ;
        $this->assertArrayHasKey( 'archive' , $page ) ;
        $this->assertNull( $page[ 'archive' ] ) ;
        $this->assertFalse( self::served( $this->ask( 'get' , [ 'token' => $token ] ) )[ 'canDownload' ] ?? null ) ;
    }

    /**
     * The page reads a text by its address, and shows it itself ; a browser that opens this address saves it. A page and an
     * archive are not read.
     */
    public function testALinkThatLetsSeeOnlyGivesATextToItsPage() :void
    {
        $token    = $this->tokenOf( $this->link( fields : [ 'canDownload' => false ] ) ) ;
        $viewable = [] ;

        foreach ( [ 'text/plain' , 'text/markdown' , 'text/csv' , 'application/json' , 'text/html' , 'application/zip' ] as $mimeType )
        {
            $this->medias->documents[ '100042' ][ 'encodingFormat' ] = $mimeType ;

            $media    = [ 'token' => $token , 'id' => '100042' ] ;
            $response = $this->ask( 'content' , $media ) ;

            $viewable[ $mimeType ] = [ $response->getStatusCode() , strstr( $response->getHeaderLine( 'Content-Disposition' ) , ';' , true ) ] ;

            $this->assertSame( 403 , $this->ask( 'content' , $media , [ 'download' => '1' ] )->getStatusCode() , 'never as a download' ) ;

            $page = array_column( (array) ( self::json( $this->ask( 'list' , [ 'token' => $token ] ) )[ 'result' ] ?? [] ) , 'viewable' , '_key' ) ;

            $this->assertSame( $response->getStatusCode() === 200 , $page[ '100042' ] ?? null , $mimeType ) ;
        }

        $this->assertSame
        (
            [
                'text/plain'       => [ 200 , 'attachment' ] ,
                'text/markdown'    => [ 200 , 'attachment' ] ,
                'text/csv'         => [ 200 , 'attachment' ] ,
                'application/json' => [ 200 , 'attachment' ] ,
                'text/html'        => [ 403 , false        ] ,
                'application/zip'  => [ 403 , false        ] ,
            ] ,
            $viewable
        ) ;
    }

    public function testACatalogueThatLetsNoDownloadMakesEveryLinkLetSee() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'maxDownloads' => 2 ] ) ) ;
        $image = [ 'token' => $token , 'id' => '100042' ] ;

        $this->secure( new MediaSecurity( [ 'link' ] , canDownload : false ) ) ;

        $page = self::json( $this->ask( 'list' , [ 'token' => $token ] ) ) ;

        $this->assertArrayHasKey( 'archive' , $page ) ;
        $this->assertNull( $page[ 'archive' ] , 'no archive' ) ;

        $served = self::served( $this->ask( 'get' , [ 'token' => $token ] ) ) ;

        $this->assertFalse( $served[ 'canDownload' ] ?? null ) ;
        $this->assertArrayHasKey( 'downloadsLeft' , $served ) ;
        $this->assertNull( $served[ 'downloadsLeft' ] , 'nor told its downloads' ) ;

        foreach ( [ $this->ask( 'content' , $image , [ 'download' => '1' ] ) , $this->ask( 'archive' , [ 'token' => $token ] ) ] as $response )
        {
            $this->assertSame( [ 403 , 'viewOnly' ] , [ $response->getStatusCode() , self::json( $response )[ 'reason' ] ?? null ] ) ;
        }

        $this->assertStringStartsWith( 'inline' , $this->ask( 'content' , $image )->getHeaderLine( 'Content-Disposition' ) , 'it is still seen' ) ;
    }

    public function testACappedLinkGivesAFileAsADownloadOnly() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'maxDownloads' => 2 ] ) ) ;
        $image = [ 'token' => $token , 'id' => '100042' ] ;
        $page  = self::json( $this->ask( 'list' , [ 'token' => $token ] , copies : true ) )[ 'result' ] ?? null ;

        $this->assertIsArray( $page ) ;
        $this->assertIsArray( $page[ 0 ] ?? null ) ;
        $this->assertFalse( $page[ 0 ][ 'viewable' ] ?? null ) ;
        $this->assertSame( [ 'thumb' , 'medium' ] , array_column( (array) ( $page[ 0 ][ 'thumbnail' ] ?? [] ) , 'name' ) , 'the largest one is downloaded' ) ;
        $this->assertSame( 200 , $this->ask( 'content' , $image , [ 'size' => 'medium' ] , copies : true )->getStatusCode() ) ;

        foreach ( [ [ [] , true ] , [ [ 'size' => 'large' ] , true ] , [ [] , false ] , [ [ 'size' => 'thumb' ] , false ] ] as [ $query , $copies ] )
        {
            $response = $this->ask( 'content' , $image , $query , copies : $copies ) ;

            $this->assertSame( [ 403 , 'downloadOnly' ] , [ $response->getStatusCode() , self::json( $response )[ 'reason' ] ?? null ] ) ;
        }

        $this->assertSame( 0 , $this->records->links[ '9001' ][ 'downloads' ] ?? null ) ;
    }

    public function testADownloadOfACappedLinkIsWholeAndCounted() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'maxDownloads' => 2 ] ) ) ;
        $image = [ 'token' => $token , 'id' => '100042' ] ;
        $whole = $this->ask( 'content' , $image , [ 'download' => '1' ] , headers : [ 'Range' => 'bytes=1-' ] ) ;
        $etag  = $whole->getHeaderLine( 'ETag' ) ;

        $this->assertSame( [ 200 , 'none' ] , [ $whole->getStatusCode() , $whole->getHeaderLine( 'Accept-Ranges' ) ] , 'never all but the first byte' ) ;
        $this->assertSame( 1 , self::served( $this->ask( 'get' , [ 'token' => $token ] ) )[ 'downloadsLeft' ] ?? null ) ;

        $this->assertSame( 422 , $this->ask( 'content' , $image , [ 'download' => '1' , 'size' => 'huge' ] , copies : true )->getStatusCode() ) ;
        $this->assertSame( 1 , $this->records->links[ '9001' ][ 'downloads' ] ?? null , 'what is not sent is given back' ) ;

        $this->assertSame( 200 , $this->ask( 'content' , $image , [ 'download' => '1' ] , headers : [ 'If-None-Match' => $etag ] )->getStatusCode() , 'sent again, and counted' ) ;
        $this->assertSame( 404 , $this->ask( 'content' , $image , [ 'download' => '1' ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'get' , [ 'token' => $token ] )->getStatusCode() , 'the link opens nothing any longer' ) ;
    }

    /**
     * Gives the media `100042` another type, and the picture of `100046` to show it.
     */
    private function pictured( string $mimeType ) :void
    {
        $picture = $this->medias->documents[ '100046' ] ;

        $this->medias->documents[ '100042' ] =
        [
            ...$this->medias->documents[ '100047' ] ,
            'name'           => 'quote' ,
            'encodingFormat' => $mimeType ,
            'companions'     => [ [ 'role' => 'thumbnail' , 'sha256' => $picture[ 'sha256' ] , 'encodingFormat' => 'image/png' , 'width' => 40 , 'height' => 20 ] ] ,
        ] ;
    }

    /**
     * The names of the copies of the media `100042`, and whether the page shows it.
     *
     * @return array{list<mixed>, mixed}
     */
    private function shownOf( string $token ) :array
    {
        $page  = self::json( $this->ask( 'list' , [ 'token' => $token ] , copies : true ) )[ 'result' ] ?? null ;
        $media = array_column( is_array( $page ) ? $page : [] , null , '_key' )[ '100042' ] ?? null ;

        $this->assertIsArray( $media ) ;
        $this->assertArrayNotHasKey( 'companions' , $media ) ;
        $this->assertNull( $media[ 'width' ] , 'the size of the picture is not that of the file' ) ;

        return [ array_column( (array) $media[ 'thumbnail' ] , 'name' ) , $media[ 'viewable' ] ] ;
    }

    public function testAFileThatIsNotAnImageIsShownByItsPictureAndSentItself() :void
    {
        $this->pictured( 'application/pdf' ) ;

        $token = $this->tokenOf( $this->link() ) ;
        $media = [ 'token' => $token , 'id' => '100042' ] ;
        $file  = $this->ask( 'content' , $media , copies : true ) ;
        $body  = (string) file_get_contents( $this->directory . '/plan.svg' ) ;

        $this->assertSame( [ [ 'thumb' , 'large' , 'medium' ] , true ] , $this->shownOf( $token ) ) ;
        $this->assertSame( [ 'application/pdf' , $body ] , [ $file->getHeaderLine( 'Content-Type' ) , (string) $file->getBody() ] ) ;
        $this->assertSame( 'image/webp' , $this->ask( 'content' , $media , [ 'size' => 'large' ] , copies : true )->getHeaderLine( 'Content-Type' ) ) ;

        $this->namesIn( (string) $this->ask( 'archive' , [ 'token' => $token ] , copies : true )->getBody() , $files ) ;

        $this->assertIsArray( $files ) ;
        $this->assertContains( $body , $files , 'the archive holds the file, not its picture' ) ;
        $this->assertArrayNotHasKey( 'quote.webp' , $files ) ;
    }

    public function testALinkThatLetsSeeOnlyShowsThePictureOfAFileItDoesNotGive() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'canDownload' => false ] ) ) ;
        $media = [ 'token' => $token , 'id' => '100042' ] ;

        foreach ( [ 'application/zip' , 'image/svg+xml' ] as $mimeType )
        {
            $this->pictured( $mimeType ) ;

            $copy = $this->ask( 'content' , $media , [ 'size' => 'large' ] , copies : true ) ;

            $this->assertSame( [ [ 'thumb' , 'large' , 'medium' ] , false ] , $this->shownOf( $token ) , $mimeType ) ;
            $this->assertSame( 200 , $copy->getStatusCode() , $mimeType ) ;
            $this->assertStringStartsWith( 'inline' , $copy->getHeaderLine( 'Content-Disposition' ) , $mimeType ) ;
            $this->assertSame( 403 , $this->ask( 'content' , $media , copies : true )->getStatusCode() , $mimeType ) ;
            $this->assertSame( 403 , $this->ask( 'content' , $media , [ 'size' => 'large' , 'download' => '1' ] , copies : true )->getStatusCode() , $mimeType ) ;
            $this->assertSame( 403 , $this->ask( 'content' , $media , [ 'size' => 'large' ] )->getStatusCode() , 'a catalogue that makes no copies' ) ;
        }
    }

    public function testACappedLinkShowsTheSmallCopiesOfAPictureOnly() :void
    {
        $this->pictured( 'application/pdf' ) ;

        $token = $this->tokenOf( $this->link( fields : [ 'maxDownloads' => 2 ] ) ) ;
        $media = [ 'token' => $token , 'id' => '100042' ] ;

        $this->assertSame( [ [ 'thumb' , 'medium' ] , false ] , $this->shownOf( $token ) ) ;
        $this->assertSame( 200 , $this->ask( 'content' , $media , [ 'size' => 'medium' ] , copies : true )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->ask( 'content' , $media , [ 'size' => 'large' ] , copies : true )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->ask( 'content' , $media , copies : true )->getStatusCode() ) ;
        $this->assertSame( 'application/pdf' , $this->ask( 'content' , $media , [ 'download' => '1' ] , copies : true )->getHeaderLine( 'Content-Type' ) ) ;
    }

    /**
     * A PDF has no size of its own : the widest copy, here a low banner, is not the one that shows the most.
     */
    public function testTheCopyACappedLinkKeepsBackIsTheLargestOfThePicture() :void
    {
        $this->pictured( 'application/pdf' ) ;

        $sizes = [ new MediaSize( 'banner' , 30 , 2 , ImageFit::COVER ) , new MediaSize( 'medium' , 20 ) ] ;

        $this->catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , sizes : $sizes , security : new MediaSecurity( [ 'link' ] ) ) ] ) ;

        $media = [ 'token' => $this->tokenOf( $this->link( fields : [ 'maxDownloads' => 2 ] ) ) , 'id' => '100042' ] ;

        $this->assertSame( 200 , $this->ask( 'content' , $media , [ 'size' => 'banner' ] )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->ask( 'content' , $media , [ 'size' => 'medium' ] )->getStatusCode() ) ;
    }

    /**
     * Makes of the media `100042` a video with French subtitles.
     */
    private function subtitled( string $mimeType = FileMimeType::MP4 ) :void
    {
        $file   = $this->directory . '/french.vtt' ;
        $sha256 = hash( 'sha256' , self::SUBTITLES ) ;

        file_put_contents( $file , self::SUBTITLES ) ;

        new DiskStorage( $this->directory . '/storage' )->put( $sha256 , $file ) ;

        $companion = new MediaCompanion( MediaCompanionRole::SUBTITLE , $sha256 , FileMimeType::VTT , inLanguage : 'fr' , name : 'Français' ) ;

        $this->medias->documents[ '100042' ] =
        [
            ...$this->medias->documents[ '100047' ] ,
            Schema::NAME            => 'visit.mp4' ,
            Schema::ENCODING_FORMAT => $mimeType ,
            MediaProp::COMPANIONS   => [ $companion->toArray() ] ,
        ] ;
    }

    /**
     * The languages of the subtitles the page of a link gives for the media `100042`, by their addresses.
     *
     * @return array<mixed>
     */
    private function subtitlesOf( string $token ) :array
    {
        $page  = self::json( $this->ask( 'list' , [ MediaShareLinkField::TOKEN => $token ] ) )[ Output::RESULT ] ?? null ;
        $media = array_column( is_array( $page ) ? $page : [] , null , Schema::_KEY )[ '100042' ] ?? null ;

        $this->assertIsArray( $media ) ;
        $this->assertArrayNotHasKey( MediaProp::COMPANIONS , $media ) ;
        $this->assertIsArray( $media[ MediaProp::SUBTITLES ] ?? null ) ;

        return array_column( $media[ MediaProp::SUBTITLES ] , Schema::IN_LANGUAGE , Schema::CONTENT_URL ) ;
    }

    public function testTheVisitorReadsTheSubtitlesOfAVideoAndNothingIsCounted() :void
    {
        $this->subtitled() ;

        foreach ( [ [] , [ MediaShareLinkField::CAN_DOWNLOAD => false ] ] as $fields )
        {
            $token   = $this->tokenOf( $this->link( fields : $fields ) ) ;
            $version = substr( hash( 'sha256' , self::SUBTITLES ) , 0 , 16 ) ;
            $address = 'https://api.example.org/links/' . $token . '/medias/100042/content?subtitle=fr&v=' . $version ;

            $this->assertSame( [ $address => 'fr' ] , $this->subtitlesOf( $token ) ) ;

            // With their version too, they are checked again on every reading : a link removed opens nothing at once.
            foreach ( [ [] , [ MediaQuery::VERSION => $version ] , [ MediaSharePublicController::DOWNLOAD => '1' ] , [ MediaQuery::SIZE => 'large' ] ] as $query )
            {
                $response = $this->ask( MediaSharePublicController::CONTENT , [ MediaShareLinkField::TOKEN => $token , Schema::ID => '100042' ] , [ ...$query , MediaQuery::SUBTITLE => 'fr' ] ) ;

                $this->assertSame( [ HttpStatusCode::OK , FileMimeType::VTT , self::SUBTITLES ] , [ $response->getStatusCode() , $response->getHeaderLine( HttpHeader::CONTENT_TYPE ) , (string) $response->getBody() ] ) ;
            }

            $this->assertSame( HttpStatusCode::NOT_FOUND , $this->ask( MediaSharePublicController::CONTENT , [ MediaShareLinkField::TOKEN => $token , Schema::ID => '100042' ] , [ MediaQuery::SUBTITLE => 'en' ] )->getStatusCode() ) ;
        }

        $this->assertSame( [] , array_filter( array_column( $this->records->links , MediaShareLinkField::DOWNLOADS ) ) ) ;
        $this->assertCount( 0 , $this->journal->lines ) ;
    }

    public function testTheSubtitlesOfAVideoTheLinkDoesNotShowAreNotGiven() :void
    {
        $refused = function( string $field , mixed $value ) :array
        {
            $token    = $this->tokenOf( $this->link( fields : [ $field => $value ] ) ) ;
            $response = $this->ask( MediaSharePublicController::CONTENT , [ MediaShareLinkField::TOKEN => $token , Schema::ID => '100042' ] , [ MediaQuery::SUBTITLE => 'fr' ] ) ;

            return [ $this->subtitlesOf( $token ) , $response->getStatusCode() , self::json( $response )[ Output::REASON ] ?? null ] ;
        } ;

        $this->subtitled() ;

        $this->assertSame( [ [] , HttpStatusCode::FORBIDDEN , MediaShareRefusal::DOWNLOAD_ONLY ] , $refused( MediaShareLinkField::MAX_DOWNLOADS , 2 ) , 'the video is downloaded, not played' ) ;

        $this->subtitled( FileMimeType::ZIP ) ;

        $this->assertSame( [ [] , HttpStatusCode::FORBIDDEN , MediaShareRefusal::VIEW_ONLY ] , $refused( MediaShareLinkField::CAN_DOWNLOAD , false ) , 'a file the page does not show' ) ;
        $this->assertCount( 0 , $this->journal->lines ) ;
    }

    public function testTheSubtitlesAreAskedWithThePassOfTheLinkAndInItsFolder() :void
    {
        $this->subtitled() ;

        $this->medias->documents[ '100049' ] = [ ...$this->medias->documents[ '100042' ] , ...array_intersect_key( $this->medias->documents[ '100049' ] , [ MediaProp::ANCESTORS => true , Schema::IS_PART_OF => true ] ) ] ;

        $query  = [ MediaQuery::SUBTITLE => 'fr' ] ;
        $locked = $this->tokenOf( $this->link( fields : [ MediaShareLinkField::PASSWORD => 'a long enough password' ] ) ) ;
        $open   = $this->tokenOf( $this->link() ) ;

        $this->assertSame( HttpStatusCode::UNAUTHORIZED , $this->ask( MediaSharePublicController::CONTENT , [ MediaShareLinkField::TOKEN => $locked , Schema::ID => '100042' ] , $query )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->ask( MediaSharePublicController::CONTENT , [ MediaShareLinkField::TOKEN => $open , Schema::ID => '100049' ] , $query )->getStatusCode() , 'a video that lies elsewhere' ) ;
    }

    public function testTheSubtitlesAreNotInAnArchive() :void
    {
        $this->subtitled() ;

        $archive = $this->ask( 'archive' , [ MediaShareLinkField::TOKEN => $this->tokenOf( $this->link() ) ] ) ;

        $this->assertSame( [ 'Oak/oak.png' , 'plan.svg' , 'visit.mp4' ] , $this->namesIn( (string) $archive->getBody() ) ) ;
    }

    public function testTheWholeFolderIsDownloadedInAnArchive() :void
    {
        $this->medias->documents[ '100050' ] = [ ...$this->medias->documents[ '100042' ] , 'name' => 'DECK.png' ] ;

        $token    = $this->tokenOf( $this->link() ) ;
        $response = $this->ask( 'archive' , [ 'token' => $token ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( 'application/zip' , $response->getHeaderLine( 'Content-Type' ) ) ;
        $this->assertStringStartsWith( 'attachment; filename="Decks.zip"' , $response->getHeaderLine( 'Content-Disposition' ) ) ;

        $body  = (string) $response->getBody() ;
        $names = $this->namesIn( $body ) ;

        $this->assertSame( (string) strlen( $body ) , $response->getHeaderLine( 'Content-Length' ) , 'its size is told when every file has one' ) ;
        $this->assertSame( [ 'DECK.png' , 'Oak/oak.png' , 'deck (2).png' , 'plan.svg' ] , $names , 'neither the closed folder, nor the trash, nor what lies elsewhere' ) ;
        $this->assertSame( 1 , $this->records->links[ '9001' ][ 'downloads' ] ?? null , 'one, whatever it holds' ) ;

        $oak = $this->ask( 'archive' , [ 'token' => $token ] , [ 'folder' => '210' ] ) ;

        $this->assertSame( [ 'oak.png' ] , $this->namesIn( (string) $oak->getBody() ) ) ;
        $this->assertStringContainsString( '"Oak.zip"' , $oak->getHeaderLine( 'Content-Disposition' ) ) ;
    }

    public function testTheImagesOfAnArchiveAreTheirLargestCopies() :void
    {
        $token    = $this->tokenOf( $this->link() ) ;
        $response = $this->ask( 'archive' , [ 'token' => $token ] , [ 'folder' => '210' ] , copies : true ) ;

        $this->assertSame( '' , $response->getHeaderLine( 'Content-Length' ) , 'a copy is made when its turn comes' ) ;
        $this->assertSame( [ 'oak.webp' ] , $this->namesIn( (string) $response->getBody() , $files ) ) ;

        $image = new Imagick() ;
        $image->readImageBlob( $files[ 'oak.webp' ] ?? '' ) ;

        $this->assertSame( [ 30 , 15 ] , [ $image->getImageWidth() , $image->getImageHeight() ] , 'never the original' ) ;
    }

    public function testWhatAnArchiveCannotGiveIsSaidBeforehand() :void
    {
        $token = $this->tokenOf( $this->link() ) ;
        $file  = $this->tokenOf( $this->link( 'media' , '100042' ) ) ;

        $this->assertSame( [ 3 , true  ] , self::measured( $this->ask( 'list' , [ 'token' => $token ] ) ) , 'at any depth' ) ;
        $this->assertSame( [ 3 , false ] , self::measured( $this->ask( 'list' , [ 'token' => $token ] , maxFiles : 2 ) ) ) ;

        $large = $this->ask( 'archive' , [ 'token' => $token ] , maxFiles : 2 ) ;

        $this->assertSame( [ 413 , 'archiveTooLarge' ] , [ $large->getStatusCode() , self::json( $large )[ 'reason' ] ?? null ] ) ;
        $this->assertSame( 404 , $this->ask( 'archive' , [ 'token' => $file ] )->getStatusCode() , 'a link to a file' ) ;

        foreach ( [ '220' , '230' , '100' , '999' ] as $folder )
        {
            $this->assertSame( 404 , $this->ask( 'archive' , [ 'token' => $token ] , [ 'folder' => $folder ] )->getStatusCode() , $folder ) ;
        }

        unset( $this->medias->documents[ '100046' ] ) ;

        $this->assertSame( 404 , $this->ask( 'archive' , [ 'token' => $token ] , [ 'folder' => '210' ] )->getStatusCode() , 'an empty folder' ) ;
        $this->assertSame( 0 , $this->records->links[ '9001' ][ 'downloads' ] ?? null ) ;
    }

    public function testAStorageThatCannotBeReadAnswersForNow() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'maxDownloads' => 1 ] ) ) ;
        $image = [ 'token' => $token , 'id' => '100042' ] ;

        $this->storages = new Storages( unreadable : [ 'disk' => 'The storage "disk" names a driver it does not know : "cloud".' ] ) ;

        $this->assertSame( 503 , $this->ask( 'archive' , [ 'token' => $token ] )->getStatusCode() ) ;
        $this->assertSame( 503 , $this->ask( 'content' , $image , [ 'download' => '1' ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->records->links[ '9001' ][ 'downloads' ] ?? null , 'neither is counted' ) ;
    }

    public function testAnArchiveThatCannotStartIsNotCounted() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'maxDownloads' => 1 ] ) ) ;

        $this->medias->documents[ '100046' ][ 'sha256' ] = str_repeat( 'a' , 64 ) ;

        $this->assertSame( 500 , $this->ask( 'archive' , [ 'token' => $token ] )->getStatusCode() , 'a file missing on the disk' ) ;

        $broken = $this->directory . '/broken.png' ;

        file_put_contents( $broken , 'no image' ) ;

        $sha256 = (string) hash_file( 'sha256' , $broken ) ;

        $this->storages->get( 'disk' )?->put( $sha256 , $broken ) ;
        $this->medias->documents[ '100046' ][ 'sha256' ] = $sha256 ;

        $this->assertSame( 500 , $this->ask( 'archive' , [ 'token' => $token ] , [ 'folder' => '210' ] , copies : true )->getStatusCode() , 'its copy cannot be made' ) ;
        $this->assertSame( 0 , $this->records->links[ '9001' ][ 'downloads' ] ?? null ) ;

        $this->assertSame( 200 , $this->ask( 'archive' , [ 'token' => $token ] , [ 'folder' => '210' ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'archive' , [ 'token' => $token ] )->getStatusCode() , 'the only one is taken' ) ;
    }

    public function testALinkWithAPasswordTellsNothingBeforeIt() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'password' => 'oak-and-pine' ] ) ) ;

        $this->assertSame( [ 'passwordRequired' => true ] , self::served( $this->ask( 'get' , [ 'token' => $token ] ) ) ) ;
        $this->assertSame( 401 , $this->ask( 'list' , [ 'token' => $token ] )->getStatusCode() ) ;
        $this->assertSame( 401 , $this->ask( 'content' , [ 'token' => $token , 'id' => '100042' ] )->getStatusCode() ) ;
        $this->assertSame( 401 , $this->ask( 'content' , [ 'token' => $token , 'id' => '999' ] )->getStatusCode() , 'nor which files there are' ) ;
        $this->assertSame( 422 , $this->ask( 'open' , [ 'token' => $token ] , body : [] )->getStatusCode() ) ;
        $this->assertSame( 401 , $this->ask( 'open' , [ 'token' => $token ] , body : [ 'password' => 'pine-and-oak' ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->records->links[ '9001' ][ 'opened' ] ?? null ) ;
    }

    public function testThePasswordGivesAPassThatOpensThisLinkOnly() :void
    {
        $token  = $this->tokenOf( $this->link( fields : [ 'password' => 'oak-and-pine' ] ) ) ;
        $other  = $this->tokenOf( $this->link( fields : [ 'password' => 'oak-and-pine' ] ) ) ;
        $opened = $this->ask( 'open' , [ 'token' => $token ] , body : [ 'password' => 'oak-and-pine' ] ) ;
        $pass   = self::served( $opened )[ 'pass' ] ?? null ;

        $this->assertSame( 200 , $opened->getStatusCode() ) ;
        $this->assertIsString( $pass ) ;
        $this->assertSame( 1 , $this->records->links[ '9001' ][ 'opened' ] ?? null ) ;

        $headers = [ 'X-Share-Pass' => $pass ] ;

        $this->assertSame( 200 , $this->ask( 'list' , [ 'token' => $token ] , headers : $headers )->getStatusCode() ) ;
        $this->assertFalse( self::served( $this->ask( 'get' , [ 'token' => $token ] , headers : $headers ) )[ 'passwordRequired' ] ?? null ) ;
        $this->assertSame( 401 , $this->ask( 'list' , [ 'token' => $other ] , headers : $headers )->getStatusCode() , 'the pass of another link' ) ;

        $this->now = '2027-01-12T16:00:00Z' ;

        $this->assertSame( 401 , $this->ask( 'list' , [ 'token' => $token ] , headers : $headers )->getStatusCode() , 'eight hours later' ) ;
    }

    public function testTooManyWrongPasswordsCloseTheEntry() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'password' => 'oak-and-pine' ] ) ) ;
        $right = [ 'password' => 'oak-and-pine' ] ;
        $wrong = [ 'password' => 'pine-and-oak' ] ;

        $this->assertSame( 200 , $this->ask( 'open' , [ 'token' => $token ] , body : $right )->getStatusCode() ) ;

        for ( $i = 0 ; $i < 3 ; $i++ )
        {
            $this->assertSame( 401 , $this->ask( 'open' , [ 'token' => $token ] , body : $wrong )->getStatusCode() ) ;
        }

        $closed = $this->ask( 'open' , [ 'token' => $token ] , body : $right ) ;

        $this->assertSame( 429 , $closed->getStatusCode() , 'even the right one' ) ;
        $this->assertGreaterThan( 0 , (int) $closed->getHeaderLine( 'Retry-After' ) ) ;
    }

    public function testEveryVisitOfALinkWithAPasswordIsKeptInTheJournal() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'password' => 'oak-and-pine' ] ) ) ;
        $right = [ 'password' => 'oak-and-pine' ] ;
        $wrong = [ 'password' => 'pine-and-oak' ] ;

        $this->ask( 'get' , [ 'token' => $token ] ) ;

        $this->assertCount( 0 , $this->journal->lines , 'nothing is opened before the password' ) ;

        $this->ask( 'open' , [ 'token' => $token ] , body : $wrong ) ;

        $pass    = self::served( $this->ask( 'open' , [ 'token' => $token ] , body : $right ) )[ 'pass' ] ?? '' ;
        $headers = [ 'X-Share-Pass' => is_string( $pass ) ? $pass : '' ] ;

        $this->ask( 'get' , [ 'token' => $token ] , headers : $headers ) ;
        $this->ask( 'content' , [ 'token' => $token , 'id' => '100046' ] , headers : $headers ) ;

        $file    = $this->ask( 'content' , [ 'token' => $token , 'id' => '100046' ] , [ 'download' => '1' ] , headers : $headers ) ;
        $archive = $this->ask( 'archive' , [ 'token' => $token ] , headers : $headers ) ;

        for ( $i = 0 ; $i < 5 ; $i++ )
        {
            $this->ask( 'open' , [ 'token' => $token ] , body : $wrong ) ;
        }

        $lines = array_values( $this->journal->lines ) ;

        $this->assertSame
        (
            [ 'passwordRefused' , 'linkOpened' , 'fileDownloaded' , 'archiveDownloaded' , 'passwordRefused' , 'passwordRefused' , 'visitorBlocked' ] ,
            array_column( $lines , 'additionalType' ) ,
            'seen and read again count nothing ; the first wrong one still counts ; the entry closed once'
        ) ;

        $this->assertSame( array_fill( 0 , 7 , '203.0.113.7' ) , array_column( $lines , 'ip' ) ) ;
        $this->assertSame( array_fill( 0 , 7 , '9001' ) , array_column( $lines , 'link' ) ) ;
        $this->assertSame( [ '100046' , '210' , [ '200' , '210' ] ] , [ $lines[ 2 ][ 'media' ] , $lines[ 2 ][ 'folder' ] , $lines[ 2 ][ 'ancestors' ] ] ) ;
        $this->assertSame( (int) $file->getHeaderLine( 'Content-Length' ) , $lines[ 2 ][ 'bytes' ] ) ;
        $this->assertSame( [ 3 , strlen( (string) $archive->getBody() ) , null , [ '100' , '200' ] ] , [ $lines[ 3 ][ 'files' ] , $lines[ 3 ][ 'bytes' ] , $lines[ 3 ][ 'media' ] , $lines[ 3 ][ 'ancestors' ] ] ) ;
        $this->assertSame( 3 , $lines[ 6 ][ 'attempts' ] ) ;
        $this->assertStringNotContainsString( $token , (string) json_encode( $lines ) , 'nor the token' ) ;
    }

    public function testALinkWithoutAPasswordIsOpenedWhenItIsRead() :void
    {
        $this->ask( 'get' , [ 'token' => $this->tokenOf( $this->link( 'media' , '100042' ) ) ] ) ;

        $line = array_values( $this->journal->lines )[ 0 ] ?? [] ;

        $this->assertSame( [ 'linkOpened' , '100042' , '200' , 'posters' ] , [ $line[ 'additionalType' ] ?? null , $line[ 'media' ] ?? null , $line[ 'folder' ] ?? null , $line[ 'catalogue' ] ?? null ] ) ;
    }

    public function testTheCodesOfAPersonalLinkAreKeptInTheJournal() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ) ;

        $this->ask( 'code' , [ 'token' => $token ] ) ;

        $code  = $this->lastCode() ;
        $wrong = $code === '000000' ? '000001' : '000000' ;

        $this->ask( 'open' , [ 'token' => $token ] , body : [ 'code' => $wrong ] ) ;
        $this->ask( 'open' , [ 'token' => $token ] , body : [ 'code' => $code ] ) ;

        $this->assertSame( [ 'codeSent' , 'codeRefused' , 'linkOpened' ] , array_column( array_values( $this->journal->lines ) , 'additionalType' ) ) ;
        $this->assertStringNotContainsString( 'jane.doe' , (string) json_encode( $this->journal->lines ) ) ;
    }

    public function testAPersonalLinkSaysWhereItsCodeGoesAndSendsNone() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ) ;

        $this->assertSame( [ 'codeRequired' => true , 'email' => 'j•••@example.org' ] , self::served( $this->ask( 'get' , [ 'token' => $token ] ) ) ) ;
        $this->assertSame( [] , $this->sent , 'reading the link sends nothing' ) ;

        $locked = $this->ask( 'list' , [ 'token' => $token ] ) ;

        $this->assertSame( [ 401 , 'code' ] , [ $locked->getStatusCode() , self::json( $locked )[ 'reason' ] ?? null ] ) ;
        $this->assertSame( 401 , $this->ask( 'content' , [ 'token' => $token , 'id' => '100042' ] )->getStatusCode() ) ;
        $this->assertSame( 401 , $this->ask( 'archive' , [ 'token' => $token ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( 'open' , [ 'token' => $token ] , body : [ 'password' => 'oak-and-pine' ] )->getStatusCode() ) ;
        $this->assertSame( 0 , $this->records->links[ '9001' ][ 'opened' ] ?? null ) ;
    }

    public function testTheCodeSentOpensThePersonalLinkOnce() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ) ;
        $asked = $this->ask( 'code' , [ 'token' => $token ] ) ;

        $this->assertSame( 200 , $asked->getStatusCode() ) ;
        $this->assertSame( [ 'email' => 'j•••@example.org' , 'ttl' => 900 , 'retryAfter' => 60 ] , self::served( $asked ) ) ;
        $this->assertCount( 1 , $this->sent ) ;

        $code  = $this->lastCode() ;
        $wrong = $code === '000000' ? '000001' : '000000' ;

        $this->assertStringNotContainsString( $code , (string) json_encode( $this->counters ) , 'the cache keeps no code' ) ;

        $refused = $this->ask( 'open' , [ 'token' => $token ] , body : [ 'code' => $wrong ] ) ;

        $this->assertSame( [ 401 , 'code' ] , [ $refused->getStatusCode() , self::json( $refused )[ 'reason' ] ?? null ] ) ;

        $opened = $this->ask( 'open' , [ 'token' => $token ] , body : [ 'code' => substr( $code , 0 , 3 ) . ' ' . substr( $code , 3 ) ] ) ;
        $served = self::served( $opened ) ;
        $pass   = $served[ 'pass' ] ?? null ;

        $this->assertSame( 200 , $opened->getStatusCode() ) ;
        $this->assertIsString( $pass ) ;
        $this->assertSame( [ false , false , 'folder' ] , [ $served[ 'passwordRequired' ] ?? null , $served[ 'codeRequired' ] ?? null , $served[ 'additionalType' ] ?? null ] ) ;
        $this->assertStringNotContainsString( 'jane.doe' , (string) $opened->getBody() ) ;
        $this->assertSame( 401 , $this->ask( 'open' , [ 'token' => $token ] , body : [ 'code' => $code ] )->getStatusCode() , 'used already' ) ;

        $headers = [ 'X-Share-Pass' => $pass ] ;

        $this->assertSame( 200 , $this->ask( 'list' , [ 'token' => $token ] , headers : $headers )->getStatusCode() ) ;
        $this->assertFalse( self::served( $this->ask( 'get' , [ 'token' => $token ] , headers : $headers ) )[ 'codeRequired' ] ?? null ) ;
        $this->assertSame( 1 , $this->records->links[ '9001' ][ 'opened' ] ?? null , 'the code accepted counts, reading again does not' ) ;

        $this->now = '2027-01-12T16:00:00Z' ;

        $this->assertSame( [ 'codeRequired' => true , 'email' => 'j•••@example.org' ] , self::served( $this->ask( 'get' , [ 'token' => $token ] , headers : $headers ) ) , 'eight hours later' ) ;
    }

    public function testCodesAreNotSentWithoutEnd() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ) ;

        $this->assertSame( 200 , $this->ask( 'code' , [ 'token' => $token ] )->getStatusCode() ) ;

        $again = $this->ask( 'code' , [ 'token' => $token ] ) ;

        $this->assertSame( 429 , $again->getStatusCode() ) ;
        $this->assertGreaterThan( 0 , (int) $again->getHeaderLine( 'Retry-After' ) ) ;
        $this->assertCount( 1 , $this->sent ) ;
    }

    public function testACodeWhoseMailDoesNotLeaveIsToldAndAnotherMayBeAsked() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ) ;

        $this->mailDown = true ;

        $this->assertSame( 502 , $this->ask( 'code' , [ 'token' => $token ] )->getStatusCode() ) ;

        $this->mailDown = false ;

        $this->assertSame( 200 , $this->ask( 'code' , [ 'token' => $token ] )->getStatusCode() ) ;
    }

    public function testNoCodeIsSentForAnyOtherLink() :void
    {
        $this->assertSame( 404 , $this->ask( 'code' , [ 'token' => $this->tokenOf( $this->link() ) ] )->getStatusCode() , 'a link anyone opens' ) ;
        $this->assertSame( 404 , $this->ask( 'code' , [ 'token' => $this->tokenOf( $this->link( fields : [ 'password' => 'oak-and-pine' ] ) ) ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'code' , [ 'token' => '9001-' . str_repeat( 'A' , 43 ) ] )->getStatusCode() ) ;

        $token = $this->tokenOf( $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ) ;

        $this->links->remove( [ '9003' ] ) ;

        $this->assertSame( 404 , $this->ask( 'code' , [ 'token' => $token ] )->getStatusCode() , 'removed' ) ;
        $this->assertSame( [] , $this->sent ) ;
    }

    public function testAPersonalLinkStaysClosedWithoutTheCache() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ) ;

        $this->ask( 'code' , [ 'token' => $token ] ) ;

        $right = [ 'code' => $this->lastCode() ] ;

        $this->cacheDown = true ;

        $this->assertSame( 503 , $this->ask( 'code' , [ 'token' => $token ] )->getStatusCode() ) ;
        $this->assertSame( 503 , $this->ask( 'open' , [ 'token' => $token ] , body : $right )->getStatusCode() ) ;

        $this->cacheDown = false ;
        $this->codes     = false ;

        $this->assertSame( 503 , $this->ask( 'code' , [ 'token' => $token ] )->getStatusCode() , 'a controller without codes' ) ;
        $this->assertSame( 503 , $this->ask( 'open' , [ 'token' => $token ] , body : $right )->getStatusCode() ) ;
    }

    public function testTooManyWrongCodesCloseTheEntry() :void
    {
        $token = $this->tokenOf( $this->link( fields : [ 'email' => 'jane.doe@example.org' ] ) ) ;

        $this->ask( 'code' , [ 'token' => $token ] ) ;

        $right = $this->lastCode() ;
        $wrong = [ 'code' => $right === '000000' ? '000001' : '000000' ] ;

        for ( $i = 0 ; $i < 3 ; $i++ )
        {
            $this->assertSame( 401 , $this->ask( 'open' , [ 'token' => $token ] , body : $wrong )->getStatusCode() ) ;
        }

        $closed = $this->ask( 'open' , [ 'token' => $token ] , body : [ 'code' => $right ] ) ;

        $this->assertSame( 429 , $closed->getStatusCode() , 'even the right one' ) ;
        $this->assertGreaterThan( 0 , (int) $closed->getHeaderLine( 'Retry-After' ) ) ;
    }

    /**
     * Opens the closed folder « Prices » (220) to Jane : it holds `price.png`, « Oaks » (221) with `oaks.png`, a closed
     * « Disputes » (222) with `dispute.png`, and `gone.png` in the trash. Returns the token of her link, and what proves her
     * code.
     *
     * @return array{string, array<string, string>}
     */
    private function openPrices() :array
    {
        $price = $this->medias->documents[ '100048' ] ;

        $this->folders->documents[ '221' ] = [ 'name' => 'Oaks'     , 'isPartOf' => '220' , 'ancestors' => [ '100' , '200' , '220' ] , 'closedIn' => '220' ] ;
        $this->folders->documents[ '222' ] = [ 'name' => 'Disputes' , 'isPartOf' => '220' , 'ancestors' => [ '100' , '200' , '220' ] , 'closedIn' => '222' ] ;
        $this->folders->documents[ '231' ] = [ 'name' => 'Beside'   , 'isPartOf' => '200' , 'ancestors' => [ '100' , '200' ]         , 'closedIn' => '231' ] ;

        $this->medias->documents[ '100051' ] = [ ...$price , 'name' => 'oaks.png'    , 'isPartOf' => '221' , 'ancestors' => [ '200' , '220' , '221' ] ] ;
        $this->medias->documents[ '100052' ] = [ ...$price , 'name' => 'dispute.png' , 'isPartOf' => '222' , 'ancestors' => [ '200' , '220' , '222' ] , 'closedIn' => '222' ] ;
        $this->medias->documents[ '100053' ] = [ ...$price , 'name' => 'gone.png'    , 'trashed' => '2027-01-10T08:00:00Z' ] ;
        $this->medias->documents[ '100054' ] = [ ...$price , 'name' => 'beside.png'  , 'isPartOf' => '231' , 'ancestors' => [ '200' , '231' ]         , 'closedIn' => '231' ] ;

        $this->enter( '73005' ) ;

        $token = $this->tokenOf( $this->linkToPrices() ) ;

        $this->assertSame( 200 , $this->ask( 'code' , [ 'token' => $token ] )->getStatusCode() ) ;

        $pass = self::served( $this->ask( 'open' , [ 'token' => $token ] , body : [ 'code' => $this->lastCode() ] ) )[ 'pass' ] ?? null ;

        $this->assertIsString( $pass ) ;

        return [ $token , [ 'X-Share-Pass' => $pass ] ] ;
    }

    public function testAClosedFolderIsReadWithoutTheClosedOnesItHolds() :void
    {
        [ $token , $headers ] = $this->openPrices() ;

        $list = fn( ?string $folder = null ) :Response => $this->ask( 'list' , [ 'token' => $token ] , $folder === null ? [] : [ 'folder' => $folder ] , headers : $headers ) ;
        $read = self::json( $list() ) ;

        $this->assertSame( [ 1 , [ 'price.png' ] ] , [ $read[ 'total' ] ?? null , array_column( (array) ( $read[ 'result' ] ?? [] ) , 'name' ) ] ) ;
        $this->assertSame( [ [ '_key' => '221' , 'name' => 'Oaks' ] ] , $read[ 'folders' ] ?? null , 'nothing tells there is another' ) ;
        $this->assertSame( [ '_key' => '220' , 'name' => 'Prices' , 'path' => [ [ '_key' => '220' , 'name' => 'Prices' ] ] ] , $read[ 'folder' ] ?? null , 'nor the folders above' ) ;
        $this->assertSame( [ 2 , true ] , self::measured( $list() ) ) ;
        $this->assertSame( [ 'oaks.png' ] , array_column( (array) ( self::json( $list( '221' ) )[ 'result' ] ?? [] ) , 'name' ) ) ;

        foreach ( [ '222' , '231' , '200' , '210' , '100' ] as $folder )
        {
            $this->assertSame( 404 , $list( $folder )->getStatusCode() , $folder ) ;
            $this->assertSame( 404 , $this->ask( 'archive' , [ 'token' => $token ] , [ 'folder' => $folder ] , headers : $headers )->getStatusCode() , $folder ) ;
        }
    }

    public function testAFileOfAClosedFolderIsReadAndNoOther() :void
    {
        [ $token , $headers ] = $this->openPrices() ;

        foreach ( [ '100048' => 200 , '100051' => 200 , '100052' => 404 , '100053' => 404 , '100054' => 404 , '100042' => 404 , '100046' => 404 ] as $key => $status )
        {
            $this->assertSame( $status , $this->ask( 'content' , [ 'token' => $token , 'id' => (string) $key ] , headers : $headers )->getStatusCode() , (string) $key ) ;
        }

        $this->assertSame( 401 , $this->ask( 'content' , [ 'token' => $token , 'id' => '100048' ] )->getStatusCode() , 'without the code' ) ;

        $this->assertSame( [ 'Oaks/oaks.png' , 'price.png' ] , $this->namesIn( (string) $this->ask( 'archive' , [ 'token' => $token ] , headers : $headers )->getBody() ) ) ;

        $this->edges->edges = [] ;

        $this->assertSame( 404 , $this->ask( 'content' , [ 'token' => $token , 'id' => '100048' ] , headers : $headers )->getStatusCode() , 'at once, even with the code given' ) ;
    }

    // ------------------------------------------------------------------ a link that takes files

    /**
     * Makes a link that takes files into « Decks », opens it with its code, and returns its token, the header of its pass
     * and what the opening serves.
     *
     * @return array{string, array<string, string>, array<mixed>}
     */
    private function openDeposit() :array
    {
        $this->takeDeposits() ;

        $token = $this->tokenOf( $this->depositLink() ) ;

        $this->ask( 'code' , [ 'token' => $token ] ) ;

        $served = self::served( $this->ask( 'open' , [ 'token' => $token ] , body : [ 'code' => $this->lastCode() ] ) ) ;
        $pass   = $served[ 'pass' ] ?? null ;

        $this->assertIsString( $pass ) ;

        return [ $token , [ 'X-Share-Pass' => $pass ] , $served ] ;
    }

    public function testALinkThatTakesFilesSaysWhatMayBeSentAndNothingOfTheFolder() :void
    {
        [ $token , $headers , $opened ] = $this->openDeposit() ;

        $this->records->links[ '9001' ] = [ ...$this->records->links[ '9001' ] ?? [] , 'files' => 5 , 'bytes' => 1000 ] ;

        $expected =
        [
            'passwordRequired' => false ,
            'codeRequired'     => false ,
            'expires'          => '2027-02-11T08:00:00Z' ,
            'role'             => 'deposit' ,
            'additionalType'   => 'folder' ,
            'folder'           => [ '_key' => '200' , 'name' => 'Decks' ] ,
            'mimeTypes'        => [ 'image/*' ] ,
            'maxBytes'         => 524288 ,
            'filesLeft'        => 15 ,
            'bytesLeft'        => 5241880 ,
        ] ;

        $this->assertSame( [ 'deposit' , 20 ] , [ $opened[ 'role' ] ?? null , $opened[ 'filesLeft' ] ?? null ] ) ;
        $this->assertSame( $expected , self::served( $this->ask( 'get' , [ 'token' => $token ] , headers : $headers ) ) ) ;
        $this->assertSame( [ 'codeRequired' => true , 'email' => 'j•••@example.org' ] , self::served( $this->ask( 'get' , [ 'token' => $token ] ) ) , 'nothing before the code' ) ;
    }

    /**
     * @return array<string, array{string, array<string, string>, array<string, string>}>
     */
    public static function readings() :array
    {
        return
        [
            'the folder'         => [ 'list'    , []                   , []                      ] ,
            'a folder below'     => [ 'list'    , []                   , [ 'folder' => '210'   ] ] ,
            'a search'           => [ 'list'    , []                   , [ 'search' => 'deck'  ] ] ,
            'a file'             => [ 'content' , [ 'id' => '100042' ] , []                      ] ,
            'a copy of an image' => [ 'content' , [ 'id' => '100042' ] , [ 'size' => 'thumb'   ] ] ,
            'a download'         => [ 'content' , [ 'id' => '100042' ] , [ 'download' => '1'   ] ] ,
            'a file below'       => [ 'content' , [ 'id' => '100046' ] , []                      ] ,
            'the archive'        => [ 'archive' , []                   , []                      ] ,
            'an archive below'   => [ 'archive' , []                   , [ 'folder' => '210'   ] ] ,
        ] ;
    }

    /**
     * @param array<string, string> $args
     * @param array<string, string> $query
     */
    #[DataProvider( 'readings' )]
    public function testALinkThatTakesFilesShowsNoneOfThem( string $method , array $args , array $query ) :void
    {
        [ $token , $headers ] = $this->openDeposit() ;

        $lines    = count( $this->journal->lines ) ;
        $answered = $this->ask( $method , [ 'token' => $token , ...$args ] , $query , headers : $headers ) ;

        $this->assertSame( 404 , $answered->getStatusCode() ) ;
        $this->assertStringNotContainsString( 'deck' , (string) $answered->getBody() ) ;
        $this->assertSame( 404 , $this->ask( $method , [ 'token' => $token , ...$args ] , $query )->getStatusCode() , 'without its pass' ) ;
        $this->assertCount( $lines , $this->journal->lines , 'nothing was read' ) ;
    }

    public function testALinkThatTakesFilesWaitsWhenNothingExaminesThem() :void
    {
        [ $token , $headers ] = $this->openDeposit() ;

        $this->deposits = null ;

        $this->secure( new MediaSecurity( deposit : true ) ) ;

        foreach ( [ 'get' , 'code' , 'open' ] as $method )
        {
            $answered = $this->ask( $method , [ 'token' => $token ] , headers : $headers ) ;

            $this->assertSame( [ 503 , 'unavailable' ] , [ $answered->getStatusCode() , self::json( $answered )[ 'reason' ] ?? null ] , $method ) ;
        }
    }

    /**
     * Opens the waiting room of the files ; their examination waits for the response with `$later`.
     */
    private function receiveFiles( ?AfterResponse $later = null , int $free = 10 * 1024 ** 3 ) :MediaDepositsModel
    {
        mkdir( $this->directory . '/room' , 0700 ) ;

        $deposits = new MediaDepositsModel() ;
        $tree     = new MediaFoldersModel() ;
        $now      = fn() :string => $this->now ;
        $room     = new MediaDeposits( $deposits , new RoomStorage( new DiskStorage( $this->directory . '/room' ) , $free ) , $this->links , $this->catalogues , clock : $now ) ;

        $tree->folders[] = [ '_key' => '200' , 'name' => 'Decks' , 'catalogue' => 'posters' , 'isPartOf' => null , 'ancestors' => [] ] ;

        $this->reception =
        [
            MediaSharePublicController::AFTER_RESPONSE => $later ,
            MediaSharePublicController::DEPOSITS       => $room ,
            MediaSharePublicController::EXAMINER       => new MediaDepositExaminer
            (
                $room ,
                new FakeMediaScanner() ,
                new MediaRecorder( $this->catalogues , $this->storages , new MediaRecordsModel() , $now ) ,
                new MediaFolders( $tree )
            ) ,
        ] ;

        return $deposits ;
    }

    /**
     * Sends a file by a link, or what a form holds under `file`.
     *
     * @param array<string, string> $headers
     * @param string|null           $path    The file ; null sends none.
     */
    private function sendFile( string $token , array $headers , ?string $path , int $error = UPLOAD_ERR_OK ) :Response
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/links/x/files' )->withAttribute( ClientIp::ATTRIBUTE , '203.0.113.7' ) ;

        foreach ( $headers as $name => $value )
        {
            $request = $request->withHeader( $name , $value ) ;
        }

        if ( $path !== null )
        {
            $sent = $this->directory . '/sent-' . bin2hex( random_bytes( 6 ) ) ;

            copy( $path , $sent ) ;

            $request = $request->withUploadedFiles( [ 'file' => new UploadedFile( $sent , 'My plan.png' , 'image/png' , (int) filesize( $sent ) , $error ) ] ) ;
        }

        $response = $this->controller( false )->deposit( $request , new SlimResponse() , [ 'token' => $token ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 'noindex, nofollow' , $response->getHeaderLine( 'X-Robots-Tag' ) ) ;

        return $response ;
    }

    public function testAVisitorSendsAFileThatWaits() :void
    {
        [ $token , $headers ] = $this->openDeposit() ;

        $file     = $this->directory . '/deck.png' ;
        $size     = (int) filesize( $file ) ;
        $deposits = $this->receiveFiles() ;
        $before   = count( $this->journal->lines ) ;
        $answered = $this->sendFile( $token , $headers , $file ) ;

        $this->assertSame( 202 , $answered->getStatusCode() ) ;
        $this->assertSame
        (
            [ 'name' => 'My plan.png' , 'encodingFormat' => 'image/png' , 'contentSize' => $size , 'filesLeft' => 19 , 'bytesLeft' => 5242880 - $size ] ,
            self::served( $answered ) ,
            'nothing of the examination, nor of the library'
        ) ;
        $this->assertSame( [ 'pending' ] , array_column( $deposits->deposits , 'status' ) , 'without PHP-FPM the scheduled task examines it' ) ;

        $line = array_last( $this->journal->lines ) ?? [] ;

        $this->assertSame
        (
            [ 'fileDeposited' , '9001' , '200' , null , '203.0.113.7' , $size , (string) array_key_first( $deposits->deposits ) ] ,
            array_map( static fn( string $field ) :mixed => $line[ $field ] ?? null , [ 'additionalType' , 'link' , 'folder' , 'media' , 'ip' , 'bytes' , 'deposit' ] )
        ) ;

        $this->assertSame( self::served( $answered ) , self::served( $this->sendFile( $token , $headers , $file ) ) , 'the same file is the same deposit' ) ;
        $this->assertCount( $before + 1 , $this->journal->lines ) ;
    }

    public function testAFileIsExaminedOnceTheAnswerIsSent() :void
    {
        [ $token , $headers ] = $this->openDeposit() ;

        $later    = new AfterResponse( null , static fn() :bool => true ) ;
        $deposits = $this->receiveFiles( $later ) ;

        $this->sendFile( $token , $headers , $this->directory . '/deck.png' ) ;

        $this->assertSame( [ 'pending' ] , array_column( $deposits->deposits , 'status' ) ) ;

        $later->run() ;

        $this->assertSame( [ 'admitted' ] , array_column( $deposits->deposits , 'status' ) ) ;
    }

    public function testAFileIsRefusedWithItsReason() :void
    {
        [ $token , $headers ] = $this->openDeposit() ;

        $deposits = $this->receiveFiles() ;
        $file     = $this->directory . '/deck.png' ;
        $empty    = $this->directory . '/empty.png' ;
        $heavy    = $this->directory . '/heavy.png' ;
        $told     = fn( Response $response ) :array => [ $response->getStatusCode() , self::json( $response )[ 'reason' ] ?? null ] ;

        touch( $empty ) ;
        file_put_contents( $heavy , file_get_contents( $file ) . str_repeat( 'x' , 524288 ) ) ;

        $this->assertSame( [ 422 , null             ] , $told( $this->sendFile( $token , $headers , null                         ) ) ) ;
        $this->assertSame( [ 422 , 'empty'          ] , $told( $this->sendFile( $token , $headers , $empty                       ) ) ) ;
        $this->assertSame( [ 413 , 'tooLarge'       ] , $told( $this->sendFile( $token , $headers , $heavy                       ) ) ) ;
        $this->assertSame( [ 413 , null             ] , $told( $this->sendFile( $token , $headers , $file , UPLOAD_ERR_INI_SIZE  ) ) ) ;
        $this->assertSame( [ 400 , null             ] , $told( $this->sendFile( $token , $headers , $file , UPLOAD_ERR_PARTIAL   ) ) ) ;
        $this->assertSame( [ 415 , 'typeNotAllowed' ] , $told( $this->sendFile( $token , $headers , __FILE__                     ) ) ) ;

        $this->records->links[ '9001' ] = [ ...$this->records->links[ '9001' ] ?? [] , 'files' => 20 ] ;

        $this->assertSame( [ 409 , 'linkFull' ] , $told( $this->sendFile( $token , $headers , $file ) ) ) ;
        $this->assertSame( [] , $deposits->deposits ) ;
    }

    public function testAFullDiskIsSaidWithoutItsFigures() :void
    {
        [ $token , $headers ] = $this->openDeposit() ;

        $this->receiveFiles( free : 1000 ) ;

        $answered = $this->sendFile( $token , $headers , $this->directory . '/deck.png' ) ;

        $this->assertSame( [ 507 , 'storageFull' ] , [ $answered->getStatusCode() , self::json( $answered )[ 'reason' ] ?? null ] ) ;
        $this->assertStringContainsString( 'There is no room left for the file.' , (string) $answered->getBody() ) ;
    }

    public function testNoFileIsReceivedWithoutTheCodeNorByAnotherLink() :void
    {
        [ $token , $headers ] = $this->openDeposit() ;

        $this->secure( new MediaSecurity( [ 'link' ] , deposit : true ) ) ;

        $deposits = $this->receiveFiles() ;
        $file     = $this->directory . '/deck.png' ;
        $seeing   = $this->tokenOf( $this->link() ) ;

        $this->assertSame( 200 , $this->ask( 'get' , [ 'token' => $seeing ] )->getStatusCode() , 'this one opens' ) ;

        $this->assertSame( 401 , $this->sendFile( $token , [] , $file )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->sendFile( $seeing , $headers , $file )->getStatusCode() , 'a link that lets see' ) ;
        $this->assertSame( 404 , $this->sendFile( 'unknown' , $headers , $file )->getStatusCode() ) ;

        $this->links->remove( [ '9001' ] ) ;

        $this->assertSame( 404 , $this->sendFile( $token , $headers , $file )->getStatusCode() , 'a link removed' ) ;
        $this->assertSame( [] , $deposits->deposits ) ;
    }

    public function testNoFileIsReceivedWithoutAWaitingRoom() :void
    {
        [ $token , $headers ] = $this->openDeposit() ;

        $answered = $this->sendFile( $token , $headers , $this->directory . '/deck.png' ) ;

        $this->assertSame( [ 503 , 'unavailable' ] , [ $answered->getStatusCode() , self::json( $answered )[ 'reason' ] ?? null ] ) ;
    }
}
