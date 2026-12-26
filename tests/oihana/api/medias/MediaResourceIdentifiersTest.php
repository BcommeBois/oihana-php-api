<?php

namespace tests\oihana\api\medias ;

use DI\Container ;

use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResourceIdentifiers ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use stdClass ;

/**
 * Tests of {@see MediaResourceIdentifiers} : what names the same resource in every instance.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaResourceIdentifiers::class )]
final class MediaResourceIdentifiersTest extends TestCase
{
    private MediaExporterModel $shows ;

    private MediaResourceIdentifiers $identifiers ;

    protected function setUp() :void
    {
        $this->shows = new MediaExporterModel
        ([
            [ '_key' => '811' , 'number' => 505     , 'name' => 'The storm' ] ,
            [ '_key' => '812' , 'number' => 'S-204' , 'name' => 'The lake'  ] ,
            [ '_key' => '813' , 'number' => ''      , 'name' => 'The road'  ] ,
            [ '_key' => '814' , 'number' => [ 'a' ] , 'name' => 'The hill'  ] ,
            [ '_key' => '815'                       , 'name' => 'The sea'   ] ,
            [ '_key' => '816' , 'number' => 'S-208' , 'name' => 'The wind'  ] ,
        ]) ;

        $this->identifiers = new MediaResourceIdentifiers( new Container( [ 'models:shows' => $this->shows , 'models:other' => new stdClass() ] ) ) ;
    }

    private static function resource( ?string $identifier = 'number' , string $model = 'models:shows' ) :MediaResource
    {
        return new MediaResource( 'shows' , 'shows' , $model , '/shows' , identifier : $identifier ) ;
    }

    public function testTheIdentifiersOfTheResourcesAskedAreReadAtOnce() :void
    {
        $this->assertSame( [ 811 => 505 , 812 => 'S-204' ] , $this->identifiers->of( self::resource() , [ '811' , '812' , '999' ] ) ) ;
        $this->assertSame( 1 , $this->shows->reads ) ;
    }

    public function testAFieldThatNamesNothingIsLeftOut() :void
    {
        $this->assertSame( [] , $this->identifiers->of( self::resource() , [ '813' , '814' , '815' ] ) ) ;
    }

    public function testATypeThatTellsNoFieldNamesNoResource() :void
    {
        $this->assertSame( [] , $this->identifiers->of( self::resource( null ) , [ '811' ] ) ) ;
        $this->assertSame( [] , $this->identifiers->of( self::resource() , [] ) ) ;
        $this->assertSame( 0 , $this->shows->reads , 'nothing is read for nothing' ) ;
    }

    public function testAModelThatIsMissingOrReadsNoListNamesNoResource() :void
    {
        $this->assertSame( [] , $this->identifiers->of( self::resource( model : 'models:gone'  ) , [ '811' ] ) ) ;
        $this->assertSame( [] , $this->identifiers->of( self::resource( model : 'models:other' ) , [ '811' ] ) ) ;
    }

    public function testAResourceIsFoundByItsIdentifier() :void
    {
        $this->assertSame( '811' , $this->identifiers->keyOf( self::resource() , 505     ) ) ;
        $this->assertSame( '812' , $this->identifiers->keyOf( self::resource() , 'S-204' ) ) ;
        $this->assertNull( $this->identifiers->keyOf( self::resource() , '505'   ) , 'a text is not a number' ) ;
        $this->assertNull( $this->identifiers->keyOf( self::resource() , 'S-999' ) ) ;
    }

    public function testAnIdentifierSeveralResourcesHaveNamesNone() :void
    {
        $this->shows->documents[] = [ '_key' => '817' , 'number' => 'S-204' ] ;

        $this->assertNull( $this->identifiers->keyOf( self::resource() , 'S-204' ) ) ;
    }

    public function testNoResourceIsFoundWithoutAFieldNorAModel() :void
    {
        $this->assertNull( $this->identifiers->keyOf( self::resource( null ) , 505 ) ) ;
        $this->assertNull( $this->identifiers->keyOf( self::resource( model : 'models:gone'  ) , 505 ) ) ;
        $this->assertNull( $this->identifiers->keyOf( self::resource( model : 'models:other' ) , 505 ) ) ;
        $this->assertSame( 0 , $this->shows->reads ) ;
    }
}
