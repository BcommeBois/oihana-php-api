<?php

namespace tests\oihana\api\helpers\routing ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\routing\matchRoutePrefix ;

/**
 * A prefix leaves declared routes aside, for the method it names or for all of them.
 */
#[CoversFunction( 'oihana\\api\\helpers\\routing\\matchRoutePrefix' )]
final class MatchRoutePrefixTest extends TestCase
{
    public function testAPrefixCoversWhatFollowsIt() :void
    {
        $this->assertTrue ( matchRoutePrefix( '/login' , '/login'          , 'GET'  ) ) ;
        $this->assertTrue ( matchRoutePrefix( '/login' , '/login/google'   , 'POST' ) ) ;
        $this->assertFalse( matchRoutePrefix( '/login' , '/shops/login'    , 'GET'  ) ) ;
        $this->assertTrue ( matchRoutePrefix( '/files/' , '/files/{id:\d+}' , 'GET' ) ) ;
    }

    public function testTheRootIsTheRootAlone() :void
    {
        $this->assertTrue ( matchRoutePrefix( '/'     , '/'      , 'GET' ) ) ;
        $this->assertFalse( matchRoutePrefix( '/'     , '/shops' , 'GET' ) ) ;
        $this->assertFalse( matchRoutePrefix( 'GET /' , '/shops' , 'GET' ) ) ;
    }

    public function testAPrefixThatNamesItsMethodKeepsTheOthers() :void
    {
        $this->assertTrue ( matchRoutePrefix( 'GET /shops' , '/shops/{id}' , 'GET'   ) ) ;
        $this->assertTrue ( matchRoutePrefix( 'GET /shops' , '/shops/{id}' , 'get'   ) ) ;
        $this->assertFalse( matchRoutePrefix( 'GET /shops' , '/shops/{id}' , 'PATCH' ) ) ;
    }
}
