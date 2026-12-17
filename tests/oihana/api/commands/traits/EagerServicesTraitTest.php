<?php

namespace tests\oihana\api\commands\traits ;

use DI\Container;

use oihana\api\commands\traits\EagerServicesTrait;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use stdClass;

/**
 * Tests that {@see EagerServicesTrait} reads the services to resolve from the init array, and resolves
 * them — through the DI identifier of their list, or the list itself — only when there are some.
 */
#[CoversTrait( EagerServicesTrait::class )]
final class EagerServicesTraitTest extends TestCase
{
    private const string LIST_KEY = 'eagers' ;
    private const string SERVICE  = 'probe' ;

    public function testANonListValueResolvesNothing() :void
    {
        $host = $this->host() ;
        $host->init( [ $host::EAGERS => 42 ] ) ;

        $this->assertNull( $host->eagers ) ;
    }

    public function testAnEmptyListResolvesNothing() :void
    {
        [ $container , $resolved ] = $this->container() ;

        $host = $this->host() ;
        $host->init( [ $host::EAGERS => [] ] ) ;
        $host->load( $container ) ;

        $this->assertSame( 0 , $resolved->count ) ;
    }

    public function testTheDefinitionOfTheListIsResolved() :void
    {
        [ $container , $resolved ] = $this->container() ;

        $host = $this->host() ;
        $host->init( [ $host::EAGERS => self::LIST_KEY ] ) ;

        $this->assertSame( self::LIST_KEY , $host->eagers ) ;

        $host->load( $container ) ;

        $this->assertSame( 1 , $resolved->count ) ;
    }

    public function testTheListItselfIsResolved() :void
    {
        [ $container , $resolved ] = $this->container() ;

        $host = $this->host() ;
        $host->init( [ $host::EAGERS => [ self::SERVICE ] ] ) ;
        $host->load( $container ) ;

        $this->assertSame( 1 , $resolved->count ) ;
    }

    public function testWithoutTheKeyNothingIsResolved() :void
    {
        [ $container , $resolved ] = $this->container() ;

        $host = $this->host() ;
        $host->init() ;
        $host->load( $container ) ;

        $this->assertNull( $host->eagers ) ;
        $this->assertSame( 0 , $resolved->count ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Builds a container holding the list of the services and one service, whose factory counts its
     * resolutions.
     *
     * @return array{0:Container,1:stdClass} The container, and the counter of the resolutions.
     */
    private function container() :array
    {
        $resolved        = new stdClass() ;
        $resolved->count = 0 ;

        $container = new Container() ;
        $container->set( self::LIST_KEY , [ self::SERVICE ] ) ;
        $container->set( self::SERVICE  , function() use ( $resolved ) :stdClass
        {
            $resolved->count++ ;
            return new stdClass() ;
        }) ;

        return [ $container , $resolved ] ;
    }

    /**
     * Builds a host of the trait, which exposes its two protected methods.
     */
    private function host() :object
    {
        return new class
        {
            use EagerServicesTrait ;

            public function init( array $init = [] ) :void
            {
                $this->initializeEagers( $init ) ;
            }

            public function load( Container $container ) :void
            {
                $this->loadEagers( $container ) ;
            }
        } ;
    }
}
