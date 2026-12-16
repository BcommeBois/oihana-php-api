<?php

namespace tests\oihana\api\init;

use RuntimeException;

use DI\Container;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

use function oihana\api\init\eagerLoad;

/**
 * Unit coverage for {@see \oihana\api\init\eagerLoad()}.
 *
 * The helper is a thin try/catch wrapper around `Container::get()`, so
 * the contract to lock down is narrow : every listed identifier is
 * resolved exactly once, and a Throwable from one resolution must not
 * abort the loop.
 */
#[AllowMockObjectsWithoutExpectations]
class EagerLoadTest extends TestCase
{
    public function testResolvesEveryListedIdentifier() :void
    {
        $container = $this->getMockBuilder( Container::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'has' ])
            ->getMock() ;

        $resolved = [] ;

        $container->method( 'has' )->willReturn( false ) ;
        $container->method( 'get' )->willReturnCallback
        (
            function( string $id ) use ( &$resolved ) :object
            {
                $resolved[] = $id ;
                return new \stdClass() ;
            }
        ) ;

        eagerLoad( $container , [ 'foo' , 'bar' , 'baz' ] ) ;

        $this->assertSame( [ 'foo' , 'bar' , 'baz' ] , $resolved ) ;
    }

    public function testSwallowsThrowableFromOneEntryAndKeepsGoing() :void
    {
        $container = $this->getMockBuilder( Container::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'has' ])
            ->getMock() ;

        $resolved = [] ;

        $container->method( 'has' )->willReturn( false ) ;
        $container->method( 'get' )->willReturnCallback
        (
            function( string $id ) use ( &$resolved ) :object
            {
                $resolved[] = $id ;

                if( $id === 'broken' )
                {
                    throw new RuntimeException( 'boom' ) ;
                }

                return new \stdClass() ;
            }
        ) ;

        eagerLoad( $container , [ 'first' , 'broken' , 'last' ] ) ;

        $this->assertSame( [ 'first' , 'broken' , 'last' ] , $resolved ) ;
    }

    public function testSkipsEmptyOrNonStringEntries() :void
    {
        $container = $this->getMockBuilder( Container::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'has' ])
            ->getMock() ;

        $resolved = [] ;

        $container->method( 'has' )->willReturn( false ) ;
        $container->method( 'get' )->willReturnCallback
        (
            function( string $id ) use ( &$resolved ) :object
            {
                $resolved[] = $id ;
                return new \stdClass() ;
            }
        ) ;

        eagerLoad( $container , [ '' , 'kept' ] ) ;

        $this->assertSame( [ 'kept' ] , $resolved ) ;
    }

    public function testStringIdResolvesArrayFromContainer() :void
    {
        $container = $this->getMockBuilder( Container::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'has' ])
            ->getMock() ;

        $resolved = [] ;

        $container->method( 'has' )->willReturnCallback
        (
            fn( string $id ) :bool => $id === 'eagers'
        ) ;

        $container->method( 'get' )->willReturnCallback
        (
            function( string $id ) use ( &$resolved ) :array|object
            {
                if( $id === 'eagers' )
                {
                    return [ 'foo' , 'bar' ] ;
                }

                $resolved[] = $id ;
                return new \stdClass() ;
            }
        ) ;

        eagerLoad( $container , 'eagers' ) ;

        $this->assertSame( [ 'foo' , 'bar' ] , $resolved ) ;
    }

    public function testStringIdNotInContainerIsNoOp() :void
    {
        $container = $this->getMockBuilder( Container::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'has' ])
            ->getMock() ;

        $container->method( 'has' )->willReturn( false ) ;
        $container->expects( $this->never() )->method( 'get' ) ;

        eagerLoad( $container , 'missing' ) ;

        $this->addToAssertionCount( 1 ) ;
    }

    public function testStringIdResolvingNonArrayIsNoOp() :void
    {
        $container = $this->getMockBuilder( Container::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'has' ])
            ->getMock() ;

        $container->method( 'has' )->willReturn( true ) ;
        $container->method( 'get' )->willReturn( 'oops-not-an-array' ) ;

        eagerLoad( $container , 'eagers' ) ;

        $this->addToAssertionCount( 1 ) ;
    }
}
