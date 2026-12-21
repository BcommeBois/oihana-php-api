<?php

namespace tests\oihana\api\medias\helpers ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Traversal ;
use oihana\arango\enums\Scope ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LoggerInterface ;
use Psr\Log\NullLogger ;

use function oihana\api\medias\helpers\mediaPropertyField ;
use function oihana\api\medias\helpers\mediaPropertyRelation ;
use function oihana\api\medias\helpers\mediaRelationFields ;

/**
 * The relation that shows the media of a property in the record of a resource : the links of the property, the media
 * the caller reads, in their order — rendered by real models of a `shops` resource.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaPropertyRelation' )]
final class MediaPropertyRelationTest extends TestCase
{
    public function testTheRelationWalksTheLinksOfTheResource() :void
    {
        $relation = mediaPropertyRelation( 'shopHasMedia' , 'photos' , '/medias' ) ;

        $this->assertSame( 'shopHasMedia'      , $relation[ AQL::MODEL     ] ) ;
        $this->assertSame( Traversal::OUTBOUND , $relation[ AQL::DIRECTION ] ) ;
        $this->assertSame( [ 'position' => Scope::EDGE , '_key' => Scope::EDGE ] , $relation[ AQL::SORT ] ) ;
        $this->assertSame( mediaRelationFields( '/medias' ) , $relation[ AQL::FIELDS ] ) ;
    }

    public function testItKeepsTheLinksOfItsPropertyOnly() :void
    {
        $aql = $this->render() ;

        $this->assertStringContainsString( "edge.property == 'cover' "  , $aql ) ;
        $this->assertStringContainsString( "edge.property == 'photos' " , $aql ) ;
    }

    public function testItKeepsTheMediaTheCallerReadsOutOfTheTrashAndOfTheClosedFolders() :void
    {
        $this->assertStringContainsString
        (
            "FILTER (vertex.catalogue IN @" . MediaRelation::BIND . " && vertex.closedIn == null && vertex.trashed == null) && edge.property == 'photos' " ,
            $this->render()
        ) ;
    }

    public function testItSortsTheMediaByTheirPlaceThenByTheirLink() :void
    {
        $this->assertStringContainsString( "edge.property == 'photos' SORT edge.position ASC, edge._key ASC RETURN" , $this->render() ) ;
    }

    public function testItReadsThePlaceOnTheLink() :void
    {
        $this->assertStringContainsString( 'position:TO_NUMBER(edge.position)' , $this->render() ) ;
    }

    public function testOneMediaIsTheFirstAndAListIsTheList() :void
    {
        $aql = $this->render() ;

        $this->assertMatchesRegularExpression( '/cover:IS_OBJECT\(cover_e\) \? cover_e : IS_ARRAY\(cover_e\) \? FIRST\(cover_e\) : null/' , $aql ) ;
        $this->assertStringContainsString( 'photos:photos_e}' , $aql ) ;
    }

    public function testItsFieldsMayBeOthers() :void
    {
        $this->assertSame( [ '_key' => [] ] , mediaPropertyRelation( 'shopHasMedia' , 'photos' , '/medias' , [ '_key' => [] ] )[ AQL::FIELDS ] ) ;
    }

    public function testItsNameIsOneAPropertyMayHave() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        mediaPropertyRelation( 'shopHasMedia' , 'shops.photos' , '/medias' ) ;
    }

    /**
     * Renders the list query of a `shops` model that shows its cover and its photos, with the random references
     * flattened to `vertex`, `edge` and `<name>_e`.
     */
    private function render() :string
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $shops  = new Documents( $container , [ AQL::COLLECTION => 'shops'  , AQL::LAZY => false ] ) ;
        $medias = new Documents( $container , [ AQL::COLLECTION => 'medias' , AQL::LAZY => false ] ) ;

        $container->set( 'shopHasMedia' , new Edges( $container ,
        [
            AQL::COLLECTION => 'shop_has_media' ,
            AQL::FROM       => $shops ,
            AQL::TO         => $medias ,
            AQL::LAZY       => false ,
        ]) ) ;

        $model = new Documents( $container ,
        [
            AQL::COLLECTION => 'shops' ,
            AQL::LAZY       => false ,
            AQL::FIELDS     => mediaPropertyField( mediaPropertyField( [ '_key' => [] ] , 'cover' , false ) , 'photos' , true ) ,
            AQL::EDGES      =>
            [
                'cover'  => mediaPropertyRelation( 'shopHasMedia' , 'cover'  , '/medias' ) ,
                'photos' => mediaPropertyRelation( 'shopHasMedia' , 'photos' , '/medias' ) ,
            ] ,
        ]) ;

        $binds = [] ;

        return preg_replace
        (
            [ '/vertex_\d+/' , '/edge_\d+/' , '/_e\d+/' ] ,
            [ 'vertex' , 'edge' , '_e' ] ,
            $model->buildListQuery( [] , $binds )
        ) ?? '' ;
    }
}
