<?php

namespace tests\oihana\api\helpers\routing ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\routing\matchRequestPattern ;

/**
 * A pattern covers the method it names, or all of them.
 */
#[CoversFunction( 'oihana\\api\\helpers\\routing\\matchRequestPattern' )]
final class MatchRequestPatternTest extends TestCase
{
    public function testAPatternThatNamesItsMethodCoversNoOther() :void
    {
        $this->assertTrue( matchRequestPattern( 'GET /shops/:id' , 'GET' , '/shops/42' ) ) ;
        $this->assertTrue( matchRequestPattern( 'GET /shops/:id' , 'get' , '/shops/42' ) ) ;

        foreach ( [ 'PATCH' , 'HEAD' , 'DELETE' , '' ] as $method )
        {
            $this->assertFalse( matchRequestPattern( 'GET /shops/:id' , $method , '/shops/42' ) , $method ) ;
        }
    }

    public function testAPatternWithoutAMethodCoversThemAll() :void
    {
        $this->assertTrue( matchRequestPattern( '/shops/:id' , 'GET'   , '/shops/42' ) ) ;
        $this->assertTrue( matchRequestPattern( '/shops/:id' , 'PATCH' , '/shops/42' ) ) ;
    }

    public function testThePathIsMatchedAsEverywhere() :void
    {
        $this->assertFalse( matchRequestPattern( 'GET /shops' , 'GET' , '/shops/42' ) , 'never a prefix' ) ;
        $this->assertTrue ( matchRequestPattern( 'GET /shops/**' , 'GET' , '/shops/42/photos' ) ) ;
    }

    /**
     * A pattern written wrong opens nothing.
     */
    public function testAPatternWrittenWrongMatchesNothing() :void
    {
        foreach ( [ 'GET shops' , 'GET,PATCH /shops' , 'GET' , '' ] as $pattern )
        {
            $this->assertFalse( matchRequestPattern( $pattern , 'GET' , '/shops' ) , $pattern ) ;
        }
    }
}
