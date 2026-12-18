<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionProperty ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaCatalogueField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\DocumentsModel ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use function oihana\api\medias\helpers\mediaTrashCondition ;

/**
 * Tests of {@see MediasController::listCatalogues()} — the catalogues the caller reads, with what he may do in them and
 * how many media they hold.
 *
 * The test declares `posters`, `datasheets` and `invoices`, in that order.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerCataloguesTest extends MediasControllerTestCase
{
    /**
     * The queries the model was given.
     *
     * @var list<array<mixed>>
     */
    private array $queries = [] ;

    /**
     * Records in memory : `[ catalogue , trashed ]`.
     *
     * @var list<array{0: string, 1: bool}>
     */
    private array $stored =
    [
        [ 'posters'    , false ] ,
        [ 'posters'    , false ] ,
        [ 'posters'    , true  ] ,
        [ 'datasheets' , false ] ,
        [ 'invoices'   , false ] ,
    ] ;

    /**
     * Lists the catalogues as the user `u42` granted the given capabilities, or as nobody.
     *
     * @param list<string>    $granted
     * @param Catalogues|null $register The register of the catalogues, instead of the one of the test.
     *
     * @return array<mixed>
     */
    private function catalogues( array $granted , ?string $userId = 'u42' , ?Catalogues $register = null ) :array
    {
        $controller = $this->controller( $granted ) ;

        if ( $register !== null )
        {
            new ReflectionProperty( MediasController::class , 'catalogues' )->setValue( $controller , $register ) ;
        }

        new ReflectionProperty( MediasController::class , 'model' )->setValue( $controller , $this->counter() ) ;

        $response = $controller->listCatalogues( $this->request( 'GET' , '/medias/catalogues' , $userId ) , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 200 , $response->getStatusCode() ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;

        return (array) ( $body[ 'result' ] ?? [] ) ;
    }

    /**
     * A model that counts the records by catalogue, under the catalogues and the trash rule the query carries.
     */
    private function counter() :DocumentsModel
    {
        $model = $this->createStub( DocumentsModel::class ) ;

        $model->method( 'list' )->willReturnCallback
        (
            function ( array $init = [] ) :array
            {
                $this->queries[] = $init ;

                $readable   = (array) ( ( (array) ( $init[ Arango::BINDS ] ?? [] ) )[ MediasController::BIND ] ?? [] ) ;
                $outOfTrash = in_array( mediaTrashCondition() , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) , true ) ;
                $totals     = [] ;

                foreach ( $this->stored as [ $catalogue , $trashed ] )
                {
                    if ( in_array( $catalogue , $readable , true ) && !( $outOfTrash && $trashed ) )
                    {
                        $totals[ $catalogue ] = ( $totals[ $catalogue ] ?? 0 ) + 1 ;
                    }
                }

                $rows = [] ;

                foreach ( $totals as $catalogue => $total )
                {
                    $rows[] = (object) [ MediaProp::CATALOGUE => $catalogue , MediaCatalogueField::TOTAL => $total ] ;
                }

                return $rows ;
            }
        ) ;

        return $model ;
    }

    public function testListsTheCataloguesTheCallerReadsInTheOrderOfTheConfiguration() :void
    {
        $catalogues = $this->catalogues( [ 'catalogue.invoices' , 'catalogue.posters' , 'upload.posters' , 'manage.invoices' ] ) ;

        $this->assertSame( [ 'posters' , 'invoices' ] , array_column( $catalogues , 'key' ) ) ;
        $this->assertSame( [ 'upload' => true  , 'manage' => false , 'publish' => false ] , $catalogues[ 0 ][ 'can' ] ) ;
        $this->assertSame( [ 'upload' => false , 'manage' => true  , 'publish' => false ] , $catalogues[ 1 ][ 'can' ] ) ;
        $this->assertSame( 'Posters' , $catalogues[ 0 ][ 'name' ] ) ;
        $this->assertSame( [ 'image/*' ] , $catalogues[ 0 ][ 'mimeTypes' ] ) ;
    }

    public function testAnArchivedCatalogueLeavesTheList() :void
    {
        $register = new Catalogues
        ([
            new Catalogue( 'posters'  , 'Posters'  , [ 'image/webp' ] , 4096 , maxPixels : 1000 , active : false ) ,
            new Catalogue( 'invoices' , 'Invoices' , [ 'application/pdf' ] , 4096 ) ,
        ]) ;

        $catalogues = $this->catalogues( [ 'catalogue.invoices' , 'catalogue.posters' ] , register : $register ) ;

        $this->assertSame( [ 'invoices' ] , array_column( $catalogues , 'key' ) ) ;
    }

    public function testCountsTheMediaOutOfTheTrashInOneQuery() :void
    {
        $catalogues = $this->catalogues( [ 'catalogue.posters' , 'catalogue.datasheets' ] ) ;

        $this->assertSame( [ 2 , 1 ] , array_column( $catalogues , 'total' ) ) ;
        $this->assertCount( 1 , $this->queries ) ;

        $query = $this->queries[ 0 ] ;

        $this->assertSame( [ 'posters' , 'datasheets' ] , ( (array) $query[ Arango::BINDS ] )[ MediasController::BIND ] ) ;
        $this->assertContains( mediaTrashCondition() , (array) $query[ Arango::CONDITIONS ] ) ;
        $this->assertArrayHasKey( AQL::AGGREGATE , (array) $query[ Arango::COLLECT ] ) ;
    }

    public function testACatalogueWithoutMediaCountsNone() :void
    {
        $this->stored = [] ;

        $this->assertSame( [ 0 ] , array_column( $this->catalogues( [ 'catalogue.invoices' ] ) , 'total' ) ) ;
    }

    public function testNoCatalogueIsAnEmptyListWithoutAQuery() :void
    {
        $this->assertSame( [] , $this->catalogues( [ 'upload.posters' , 'manage.posters' ] ) ) ;
        $this->assertSame( [] , $this->catalogues( [ 'catalogue.posters' ] , null ) ) ;
        $this->assertSame( [] , $this->queries ) ;
    }
}
