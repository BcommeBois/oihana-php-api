<?php

namespace tests\oihana\api\helpers\http ;

use oihana\api\middlewares\MaxBodySize ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\http\maxBodyBytesFor ;

/**
 * The ceiling of the body of a request : the one of the most precise route covering its path,
 * the default otherwise.
 */
#[CoversFunction( 'oihana\api\helpers\http\maxBodyBytesFor' )]
final class MaxBodyBytesForTest extends TestCase
{
    private const int DEFAULT = 100 ;

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function paths() :array
    {
        return
        [
            'the path of a route'          => [ '/uploads'           , 1000 ] ,
            'a path under a route'         => [ '/uploads/42'        , 1000 ] ,
            'a path that only starts like' => [ '/uploadsX'          , self::DEFAULT ] ,
            'the most precise route wins'  => [ '/uploads/avatars/7' , 10   ] ,
            'a lower route, written first' => [ '/files/big/1'       , 5000 ] ,
            'a path no route covers'       => [ '/orders'            , self::DEFAULT ] ,
            'the root'                     => [ '/'                  , self::DEFAULT ] ,
        ] ;
    }

    #[DataProvider( 'paths' )]
    public function testThePathGetsTheCeilingOfItsRoute( string $path , int $expected ) :void
    {
        $routes =
        [
            self::route( '/files/big'       , 5000 ) ,
            self::route( '/uploads'         , 1000 ) ,
            self::route( '/uploads/avatars' , 10   ) ,
            self::route( '/files'           , 500  ) ,
        ] ;

        $this->assertSame( $expected , maxBodyBytesFor( $path , $routes , self::DEFAULT ) ) ;
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function segments() :array
    {
        return
        [
            'the route'                    => [ '/boxes/a-B_9/files' , 1000 ] ,
            'a path under it'              => [ '/boxes/42/files/7'  , 1000 ] ,
            'another route of the same'    => [ '/boxes/42/open'     , self::DEFAULT ] ,
            'its parent'                   => [ '/boxes/42'          , self::DEFAULT ] ,
            'two segments in place of one' => [ '/boxes/42/43/files' , self::DEFAULT ] ,
            'no segment'                   => [ '/boxes//files'      , self::DEFAULT ] ,
            'a path that only starts like' => [ '/boxes/42/filesX'   , self::DEFAULT ] ,
            'one further down'             => [ '/v2/boxes/42/files' , self::DEFAULT ] ,
        ] ;
    }

    /**
     * 🚨 A name in the path of a route opens that route alone, never those beside it.
     */
    #[DataProvider( 'segments' )]
    public function testANameInTheRouteStandsForOneSegment( string $path , int $expected ) :void
    {
        $this->assertSame( $expected , maxBodyBytesFor( $path , [ self::route( '/boxes/:id/files' , 1000 ) ] , self::DEFAULT ) ) ;
    }

    public function testNoRouteGivesTheDefault() :void
    {
        $this->assertSame( self::DEFAULT , maxBodyBytesFor( '/uploads' , [] , self::DEFAULT ) ) ;
    }

    public function testATrailingSlashOfARouteIsIgnored() :void
    {
        $routes = [ self::route( '/uploads/' , 1000 ) ] ;

        $this->assertSame( 1000 , maxBodyBytesFor( '/uploads'    , $routes , self::DEFAULT ) ) ;
        $this->assertSame( 1000 , maxBodyBytesFor( '/uploads/42' , $routes , self::DEFAULT ) ) ;
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badRoutes() :array
    {
        return
        [
            'not an array'               => [ '/uploads' ] ,
            'no path'                    => [ [ MaxBodySize::MAX_BYTES => 1000 ] ] ,
            'an empty path'              => [ self::route( ''        , 1000 ) ] ,
            'a path without a slash'     => [ self::route( 'uploads' , 1000 ) ] ,
            'a path that is not a string'=> [ [ MaxBodySize::PATH => 42 , MaxBodySize::MAX_BYTES => 1000 ] ] ,
            'no ceiling'                 => [ [ MaxBodySize::PATH => '/uploads' ] ] ,
            'a zero ceiling'             => [ self::route( '/uploads' , 0    ) ] ,
            'a negative ceiling'         => [ self::route( '/uploads' , -1   ) ] ,
            'a ceiling written as text'  => [ [ MaxBodySize::PATH => '/uploads' , MaxBodySize::MAX_BYTES => '1000' ] ] ,
            'a decimal ceiling'          => [ [ MaxBodySize::PATH => '/uploads' , MaxBodySize::MAX_BYTES => 1000.5 ] ] ,
        ] ;
    }

    #[DataProvider( 'badRoutes' )]
    public function testABadlyWrittenRouteIsIgnored( mixed $route ) :void
    {
        $this->assertSame( self::DEFAULT , maxBodyBytesFor( '/uploads/42' , [ $route ] , self::DEFAULT ) ) ;
    }

    public function testABadlyWrittenRouteDoesNotHideAGoodOne() :void
    {
        $routes =
        [
            self::route( '/uploads'    , 1000 ) ,
            self::route( '/uploads/42' , 0    ) ,
        ] ;

        $this->assertSame( 1000 , maxBodyBytesFor( '/uploads/42' , $routes , self::DEFAULT ) ) ;
    }

    /**
     * @return array<string, mixed>
     */
    private static function route( string $path , int $maxBytes ) :array
    {
        return [ MaxBodySize::PATH => $path , MaxBodySize::MAX_BYTES => $maxBytes ] ;
    }
}
