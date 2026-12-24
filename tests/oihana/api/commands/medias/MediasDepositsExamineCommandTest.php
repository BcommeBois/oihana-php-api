<?php

namespace tests\oihana\api\commands\medias ;

use InvalidArgumentException ;
use RuntimeException ;

use oihana\api\commands\medias\MediasDepositsExamineCommand ;
use oihana\api\medias\MediaDepositExaminer ;
use oihana\api\medias\MediaDepositNotifier ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaDepositsFixtureTrait ;
use tests\oihana\api\medias\MediaShareLinkMailsTrait ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasDepositsExamineCommand} : what it examines, and when it alerts.
 *
 * @package tests\oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasDepositsExamineCommand::class )]
final class MediasDepositsExamineCommandTest extends TestCase
{
    use MediaDepositsFixtureTrait ,
        MediaShareLinkMailsTrait ;

    protected function setUp() :void
    {
        $this->openRoom() ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->files ) ;
    }

    /**
     * Runs the command : its end, and what it says on one line.
     *
     * @return array{int, string}
     */
    private function examine() :array
    {
        $tester = new CommandTester( new MediasDepositsExamineCommand
        (
            'command:medias:deposits:examine' ,
            ControllerContainer::create
            ([
                MediaDepositExaminer::class => $this->examiner() ,
                MediaDepositNotifier::class => $this->depositNotifier( $this->room() , $this->links , $this->shares ) ,
            ]) ,
            [
                MediasDepositsExamineCommand::EXAMINER => MediaDepositExaminer::class ,
                MediasDepositsExamineCommand::NOTIFIER => MediaDepositNotifier::class ,
            ]
        )) ;

        return [ $tester->execute( [] ) , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    public function testTheFilesThatWaitAreExamined() :void
    {
        $this->send() ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 0 , $code ) ;
        $this->assertStringContainsString( 'admitted : 1' , $said ) ;
        $this->assertStringContainsString( '1 files examined' , $said ) ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 0 , $code ) ;
        $this->assertStringContainsString( 'No file to examine' , $said ) ;
    }

    public function testAnExaminerStoppedAlertsAfterHalfAnHour() :void
    {
        $this->scanner->works = false ;

        $this->send() ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 0 , $code , 'a short stop alerts nobody' ) ;
        $this->assertStringContainsString( 'the files wait' , $said ) ;

        $this->now = '2027-01-12T08:31:00Z' ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 1 , $code ) ;
        $this->assertStringContainsString( 'more than 30 minutes' , $said ) ;
    }

    public function testAnExaminationThatBreaksIsSaid() :void
    {
        $this->scanner->error = new RuntimeException( 'Something broke.' ) ;

        $this->send() ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 1 , $code ) ;
        $this->assertStringContainsString( 'Something broke.' , $said ) ;
        $this->assertStringContainsString( '1 examinations failed' , $said ) ;
    }

    public function testWhoMadeTheLinkIsToldAfterTheExaminations() :void
    {
        $this->ends[ 'user' ]->documents[ '73005' ][ 'email' ] = 'lea@example.org' ;

        $this->send() ;

        $this->assertStringNotContainsString( 'mails sent' , $this->examine()[ 1 ] , 'other files may come' ) ;

        $this->now = '2027-01-12T08:11:00Z' ;

        [ $code , $said ] = $this->examine() ;

        $this->assertSame( 0 , $code ) ;
        $this->assertStringContainsString( 'mails sent : 1' , $said ) ;
        $this->assertCount( 1 , $this->sent ) ;
    }

    public function testTheCommandNeedsItsExaminer() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasDepositsExamineCommand( 'command:medias:deposits:examine' , ControllerContainer::create() , [] ) ;
    }
}
