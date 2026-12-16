<?php

namespace tests\oihana\api\controllers\auth;

use ReflectionClass;
use ReflectionException;
use RuntimeException;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Log\AbstractLogger;

use oihana\api\controllers\auth\UsersInviteController;
use oihana\models\interfaces\DocumentsModel;

/**
 * Pins the contract of the lazy expiry writeback.
 *
 * `markExpired()` used to answer nothing and let its exception travel. Two
 * surfaces call it, and they do not want the same thing from a failed write :
 *
 * - `GET /users/{id}/invitation` only reads a status, and used to answer `500`
 *   when the housekeeping write failed — the administrator could no longer read
 *   anything at all, over a row that was merely late ;
 * - `POST /users/{id}/invitation` creates the next invitation right after, so an
 *   expiry that did not land leaves the old one `pending` beside the new one.
 *
 * Hence the boolean : it never throws, and the caller decides. The last test
 * reads the source of the resend, because that decision cannot be seen from the
 * outside without a live Zitadel.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( UsersInviteController::class )]
#[AllowMockObjectsWithoutExpectations]
final class UsersInviteControllerTest extends TestCase
{
    /**
     * A write that lands answers true.
     *
     * @throws ReflectionException
     */
    public function testAnExpiryThatLandsAnswersTrue() :void
    {
        $this->assertTrue( $this->markExpired( $this->model() ) ) ;
    }

    /**
     * A write that throws answers false instead of travelling.
     *
     * @throws ReflectionException
     */
    public function testAFailedExpiryAnswersFalseAndIsLogged() :void
    {
        $logger = $this->logger() ;

        $this->assertFalse( $this->markExpired( $this->model( fails: true ) , $logger ) ) ;

        $this->assertCount( 1 , $logger->lines , 'A failed expiry must leave a warning behind.' ) ;
        $this->assertStringContainsString( 'warning' , $logger->lines[ 0 ] ) ;
        $this->assertStringContainsString( 'expired' , $logger->lines[ 0 ] ) ;
    }

    /**
     * No model, nothing written, and still no exception.
     *
     * @throws ReflectionException
     */
    public function testAMissingModelAnswersFalse() :void
    {
        $this->assertFalse( $this->markExpired( null ) ) ;
    }

    /**
     * The resend reads the answer : it is a precondition, not housekeeping.
     */
    public function testTheResendRefusesWhenTheExpiryDidNotLand() :void
    {
        $source = (string) file_get_contents
        (
            ( new ReflectionClass( UsersInviteController::class ) )->getFileName() ?: ''
        ) ;

        $this->assertStringContainsString
        (
            'if( !$this->markExpired(' ,
            $source ,
            'The resend ignores the answer of markExpired() : a failed expiry would leave two invitations pending.' ,
        ) ;
    }

    /**
     * 🚨 Whether an invitation has run out, and nothing covered it here.
     *
     * The same nine lines live in three places — this controller, the validation trait and
     * the password-reset surface — and only the two others were pinned. The comparison is
     * the whole method : a row without an end time has **not** run out, which is what lets
     * an invitation created without a deadline stay usable.
     *
     * @throws ReflectionException
     */
    public function testAnInvitationIsExpiredOnlyOnceItsEndTimeHasPassed() :void
    {
        $this->assertTrue
        (
            $this->isExpired( gmdate( 'Y-m-d\\TH:i:s\\Z' , time() - 3600 ) ) ,
            'An end time one hour in the past has run out.'
        ) ;

        $this->assertFalse
        (
            $this->isExpired( gmdate( 'Y-m-d\\TH:i:s\\Z' , time() + 3600 ) ) ,
            'An end time one hour ahead has not.'
        ) ;
    }

    /**
     * An invitation without a deadline never runs out.
     *
     * @throws ReflectionException
     */
    public function testAnInvitationWithoutAnEndTimeIsNotExpired() :void
    {
        $this->assertFalse( $this->isExpired( null ) ) ;
        $this->assertFalse( $this->isExpired( ''   ) ) ;
    }

    /**
     * A date the parser cannot read is not treated as run out : refusing a usable
     * invitation over a malformed stamp would lock the person out for nothing.
     *
     * @throws ReflectionException
     */
    public function testAnUnreadableEndTimeIsNotTreatedAsExpired() :void
    {
        $this->assertFalse( $this->isExpired( 'not a date' ) ) ;
    }

    /**
     * Calls the expiry test on a controller built without its constructor.
     *
     * @throws ReflectionException
     */
    private function isExpired( ?string $endTime ) :bool
    {
        $class      = new ReflectionClass( UsersInviteController::class ) ;
        $controller = $class->newInstanceWithoutConstructor() ;

        return (bool) $class->getMethod( 'isExpired' )->invoke( $controller , (object) [ 'endTime' => $endTime ] ) ;
    }

    /**
     * Calls the writeback on a controller built without its constructor.
     *
     * @throws ReflectionException
     */
    private function markExpired( ?DocumentsModel $model , ?AbstractLogger $logger = null ) :bool
    {
        $class      = new ReflectionClass( UsersInviteController::class ) ;
        $controller = $class->newInstanceWithoutConstructor() ;

        $class->getProperty( 'model'  )->setValue( $controller , $model  ) ;
        $class->getProperty( 'logger' )->setValue( $controller , $logger ) ;

        $method = $class->getMethod( 'markExpired' ) ;

        return (bool) $method->invoke( $controller , 'fictional-key' ) ;
    }

    /**
     * A model that writes, or that refuses to.
     */
    private function model( bool $fails = false ) :DocumentsModel
    {
        $model = $this->createMock( DocumentsModel::class ) ;

        $update = $model->method( 'update' ) ;

        if ( $fails )
        {
            $update->willThrowException( new RuntimeException( 'write refused' ) ) ;
        }
        else
        {
            $update->willReturn( (object) [ '_key' => 'fictional-key' ] ) ;
        }

        return $model ;
    }

    /**
     * A logger that only remembers what it was told.
     */
    private function logger() :AbstractLogger
    {
        return new class extends AbstractLogger
        {
            /** @var array<int,string> */
            public array $lines = [] ;

            /**
             * @param mixed               $level
             * @param string|\Stringable  $message
             * @param array<string,mixed> $context
             */
            public function log( $level , string|\Stringable $message , array $context = [] ) :void
            {
                $this->lines[] = $level . ' ' . $message ;
            }
        } ;
    }
}
