<?php

namespace tests\oihana\api\exceptions ;

use oihana\api\enums\ApiReason ;
use oihana\api\exceptions\HelpRefusedException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * What a refusal about a help guide says.
 *
 * @package tests\oihana\api\exceptions
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpRefusedException::class )]
final class HelpRefusedExceptionTest extends TestCase
{
    /**
     * Each `help_…` reason has its own sentence, and answers `409`.
     */
    public function testEachReasonHasItsSentence() :void
    {
        $reasons   = array_filter( ApiReason::enums() , static fn( string $reason ) :bool => str_starts_with( $reason , 'help_' ) ) ;
        $sentences = [] ;

        foreach( $reasons as $reason )
        {
            $exception = new HelpRefusedException( $reason ) ;

            $this->assertSame( $reason , $exception->reason ) ;
            $this->assertSame( 409 , $exception->getCode() ) ;
            $this->assertNotSame( HelpRefusedException::DEFAULT_MESSAGE , $exception->getMessage() ) ;

            $sentences[] = $exception->getMessage() ;
        }

        $this->assertCount( 5 , $sentences ) ;
        $this->assertSame( $sentences , array_unique( $sentences ) ) ;
    }
}
