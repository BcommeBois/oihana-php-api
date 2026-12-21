<?php

namespace tests\oihana\api\init ;

use oihana\files\exceptions\DirectoryException ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use Slim\App ;
use Slim\Factory\AppFactory ;
use Slim\Routing\RoutingResults ;

use function oihana\api\init\cacheRoutes ;
use function oihana\files\deleteDirectory ;

/**
 * Unit coverage for {@see cacheRoutes()}.
 *
 * 🚨 Slim reads a cached table without checking that it goes with the routes : three routes added before the others sent
 * each address to the controller of another one.
 */
#[CoversFunction( 'oihana\api\init\cacheRoutes' )]
final class CacheRoutesTest extends TestCase
{
    private string $directory = '' ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/cache-routes-test-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * An application whose routes are cached. The handler of a route is its own pattern.
     *
     * @param list<string> $patterns
     *
     * @return App<\Psr\Container\ContainerInterface|null>
     */
    private function app( array $patterns , string $basePath = '' ) :App
    {
        $app = AppFactory::create() ;

        $app->setBasePath( $basePath ) ;

        foreach ( $patterns as $pattern )
        {
            $app->get( $pattern , $pattern ) ;
        }

        cacheRoutes( $app->getRouteCollector() , $this->directory . '/routes.php' ) ;

        return $app ;
    }

    /**
     * The pattern of the route that answers an address.
     *
     * @param App<\Psr\Container\ContainerInterface|null> $app
     */
    private function answers( App $app , string $address ) :?string
    {
        $results = $app->getRouteResolver()->computeRoutingResults( $address , 'GET' ) ;

        return $results->getRouteStatus() === RoutingResults::FOUND
             ? $app->getRouteResolver()->resolveRoute( (string) $results->getRouteIdentifier() )->getPattern()
             : null ;
    }

    /**
     * @return list<string>
     */
    private function tables() :array
    {
        return array_values( array_diff( scandir( $this->directory ) ?: [] , [ '.' , '..' ] ) ) ;
    }

    public function testTheTableIsNamedAfterItsRoutes() :void
    {
        $this->app( [ '/users' , '/users/{id:[0-9]+}' ] ) ;

        $tables = $this->tables() ;

        $this->assertCount( 1 , $tables , 'the table, and nothing left of its writing' ) ;
        $this->assertMatchesRegularExpression( '/^routes\.[0-9a-f]{32}\.php$/' , $tables[ 0 ] ) ;
    }

    /**
     * 🚨 The guard itself : a table was written, then routes come before the others.
     */
    public function testARouteAddedNeverSendsAnAddressToAnother() :void
    {
        $before = $this->app( [ '/users' , '/users/{id:[0-9]+}' , '/news' ] ) ;
        $after  = $this->app( [ '/closed' , '/users' , '/users/{id:[0-9]+}' , '/news' ] ) ;

        foreach ( [ '/users' => '/users' , '/users/12' => '/users/{id:[0-9]+}' , '/news' => '/news' ] as $address => $pattern )
        {
            $this->assertSame( $pattern , $this->answers( $before , $address ) ) ;
            $this->assertSame( $pattern , $this->answers( $after  , $address ) ) ;
        }

        $this->assertNull( $this->answers( $before , '/closed' ) ) ;
        $this->assertSame( '/closed' , $this->answers( $after , '/closed' ) ) ;
        $this->assertCount( 2 , $this->tables() ) ;
    }

    public function testTheSameRoutesReadTheTableAndDoNotWriteItAgain() :void
    {
        $this->app( [ '/users' ] ) ;

        $file = $this->directory . '/' . $this->tables()[ 0 ] ;

        // Another table under the same name : what is read is the file, not the routes.
        file_put_contents( $file , str_replace( '/users' , '/people' , (string) file_get_contents( $file ) ) ) ;

        $app = $this->app( [ '/users' ] ) ;

        $this->assertSame( '/users' , $this->answers( $app , '/people' ) ) ;
        $this->assertNull( $this->answers( $app , '/users' ) ) ;
        $this->assertCount( 1 , $this->tables() ) ;
    }

    public function testTheBasePathIsInTheTable() :void
    {
        $app = $this->app( [ '/users' ] , '/v2' ) ;

        $this->assertSame( '/users' , $this->answers( $app , '/v2/users' ) ) ;
        $this->assertNull( $this->answers( $app , '/users' ) ) ;
    }

    public function testAPathWithoutAnExtension() :void
    {
        $collector = AppFactory::create()->getRouteCollector() ;

        $this->assertMatchesRegularExpression( '#/routes\.[0-9a-f]{32}$#' , cacheRoutes( $collector , $this->directory . '/routes' ) ) ;
    }

    public function testAMissingDirectoryIsRefusedAndTheCollectorKeepsNoCache() :void
    {
        $collector = AppFactory::create()->getRouteCollector() ;

        try
        {
            cacheRoutes( $collector , $this->directory . '/missing/routes.php' ) ;
            $this->fail( 'a table that cannot be written is refused' ) ;
        }
        catch ( DirectoryException )
        {
            $this->assertNull( $collector->getCacheFile() ) ;
        }
    }
}
