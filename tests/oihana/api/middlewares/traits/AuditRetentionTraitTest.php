<?php

namespace tests\oihana\api\middlewares\traits;

use DateTimeImmutable;
use DateTimeInterface;

use oihana\api\middlewares\AuditLog;
use oihana\api\middlewares\traits\AuditRetentionTrait;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The date a trace is removed, and the settings that keep it for ever.
 *
 * @package tests\oihana\api\middlewares\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( AuditRetentionTrait::class )]
final class AuditRetentionTraitTest extends TestCase
{
    public function testTheOptionIsTheOneOfTheMiddleware() :void
    {
        $this->assertSame( AuditLog::PURGE_AFTER , $this->surface()::PURGE_AFTER ) ;
    }

    /**
     * The date is in UTC, to the second, so many days from now ; the rest of the trace is untouched.
     */
    public function testATraceCarriesTheDateItIsRemoved() :void
    {
        $since   = time() ;
        $surface = $this->surface() ;
        $trace   = $surface->trace( [ $surface::PURGE_AFTER => 10 ] ) ;
        $date    = DateTimeImmutable::createFromFormat( DateTimeInterface::ATOM , str_replace( 'Z' , '+00:00' , $trace[ AuditLog::PURGE_AT ] ) ) ;

        $this->assertStringEndsWith( 'Z' , $trace[ AuditLog::PURGE_AT ] ) ;
        $this->assertInstanceOf( DateTimeImmutable::class , $date ) ;
        $this->assertGreaterThanOrEqual( $since + 864000 , $date->getTimestamp() ) ;
        $this->assertLessThanOrEqual( time() + 864000 , $date->getTimestamp() ) ;

        unset( $trace[ AuditLog::PURGE_AT ] ) ;

        $this->assertSame( [ 'event' => 'tested' ] , $trace ) ;
    }

    /**
     * No number of days, or one that keeps nothing : the trace is never removed at once.
     *
     * @param array<string, mixed> $init The options.
     */
    #[DataProvider( 'keptForEver' )]
    public function testATraceIsKeptForEverWithoutANumberOfDays( array $init ) :void
    {
        $this->assertSame( [ 'event' => 'tested' ] , $this->surface()->trace( $init ) ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function keptForEver() :array
    {
        return
        [
            'no option' => [ [] ] ,
            'null'      => [ [ AuditLog::PURGE_AFTER => null ] ] ,
            'zero'      => [ [ AuditLog::PURGE_AFTER => 0    ] ] ,
            'negative'  => [ [ AuditLog::PURGE_AFTER => -10  ] ] ,
            'a string'  => [ [ AuditLog::PURGE_AFTER => '10' ] ] ,
        ] ;
    }

    /**
     * A class that writes its own traces.
     */
    private function surface() :object
    {
        return new class
        {
            use AuditRetentionTrait ;

            /**
             * A trace, as it would be written.
             *
             * @param array<string, mixed> $init The options.
             *
             * @return array<string, mixed>
             */
            public function trace( array $init ) :array
            {
                return $this->initializePurgeAfter( $init )->withPurgeAt( [ 'event' => 'tested' ] ) ;
            }
        } ;
    }
}
