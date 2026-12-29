<?php

namespace tests\oihana\api\exceptions ;

use oihana\api\enums\ApiReason ;
use oihana\api\exceptions\LegalInvalidException ;
use oihana\api\exceptions\LegalRefusedException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * What a refusal about a text says.
 *
 * @package tests\oihana\api\exceptions
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalInvalidException::class )]
#[CoversClass( LegalRefusedException::class )]
final class LegalRefusedExceptionTest extends TestCase
{
    /**
     * Each `legal_…` reason has its own sentence, and answers `409`.
     */
    public function testEachReasonHasItsSentence() :void
    {
        $reasons   = array_filter( ApiReason::enums() , static fn( string $reason ) :bool => str_starts_with( $reason , 'legal_' ) ) ;
        $sentences = [] ;

        foreach( $reasons as $reason )
        {
            $exception = new LegalRefusedException( $reason ) ;

            $this->assertSame( $reason , $exception->reason ) ;
            $this->assertSame( 409 , $exception->getCode() ) ;
            $this->assertNotSame( LegalRefusedException::DEFAULT_MESSAGE , $exception->getMessage() ) ;

            $sentences[] = $exception->getMessage() ;
        }

        $this->assertCount( 7 , $sentences ) ;
        $this->assertSame( $sentences , array_unique( $sentences ) ) ;
    }

    /**
     * What is missing is told by field, and in one sentence.
     */
    public function testWhatIsMissingIsToldByField() :void
    {
        $exception = new LegalInvalidException( [ 'text.fr' => 'text.fr is required' , 'strategy' => 'strategy is required' ] ) ;

        $this->assertSame( [ 'text.fr' , 'strategy' ] , array_keys( $exception->errors ) ) ;
        $this->assertSame( 'text.fr is required, strategy is required' , $exception->getMessage() ) ;
    }
}
