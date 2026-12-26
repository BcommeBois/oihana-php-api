<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaPropertyTypeIssues ;

/**
 * Tests of {@see mediaPropertyTypeIssues()} : what goes wrong with a property, from its type of resource.
 *
 * The type `shops` shows one logo and a list of photos ; `visits` does not tell what it shows.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaPropertyTypeIssues' )]
final class MediaPropertyTypeIssuesTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function properties() :array
    {
        return
        [
            'one media, as shown'             => [ [ 'resource' => 'shops'     , 'name' => 'logo'   , 'max' => 1  ] , [] ] ,
            'one media, told by no max'       => [ [ 'resource' => 'shops'     , 'name' => 'logo'                 ] , [] ] ,
            'a list, as shown'                => [ [ 'resource' => 'shops'     , 'name' => 'photos' , 'max' => 12 ] , [] ] ,
            'a list where one is shown'       => [ [ 'resource' => 'shops'     , 'name' => 'logo'   , 'max' => 2  ] , [ 'shape' ] ] ,
            'one media where a list is shown' => [ [ 'resource' => 'shops'     , 'name' => 'photos' , 'max' => 1  ] , [ 'shape' ] ] ,
            'a property its type never shows' => [ [ 'resource' => 'shops'     , 'name' => 'plan'   , 'max' => 3  ] , [] ] ,
            'a type that does not tell'       => [ [ 'resource' => 'visits'    , 'name' => 'photos' , 'max' => 1  ] , [] ] ,
            'a type not declared'             => [ [ 'resource' => 'customers' , 'name' => 'logo'   , 'max' => 1  ] , [ 'unknownResource' ] ] ,
            'read without its type'           => [ [ 'name' => 'logo' ] , [] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $property
     * @param list<string>         $issues
     */
    #[DataProvider( 'properties' )]
    public function testTellsWhatGoesWrong( array $property , array $issues ) :void
    {
        $resources = new MediaResources
        ([
            new MediaResource( 'shops'  , 'places' , 'models:shops'  , '/shops' , fields : [ 'logo' => false , 'photos' => true ] ) ,
            new MediaResource( 'visits' , 'events' , 'models:visits' , '/visits' ) ,
        ]) ;

        $this->assertSame( $issues , mediaPropertyTypeIssues( $property , $resources ) ) ;
    }
}
