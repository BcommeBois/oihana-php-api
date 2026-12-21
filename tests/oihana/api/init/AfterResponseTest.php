<?php

namespace tests\oihana\api\init ;

use RuntimeException ;
use Stringable ;

use oihana\api\init\AfterResponse ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\AbstractLogger ;

/**
 * Tests of {@see AfterResponse} : a task waits for the response to be handed over, or runs at once when nothing can.
 *
 * @package tests\oihana\api\init
 * @author  Marc Alcaraz
 */
#[CoversClass( AfterResponse::class )]
final class AfterResponseTest extends TestCase
{
    /**
     * What happened, in order.
     *
     * @var list<string>
     */
    private array $events = [] ;

    /**
     * The keeper of the tasks, whose release and logger are noted in the events.
     */
    private function afterResponse() :AfterResponse
    {
        return new AfterResponse( $this->logger() , function() :void { $this->events[] = 'released' ; } ) ;
    }

    private function logger() :AbstractLogger
    {
        $events = &$this->events ;

        return new class( $events ) extends AbstractLogger
        {
            /**
             * @param list<string> $events
             */
            public function __construct( private array &$events )
            {
            }

            /**
             * @param array<mixed> $context
             */
            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->events[] = $level . ' ' . $message ;
            }
        } ;
    }

    /**
     * A task that notes its name.
     */
    private function task( string $name ) :\Closure
    {
        return function() use ( $name ) :void { $this->events[] = $name ; } ;
    }

    public function testTheTasksRunInOrderOnceTheResponseIsReleased() :void
    {
        $after = $this->afterResponse() ;

        $after->defer( $this->task( 'first'  ) ) ;
        $after->defer( $this->task( 'second' ) ) ;

        $this->assertTrue( $after->isAvailable() ) ;
        $this->assertSame( [] , $this->events , 'nothing runs before the response' ) ;

        $after->run() ;

        $this->assertSame( [ 'released' , 'first' , 'second' ] , $this->events ) ;

        $after->run() ;

        $this->assertCount( 3 , $this->events , 'each task runs once' ) ;
    }

    public function testWithoutATaskNothingIsReleased() :void
    {
        $this->afterResponse()->run() ;

        $this->assertSame( [] , $this->events ) ;
    }

    public function testATaskThatFailsIsLoggedAndDoesNotStopTheNextOne() :void
    {
        $after = $this->afterResponse() ;

        $after->defer( fn() => throw new RuntimeException( 'The server is down.' ) ) ;
        $after->defer( $this->task( 'next' ) ) ;
        $after->run() ;

        $this->assertSame( [ 'released' , 'error A task left for after the response failed : The server is down.' , 'next' ] , $this->events ) ;
    }

    public function testATaskDeferredByATaskRunsToo() :void
    {
        $after = $this->afterResponse() ;

        $after->defer( fn() => $after->defer( $this->task( 'nested' ) ) ) ;
        $after->run() ;

        $this->assertSame( [ 'released' , 'nested' ] , $this->events ) ;
    }

    public function testOutsidePhpFpmATaskRunsAtOnce() :void
    {
        $this->assertFalse( function_exists( 'fastcgi_finish_request' ) , 'the tests run on the command line' ) ;

        $after = new AfterResponse( $this->logger() ) ;

        $this->assertFalse( $after->isAvailable() ) ;

        $after->defer( $this->task( 'now' ) ) ;
        $after->defer( fn() => throw new RuntimeException( 'No.' ) ) ;

        $this->assertSame( [ 'now' , 'error A task left for after the response failed : No.' ] , $this->events ) ;

        $after->run() ;

        $this->assertCount( 2 , $this->events ) ;
    }
}
