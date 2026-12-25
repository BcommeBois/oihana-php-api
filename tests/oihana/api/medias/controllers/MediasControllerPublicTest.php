<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionProperty ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaLinks ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\Storages ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\files\enums\FileMimeType ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\enums\SvgThreat ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\medias\MediaCopiesModel ;

use function oihana\api\medias\helpers\mediaSubtitleVersion ;

/**
 * Tests of the reading without a token in {@see MediasController} : the publication (`PATCH … published`), the public
 * route (`file()`) and its two keys, the signed links (`link()`), and the public addresses of a record.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerPublicTest extends MediasControllerTestCase
{
    /**
     * The capabilities of who publishes the drawings.
     */
    private const array DRAWER = [ 'catalogue.drawings' , 'manage.drawings' , 'publish.drawings' ] ;

    /**
     * The capabilities of a caller who publishes in the public catalogues.
     */
    private const array PUBLISHER =
    [
        'catalogue.gallery' , 'manage.gallery' , 'publish.gallery' ,
        'catalogue.leaflets' , 'manage.leaflets' , 'publish.leaflets' ,
        'catalogue.posters' , 'manage.posters' , 'publish.posters' ,
    ] ;

    /**
     * The address of the public route.
     */
    private const string PUBLIC_URL = 'https://api.example.org/files' ;

    /**
     * The secret of the links.
     */
    private const string SECRET = 'a-fictitious-secret' ;

    /**
     * The subtitles of the videos.
     */
    private const string SUBTITLES = "WEBVTT\n\n00:01.000 --> 00:04.000\nBonjour\n" ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $cache = dirname( $this->root ) . '/copies' ;

        mkdir( $cache , 0700 , true ) ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'posters'  , 'Posters'  , [ 'image/*' ]         , 1048576 , maxPixels : 1000000 , duplicates : MediaDuplicates::REUSE ) ,
            new Catalogue( 'leaflets' , 'Leaflets' , [ 'application/pdf' ] , 1048576 , public : true ) ,
            new Catalogue( 'gallery'  , 'Gallery'  , [ 'image/*' ]         , 1048576 , public : true , maxPixels : 1000000 , sizes : [ new MediaSize( 'thumb' , 8 , 8 ) ] ) ,
            new Catalogue( 'films'    , 'Films'    , [ 'video/mp4' ]       , 1048576 , public : true , duplicates : MediaDuplicates::ALLOW ) ,
            new Catalogue( 'rushes'   , 'Rushes'   , [ 'video/mp4' ]       , 1048576 , duplicates : MediaDuplicates::ALLOW ) ,
        ]) ;

        $this->storages = new Storages( [ 'disk' => new DiskStorage( $this->root ) ] , [ 'disk' => new DiskStorage( $cache ) ] ) ;
    }

    /**
     * The controller, with the public route, the links and the copies.
     *
     * @param list<string> $granted
     */
    private function publicController( array $granted = [] , ?MediaLinks $links = null ) :MediasController
    {
        $controller = $this->controller( $granted ) ;

        new ReflectionProperty( MediasController::class , 'copier'    )->setValue( $controller , new MediaCopier( $this->catalogues , $this->storages , new MediaCopiesModel() , temporary : $this->work ) ) ;
        new ReflectionProperty( MediasController::class , 'links'     )->setValue( $controller , $links ?? new MediaLinks( self::SECRET ) ) ;
        new ReflectionProperty( MediasController::class , 'publicUrl' )->setValue( $controller , self::PUBLIC_URL ) ;

        return $controller ;
    }

    /**
     * Reads a file without a token.
     *
     * @param array<string, string> $headers
     */
    private function file( string $key , string $query = '' , array $headers = [] ) :Response
    {
        parse_str( $query , $params ) ;

        $request = $this->request( 'GET' , '/files/' . $key . ( $query === '' ? '' : '?' . $query ) , null )->withQueryParams( $params ) ;

        foreach ( $headers as $name => $value )
        {
            $request = $request->withHeader( $name , $value ) ;
        }

        $response = $this->publicController()->file( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Makes a link.
     *
     * @param list<string>              $granted
     * @param array<string, mixed>|null $body
     */
    private function link( string $key , array $granted = self::PUBLISHER , ?array $body = null , ?MediaLinks $links = null ) :Response
    {
        $request = $this->request( 'POST' , '/medias/' . $key . '/links' ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->publicController( $granted , $links )->link( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Changes a record.
     *
     * @param list<string>         $granted
     * @param array<string, mixed> $body
     */
    private function patch( string $key , array $body , array $granted = self::PUBLISHER ) :Response
    {
        $request  = $this->request( 'PATCH' , '/medias/' . $key )->withParsedBody( $body ) ;
        $response = $this->publicController( $granted )->patch( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Records a file through the way in, and returns the key of its record.
     */
    private function record( string $catalogue , string $file , bool $published = false ) :string
    {
        $record = $this->recorder()->record( $catalogue , $file , MediaProvenance::UPLOADED ) ;

        $this->assertIsObject( $record ) ;

        $key = $record->{ Schema::_KEY } ?? null ;

        $this->assertIsString( $key ) ;

        if ( $published )
        {
            $this->records->update( [ 'value' => $key , 'doc' => [ Schema::DATE_PUBLISHED => '2026-01-02T10:00:00Z' ] ] ) ;
        }

        return $key ;
    }

    /**
     * The stored record.
     *
     * @return array<string, mixed>
     */
    private function stored( string $key ) :array
    {
        foreach ( $this->records->records as $record )
        {
            if ( $record[ Schema::_KEY ] === $key )
            {
                return $record ;
            }
        }

        $this->fail( 'No record ' . $key ) ;
    }

    // ------------------------------------------------------------------ publish

    public function testPublishingWritesTheDateAndTheAccountAndUnpublishingRemovesThem() :void
    {
        $key = $this->record( 'leaflets' , $this->pdf() ) ;

        $response = $this->patch( $key , [ 'published' => true ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;

        $date = $this->stored( $key )[ Schema::DATE_PUBLISHED ] ?? null ;

        $this->assertIsString( $date ) ;
        $this->assertSame( self::USER , $this->stored( $key )[ MediaProp::PUBLISHED_BY ] ?? null , 'the user, by its key' ) ;
        $this->assertSame( self::PUBLIC_URL . '/' . $key , self::json( $response )[ 'result' ][ 'contentUrl' ] ?? null , 'the record gives its public address' ) ;

        $this->records->update( [ 'value' => $key , 'doc' => [ Schema::DATE_PUBLISHED => '2026-01-02T10:00:00Z' ] ] ) ;

        $this->assertSame( 200 , $this->patch( $key , [ 'published' => true ] )->getStatusCode() ) ;
        $this->assertSame( '2026-01-02T10:00:00Z' , $this->stored( $key )[ Schema::DATE_PUBLISHED ] , 'a media already published keeps its date' ) ;

        $this->assertSame( 200 , $this->patch( $key , [ 'published' => false ] )->getStatusCode() ) ;
        $this->assertNull( $this->stored( $key )[ Schema::DATE_PUBLISHED ] ) ;
        $this->assertNull( $this->stored( $key )[ MediaProp::PUBLISHED_BY ] ) ;
    }

    public function testPublishingAsksForItsCapability() :void
    {
        $key = $this->record( 'leaflets' , $this->pdf() ) ;

        $this->assertSame( 403 , $this->patch( $key , [ 'published' => true ] , [ 'catalogue.leaflets' , 'manage.leaflets' ] )->getStatusCode() ) ;
        $this->assertArrayNotHasKey( Schema::DATE_PUBLISHED , $this->stored( $key ) ) ;
    }

    public function testAMediaOfACatalogueNoLongerPublicIsUnpublishedByWhoManagesIt() :void
    {
        $paused  = $this->record( 'posters' , $this->png() , published : true ) ;
        $manager = [ 'catalogue.posters' , 'manage.posters' ] ;

        $this->assertSame( 200 , $this->patch( $paused , [ 'published' => false ] , $manager )->getStatusCode() , 'no capability publishes in it' ) ;
        $this->assertNull( $this->stored( $paused )[ Schema::DATE_PUBLISHED ] ) ;
        $this->assertSame( 403 , $this->patch( $paused , [ 'published' => true ] , $manager )->getStatusCode() , 'publishing still asks for its capability' ) ;

        $leaflet = $this->record( 'leaflets' , $this->pdf() , published : true ) ;

        $this->assertSame( 403 , $this->patch( $leaflet , [ 'published' => false ] , [ 'catalogue.leaflets' , 'manage.leaflets' ] )->getStatusCode() , 'a public catalogue : the capability that publishes' ) ;
        $this->assertSame( '2026-01-02T10:00:00Z' , $this->stored( $leaflet )[ Schema::DATE_PUBLISHED ] ) ;
    }

    public function testAMediaOfACatalogueThatIsNotPublicIsNotPublished() :void
    {
        $key      = $this->record( 'posters' , $this->png() ) ;
        $response = $this->patch( $key , [ 'published' => true ] ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertSame( 'notPublic' , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( 200 , $this->patch( $key , [ 'published' => false ] )->getStatusCode() , 'unpublishing is always possible' ) ;
    }

    public function testAMediaItsCatalogueNoLongerTakesIsNotPublishedForTheFirstTime() :void
    {
        $unpublished = $this->record( 'gallery' , $this->png( 'red'  ) ) ;
        $published   = $this->record( 'gallery' , $this->png( 'blue' ) , true ) ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'gallery' , 'Gallery' , [ 'image/webp' ] , 1048576 , public : true , maxPixels : 1000000 , sizes : [ new MediaSize( 'thumb' , 8 , 8 ) ] ) ,
        ]) ;

        $response = $this->patch( $unpublished , [ 'published' => true ] ) ;

        $this->assertSame( 409 , $response->getStatusCode() ) ;
        $this->assertSame( 'notAdmitted' , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertArrayNotHasKey( Schema::DATE_PUBLISHED , $this->stored( $unpublished ) ) ;

        $this->assertSame( 200 , $this->patch( $published , [ 'published' => true ] )->getStatusCode() , 'a media already published stays so' ) ;
        $this->assertSame( '2026-01-02T10:00:00Z' , $this->stored( $published )[ Schema::DATE_PUBLISHED ] ) ;
        $this->assertSame( 200 , $this->patch( $published , [ 'published' => false ] )->getStatusCode() , 'unpublishing is always possible' ) ;
        $this->assertSame( 200 , $this->patch( $unpublished , [ Schema::CAPTION => 'A red square' ] )->getStatusCode() , 'its record still changes' ) ;
    }

    public function testAMediaWhoseRightsHaveEndedIsNotPublished() :void
    {
        $key = $this->record( 'leaflets' , $this->pdf() ) ;

        $this->records->update( [ 'value' => $key , 'doc' => [ Schema::EXPIRES => '2020-01-01T00:00:00Z' ] ] ) ;

        $response = $this->patch( $key , [ 'published' => true ] ) ;

        $this->assertSame( 409 , $response->getStatusCode() ) ;
        $this->assertSame( 'rightsEnded' , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertArrayNotHasKey( Schema::DATE_PUBLISHED , $this->stored( $key ) ) ;
        $this->assertSame( 200 , $this->patch( $key , [ 'published' => false ] )->getStatusCode() , 'unpublishing is always possible' ) ;
    }

    public function testTheEndGivenWithThePublicationCounts() :void
    {
        $key     = $this->record( 'leaflets' , $this->pdf() ) ;
        $granted = [ ...self::PUBLISHER , 'FIELDS:rights.update' ] ;

        $response = $this->patch( $key , [ 'published' => true , Schema::EXPIRES => '2020-01-01' ] , $granted ) ;

        $this->assertSame( 409 , $response->getStatusCode() ) ;
        $this->assertSame( 'rightsEnded' , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertArrayNotHasKey( Schema::EXPIRES , $this->stored( $key ) , 'nothing is written' ) ;

        $this->records->update( [ 'value' => $key , 'doc' => [ Schema::EXPIRES => '2020-01-01T00:00:00Z' ] ] ) ;

        $this->assertSame( 200 , $this->patch( $key , [ 'published' => true , Schema::EXPIRES => null ] , $granted )->getStatusCode() , 'rights without an end any more' ) ;
        $this->assertIsString( $this->stored( $key )[ Schema::DATE_PUBLISHED ] ?? null ) ;
    }

    public function testPublishedIsTrueOrFalse() :void
    {
        $key = $this->record( 'leaflets' , $this->pdf() ) ;

        $this->assertSame( 422 , $this->patch( $key , [ 'published' => 'yes' ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->patch( $key , [ 'published' => null ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->patch( $key , [ Schema::DATE_PUBLISHED => '2026-01-02T10:00:00Z' ] )->getStatusCode() , 'the date is never written by hand' ) ;
    }

    // ------------------------------------------------------------------ the public key

    public function testAPublishedDocumentOfAPublicCatalogueIsReadWithoutAToken() :void
    {
        $file     = $this->pdf() ;
        $key      = $this->record( 'leaflets' , $file , true ) ;
        $response = $this->file( $key ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( 'application/pdf' , $response->getHeaderLine( 'Content-Type' ) ) ;
        $this->assertSame( 'public, max-age=3600' , $response->getHeaderLine( 'Cache-Control' ) ) ;
        $this->assertSame( (string) file_get_contents( $file ) , (string) $response->getBody() ) ;

        $etag = $response->getHeaderLine( 'ETag' ) ;

        $this->assertSame( 304 , $this->file( $key , '' , [ 'If-None-Match' => $etag ] )->getStatusCode() ) ;
    }

    public function testTheEndOfTheRightsPausesThePublication() :void
    {
        $granted = [ ...self::PUBLISHER , 'FIELDS:rights.update' ] ;
        $leaflet = $this->record( 'leaflets' , $this->pdf() , true ) ;
        $photo   = $this->record( 'gallery'  , $this->png() , true ) ;

        foreach ( [ [ $leaflet , '' ] , [ $photo , 'size=thumb' ] ] as [ $key , $query ] )
        {
            $this->assertSame( 200 , $this->file( $key , $query )->getStatusCode() ) ;

            $ended = $this->patch( $key , [ Schema::EXPIRES => '2020-01-01' ] , $granted ) ;

            $this->assertSame( 200 , $ended->getStatusCode() ) ;
            $this->assertStringNotContainsString( self::PUBLIC_URL , (string) json_encode( self::json( $ended ) , JSON_UNESCAPED_SLASHES ) , 'its record gives no public address' ) ;

            $response = $this->file( $key , $query ) ;

            $this->assertSame( 404 , $response->getStatusCode() ) ;
            $this->assertArrayNotHasKey( 'reason' , self::json( $response ) ) ;
            $this->assertSame( '2026-01-02T10:00:00Z' , $this->stored( $key )[ Schema::DATE_PUBLISHED ] , 'paused, not removed' ) ;

            $longer = $this->patch( $key , [ Schema::EXPIRES => '2099-01-01' ] , $granted ) ;

            $this->assertSame( 200 , $longer->getStatusCode() ) ;
            $this->assertSame( 200 , $this->file( $key , $query )->getStatusCode() , 'public again' ) ;

            if ( $key === $leaflet )
            {
                $this->assertSame( self::PUBLIC_URL . '/' . $key , self::json( $longer )[ 'result' ][ 'contentUrl' ] ?? null ) ;
            }
        }
    }

    public function testAFileIsKeptNoLongerThanItsRights() :void
    {
        $key = $this->record( 'leaflets' , $this->pdf() , true ) ;

        foreach ( [ [ 600 , 595 , 600 ] , [ 7200 , 3600 , 3600 ] ] as [ $left , $least , $most ] )
        {
            $this->records->update( [ 'value' => $key , 'doc' => [ Schema::EXPIRES => gmdate( 'Y-m-d\TH:i:s\Z' , time() + $left ) ] ] ) ;

            $header = $this->file( $key )->getHeaderLine( 'Cache-Control' ) ;

            $this->assertMatchesRegularExpression( '/^public, max-age=\d+$/' , $header ) ;

            $seconds = (int) substr( $header , strlen( 'public, max-age=' ) ) ;

            $this->assertGreaterThanOrEqual( $least , $seconds ) ;
            $this->assertLessThanOrEqual( $most , $seconds ) ;
        }
    }

    public function testALinkStillOpensAMediaWhoseRightsHaveEnded() :void
    {
        $key  = $this->record( 'leaflets' , $this->pdf() , true ) ;
        $link = self::json( $this->link( $key ) )[ 'result' ][ 'url' ] ?? null ;

        $this->assertIsString( $link ) ;

        $this->records->update( [ 'value' => $key , 'doc' => [ Schema::EXPIRES => '2020-01-01T00:00:00Z' ] ] ) ;

        $this->assertSame( 404 , $this->file( $key )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->file( $key , (string) parse_url( $link , PHP_URL_QUERY ) )->getStatusCode() , 'a link has its own end' ) ;
    }

    public function testAPublishedImageOfAPublicCatalogueIsReadInItsSizesOnly() :void
    {
        $key = $this->record( 'gallery' , $this->png() , true ) ;

        $copy = $this->file( $key , 'size=thumb' ) ;

        $this->assertSame( 200 , $copy->getStatusCode() ) ;
        $this->assertSame( 'public, max-age=3600' , $copy->getHeaderLine( 'Cache-Control' ) , 'never immutable' ) ;
        $this->assertSame( 404 , $this->file( $key )->getStatusCode() , 'its original is not public' ) ;
    }

    /**
     * Records a video with French subtitles, and returns the key of its record.
     */
    private function film( string $catalogue , bool $published ) :string
    {
        $key    = $this->record( $catalogue , $this->mp4() , $published ) ;
        $file   = $this->work . '/french.vtt' ;
        $sha256 = hash( 'sha256' , self::SUBTITLES ) ;

        file_put_contents( $file , self::SUBTITLES ) ;

        new DiskStorage( $this->root )->put( $sha256 , $file ) ;

        $companion = new MediaCompanion( MediaCompanionRole::SUBTITLE , $sha256 , FileMimeType::VTT , inLanguage : 'fr' , name : 'Français' ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::COMPANIONS => [ $companion->toArray() ] ] ] ) ;

        return $key ;
    }

    public function testTheSubtitlesOfAPublishedVideoAreReadWithoutAToken() :void
    {
        $key      = $this->film( 'films' , true ) ;
        $response = $this->file( $key , 'subtitle=fr&v=' . mediaSubtitleVersion( hash( 'sha256' , self::SUBTITLES ) ) ) ;

        $this->assertSame( [ HttpStatusCode::OK , self::SUBTITLES ] , [ $response->getStatusCode() , (string) $response->getBody() ] ) ;
        $this->assertSame( FileMimeType::VTT , $response->getHeaderLine( HttpHeader::CONTENT_TYPE ) ) ;
        $this->assertSame( 'public, max-age=3600' , $response->getHeaderLine( HttpHeader::CACHE_CONTROL ) , 'never for good : a video unpublished stops being seen' ) ;
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->file( $key , 'subtitle=en' )->getStatusCode() ) ;
        $this->assertSame( FileMimeType::MP4 , $this->file( $key )->getHeaderLine( HttpHeader::CONTENT_TYPE ) , 'the video stays itself' ) ;
    }

    public function testTheSubtitlesOfAVideoThatIsNotReadAreNotEither() :void
    {
        $unpublished = $this->film( 'films'  , false ) ;
        $private     = $this->film( 'rushes' , true  ) ;
        $trashed     = $this->film( 'films'  , true  ) ;
        $ended       = $this->film( 'films'  , true  ) ;

        $this->records->update( [ Arango::VALUE => $trashed , Arango::DOC => [ MediaProp::TRASHED => '2026-01-03T10:00:00Z' ] ] ) ;
        $this->records->update( [ Arango::VALUE => $ended   , Arango::DOC => [ Schema::EXPIRES    => '2020-01-01T00:00:00Z' ] ] ) ;

        foreach ( [ $unpublished , $private , $trashed , $ended ] as $key )
        {
            $this->assertSame( HttpStatusCode::NOT_FOUND , $this->file( $key , 'subtitle=fr' )->getStatusCode() , $key ) ;
        }
    }

    public function testALinkToAVideoOpensTheVideoOnly() :void
    {
        $key    = $this->film( 'films' , true ) ;
        $result = self::json( $this->link( $key , [ 'catalogue.films' ] ) )[ Output::RESULT ] ?? null ;
        $link   = is_array( $result ) ? $result[ Schema::URL ] ?? null : null ;

        $this->assertIsString( $link ) ;

        $query = (string) parse_url( $link , PHP_URL_QUERY ) ;

        $this->assertSame( HttpStatusCode::OK , $this->file( $key , $query )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->file( $key , $query . '&subtitle=fr' )->getStatusCode() ) ;
    }

    public function testEveryOtherMediaAnswersNotFound() :void
    {
        $unpublished = $this->record( 'leaflets' , $this->pdf( 'a' ) ) ;
        $private     = $this->record( 'posters'  , $this->png() , true ) ;
        $trashed     = $this->record( 'leaflets' , $this->pdf( 'b' ) , true ) ;

        $this->records->update( [ 'value' => $trashed , 'doc' => [ MediaProp::TRASHED => '2026-01-03T10:00:00Z' ] ] ) ;

        foreach ( [ $unpublished , $private , $trashed , '999999' ] as $key )
        {
            $response = $this->file( $key ) ;

            $this->assertSame( 404 , $response->getStatusCode() , $key ) ;
            $this->assertArrayNotHasKey( 'reason' , self::json( $response ) ) ;
        }
    }

    // ------------------------------------------------------------------ the signed key

    public function testALinkOpensAMediaThatIsNotPublicUntilItExpires() :void
    {
        $file     = $this->pdf() ;
        $key      = $this->record( 'leaflets' , $file ) ;
        $response = $this->link( $key ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;

        $link = self::json( $response )[ 'result' ] ?? [] ;
        $url  = is_array( $link ) && is_string( $link[ 'url' ] ?? null ) ? $link[ 'url' ] : '' ;

        $this->assertStringStartsWith( self::PUBLIC_URL . '/' . $key . '?' , $url ) ;
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/' , (string) ( $link[ 'expires' ] ?? '' ) ) ;
        $this->assertSame( gmdate( 'Y-m-d\TH:i' , time() + MediaLinks::TTL ) , substr( (string) $link[ 'expires' ] , 0 , 16 ) ) ;

        $query  = (string) parse_url( $url , PHP_URL_QUERY ) ;
        $opened = $this->file( $key , $query ) ;

        $this->assertSame( 200 , $opened->getStatusCode() ) ;
        $this->assertSame( (string) file_get_contents( $file ) , (string) $opened->getBody() ) ;
        $this->assertMatchesRegularExpression( '/^private, max-age=(3599|3600)$/' , $opened->getHeaderLine( 'Cache-Control' ) ) ;

        $this->assertSame( 404 , $this->file( $key , str_replace( 'sig=' , 'sig=x' , $query ) )->getStatusCode() , 'a signature changed' ) ;
        $this->assertSame( 404 , $this->file( $key , (string) preg_replace( '/exp=\d+/' , 'exp=' . ( time() - 1 ) , $query ) )->getStatusCode() , 'expired' ) ;

        $other = $this->record( 'leaflets' , $this->pdf( 'other' ) ) ;

        $this->assertSame( 404 , $this->file( $other , $query )->getStatusCode() , 'another media' ) ;

        $this->catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 ) ] ) ;

        $this->assertSame( 404 , $this->file( $key , $query )->getStatusCode() , 'a catalogue no longer declared' ) ;
    }

    public function testALinkToACopyOpensThatCopyOnly() :void
    {
        $key      = $this->record( 'gallery' , $this->png() ) ;
        $response = $this->link( $key , body : [ 'size' => 'thumb' ] ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;

        $url   = (string) ( self::json( $response )[ 'result' ][ 'url' ] ?? '' ) ;
        $query = (string) parse_url( $url , PHP_URL_QUERY ) ;

        $this->assertStringContainsString( 'size=thumb' , $query ) ;
        $this->assertSame( 200 , $this->file( $key , $query )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->file( $key , str_replace( '&size=thumb' , '' , $query ) )->getStatusCode() , 'not its original' ) ;
    }

    public function testALinkToAnOriginalAsksForTheCapabilityToReadIt() :void
    {
        $key = $this->record( 'gallery' , $this->png() ) ;

        $this->assertSame( 403 , $this->link( $key )->getStatusCode() ) ;
        $this->assertSame( 201 , $this->link( $key , [ ...self::PUBLISHER , 'FIELDS:content.original' ] )->getStatusCode() ) ;
    }

    public function testTheRulesOfALink() :void
    {
        $gallery  = $this->record( 'gallery'  , $this->png() ) ;
        $leaflet  = $this->record( 'leaflets' , $this->pdf() ) ;

        $tooLong = $this->link( $leaflet , body : [ 'expires' => gmdate( 'c' , time() + MediaLinks::MAX_TTL + 60 ) ] ) ;

        $this->assertSame( 422 , $tooLong->getStatusCode() ) ;
        $this->assertSame( 'tooLong' , self::json( $tooLong )[ 'reason' ] ?? null ) ;

        $this->assertSame( 201 , $this->link( $leaflet , body : [ 'expires' => gmdate( 'c' , time() + 600 ) ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->link( $leaflet , body : [ 'expires' => gmdate( 'c' , time() - 60 ) ] )->getStatusCode() , 'a past date' ) ;
        $this->assertSame( 422 , $this->link( $leaflet , body : [ 'expires' => 'soon' ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->link( $leaflet , body : [ 'owner' => 'u7' ] )->getStatusCode() ) ;

        $unknown = $this->link( $gallery , body : [ 'size' => 'huge' ] ) ;

        $this->assertSame( 422 , $unknown->getStatusCode() ) ;
        $this->assertSame( 'unknownSize' , self::json( $unknown )[ 'reason' ] ?? null ) ;
        $this->assertSame( 422 , $this->link( $leaflet , body : [ 'size' => 'thumb' ] )->getStatusCode() , 'a document has no copies' ) ;

        $this->assertSame( 404 , $this->link( $leaflet , [ 'catalogue.posters' ] )->getStatusCode() , 'a media the caller cannot read' ) ;
        $this->assertSame( 503 , $this->link( $leaflet , links : new MediaLinks() )->getStatusCode() , 'no secret' ) ;
    }

    public function testWithoutASecretNoLinkOpens() :void
    {
        $key   = $this->record( 'leaflets' , $this->pdf() ) ;
        $url   = (string) ( self::json( $this->link( $key ) )[ 'result' ][ 'url' ] ?? '' ) ;
        $query = (string) parse_url( $url , PHP_URL_QUERY ) ;

        parse_str( $query , $params ) ;

        $request = $this->request( 'GET' , '/files/' . $key . '?' . $query , null )->withQueryParams( $params ) ;

        $response = $this->publicController( [] , new MediaLinks() )->file( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 404 , $response->getStatusCode() ) ;
    }

    /**
     * Keeps a SVG in the public catalogue `drawings`, as if it had come in before the way in looked into it, and returns
     * its key.
     */
    private function drawing( string $content , ?string $published = null ) :string
    {
        $file   = $this->work . '/drawing.svg' ;
        $sha256 = hash( 'sha256' , $content ) ;

        file_put_contents( $file , $content ) ;

        $this->storages->get( 'disk' )?->put( $sha256 , $file ) ;

        $this->records->records[] =
        [
            Schema::_KEY            => 'svg' ,
            Schema::DATE_PUBLISHED  => $published ,
            Schema::ENCODING_FORMAT => ImageMimeType::SVG ,
            Schema::NAME            => 'Star' ,
            Schema::SHA256          => $sha256 ,
            MediaProp::CATALOGUE    => 'drawings' ,
            MediaProp::NATURE       => MediaNature::HOSTED ,
            MediaProp::STORAGE      => 'disk' ,
        ] ;

        $this->catalogues = new Catalogues( [ new Catalogue( 'drawings' , 'Drawings' , [ ImageMimeType::SVG ] , 1048576 , public : true ) ] ) ;

        return 'svg' ;
    }

    public function testASvgThatRunsCodeIsNotPublished() :void
    {
        $key      = $this->drawing( '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script/></svg>' ) ;
        $response = $this->patch( $key , [ 'published' => true , 'name' => 'Moon' ] , self::DRAWER ) ;
        $json     = self::json( $response ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertSame( 'unsafeSvg' , $json[ Output::REASON ] ?? null ) ;
        $this->assertSame( [ SvgThreat::EVENT , SvgThreat::SCRIPT ] , $json[ 'threats' ] ?? null ) ;
        $this->assertSame( [ 'Star' , null ] , [ $this->stored( $key )[ Schema::NAME ] , $this->stored( $key )[ Schema::DATE_PUBLISHED ] ] , 'nothing is written' ) ;
    }

    public function testASvgThatOnlyDrawsIsPublished() :void
    {
        $key = $this->drawing( '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h4"/></svg>' ) ;

        $this->assertSame( 200 , $this->patch( $key , [ 'published' => true ] , self::DRAWER )->getStatusCode() ) ;
        $this->assertIsString( $this->stored( $key )[ Schema::DATE_PUBLISHED ] ) ;
    }

    /**
     * The diagnosis tells it : a rule that comes after never takes back what is published.
     */
    public function testASvgAlreadyPublishedIsStillChangedAndWithdrawn() :void
    {
        $key = $this->drawing( '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>' , '2026-01-02T10:00:00Z' ) ;

        $this->assertSame( 200 , $this->patch( $key , [ 'published' => true , 'name' => 'Moon' ] , self::DRAWER )->getStatusCode() ) ;
        $this->assertSame( '2026-01-02T10:00:00Z' , $this->stored( $key )[ Schema::DATE_PUBLISHED ] ) ;

        $this->assertSame( 200 , $this->patch( $key , [ 'published' => false ] , self::DRAWER )->getStatusCode() ) ;
        $this->assertNull( $this->stored( $key )[ Schema::DATE_PUBLISHED ] ) ;
    }
}
