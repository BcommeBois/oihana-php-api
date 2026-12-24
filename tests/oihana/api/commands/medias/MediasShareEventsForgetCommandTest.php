<?php

namespace tests\oihana\api\commands\medias ;

use InvalidArgumentException ;

use oihana\api\commands\medias\MediasShareEventsForgetCommand ;
use oihana\api\medias\MediaShareEvents ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaShareEventsModel ;

/**
 * The command that erases the old addresses of the journal of the shares : two lines older than 180 days, one younger.
 *
 * @package tests\oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasShareEventsForgetCommand::class )]
final class MediasShareEventsForgetCommandTest extends TestCase
{
    private const int NOW = 1_799_740_800 ; // 2027-01-12T08:00:00Z

    private MediaShareEventsModel $journal ;

    private int $clock = self::NOW ;

    protected function setUp() :void
    {
        $this->journal = new MediaShareEventsModel() ;

        $events = $this->events() ;
        $link   = (object) [ '_key' => '4100' , 'additionalType' => 'folder' ] ;
        $folder = (object) [ '_key' => '200' , 'catalogue' => 'contracts' , 'ancestors' => [] ] ;

        foreach ( [ 200 , 190 , 10 ] as $age )
        {
            $this->clock = self::NOW - $age * 86400 ;
            $events->write( 'linkOpened' , $link , $folder , ip : '203.0.113.7' ) ;
        }

        $this->clock = self::NOW ;
    }

    private function events() :MediaShareEvents
    {
        return new MediaShareEvents( $this->journal , clock : fn() :int => $this->clock ) ;
    }

    private function tester() :CommandTester
    {
        return new CommandTester( new MediasShareEventsForgetCommand( 'command:medias:shares:events:forget' , ControllerContainer::create() , [ MediasShareEventsForgetCommand::EVENTS => $this->events() ] ) ) ;
    }

    public function testTheCommandNeedsTheJournal() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasShareEventsForgetCommand( 'command:medias:shares:events:forget' , ControllerContainer::create() ) ;
    }

    public function testWithoutYesItCountsAndErasesNothing() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( '2 lines older than 180 days would lose their address' , $tester->getDisplay() ) ;
        $this->assertSame( [ '203.0.113.7' , '203.0.113.7' , '203.0.113.7' ] , array_column( array_values( $this->journal->lines ) , 'ip' ) ) ;
    }

    public function testWithYesItErasesTheOldAddressesAndKeepsTheLines() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'Addresses erased : 2 lines older than 180 days' , $tester->getDisplay() ) ;
        $this->assertSame( [ null , null , '203.0.113.7' ] , array_column( array_values( $this->journal->lines ) , 'ip' ) ) ;
    }

    public function testAJournalThatCannotBeReadEndsOnAFailure() :void
    {
        $this->journal->broken = true ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'cannot be written' , $tester->getDisplay() ) ;
    }
}
