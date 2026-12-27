<?php

namespace tests\oihana\api\medias\controllers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\arango\enums\Arango ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use ReflectionMethod ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use xyz\oihana\schema\medias\ImageObject ;

use function oihana\api\medias\helpers\mediaPurgeDate ;
use function oihana\files\storage\hashPath ;

/**
 * Tests of {@see MediasController::patch()}, {@see MediasController::delete()}, {@see MediasController::restore()}
 * and {@see MediasController::purge()} : change a record, throw it away, bring it back, remove it for good.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerTrashTest extends MediasControllerTestCase
{
    /**
     * The capabilities of a manager of the posters.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' ] ;

    /**
     * Asks a method of the controller about a media, and returns its response.
     *
     * @param list<string>              $granted The capabilities of the caller.
     * @param array<string, mixed>|null $body    The body of the request.
     */
    private function ask( string $method , array $granted , string $key , ?array $body = null ) :Response
    {
        $request = $this->request( 'POST' , '/medias/' . $key ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->controller( $granted )->{ $method }( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Returns the SHA-256 hash of a file.
     */
    private static function hash( string $file ) :string
    {
        return (string) hash_file( 'sha256' , $file ) ;
    }

    /**
     * Records a file through the way in, and returns the key of its record.
     */
    private function record( string $catalogue , string $file ) :string
    {
        $record = $this->recorder()->record( $catalogue , $file , MediaProvenance::UPLOADED , [ Schema::NAME => 'Facade' ] ) ;

        $this->assertIsObject( $record ) ;

        $key = $record->{ Schema::_KEY } ?? null ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    /**
     * Changes a media, and returns the status of the response ; the caller manages the posters and the sheets, unless he is
     * given other capabilities.
     *
     * @param array<string, mixed> $body
     * @param list<string>         $granted
     */
    private function changed( string $key , array $body , array $granted = [ ...self::MANAGER , 'catalogue.sheets' , 'manage.sheets' ] ) :int
    {
        return $this->ask( 'patch' , $granted , $key , $body )->getStatusCode() ;
    }

    public function testAManagerChangesTheProperties() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        $response = $this->ask( 'patch' , self::MANAGER , $key , [ Schema::NAME => '  North facade ' , Schema::CAPTION => 'Seen from the street' ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( 'North facade'         , $this->records->find( $key )[ Schema::NAME    ] ?? null ) ;
        $this->assertSame( 'Seen from the street' , $this->records->find( $key )[ Schema::CAPTION ] ?? null ) ;
    }

    public function testAnEmptyTextOrNullClearsAProperty() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        $this->ask( 'patch' , self::MANAGER , $key , [ Schema::NAME => '' , Schema::CAPTION => null ] ) ;

        $this->assertNull( $this->records->find( $key )[ Schema::NAME    ] ?? null ) ;
        $this->assertNull( $this->records->find( $key )[ Schema::CAPTION ] ?? null ) ;
    }

    public function testWhatTheWayInReadIsNeverWrittenByHand() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        foreach ( [ MediaProp::CATALOGUE => 'invoices' , Schema::SHA256 => 'x' , Schema::ENCODING_FORMAT => 'image/gif' , MediaProp::TRASHED => null ] as $field => $value )
        {
            $response = $this->ask( 'patch' , self::MANAGER , $key , [ $field => $value ] ) ;

            $this->assertSame( 422 , $response->getStatusCode() , $field ) ;
        }

        $this->assertSame( 'posters' , $this->records->find( $key )[ MediaProp::CATALOGUE ] ?? null ) ;
    }

    /**
     * What is told of a file is changed with the right of its caption, for the type of the file only ; null clears it.
     */
    public function testWhatIsToldOfAFileIsChangedForItsType() :void
    {
        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' , 'video/*' ] , 1048576 , maxPixels : 1000000 ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ]     , 1048576 ) ,
        ]) ;

        $film  = $this->record( 'posters' , $this->mp4() ) ;
        $image = $this->record( 'posters' , $this->png() ) ;
        $sheet = $this->record( 'sheets'  , $this->pdf() ) ;
        $told  = fn( string $key ) :array => array_intersect_key( $this->records->find( $key ) ?? [] , array_flip( MediaUploadField::FACT_FIELDS ) ) ;

        $this->assertSame( 200 , $this->changed( $film , [ 'duration' => 192.4 , 'width' => 1920 , 'height' => 1080 , 'peaks' => [ 0.061 , 1 ] ] ) ) ;
        $this->assertEquals( [ 'duration' => 192.4 , 'width' => 1920 , 'height' => 1080 , 'peaks' => [ 0.06 , 1.0 ] ] , $told( $film ) ) ;

        $this->assertSame( 200 , $this->changed( $film , [ 'peaks' => null , Schema::CAPTION => 'The fair' ] ) ) ;
        $this->assertEquals( [ 'duration' => 192.4 , 'width' => 1920 , 'height' => 1080 , 'peaks' => null ] , $told( $film ) , 'the others stay' ) ;

        $this->assertSame( 200 , $this->changed( $sheet , [ 'numberOfPages' => 12 ] ) ) ;
        $this->assertSame( [ 'numberOfPages' => 12 ] , $told( $sheet ) ) ;

        $before = $this->records->records ;

        $this->assertSame( 422 , $this->changed( $film  , [ 'numberOfPages' => 12 ] ) ) ;
        $this->assertSame( 422 , $this->changed( $film  , [ 'width' => null ] ) , 'the height would stay alone' ) ;
        $this->assertSame( 422 , $this->changed( $film  , [ 'duration' => 'long' ] ) ) ;
        $this->assertSame( 422 , $this->changed( $image , [ 'width' => 9999 , 'height' => 9999 ] ) , 'the size of an image is measured' ) ;
        $this->assertSame( 422 , $this->changed( $image , [ 'width' => null , 'height' => null ] ) ) ;
        $this->assertSame( 403 , $this->changed( $film  , [ 'duration' => 12 ] , [ 'catalogue.posters' ] ) , 'reading is not changing' ) ;
        $this->assertSame( $before , $this->records->records ) ;
    }

    public function testAnUnreadableBodyIsRefused() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        $this->assertSame( 422 , $this->ask( 'patch' , self::MANAGER , $key , [] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , self::MANAGER , $key , [ Schema::NAME => 42 ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , self::MANAGER , $key , [ Schema::EXPIRES => 'someday' ] )->getStatusCode() ) ;
    }

    public function testTheRightsOfUseAskForTheirCapability() :void
    {
        $key  = $this->record( 'posters' , $this->png() ) ;
        $body = [ Schema::LICENSE => 'CC-BY-4.0' , Schema::EXPIRES => '2030-01-01' ] ;

        $this->assertRefused( 403 , 'rightsOfUse' , $this->ask( 'patch' , self::MANAGER , $key , $body ) ) ;
        $this->assertNull( $this->records->find( $key )[ Schema::LICENSE ] ?? null ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , [ ...self::MANAGER , 'FIELDS:rights.update' ] , $key , $body )->getStatusCode() ) ;
        $this->assertSame( 'CC-BY-4.0' , $this->records->find( $key )[ Schema::LICENSE ] ?? null ) ;
    }

    public function testTheEndOfTheRightsIsStoredAsAMomentInUtc() :void
    {
        $key     = $this->record( 'posters' , $this->png() ) ;
        $granted = [ ...self::MANAGER , 'FIELDS:rights.update' ] ;

        foreach ( [ '2030-01-01' => '2030-01-01T00:00:00Z' , '2030-03-31T23:59:59+02:00' => '2030-03-31T21:59:59Z' ] as $given => $stored )
        {
            $this->assertSame( 200 , $this->ask( 'patch' , $granted , $key , [ Schema::EXPIRES => $given ] )->getStatusCode() ) ;
            $this->assertSame( $stored , $this->records->find( $key )[ Schema::EXPIRES ] ?? null ) ;
        }

        $this->assertSame( 200 , $this->ask( 'patch' , $granted , $key , [ Schema::EXPIRES => 'tomorrow' ] )->getStatusCode() ) ;
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T00:00:00Z$/' , (string) ( $this->records->find( $key )[ Schema::EXPIRES ] ?? '' ) , 'a relative date is fixed when it is written' ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , $granted , $key , [ Schema::EXPIRES => null ] )->getStatusCode() ) ;
        $this->assertNull( $this->records->find( $key )[ Schema::EXPIRES ] ?? null ) ;
    }

    public function testReadingWithoutManagingIsForbidden() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        $this->assertSame( 403 , $this->ask( 'patch'  , [ 'catalogue.posters' ] , $key , [ Schema::NAME => 'x' ] )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->ask( 'delete' , [ 'catalogue.posters' ] , $key )->getStatusCode() ) ;
    }

    public function testAMediaOfACatalogueNotReadIsNotFound() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        $this->assertSame( 404 , $this->ask( 'patch'  , [ 'manage.posters' ] , $key , [ Schema::NAME => 'x' ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , [ 'manage.posters' ] , $key )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , self::MANAGER , '999' )->getStatusCode() ) ;
    }

    public function testDeletingPutsTheMediaInTheTrash() :void
    {
        $file = $this->png() ;
        $key  = $this->record( 'posters' , $file ) ;

        $response = $this->ask( 'delete' , self::MANAGER , $key ) ;
        $record   = $this->records->find( $key ) ;

        $this->assertSame( 204 , $response->getStatusCode() ) ;
        $this->assertIsArray( $record ) ;
        $this->assertIsString( $record[ MediaProp::TRASHED ] ?? null ) ;
        $this->assertSame( self::USER , $record[ MediaProp::TRASHED_BY ] ?? null , 'the user, by its key' ) ;
        $this->assertSame( mediaPurgeDate( $record[ MediaProp::TRASHED ] , 30 ) , $record[ MediaProp::PURGE_DATE ] ?? null , 'written once, with the days of the catalogue now' ) ;
        $this->assertFileExists( $this->root . '/' . hashPath( self::hash( $file ) ) ) ;
    }

    public function testAMediaInTheTrashIsOutOfEveryReading() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        $this->ask( 'delete' , self::MANAGER , $key ) ;

        $this->assertSame( 404 , $this->ask( 'content' , self::MANAGER , $key )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'patch'   , self::MANAGER , $key , [ Schema::NAME => 'x' ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'delete'  , self::MANAGER , $key )->getStatusCode() ) ;
    }

    public function testRestoringTakesTheMediaOutOfTheTrash() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        $this->assertSame( 404 , $this->ask( 'restore' , self::MANAGER , $key )->getStatusCode() , 'a media out of the trash is not restored' ) ;

        $this->ask( 'delete' , self::MANAGER , $key ) ;

        $this->assertSame( 403 , $this->ask( 'restore' , [ 'catalogue.posters' ] , $key )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->ask( 'restore' , self::MANAGER , $key )->getStatusCode() ) ;

        $this->assertNull( $this->records->find( $key )[ MediaProp::TRASHED    ] ?? null ) ;
        $this->assertNull( $this->records->find( $key )[ MediaProp::TRASHED_BY ] ?? null ) ;
        $this->assertNull( $this->records->find( $key )[ MediaProp::PURGE_DATE ] ?? null ) ;
        $this->assertSame( 200 , $this->ask( 'content' , self::MANAGER , $key )->getStatusCode() ) ;
    }

    public function testPurgingRemovesTheRecordAndItsFile() :void
    {
        $file = $this->png() ;
        $key  = $this->record( 'posters' , $file ) ;

        $this->assertSame( 404 , $this->ask( 'purge' , self::MANAGER , $key )->getStatusCode() , 'a media out of the trash is not purged' ) ;

        $this->ask( 'delete' , self::MANAGER , $key ) ;

        $this->assertSame( 403 , $this->ask( 'purge' , [ 'catalogue.posters' ] , $key )->getStatusCode() ) ;
        $this->assertSame( 204 , $this->ask( 'purge' , self::MANAGER , $key )->getStatusCode() ) ;

        $this->assertNull( $this->records->find( $key ) ) ;
        $this->assertFileDoesNotExist( $this->root . '/' . hashPath( self::hash( $file ) ) ) ;
    }

    public function testAFileHeldByAnotherRecordStays() :void
    {
        $manager = [ 'catalogue.invoices' , 'manage.invoices' ] ;
        $file    = $this->pdf() ;
        $path    = $this->root . '/' . hashPath( self::hash( $file ) ) ;
        $first   = $this->record( 'invoices' , $file ) ;
        $second  = $this->record( 'invoices' , $file ) ;

        $this->assertNotSame( $first , $second , 'the catalogue allows duplicates' ) ;

        $this->ask( 'delete' , $manager , $first ) ;
        $this->ask( 'purge'  , $manager , $first ) ;

        $this->assertNull( $this->records->find( $first ) ) ;
        $this->assertFileExists( $path , 'the second record still holds the file' ) ;

        $this->ask( 'delete' , $manager , $second ) ;
        $this->ask( 'purge'  , $manager , $second ) ;

        $this->assertFileDoesNotExist( $path ) ;
    }

    public function testTheTrashIsAListOfTheMediaThrownAway() :void
    {
        $controller = new class extends MediasController
        {
            /**
             * The options of the last list asked.
             *
             * @var array<string,mixed>
             */
            public array $listed = [] ;

            public function __construct() {}

            /**
             * Keeps the options of the list, and lists nothing.
             *
             * @param array<string,mixed> $args
             * @param array<string,mixed> $init
             */
            public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
            {
                $this->listed = $init ;
                return null ;
            }
        } ;

        $controller->trash( null , null , [] , [ Arango::CONDITIONS => 'doc.nature == "hosted"' ] ) ;

        $this->assertSame( [ 'doc.nature == "hosted"' , 'doc.trashed != null' ] , $controller->listed[ Arango::CONDITIONS ] ) ;
    }

    public function testEachMediaOfTheTrashGetsTheDayOfItsPurge() :void
    {
        $result =
        [
            (object) [ MediaProp::CATALOGUE => 'posters'  , MediaProp::TRASHED => '2027-01-12T09:30:00Z' ] ,
            (object) [ MediaProp::CATALOGUE => 'archives' , MediaProp::TRASHED => '2027-01-12T09:30:00Z' ] ,
            new ImageObject( [ MediaProp::CATALOGUE => 'posters' , MediaProp::TRASHED => '2027-01-12T09:30:00Z' ] ) ,
        ] ;

        $init = [ Arango::CONDITIONS => [ 'doc.trashed != null' ] ] ;

        new ReflectionMethod( MediasController::class , 'afterModelCall' )->invokeArgs( $this->controller() , [ null , &$init , &$result ] ) ;

        $this->assertSame( '2027-02-11T09:30:00Z' , $result[ 0 ]->{ MediaProp::PURGE_DATE } , 'the form of trashed, to the second' ) ;
        $this->assertNull( $result[ 1 ]->{ MediaProp::PURGE_DATE } , 'a catalogue no longer declared' ) ;
        $this->assertSame( '2027-02-11T09:30:00Z' , $result[ 2 ]->{ MediaProp::PURGE_DATE } , 'a media of its class' ) ;
    }

    public function testTheDayWrittenIsTheDayOfThePurgeWhateverTheCatalogueKeepsToday() :void
    {
        $result = [ (object) [ MediaProp::CATALOGUE => 'posters' , MediaProp::TRASHED => '2027-01-12T09:30:00Z' , MediaProp::PURGE_DATE => '2027-01-19T09:30:00Z' ] ] ;
        $init   = [ Arango::CONDITIONS => [ 'doc.trashed != null' ] ] ;

        new ReflectionMethod( MediasController::class , 'afterModelCall' )->invokeArgs( $this->controller() , [ null , &$init , &$result ] ) ;

        $this->assertSame( '2027-01-19T09:30:00Z' , $result[ 0 ]->{ MediaProp::PURGE_DATE } , 'not the 30 days posters keeps today' ) ;
    }

    public function testAListOutOfTheTrashGetsNoDayOfPurge() :void
    {
        $result = [ (object) [ MediaProp::CATALOGUE => 'posters' ] ] ;
        $init   = [ Arango::CONDITIONS => [ 'doc.trashed == null' ] ] ;

        new ReflectionMethod( MediasController::class , 'afterModelCall' )->invokeArgs( $this->controller() , [ null , &$init , &$result ] ) ;

        $this->assertObjectNotHasProperty( MediaProp::PURGE_DATE , $result[ 0 ] ) ;
    }
}
