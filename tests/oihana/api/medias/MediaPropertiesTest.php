<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaPropertyChange ;
use oihana\api\medias\enums\MediaPropertyRefusal ;
use oihana\api\medias\exceptions\MediaPropertyRefusedException ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaProperty ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaProperties} : make, change, read, export and import the properties of the types of resource.
 *
 * The type of the test is `shops` ; its catalogue `posters` takes every image, 2 MiB at most.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaProperties::class )]
final class MediaPropertiesTest extends TestCase
{
    private MediaPropertiesModel $model ;

    private MediaProperties $properties ;

    protected function setUp() :void
    {
        $this->model      = new MediaPropertiesModel() ;
        $this->properties = new MediaProperties
        (
            $this->model ,
            new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) ,
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 2097152 , maxPixels : 1000000 ) ] )
        ) ;
    }

    /**
     * @return array<string, mixed>
     */
    private static function photos() :array
    {
        return [ 'resource' => 'shops' , 'name' => 'photos' , 'max' => 12 , 'catalogues' => [ 'posters' ] ] ;
    }

    public function testMakesAPropertyUnderTheKeyOfItsTypeAndName() :void
    {
        $made = $this->properties->create( [ ...self::photos() , 'alternateName' => [ 'fr' => 'Galerie' , 'en' => 'Gallery' ] ] , 'u42' ) ;

        $this->assertNotNull( $made ) ;
        $this->assertSame( [ 'shops.photos' ] , array_keys( $this->model->documents ) ) ;

        $document = $this->model->documents[ 'shops.photos' ] ;

        $this->assertSame( 'u42' , $document[ 'author' ] ) ;
        $this->assertSame( 12 , $document[ 'max' ] ) ;
        $this->assertSame( [] , $document[ 'mimeTypes' ] ) ;
        $this->assertTrue( $document[ 'active' ] ) ;
        $this->assertSame( [ 'fr' => 'Galerie' , 'en' => 'Gallery' ] , $document[ 'alternateName' ] ) ;
        $this->assertTrue( $this->properties->get( 'shops' , 'photos' )?->isList() ) ;
        $this->assertNull( $this->properties->get( 'shops' , 'logo' ) ) ;
    }

    public function testATypeNeverHasTwoPropertiesOfOneName() :void
    {
        $this->properties->create( self::photos() ) ;

        $this->assertNull( $this->properties->create( [ ...self::photos() , 'max' => 3 ] ) ) ;
        $this->assertSame( 12 , $this->model->documents[ 'shops.photos' ][ 'max' ] ) ;
    }

    /**
     * @return array<string, array{0: array<mixed>}>
     */
    public static function refusedCreations() :array
    {
        return
        [
            'an empty body'          => [ [] ] ,
            'an unknown field'       => [ [ ...self::photos() , 'colour' => 'red' ] ] ,
            'a key in the body'      => [ [ ...self::photos() , '_key' => 'shops.photos' ] ] ,
            'the flag of a system'   => [ [ ...self::photos() , 'system' => true ] ] ,
            'an empty max'           => [ [ ...self::photos() , 'max' => null ] ] ,
            'a label not a text'     => [ [ ...self::photos() , 'description' => 12 ] ] ,
            'a label in no language' => [ [ ...self::photos() , 'alternateName' => [ 'french' => 'Galerie' ] ] ] ,
            'an undeclared type'     => [ [ ...self::photos() , 'resource' => 'customers' ] ] ,
            'more than the catalogue' => [ [ ...self::photos() , 'maxBytes' => 4194304 ] ] ,
        ] ;
    }

    /**
     * @param array<mixed> $fields
     */
    #[DataProvider( 'refusedCreations' )]
    public function testARefusedPropertyIsNeverWritten( array $fields ) :void
    {
        try
        {
            $this->properties->create( $fields ) ;
            $this->fail( 'The property should be refused.' ) ;
        }
        catch ( InvalidArgumentException )
        {
            $this->assertSame( 0 , $this->model->writes ) ;
        }
    }

    /**
     * The base merges an object with the one that is there : a rule taken out stayed, and the property kept the place of the
     * photos though nobody asked for it any more.
     */
    public function testWhatAnObjectNoLongerNamesIsGone() :void
    {
        $this->properties->create( [ ...self::photos() , 'photoData' => [ 'author' => 'keep' , 'location' => 'drop' ] , 'alternateName' => [ 'fr' => 'Galerie' , 'en' => 'Gallery' ] ] ) ;

        $this->properties->change( 'shops.photos' , [ 'photoData' => [ 'location' => 'drop' ] ] ) ;

        $this->assertSame( [ 'location' => 'drop' ] , $this->model->documents[ 'shops.photos' ][ 'photoData' ] ) ;
        $this->assertSame( [ 'fr' => 'Galerie' , 'en' => 'Gallery' ] , $this->model->documents[ 'shops.photos' ][ 'alternateName' ] , 'a field the body does not name stays' ) ;

        $this->properties->change( 'shops.photos' , [ 'alternateName' => [ 'fr' => 'Photos' ] ] ) ;

        $this->assertSame( [ 'fr' => 'Photos' ] , $this->model->documents[ 'shops.photos' ][ 'alternateName' ] ) ;
        $this->assertSame( [ 'location' => 'drop' ] , $this->model->documents[ 'shops.photos' ][ 'photoData' ] ) ;
    }

    /**
     * An import says the property is as the file tells it : run again, it changes nothing.
     */
    public function testAnImportTakesOutWhatItsObjectsNoLongerName() :void
    {
        $this->properties->create( [ ...self::photos() , 'photoData' => [ 'author' => 'keep' , 'location' => 'drop' ] ] ) ;

        $file = [ [ ...self::photos() , 'photoData' => [ 'location' => 'drop' ] ] ] ;

        $this->assertSame( [ 'shops.photos' => MediaPropertyChange::UPDATED   ] , $this->properties->import( $file , true ) ) ;
        $this->assertSame( [ 'shops.photos' => MediaPropertyChange::UNCHANGED ] , $this->properties->import( $file , true ) ) ;
        $this->assertSame( [ 'location' => 'drop' ] , $this->model->documents[ 'shops.photos' ][ 'photoData' ] ) ;
    }

    public function testChangesTheRulesAndEmptiesALimit() :void
    {
        $this->properties->create( [ ...self::photos() , 'maxBytes' => 1048576 , 'description' => 'The gallery.' ] ) ;

        $changed = $this->properties->change( 'shops.photos' , [ 'max' => 20 , 'maxBytes' => null , 'active' => false ] ) ;

        $this->assertNotNull( $changed ) ;

        $document = $this->model->documents[ 'shops.photos' ] ;

        $this->assertSame( 20 , $document[ 'max' ] ) ;
        $this->assertNull( $document[ 'maxBytes' ] ) ;
        $this->assertFalse( $document[ 'active' ] ) ;
        $this->assertSame( 'The gallery.' , $document[ 'description' ] ) ;
    }

    public function testATypeAndANameNeverChange() :void
    {
        $this->properties->create( self::photos() ) ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'name' ) ;

        $this->properties->change( 'shops.photos' , [ 'name' => 'gallery' ] ) ;
    }

    public function testAChangeIsCheckedAgain() :void
    {
        $this->properties->create( self::photos() ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $this->properties->change( 'shops.photos' , [ 'mimeTypes' => [ 'application/pdf' ] ] ) ;
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: string}>
     */
    public static function changedShapes() :array
    {
        return
        [
            'a list made one media' => [ 12 , 1 , 'holds a list of media' ] ,
            'one media made a list' => [ 1  , 4 , 'holds one media'       ] ,
        ] ;
    }

    #[DataProvider( 'changedShapes' )]
    public function testAPropertyNeverChangesItsShape( int $max , int $changed , string $reason ) :void
    {
        $this->properties->create( [ ...self::photos() , 'max' => $max ] ) ;

        $writes = $this->model->writes ;

        try
        {
            $this->properties->change( 'shops.photos' , [ 'max' => $changed ] ) ;
            $this->fail( 'The change should be refused.' ) ;
        }
        catch ( MediaPropertyRefusedException $exception )
        {
            $this->assertStringContainsString( $reason , $exception->getMessage() ) ;
            $this->assertSame( MediaPropertyRefusal::SHAPE  , $exception->reason ) ;
            $this->assertSame( 'shops.photos'               , $exception->property ) ;
            $this->assertSame( [ 'max' => $changed ]        , $exception->details , 'the value refused' ) ;
            $this->assertSame( $writes , $this->model->writes ) ;
            $this->assertSame( $max , $this->model->documents[ 'shops.photos' ][ 'max' ] ) ;
        }
    }

    public function testAListKeepsItsShapeWhenItsMaxChanges() :void
    {
        $this->properties->create( self::photos() ) ;

        $this->assertNotNull( $this->properties->change( 'shops.photos' , [ 'max' => 2 ] ) ) ;
        $this->assertSame( 2 , $this->model->documents[ 'shops.photos' ][ 'max' ] ) ;
    }

    public function testChangingAPropertyThatIsNotThereChangesNothing() :void
    {
        $this->assertNull( $this->properties->change( 'shops.logo' , [ 'max' => 2 ] ) ) ;
        $this->assertSame( 0 , $this->model->writes ) ;
    }

    public function testExportsEveryPropertyInTheOrderOfTheirKeys() :void
    {
        $this->properties->create( self::photos() ) ;
        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] ] ) ;

        $this->assertSame( [ 'shops.logo' , 'shops.photos' ] , array_column( $this->properties->all() , '_key' ) ) ;
    }

    public function testImportTellsWhatWouldChangeAndWritesNothing() :void
    {
        $this->properties->create( self::photos() ) ;
        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] ] ) ;

        $writes  = $this->model->writes ;
        $changes = $this->properties->import
        ([
            self::photos() ,
            [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] , 'minWidth' => 200 ] ,
            [ 'resource' => 'shops' , 'name' => 'signs' , 'max' => 4 , 'catalogues' => [ 'posters' ] ] ,
        ]) ;

        $this->assertSame( [ 'shops.photos' => 'unchanged' , 'shops.logo' => 'updated' , 'shops.signs' => 'created' ] , $changes ) ;
        $this->assertSame( $writes , $this->model->writes ) ;
    }

    public function testImportWritesAnExportBack() :void
    {
        $this->properties->create( [ ...self::photos() , 'alternateName' => 'Gallery' , 'photoData' => [ 'location' => 'drop' ] ] ) ;

        $export = $this->properties->all() ;

        $this->model->documents = [] ;

        $this->assertSame( [ 'shops.photos' => 'created' ] , $this->properties->import( $export , true ) ) ;
        $this->assertSame( [ 'shops.photos' => 'unchanged' ] , $this->properties->import( $export , true ) ) ;
        $document = (array) $this->properties->find( 'shops.photos' ) ;

        $this->assertSame( 'Gallery' , $document[ 'alternateName' ] ?? null ) ;
        $this->assertSame( [ 'location' => 'drop' ] , $document[ 'photoData' ] ?? null ) ;
    }

    /**
     * @return array<string, array{0: array<mixed>, 1: string}>
     */
    public static function refusedImports() :array
    {
        return
        [
            'a property not a table' => [ [ 'shops.photos' ] , 'must be a table' ] ,
            'a key that lies'        => [ [ [ '_key' => 'shops.logo' , ...self::photos() ] ] , 'its type and its name say' ] ,
            'a property twice'       => [ [ self::photos() , self::photos() ] , 'named twice' ] ,
            'a property too greedy'  => [ [ self::photos() , [ ...self::photos() , 'name' => 'big' , 'maxBytes' => 4194304 ] ] , 'larger than' ] ,
        ] ;
    }

    public function testAnImportNeverChangesTheShapeOfAProperty() :void
    {
        $this->properties->create( self::photos() ) ;

        $writes = $this->model->writes ;

        try
        {
            $this->properties->import( [ [ 'resource' => 'shops' , 'name' => 'signs' , 'max' => 4 , 'catalogues' => [ 'posters' ] ] , [ ...self::photos() , 'max' => 1 ] ] , true ) ;
            $this->fail( 'The import should be refused.' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( 'holds a list of media' , $exception->getMessage() ) ;
            $this->assertSame( $writes , $this->model->writes ) ;
            $this->assertArrayNotHasKey( 'shops.signs' , $this->model->documents ) ;
        }
    }

    /**
     * @param array<mixed> $documents
     */
    #[DataProvider( 'refusedImports' )]
    public function testAnImportIsReadWholeBeforeOnePropertyIsWritten( array $documents , string $reason ) :void
    {
        try
        {
            $this->properties->import( $documents , true ) ;
            $this->fail( 'The import should be refused.' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( $reason , $exception->getMessage() ) ;
            $this->assertSame( 0 , $this->model->writes ) ;
        }
    }

    /**
     * What becomes of the media changes by a route ; that the application needs the property, only by an import.
     */
    public function testOnlyAnImportSaysThatTheApplicationNeedsAProperty() :void
    {
        $this->properties->create( self::photos() ) ;
        $this->properties->import( [ [ ...self::photos() , 'system' => true ] ] , true ) ;

        $this->assertTrue( $this->properties->get( 'shops' , 'photos' )?->system ) ;

        $this->properties->change( 'shops.photos' , [ 'onRemove' => 'trash' ] ) ;

        $this->assertSame( 'trash' , $this->properties->get( 'shops' , 'photos' )?->onRemove ) ;
        $this->assertTrue( $this->properties->get( 'shops' , 'photos' )?->system , 'a change does not lose it' ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $this->properties->change( 'shops.photos' , [ 'system' => false ] ) ;
    }

    /**
     * A change starts from the document read : a rule left out of the fields read would be lost with the next change.
     */
    public function testEveryRuleOfAPropertyIsRead() :void
    {
        $this->assertSame( [] , array_values( array_diff( MediaProperty::RULES , array_keys( MediaProperties::FIELDS ) ) ) ) ;
    }

    public function testAPreviewGivesThePropertyChangedAndWritesNothing() :void
    {
        $this->properties->create( self::photos() ) ;

        $before = $this->model->documents ;

        $this->assertSame( 640 , $this->properties->preview( 'shops.photos' , [ 'minWidth' => 640 ] )?->minWidth ) ;
        $this->assertSame( $before , $this->model->documents ) ;
        $this->assertNull( $this->properties->preview( 'shops.gone' , [ 'minWidth' => 640 ] ) ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $this->properties->preview( 'shops.photos' , [ 'max' => 1 ] ) ;
    }

    public function testTheFlagIsSetAloneAndCleared() :void
    {
        $this->properties->create( self::photos() ) ;

        $before = $this->model->documents[ 'shops.photos' ] ;

        $this->assertTrue( $this->properties->system( 'shops.photos' , true )->system ?? null ) ;
        $this->assertSame( [ ...$before , 'system' => true ] , $this->model->documents[ 'shops.photos' ] ) ;

        $this->assertFalse( $this->properties->system( 'shops.photos' , false )->system ?? null ) ;
        $this->assertNull( $this->properties->system( 'shops.plan' , true ) ) ;
        $this->assertSame( [ 'shops.photos' ] , array_keys( $this->model->documents ) ) ;
    }

    public function testTheFlagOfAPropertyThatIsNotThereIsNotWritten() :void
    {
        $model = $this->createMockForIntersectionOfInterfaces( [ GetModel::class , InsertModel::class , ListModel::class , UpdateModel::class ] ) ;

        $model->method( 'get' )->willReturn( null ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $this->assertNull( new MediaProperties( $model , new MediaResources() , new Catalogues( [] ) )->system( 'shops.plan' , true ) ) ;
    }
}
