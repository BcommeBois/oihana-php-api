<?php

namespace tests\oihana\api\controllers\auth\traits;

use RuntimeException;
use Stringable;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Log\AbstractLogger;

use oihana\api\controllers\auth\traits\AddressedTokenTrait;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\enums\HashAlgorithm;
use oihana\models\interfaces\DocumentsModel;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\Invitation;

/**
 * The three gestures of a token's life, read on the arguments they actually send.
 *
 * 🚨 **This test exists because the controller tests could not see them.** Those mock the
 * model and hand back a fixed row whatever the query, so three things were invisible from
 * there, and three mutations proved it : the hash could become SHA-512, the read could stop
 * limiting itself to one row, and the expiry could write its status into the wrong property —
 * and the 357 tests of the folder stayed green on all three.
 *
 * So this one captures what is handed to `list()` and to `update()`, and reads it.
 *
 * @package tests\oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( AddressedTokenTrait::class )]
final class AddressedTokenTraitTest extends TestCase
{
    /**
     * 🚨 The code is never stored : the row is found by the **SHA-256** hash of it. A surface
     * hashing another way would simply never find a token, and nothing would fail — the
     * caller would be told their link is invalid.
     */
    public function testTheRowIsFoundByTheSha256HashOfTheClearCode() :void
    {
        $model   = $this->capturingModel([ (object) [ '_key' => 'r1' ] ]) ;
        $harness = $this->harness() ;

        $harness->find( $model->model , Invitation::TOKEN , 'the-clear-code' ) ;

        $this->assertContains
        (
            hash( HashAlgorithm::SHA256 , 'the-clear-code' ) ,
            array_values( $model->lastInit[ AQL::BINDS ] ?? [] ) ,
            'The query must carry the SHA-256 hash of the code, never the code itself.'
        ) ;

        $this->assertNotContains
        (
            'the-clear-code' ,
            array_values( $model->lastInit[ AQL::BINDS ] ?? [] ) ,
            'The clear code must never travel to the database.'
        ) ;
    }

    /**
     * One token answers one code : the read is limited to a single row.
     */
    public function testTheReadIsLimitedToOneRow() :void
    {
        $model   = $this->capturingModel([ (object) [ '_key' => 'r1' ] ]) ;
        $harness = $this->harness() ;

        $harness->find( $model->model , Invitation::TOKEN , 'the-clear-code' ) ;

        $this->assertSame( 1 , $model->lastInit[ AQL::LIMIT ] ?? null ) ;
    }

    public function testWithoutAModelOrWithoutACodeNothingIsRead() :void
    {
        $model   = $this->capturingModel([ (object) [ '_key' => 'r1' ] ]) ;
        $harness = $this->harness() ;

        $this->assertNull( $harness->find( null , Invitation::TOKEN , 'the-clear-code' ) ) ;
        $this->assertNull( $harness->find( $model->model , Invitation::TOKEN , '' ) ) ;
        $this->assertSame( 0 , $model->reads , 'An empty code must not reach the database.' ) ;
    }

    /**
     * 🚨 What the expiry actually writes : the status in `actionStatus`, and a stamp in
     * `modified`. Nothing else, and nowhere else.
     */
    public function testTheExpiryWritesTheStatusAndTheStamp() :void
    {
        $model   = $this->capturingModel() ;
        $harness = $this->harness() ;

        $this->assertTrue( $harness->expire( $model->model , 'r1' , Invitation::ACTION_STATUS_EXPIRED ) ) ;

        $this->assertSame( 'r1' , $model->lastInit[ Arango::VALUE ] ?? null ) ;

        $doc = $model->lastInit[ Arango::DOC ] ?? [] ;

        $this->assertSame
        (
            Invitation::ACTION_STATUS_EXPIRED ,
            $doc[ Schema::ACTION_STATUS ] ?? null ,
            'The status must be written in actionStatus.'
        ) ;

        $this->assertMatchesRegularExpression
        (
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/' ,
            (string) ( $doc[ Schema::MODIFIED ] ?? '' ) ,
            'The stamp must be a Zulu ISO-8601 instant.'
        ) ;

        $this->assertSame
        (
            [ Schema::ACTION_STATUS , Schema::MODIFIED ] ,
            array_keys( $doc ) ,
            'The expiry touches those two properties and no other.'
        ) ;
    }

    public function testAnExpiryWithoutAKeyOrWithoutAModelWritesNothing() :void
    {
        $model   = $this->capturingModel() ;
        $harness = $this->harness() ;

        $this->assertFalse( $harness->expire( $model->model , null , Invitation::ACTION_STATUS_EXPIRED ) ) ;
        $this->assertFalse( $harness->expire( null , 'r1' , Invitation::ACTION_STATUS_EXPIRED ) ) ;
        $this->assertSame( 0 , $model->writes ) ;
    }

    /**
     * A refused write is logged and answered `false` : it is housekeeping done while
     * answering a read, and must never turn that read into a `500`. The journal names the
     * schema of the token, so the line says which rows are concerned.
     */
    public function testARefusedWriteIsLoggedAndAnsweredFalse() :void
    {
        $harness = $this->harness() ;

        $this->assertFalse( $harness->expire( $this->refusingModel() , 'r1' , Invitation::ACTION_STATUS_EXPIRED ) ) ;

        $this->assertCount( 1 , $harness->journal->lines ) ;
        $this->assertStringContainsString( 'warning' , $harness->journal->lines[ 0 ] ) ;
        $this->assertStringContainsString( 'Invitation' , $harness->journal->lines[ 0 ] ) ;
        $this->assertStringContainsString( 'r1' , $harness->journal->lines[ 0 ] ) ;
        $this->assertStringContainsString( 'expired' , $harness->journal->lines[ 0 ] ) ;
    }

    public function testADeadlineIsReadRelativeToNow() :void
    {
        $harness = $this->harness() ;

        $this->assertTrue ( $harness->expired( (object) [ 'endTime' => gmdate( 'Y-m-d\TH:i:s\Z' , time() - 60 ) ] ) ) ;
        $this->assertFalse( $harness->expired( (object) [ 'endTime' => gmdate( 'Y-m-d\TH:i:s\Z' , time() + 60 ) ] ) ) ;
        $this->assertFalse( $harness->expired( (object) [ 'endTime' => null ] ) ) ;
        $this->assertFalse( $harness->expired( (object) [ 'endTime' => 'not a date' ] ) ) ;
    }

    /**
     * A deadline that is neither a scalar nor a stringable object cannot be read : the token
     * has not run out, rather than refusing a good link over a malformed row.
     */
    public function testADeadlineThatIsNotAStringIsNotRunOut() :void
    {
        $harness = $this->harness() ;

        $this->assertFalse( $harness->expired( (object) [ Schema::END_TIME => [ '2020-01-01T00:00:00Z' ] ] ) ) ;
    }

    // ----------------------------------------------------------------- helpers

    /**
     * A surface that does nothing but expose the three gestures.
     */
    private function harness() :object
    {
        return new class
        {
            use AddressedTokenTrait ;

            public object $journal ;

            public function __construct()
            {
                $this->journal = new class extends AbstractLogger
                {
                    /** @var array<int,string> */
                    public array $lines = [] ;

                    /**
                     * @param mixed               $level
                     * @param string|Stringable   $message
                     * @param array<string,mixed> $context
                     */
                    public function log( $level , string|Stringable $message , array $context = [] ) :void
                    {
                        $this->lines[] = $level . ' ' . $message ;
                    }
                } ;

                $this->setLogger( $this->journal ) ;
            }

            public function find( ?DocumentsModel $model , string $property , string $code ) :?object
            {
                return $this->findByTokenHash( $model , $property , $code ) ;
            }

            public function expired( object $document ) :bool
            {
                return $this->isExpired( $document ) ;
            }

            public function expire( ?DocumentsModel $model , ?string $key , string $status ) :bool
            {
                return $this->markTokenExpired( $model , $key , $status , Invitation::class ) ;
            }
        } ;
    }

    /**
     * A model that remembers what it was asked, and answers those rows.
     *
     * @param array<int,object> $rows
     */
    private function capturingModel( array $rows = [] ) :object
    {
        $spy = new class
        {
            /** @var array<string,mixed> */
            public array $lastInit = [] ;
            public int $reads  = 0 ;
            public int $writes = 0 ;
            public ?DocumentsModel $model = null ;
        } ;

        $model = $this->createStub( DocumentsModel::class ) ;

        $model->method( 'list' )->willReturnCallback
        (
            function( array $init = [] ) use ( $spy , $rows ) :array
            {
                $spy->lastInit = $init ;
                $spy->reads++ ;

                return $rows ;
            }
        ) ;

        $model->method( 'update' )->willReturnCallback
        (
            function( array $init = [] ) use ( $spy ) :object
            {
                $spy->lastInit = $init ;
                $spy->writes++ ;

                return (object) [ '_key' => 'r1' ] ;
            }
        ) ;

        $spy->model = $model ;

        return $spy ;
    }

    /**
     * A model that refuses to write.
     */
    private function refusingModel() :DocumentsModel
    {
        $model = $this->createStub( DocumentsModel::class ) ;
        $model->method( 'update' )->willThrowException( new RuntimeException( 'write refused' ) ) ;

        return $model ;
    }
}
