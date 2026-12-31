<?php

namespace tests\oihana\api\exceptions ;

use oihana\api\enums\ApiReason ;
use oihana\api\exceptions\ContactRefusedException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use RuntimeException ;

/**
 * @package tests\oihana\api\exceptions
 * @author  Marc Alcaraz
 */
#[CoversClass( ContactRefusedException::class )]
final class ContactRefusedExceptionTest extends TestCase
{
    public function testEachReasonHasItsStatusAndItsSentence() :void
    {
        foreach( ContactRefusedException::STATUS as $reason => $status )
        {
            $exception = new ContactRefusedException( $reason ) ;

            $this->assertSame( [ $reason , $status ] , [ $exception->reason , $exception->status ] ) ;
            $this->assertNotSame( $reason , $exception->getMessage() , 'a sentence tells it' ) ;
        }
    }

    public function testTheCauseIsKeptAndAnUnknownReasonIsAFailure() :void
    {
        $cause = new RuntimeException( '550' ) ;

        $this->assertSame( $cause , new ContactRefusedException( ApiReason::EMAIL_NOT_SENT , $cause )->getPrevious() ) ;
        $this->assertSame( [ 500 , 'other' ] , [ new ContactRefusedException( 'other' )->status , new ContactRefusedException( 'other' )->getMessage() ] ) ;
    }
}
