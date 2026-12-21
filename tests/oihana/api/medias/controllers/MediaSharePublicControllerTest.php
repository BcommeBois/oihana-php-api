<?php

namespace tests\oihana\api\medias\controllers ;

use Imagick ;
use ImagickPixel ;
use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaSharePublicController ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareLinkAttempts ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\Storages ;
use oihana\files\storage\DiskStorage ;
use oihana\models\interfaces\StreamModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaCountersTrait ;
use tests\oihana\api\medias\MediaPublicModel ;
use tests\oihana\api\medias\MediaShareLinksFixtureTrait ;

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
        MediaShareLinksFixtureTrait ;

    /**
     * The files of the test : the storage and the work.
     */
    private string $directory ;

    private MediaPublicModel $folders ;

    private MediaPublicModel $medias ;

    private Storages $storages ;

    protected function setUp() :void
    {
        $this->openLinks() ;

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
    private function ask( string $method , array $args , array $query = [] , ?array $body = null , array $headers = [] , bool $copies = false ) :Response
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/links/x' )->withQueryParams( $query ) ;

        foreach ( $headers as $name => $value )
        {
            $request = $request->withHeader( $name , $value ) ;
        }

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->controller( $copies )->{ $method }( $request , new SlimResponse() , $args ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 'noindex, nofollow' , $response->getHeaderLine( 'X-Robots-Tag' ) ) ;
        $this->assertSame( 'no-referrer' , $response->getHeaderLine( 'Referrer-Policy' ) ) ;
        $this->assertStringContainsString( 'no-cache' , $response->getHeaderLine( 'Cache-Control' ) ) ;

        return $response ;
    }

    /**
     * Builds the controller ; with `$copies`, the catalogue of the posters makes copies.
     */
    private function controller( bool $copies ) :MediaSharePublicController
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

        return new MediaSharePublicController
        (
            ControllerContainer::create() ,
            [
                MediaSharePublicController::ATTEMPTS   => new MediaShareLinkAttempts( $this->memcached() , 3 , 86400 ) ,
                MediaSharePublicController::CATALOGUES => $catalogues ,
                MediaSharePublicController::COPIER     => new MediaCopier( $catalogues , $this->storages , $this->createStub( StreamModel::class ) , $this->directory ) ,
                MediaSharePublicController::FOLDERS    => $this->folders ,
                MediaSharePublicController::LINKS      => $this->links ,
                MediaSharePublicController::MEDIAS     => $this->medias ,
                MediaSharePublicController::STORAGES   => $this->storages ,
                MediaSharePublicController::URL        => 'https://api.example.org/links/' ,
            ]
        ) ;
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
            [ 'passwordRequired' => false , 'expires' => '2027-02-11T08:00:00Z' , 'type' => 'folder' , 'folder' => [ '_key' => '200' , 'name' => 'Decks' ] ] ,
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
        $this->assertSame( [ '_key' , 'name' , 'encodingFormat' , 'contentSize' , 'width' , 'height' , 'contentUrl' , 'thumbnail' ] , array_keys( $media ) ) ;
        $this->assertSame( 'https://api.example.org/links/' . $token . '/medias/100042/content' , $media[ 'contentUrl' ] ) ;
        $this->assertSame( [ 'thumb' , 'large' , 'medium' ] , array_column( (array) $media[ 'thumbnail' ] , 'name' ) ) ;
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
            foreach ( [ 'get' , 'open' , 'list' , 'content' ] as $method )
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
        $this->assertSame( [ 'plan.svg' ] , array_column( (array) ( $next[ 'result' ] ?? [] ) , 'name' ) ) ;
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
}
