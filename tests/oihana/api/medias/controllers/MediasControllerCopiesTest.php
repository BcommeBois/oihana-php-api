<?php

namespace tests\oihana\api\medias\controllers ;

use Imagick ;
use LogicException ;
use ReflectionMethod ;
use ReflectionProperty ;
use stdClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\Storages ;
use oihana\files\enums\ImageFit ;
use oihana\files\enums\ImageFormat ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\medias\MediaCopiesModel ;

use function oihana\api\medias\helpers\mediaCopyVersion ;

/**
 * Tests of the copies in {@see MediasController} : `?size=` on the content, the original kept behind its capability,
 * and `thumbnail` on the records.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerCopiesTest extends MediasControllerTestCase
{
    /**
     * The capability that reads the original of a media whose catalogue makes copies.
     */
    private const string CONTENT_ORIGINAL = 'FIELDS:content.original' ;

    /**
     * The root of the copies.
     */
    private string $cache ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->cache = dirname( $this->root ) . '/copies' ;

        mkdir( $this->cache , 0700 , true ) ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , duplicates : MediaDuplicates::REUSE ) ,
            new Catalogue
            (
                'photos' ,
                'Photos' ,
                [ 'image/*' , 'application/pdf' ] ,
                1048576 ,
                maxPixels : 1000000 ,
                sizes     : [ new MediaSize( 'thumb' , 8 , 8 , ImageFit::COVER ) , new MediaSize( 'medium' , 10 ) ] ,
                formats   : [ ImageFormat::WEBP , ImageFormat::JPEG ]
            ) ,
        ]) ;

        $this->storages = new Storages( [ 'disk' => new DiskStorage( $this->root ) ] , [ 'disk' => new DiskStorage( $this->cache ) ] ) ;
    }

    private function copier() :MediaCopier
    {
        return new MediaCopier( $this->catalogues , $this->storages , new MediaCopiesModel() , temporary : $this->work ) ;
    }

    /**
     * Records a file through the way in, and returns the key of its record.
     *
     * @param array<string, mixed> $fields
     */
    private function record( string $catalogue , string $file , array $fields = [] ) :string
    {
        $record = $this->recorder()->record( $catalogue , $file , MediaProvenance::UPLOADED , $fields ) ;

        $this->assertIsObject( $record ) ;

        $key = $record->{ Schema::_KEY } ?? null ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    /**
     * Asks the content of a media.
     *
     * @param list<string>          $granted The capabilities of the caller.
     * @param array<string, mixed>  $query   The parameters of the query.
     * @param array<string, string> $headers The headers of the request.
     */
    private function content( array $granted , string $key , array $query = [] , array $headers = [] , bool $copier = true ) :Response
    {
        $request = $this->request( 'GET' , '/medias/' . $key . '/content' )->withQueryParams( $query ) ;

        foreach ( $headers as $name => $value )
        {
            $request = $request->withHeader( $name , $value ) ;
        }

        $controller = $this->controller( $granted ) ;

        if ( $copier )
        {
            new ReflectionProperty( MediasController::class , 'copier' )->setValue( $controller , $this->copier() ) ;
        }

        $response = $controller->content( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    public function testACopyIsSentInTheFormatTheReaderAccepts() :void
    {
        $sha256 = (string) hash_file( 'sha256' , $file = $this->png() ) ;
        $key    = $this->record( 'photos' , $file , [ Schema::NAME => 'Spring fair.png' ] ) ;
        $copy   = $this->copier()->copy( $this->catalogues->get( 'photos' ) ?? throw new LogicException() , 'disk' , $sha256 , 'image/png' , 'medium' ) ;

        $response = $this->content( [ 'catalogue.photos' ] , $key , [ 'size' => 'medium' ] , [ 'Accept' => 'image/avif,image/webp,*/*' ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( 'image/webp'               , $response->getHeaderLine( 'Content-Type'  ) ) ;
        $this->assertSame( '"' . $copy->key . '"'     , $response->getHeaderLine( 'ETag'          ) ) ;
        $this->assertSame( 'Accept'                   , $response->getHeaderLine( 'Vary'          ) ) ;
        $this->assertSame( 'private, no-cache'        , $response->getHeaderLine( 'Cache-Control' ) ) ;
        $this->assertStringStartsWith( 'inline; filename="Spring fair.webp"' , $response->getHeaderLine( 'Content-Disposition' ) ) ;

        $image = new Imagick() ;
        $image->readImageBlob( (string) $response->getBody() ) ;

        $this->assertSame( [ 10 , 5 , 'WEBP' ] , [ $image->getImageWidth() , $image->getImageHeight() , $image->getImageFormat() ] ) ;

        $jpeg = $this->content( [ 'catalogue.photos' ] , $key , [ 'size' => 'thumb' ] , [ 'Accept' => 'image/jpeg' ] ) ;

        $this->assertSame( 200 , $jpeg->getStatusCode() ) ;
        $this->assertSame( 'image/jpeg' , $jpeg->getHeaderLine( 'Content-Type' ) ) ;
    }

    public function testTheKeyTheClientHoldsAnswersNotModified() :void
    {
        $key  = $this->record( 'photos' , $this->png() ) ;
        $etag = $this->content( [ 'catalogue.photos' ] , $key , [ 'size' => 'thumb' ] )->getHeaderLine( 'ETag' ) ;

        $response = $this->content( [ 'catalogue.photos' ] , $key , [ 'size' => 'thumb' ] , [ 'If-None-Match' => $etag ] ) ;

        $this->assertSame( 304 , $response->getStatusCode() ) ;
        $this->assertSame( $etag , $response->getHeaderLine( 'ETag' ) ) ;
        $this->assertSame( 'Accept' , $response->getHeaderLine( 'Vary' ) ) ;
        $this->assertSame( '' , (string) $response->getBody() ) ;
    }

    public function testACopyWhoseAddressCarriesItsVersionIsKeptForGood() :void
    {
        $sha256  = (string) hash_file( 'sha256' , $file = $this->png() ) ;
        $key     = $this->record( 'photos' , $file ) ;
        $photos  = $this->catalogues->get( 'photos' ) ?? throw new LogicException() ;
        $version = mediaCopyVersion( $sha256 , $photos , $photos->size( 'thumb' ) ?? throw new LogicException() ) ;

        $kept = $this->content( [ 'catalogue.photos' ] , $key , [ 'size' => 'thumb' , 'v' => $version ] ) ;

        $this->assertSame( 200 , $kept->getStatusCode() ) ;
        $this->assertSame( 'private, max-age=31536000, immutable' , $kept->getHeaderLine( 'Cache-Control' ) ) ;

        $again = $this->content( [ 'catalogue.photos' ] , $key , [ 'size' => 'thumb' , 'v' => $version ] , [ 'If-None-Match' => $kept->getHeaderLine( 'ETag' ) ] ) ;

        $this->assertSame( 304 , $again->getStatusCode() ) ;
        $this->assertSame( 'private, max-age=31536000, immutable' , $again->getHeaderLine( 'Cache-Control' ) ) ;
    }

    public function testAWrongOrMissingVersionStillGivesTheCopyCheckedAgain() :void
    {
        $sha256  = (string) hash_file( 'sha256' , $file = $this->png() ) ;
        $key     = $this->record( 'photos' , $file ) ;
        $photos  = $this->catalogues->get( 'photos' ) ?? throw new LogicException() ;
        $medium  = mediaCopyVersion( $sha256 , $photos , $photos->size( 'medium' ) ?? throw new LogicException() ) ;

        $cases =
        [
            'no version'                  => [ 'size' => 'thumb' ] ,
            'a version of another size'   => [ 'size' => 'thumb' , 'v' => $medium ] ,
            'a version of nothing'        => [ 'size' => 'thumb' , 'v' => '0000000000000000' ] ,
            'a version that is no string' => [ 'size' => 'thumb' , 'v' => [ $medium ] ] ,
        ] ;

        foreach ( $cases as $case => $query )
        {
            $response = $this->content( [ 'catalogue.photos' ] , $key , $query ) ;

            $this->assertSame( 200 , $response->getStatusCode() , $case ) ;
            $this->assertSame( 'private, no-cache' , $response->getHeaderLine( 'Cache-Control' ) , $case ) ;
        }
    }

    public function testASizeTheCatalogueDoesNotDeclareIsUnknown() :void
    {
        $photo  = $this->record( 'photos'  , $this->png() ) ;
        $poster = $this->record( 'posters' , $this->png( 'red' ) ) ;

        foreach
        (
            [
                [ [ 'catalogue.photos'  ] , $photo  , [ 'size' => 'huge'     ] ] ,
                [ [ 'catalogue.photos'  ] , $photo  , [ 'size' => [ 'thumb' ] ] ] ,
                [ [ 'catalogue.posters' ] , $poster , [ 'size' => 'thumb'    ] ] ,
            ]
            as [ $granted , $key , $query ]
        )
        {
            $response = $this->content( $granted , $key , $query ) ;

            $this->assertSame( 422 , $response->getStatusCode() ) ;
            $this->assertSame( 'unknownSize' , self::json( $response )[ 'reason' ] ?? null ) ;
        }
    }

    public function testTheRuleOfReadingComesFirst() :void
    {
        $key = $this->record( 'photos' , $this->png() ) ;

        $this->assertSame( 404 , $this->content( [ 'catalogue.posters' ] , $key , [ 'size' => 'thumb' ] )->getStatusCode() ) ;
        $this->assertSame( [] , glob( $this->cache . '/*' ) , 'no copy is made for who cannot read the media' ) ;
    }

    public function testTheOriginalOfACatalogueWithCopiesAsksForItsCapability() :void
    {
        $photo  = $this->record( 'photos'  , $this->png() ) ;
        $poster = $this->record( 'posters' , $this->png( 'red' ) ) ;

        $this->assertSame( 403 , $this->content( [ 'catalogue.photos' ] , $photo )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->content( [ 'catalogue.photos' , self::CONTENT_ORIGINAL ] , $photo )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->content( [ 'catalogue.posters' ] , $poster )->getStatusCode() , 'a catalogue without copies keeps its original open' ) ;
    }

    public function testAMediaWithoutCopiesOfACatalogueWithCopiesKeepsItsOriginalOpen() :void
    {
        $sheet = $this->record( 'photos' , $this->pdf() ) ;

        $this->assertSame( 200 , $this->content( [ 'catalogue.photos' ] , $sheet )->getStatusCode() , 'a file that has no copies has nothing else to be read in' ) ;
        $this->assertSame( 422 , $this->content( [ 'catalogue.photos' ] , $sheet , [ 'size' => 'thumb' ] )->getStatusCode() ) ;
    }

    public function testACopyThatCannotBeMadeIsAFailure() :void
    {
        $file = $this->png() ;
        $key  = $this->record( 'photos' , $file ) ;

        new DiskStorage( $this->root )->delete( (string) hash_file( 'sha256' , $file ) ) ;

        $response = $this->content( [ 'catalogue.photos' ] , $key , [ 'size' => 'thumb' ] ) ;

        $this->assertSame( 500 , $response->getStatusCode() ) ;
        $this->assertStringNotContainsString( $this->root , (string) $response->getBody() , 'the path of the storage never reaches the client' ) ;
    }

    public function testACopyNeedsTheCopier() :void
    {
        $key = $this->record( 'photos' , $this->png() ) ;

        $this->expectException( LogicException::class ) ;

        $this->content( [ 'catalogue.photos' ] , $key , [ 'size' => 'thumb' ] , copier : false ) ;
    }

    public function testARecordListsItsCopies() :void
    {
        $image = static fn( string $catalogue , string $mimeType = 'image/jpeg' , string $nature = MediaNature::HOSTED ) :stdClass => (object)
        [
            Schema::_KEY            => '42' ,
            Schema::ENCODING_FORMAT => $mimeType ,
            Schema::WIDTH           => 4032 ,
            Schema::HEIGHT          => 3024 ,
            Schema::CONTENT_URL     => 'https://api.example.org/medias/42/content' ,
            MediaProp::CATALOGUE    => $catalogue ,
            MediaProp::NATURE       => $nature ,
        ] ;

        $after = new ReflectionMethod( MediasController::class , 'afterModelCall' ) ;
        $init  = [] ;

        $list = [ $image( 'photos' ) , $image( 'posters' ) , $image( 'photos' , 'image/svg+xml' ) , $image( 'photos' , 'image/jpeg' , 'remote' ) , (object) [ Schema::NAME => 'Plain' ] ] ;

        $after->invokeArgs( $this->controller() , [ $this->request( 'GET' , '/medias' ) , &$init , &$list ] ) ;

        $this->assertSame
        (
            [
                [ 'name' => 'thumb'  , 'width' => 8  , 'height' => 8 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=thumb'  ] ,
                [ 'name' => 'medium' , 'width' => 10 , 'height' => 8 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=medium' ] ,
            ] ,
            $list[ 0 ]->{ Schema::THUMBNAIL } ?? null
        ) ;

        foreach ( array_slice( $list , 1 ) as $media )
        {
            $this->assertObjectNotHasProperty( Schema::THUMBNAIL , $media ) ;
        }
    }
}
