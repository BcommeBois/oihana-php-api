<?php

namespace tests\oihana\api\medias\controllers ;

use Imagick ;
use ImagickPixel ;
use ReflectionClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\embeds\MediaEmbedRecorder ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\Storages ;
use oihana\arango\enums\Arango ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\RequestAttribute ;
use oihana\files\storage\DiskStorage ;
use oihana\models\interfaces\DocumentsModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\medias\MediaFoldersModel ;
use tests\oihana\api\medias\MediaRecordsModel ;

use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\files\deleteDirectory ;
use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\controllers\traits\MediaRefusalAssertionTrait ;

/**
 * The common ground of the tests of the sending and the content of {@see MediasController} : the catalogues
 * `posters` (images, rule `reuse`), `datasheets` (PDF, rule `refuse`) and `invoices` (PDF), a disk storage in a
 * temporary directory, the records kept in memory, and an enforcer that grants the capabilities given.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
abstract class MediasControllerTestCase extends TestCase
{
    use MediaAccountsStubTrait ,
        MediaRefusalAssertionTrait ;

    /**
     * The catalogues.
     */
    protected Catalogues $catalogues ;

    /**
     * The way in of a media of another site, when a test gives one.
     */
    protected ?MediaEmbedRecorder $embedRecorder = null ;

    /**
     * The folders, in memory.
     */
    protected MediaFoldersModel $folderRecords ;

    /**
     * The records, in memory.
     */
    protected MediaRecordsModel $records ;

    /**
     * The root of the disk storage.
     */
    protected string $root ;

    /**
     * The storages.
     */
    protected Storages $storages ;

    /**
     * The directory of the files of a test.
     */
    protected string $work ;

    protected function setUp() :void
    {
        $base = sys_get_temp_dir() . '/medias-controller-' . bin2hex( random_bytes( 6 ) ) ;

        $this->root = $base . '/storage' ;
        $this->work = $base . '/work' ;

        mkdir( $this->root , 0700 , true ) ;
        mkdir( $this->work , 0700 , true ) ;

        $this->folderRecords = new MediaFoldersModel() ;
        $this->records       = new MediaRecordsModel() ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'posters'    , 'Posters'    , [ 'image/*' ]         , 1048576 , maxPixels : 1000000 , duplicates : MediaDuplicates::REUSE  ) ,
            new Catalogue( 'datasheets' , 'Datasheets' , [ 'application/pdf' ] , 1048576 , duplicates : MediaDuplicates::REFUSE ) ,
            new Catalogue( 'invoices'   , 'Invoices'   , [ 'application/pdf' ] , 1048576 ) ,
        ]) ;

        $this->storages = new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( dirname( $this->root ) ) ;
    }

    /**
     * Builds the controller, granting the given capabilities on `/medias` to the user `u42` — `PARAM:` ones without
     * their prefix, the others with it (`FIELDS:rights.update`) — and the service `72002` calling when `$m2m` is true.
     *
     * @param list<string> $granted
     */
    protected function controller( array $granted = [] , bool $m2m = false ) :MediasController
    {
        $reflection = new ReflectionClass( MediasController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias'
                && in_array( $prefix === CapabilityAction::PARAM ? $capability : $prefix . ':' . $capability , $granted , true )
        ) ;

        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $this->catalogues ) ;
        $reflection->getProperty( 'embedRecorder'      )->setValue( $controller , $this->embedRecorder ) ;
        $reflection->getProperty( 'folders'            )->setValue( $controller , new MediaFolders( $this->folderRecords , $this->records ) ) ;
        $reflection->getProperty( 'model'              )->setValue( $controller , $this->model() ) ;
        $reflection->getProperty( 'purger'             )->setValue( $controller , $this->purger() ) ;
        $reflection->getProperty( 'recorder'           )->setValue( $controller , $this->recorder() ) ;
        $reflection->getProperty( 'storages'           )->setValue( $controller , $this->storages ) ;

        return $this->withAccounts( $controller , $m2m ) ;
    }

    /**
     * Writes a small PNG image in the directory of the test.
     */
    protected function png( string $color = 'white' ) :string
    {
        $file  = $this->work . '/' . bin2hex( random_bytes( 4 ) ) . '.png' ;
        $image = new Imagick() ;

        $image->newImage( 20 , 10 , new ImagickPixel( $color ) ) ;
        $image->setImageFormat( 'png' ) ;
        $image->writeImage( $file ) ;
        $image->clear() ;

        return $file ;
    }

    /**
     * Writes a small PDF in the directory of the test.
     */
    protected function pdf( string $text = 'datasheet' ) :string
    {
        $file = $this->work . '/' . bin2hex( random_bytes( 4 ) ) . '.pdf' ;

        file_put_contents( $file , "%PDF-1.4\n% " . $text . "\n%%EOF\n" ) ;

        return $file ;
    }

    /**
     * Writes the start of a video in the directory of the test.
     */
    protected function mp4( string $text = 'film' ) :string
    {
        $file = $this->work . '/' . bin2hex( random_bytes( 4 ) ) . '.mp4' ;

        file_put_contents( $file , "\0\0\0\x18ftypmp42\0\0\0\0mp42isom" . $text ) ;

        return $file ;
    }

    /**
     * The way out, over the catalogues, the storages and the records of the test.
     */
    protected function purger() :MediaPurger
    {
        return new MediaPurger( $this->catalogues , $this->storages , $this->records ) ;
    }

    /**
     * The way in, over the catalogues, the storages and the records of the test.
     */
    protected function recorder() :MediaRecorder
    {
        return new MediaRecorder( $this->catalogues , $this->storages , $this->records ) ;
    }

    /**
     * Returns a request of the user `u42`, or of nobody.
     */
    protected function request( string $method , string $path , ?string $userId = 'u42' ) :Request
    {
        $request = new ServerRequestFactory()->createServerRequest( $method , $path ) ;

        return $userId === null ? $request : $request->withAttribute( RequestAttribute::USER_ID , $userId ) ;
    }

    protected function response() :Response
    {
        return new SlimResponse() ;
    }

    /**
     * Decodes the body of a response.
     *
     * @return array<mixed>
     */
    protected static function json( Response $response ) :array
    {
        $json = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $json ) ? $json : [] ;
    }

    /**
     * Whether the branches of the shares of a rule open a record : its key among the media shared, a folder shared on
     * its path, or the caller among its accounts.
     *
     * @param array<string, mixed> $record
     * @param array<mixed>         $binds
     */
    private static function shared( array $record , array $binds ) :bool
    {
        $me = $binds[ MediasController::BIND . MediasController::BIND_SHARED_ME ] ?? null ;

        if ( in_array( $record[ Schema::_KEY ] , (array) ( $binds[ MediasController::BIND . MediasController::BIND_SHARED_MEDIA ] ?? [] ) , true ) )
        {
            return true ;
        }

        foreach ( $binds as $name => $folder )
        {
            if ( str_starts_with( (string) $name , MediasController::BIND . MediasController::BIND_SHARED_FOLDER ) && in_array( $folder , (array) ( $record[ MediaProp::ANCESTORS ] ?? [] ) , true ) )
            {
                return true ;
            }
        }

        return $me !== null && ( ( $record[ Schema::OWNER ] ?? null ) === $me || ( $record[ Schema::AUTHOR ] ?? null ) === $me || in_array( $me , (array) ( $record[ Schema::CONTRIBUTOR ] ?? [] ) , true ) ) ;
    }

    /**
     * The model of the controller : it reads the records in memory, under the rule of the catalogues and of the trash
     * it is given, returns only the fields asked, as a model would, and writes the records in memory.
     */
    private function model() :DocumentsModel
    {
        $model = $this->createStub( DocumentsModel::class ) ;

        $model->method( 'get' )->willReturnCallback
        (
            function ( array $init = [] ) :?object
            {
                $binds    = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
                $readable   = array_key_exists( MediasController::BIND , $binds ) ? (array) $binds[ MediasController::BIND ] : null ;
                $fields     = (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ;
                $conditions = (array) ( $init[ Arango::CONDITIONS ] ?? [] ) ;

                foreach ( $this->records->records as $record )
                {
                    if ( $record[ Schema::_KEY ] !== ( $init[ Arango::VALUE ] ?? null ) )
                    {
                        continue ;
                    }

                    $closedIn = $record[ MediaProp::CLOSED_IN ] ?? null ;

                    $read = $closedIn === null
                          ? $readable === null || in_array( $record[ 'catalogue' ] , $readable , true ) || self::shared( $record , $binds )
                          : $readable === null || in_array( $closedIn , (array) ( $binds[ MediasController::BIND . MediasController::BIND_CLOSED ] ?? [] ) , true ) ;

                    if ( !$read )
                    {
                        return null ;
                    }

                    $trashed = ( $record[ MediaProp::TRASHED ] ?? null ) !== null ;

                    if
                    (
                        ( $trashed  && in_array( mediaTrashCondition()       , $conditions , true ) ) ||
                        ( !$trashed && in_array( mediaTrashCondition( true ) , $conditions , true ) )
                    )
                    {
                        return null ;
                    }

                    return (object) ( $fields === [] ? $record : array_intersect_key( $record , $fields ) ) ;
                }

                return null ;
            }
        ) ;

        $model->method( 'update' )->willReturnCallback( fn( array $init = [] ) :mixed => $this->records->update( $init ) ) ;
        $model->method( 'delete' )->willReturnCallback( fn( array $init = [] ) :mixed => $this->records->delete( $init ) ) ;

        return $model ;
    }
}
