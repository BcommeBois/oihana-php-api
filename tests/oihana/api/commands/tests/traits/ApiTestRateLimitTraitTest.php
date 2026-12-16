<?php

namespace tests\oihana\api\commands\tests\traits;

use PHPUnit\Framework\TestCase;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

use oihana\api\commands\tests\traits\ApiTestRateLimitTrait;

/**
 * Emptying the rate-limit counters before a live test command runs.
 *
 * 🚨 **The announcement is the only evidence the cache was wired.** The reset
 * does nothing at all when the command's definition never passed a Memcached
 * instance — which is how it once went unnoticed — so a run that never prints the
 * line is a run whose counters were never cleared. These tests hold that line to
 * the cases where something really happened.
 *
 * @package tests\oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
final class ApiTestRateLimitTraitTest extends TestCase
{
    private function host() :object
    {
        return new class
        {
            use ApiTestRateLimitTrait ;

            public ?object $memcached = null ;

            public function resetCounters( SymfonyStyle $io , bool $announce = true ) :void
            {
                $this->resetRateLimitCounters( $io , $announce ) ;
            }
        } ;
    }

    private function cache() :object
    {
        return new class
        {
            public int $flushed = 0 ;

            public function flush() :bool
            {
                ++$this->flushed ;

                return true ;
            }
        } ;
    }

    private function style( BufferedOutput $output ) :SymfonyStyle
    {
        return new SymfonyStyle( new ArrayInput( [] ) , $output ) ;
    }

    public function testTheCountersAreLeftAloneWithoutACache() :void
    {
        $output = new BufferedOutput() ;

        $this->host()->resetCounters( $this->style( $output ) ) ;

        // Nothing announced, because nothing happened — and that silence is the
        // signal a definition forgot to pass the cache.
        $this->assertSame( '' , $output->fetch() ) ;
    }

    public function testTheCountersAreEmptiedAndSaidSo() :void
    {
        $host   = $this->host() ;
        $output = new BufferedOutput() ;

        $host->memcached = $this->cache() ;

        $host->resetCounters( $this->style( $output ) ) ;

        $this->assertSame( 1 , $host->memcached->flushed ) ;
        $this->assertStringContainsString( 'rate-limit counters reset' , $output->fetch() ) ;
    }

    public function testTheCountersCanBeEmptiedWithoutSayingSo() :void
    {
        // A step that resets the counters mid-run says nothing, or the report
        // drowns in a line that means « still fine ».
        $host   = $this->host() ;
        $output = new BufferedOutput() ;

        $host->memcached = $this->cache() ;

        $host->resetCounters( $this->style( $output ) , announce : false ) ;

        $this->assertSame( 1 , $host->memcached->flushed ) ;
        $this->assertSame( '' , $output->fetch() ) ;
    }
}
