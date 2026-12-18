<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaCatalogues ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaUnadmittedFormats ;

/**
 * Tests of {@see mediaUnadmittedFormats()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaUnadmittedFormatsTest extends TestCase
{
    /**
     * Returns the register : `posters` takes the images but SVG, `sheets` the PDF.
     */
    private static function catalogues() :Catalogues
    {
        return Catalogues::fromDocuments
        ([
            [ Schema::_KEY => 'posters' , MediaConfig::MIME_TYPES => [ 'image/*' ] , MediaConfig::MAX_BYTES => 1024 , MediaConfig::MAX_PIXELS => 100 ] ,
            [ Schema::_KEY => 'sheets'  , MediaConfig::MIME_TYPES => [ 'application/pdf' ] , MediaConfig::MAX_BYTES => 1024 ] ,
        ]) ;
    }

    /**
     * Returns a model that answers the rows given, and keeps the query it received.
     *
     * @param list<array{0: string|null, 1: string|null, 2: bool, 3: int}> $rows Each row : the catalogue, the type, in
     *                                                                         the trash, the count.
     */
    private static function model( array $rows ) :ListModel
    {
        return new class( $rows ) implements ListModel
        {
            /**
             * The query the model received.
             *
             * @var array<mixed>
             */
            public array $query = [] ;

            /**
             * @param list<array{0: string|null, 1: string|null, 2: bool, 3: int}> $rows
             */
            public function __construct( private readonly array $rows )
            {
            }

            /**
             * @param array<mixed> $init
             *
             * @return list<object>
             */
            public function list( array $init = [] ) :array
            {
                $this->query = $init ;

                return array_map
                (
                    static fn( array $row ) :object => (object)
                    [
                        MediaProp::CATALOGUE    => $row[ 0 ] ,
                        Schema::ENCODING_FORMAT => $row[ 1 ] ,
                        MediaProp::TRASHED      => $row[ 2 ] ,
                        MediaCatalogues::COUNT  => $row[ 3 ] ,
                    ] ,
                    $this->rows
                ) ;
            }
        } ;
    }

    public function testTellsTheTypesEachCatalogueNoLongerTakes() :void
    {
        $model = self::model
        ([
            [ 'posters' , 'image/webp'      , false , 30 ] ,
            [ 'posters' , 'image/svg+xml'   , false , 2  ] ,
            [ 'posters' , 'application/pdf' , false , 1  ] ,
            [ 'sheets'  , 'application/pdf' , false , 12 ] ,
            [ 'sheets'  , 'text/plain'      , false , 4  ] ,
        ]) ;

        $this->assertSame
        (
            [
                'posters' => [ 'image/svg+xml' => 2 , 'application/pdf' => 1 ] ,
                'sheets'  => [ 'text/plain' => 4 ] ,
            ] ,
            mediaUnadmittedFormats( $model , self::catalogues() )
        ) ;

        $this->assertArrayHasKey( Arango::COLLECT , $model->query ) ;
    }

    public function testTheTrashCountsOnlyWhenAsked() :void
    {
        $rows =
        [
            [ 'sheets' , 'text/plain' , false , 4 ] ,
            [ 'sheets' , 'text/plain' , true  , 3 ] ,
            [ 'sheets' , 'text/csv'   , true  , 1 ] ,
        ] ;

        $this->assertSame( [ 'sheets' => [ 'text/plain' => 4 ] ] , mediaUnadmittedFormats( self::model( $rows ) , self::catalogues() ) ) ;
        $this->assertSame( [ 'sheets' => [ 'text/plain' => 7 , 'text/csv' => 1 ] ] , mediaUnadmittedFormats( self::model( $rows ) , self::catalogues() , true ) ) ;
    }

    public function testACatalogueTheRegisterDoesNotKnowIsLeftOut() :void
    {
        $model = self::model
        ([
            [ 'archive' , 'text/plain' , false , 9 ] ,
            [ null      , 'text/plain' , false , 1 ] ,
        ]) ;

        $this->assertSame( [] , mediaUnadmittedFormats( $model , self::catalogues() ) ) ;
    }

    public function testAMediaWithoutATypeIsNotTaken() :void
    {
        $model = self::model( [ [ 'posters' , null , false , 1 ] ] ) ;

        $this->assertSame( [ 'posters' => [ '' => 1 ] ] , mediaUnadmittedFormats( $model , self::catalogues() ) ) ;
    }
}
