<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionMethod ;
use ReflectionProperty ;

use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaCatalogues ;
use oihana\arango\controllers\enums\ModelOperation ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\DocumentsModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

/**
 * Tests of the parameter `admitted` of a list or a count in {@see MediasController} : the media their catalogue no
 * longer takes, or only those it takes.
 *
 * `posters` takes the images but SVG : its records are 4 WebP, 2 SVG out of the trash and 1 in it ; `datasheets` takes
 * the PDF : 3 PDF, 1 text.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerAdmittedTest extends MediasControllerTestCase
{
    /**
     * Asks the hook of the model of a controller for an operation, with the query given, and returns the init array.
     *
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    private function prepare( string $operation , array $query ) :array
    {
        $controller = $this->controller( [ 'catalogue.posters' , 'catalogue.datasheets' ] ) ;

        $model = $this->createStub( DocumentsModel::class ) ;

        $model->method( 'list' )->willReturn
        ([
            (object) [ MediaProp::CATALOGUE => 'posters'    , Schema::ENCODING_FORMAT => 'image/webp'      , MediaProp::TRASHED => false , MediaCatalogues::COUNT => 4 ] ,
            (object) [ MediaProp::CATALOGUE => 'posters'    , Schema::ENCODING_FORMAT => 'image/svg+xml'   , MediaProp::TRASHED => false , MediaCatalogues::COUNT => 2 ] ,
            (object) [ MediaProp::CATALOGUE => 'posters'    , Schema::ENCODING_FORMAT => 'image/svg+xml'   , MediaProp::TRASHED => true  , MediaCatalogues::COUNT => 1 ] ,
            (object) [ MediaProp::CATALOGUE => 'datasheets' , Schema::ENCODING_FORMAT => 'application/pdf' , MediaProp::TRASHED => false , MediaCatalogues::COUNT => 3 ] ,
            (object) [ MediaProp::CATALOGUE => 'datasheets' , Schema::ENCODING_FORMAT => 'text/plain'      , MediaProp::TRASHED => true  , MediaCatalogues::COUNT => 1 ] ,
        ]) ;

        new ReflectionProperty( MediasController::class , 'model' )->setValue( $controller , $model ) ;

        $init    = [ Arango::OPERATION => $operation ] ;
        $request = $this->request( 'GET' , '/medias' )->withQueryParams( $query ) ;

        new ReflectionMethod( MediasController::class , 'beforeModelCall' )->invokeArgs( $controller , [ $request , &$init ] ) ;

        return $init ;
    }

    public function testKeepsTheMediaTheirCatalogueNoLongerTakes() :void
    {
        foreach ( [ ModelOperation::LIST , ModelOperation::COUNT ] as $operation )
        {
            $init = $this->prepare( $operation , [ MediasController::ADMITTED => 'false' ] ) ;

            $this->assertContains( '[doc.catalogue, (doc.nature == \'embedded\' ? doc.source.name : doc.encodingFormat)] IN @mediasAdmission' , (array) $init[ Arango::CONDITIONS ] ) ;
            $this->assertSame
            (
                [ [ 'posters' , 'image/svg+xml' ] , [ 'datasheets' , 'text/plain' ] ] ,
                ( (array) $init[ Arango::BINDS ] )[ MediasController::BIND_ADMISSION ] ,
                'the trash too : the type of a media of the trash is judged as the others'
            ) ;
        }
    }

    public function testKeepsOnlyTheMediaTheirCatalogueTakes() :void
    {
        $init = $this->prepare( ModelOperation::LIST , [ MediasController::ADMITTED => 'true' ] ) ;

        $this->assertContains( '[doc.catalogue, (doc.nature == \'embedded\' ? doc.source.name : doc.encodingFormat)] NOT IN @mediasAdmission' , (array) $init[ Arango::CONDITIONS ] ) ;
    }

    public function testOnlyAListOrACountAsksIt() :void
    {
        $this->assertArrayNotHasKey( MediasController::BIND_ADMISSION , (array) $this->prepare( ModelOperation::GET , [ MediasController::ADMITTED => 'false' ] )[ Arango::BINDS ] ) ;
        $this->assertArrayNotHasKey( MediasController::BIND_ADMISSION , (array) $this->prepare( ModelOperation::LIST , [] )[ Arango::BINDS ] ) ;
    }

    public function testAnyOtherValueIsABadRequest() :void
    {
        try
        {
            $this->prepare( ModelOperation::LIST , [ MediasController::ADMITTED => 'no' ] ) ;
            $this->fail( 'The value should be refused.' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertSame( 400 , $exception->getCode() ) ;
        }
    }
}
