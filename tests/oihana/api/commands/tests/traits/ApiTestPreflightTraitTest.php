<?php

namespace tests\oihana\api\commands\tests\traits;

use PHPUnit\Framework\TestCase;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

use GuzzleHttp\Client;

use oihana\api\commands\tests\traits\ApiTestPreflightTrait;

/**
 * The door a live test command tries before it seeds anything.
 *
 * 🚨 **A dead token makes a whole run look like a regression.** Every request
 * answers `401`, so each positive assertion finds nothing and fails, and each
 * « does NOT return » assertion passes trivially — the report reads like a broken
 * surface when the only broken thing is the token. These tests hold the three
 * obstacles apart, and hold the `403` to naming the surface that refused.
 *
 * Nothing here reaches the network : the probe answers whatever status the case
 * is about.
 *
 * @package tests\oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
final class ApiTestPreflightTraitTest extends TestCase
{
    /**
     * A host whose probe answers one status, and that records what it was asked.
     */
    private function host( int $status ) :object
    {
        return new class( $status )
        {
            use ApiTestPreflightTrait ;

            /** @var string[] */
            public array $probed = [] ;

            public function __construct( private int $status ) {}

            protected function apiGetStatus( Client $client , string $path ) :int
            {
                $this->probed[] = $path ;

                return $this->status ;
            }

            /**
             * @param string[] $andAlso
             */
            public function tryTheDoor( SymfonyStyle $io , string $probePath , string $forbidden , array $andAlso = [] ) :bool
            {
                return $this->assertApiReachableAndAuthorized( $io , new Client() , $probePath , $forbidden , $andAlso ) ;
            }

        } ;
    }

    private function style( BufferedOutput $output ) :SymfonyStyle
    {
        return new SymfonyStyle( new ArrayInput( [] ) , $output ) ;
    }

    // ================================================================ the door

    public function testAnAnsweringSurfaceLetsTheRunGoOn() :void
    {
        $host   = $this->host( 200 ) ;
        $output = new BufferedOutput() ;

        $this->assertTrue( $host->tryTheDoor( $this->style( $output ) , '/customers' , 'needs customers:list' ) ) ;
        $this->assertSame( '' , $output->fetch() ) ;
    }

    public function testTheProbeAsksForOneRowOnly() :void
    {
        // 🔑 The probe must cost nothing : a run that reads a whole collection to
        // find out whether the token is alive is a run nobody launches twice.
        $host = $this->host( 200 ) ;

        $host->tryTheDoor( $this->style( new BufferedOutput() ) , '/customers' , 'needs customers:list' ) ;

        $this->assertSame( [ '/customers?limit=1' ] , $host->probed ) ;
    }

    public function testNoAnswerAtAllStopsTheRunAndNamesTheServer() :void
    {
        $host   = $this->host( 0 ) ;
        $output = new BufferedOutput() ;

        $this->assertFalse( $host->tryTheDoor( $this->style( $output ) , '/customers' , 'needs customers:list' ) ) ;

        $written = $output->fetch() ;

        $this->assertStringContainsString( 'unreachable' , $written ) ;
        $this->assertStringContainsString( '--url' , $written ) ;
    }

    public function testADeadTokenStopsTheRunAndSaysHowToRenewIt() :void
    {
        $host   = $this->host( 401 ) ;
        $output = new BufferedOutput() ;

        $this->assertFalse( $host->tryTheDoor( $this->style( $output ) , '/customers' , 'needs customers:list' ) ) ;

        $written = $output->fetch() ;

        $this->assertStringContainsString( '401' , $written ) ;
        $this->assertStringContainsString( 'fresh PKCE token' , $written ) ;
    }

    public function testACommandCanAddItsOwnWordToTheDeadTokenCase() :void
    {
        $host   = $this->host( 401 ) ;
        $output = new BufferedOutput() ;

        $host->tryTheDoor( $this->style( $output ) , '/people' , 'needs people:list' , [ 'every "does NOT return" check would pass trivially' ] ) ;

        $this->assertStringContainsString( 'pass trivially' , $output->fetch() ) ;
    }

    public function testARefusedRoleStopsTheRunAndNamesWhatRefused() :void
    {
        // 🔑 The only part of the three that is the caller's business : which
        // surface, and which permission opens it. A bare « 403 » sends the reader
        // hunting through the seeds.
        $host   = $this->host( 403 ) ;
        $output = new BufferedOutput() ;

        $this->assertFalse( $host->tryTheDoor( $this->style( $output ) , '/me/favorites' , 'the token role cannot read /me/favorites (needs me.favorites:list).' ) ) ;

        $written = $output->fetch() ;

        $this->assertStringContainsString( '403' , $written ) ;
        $this->assertStringContainsString( 'me.favorites:list' , $written ) ;
    }

    public function testTheExtraWordIsForTheTokenCaseOnly() :void
    {
        $host   = $this->host( 403 ) ;
        $output = new BufferedOutput() ;

        $host->tryTheDoor( $this->style( $output ) , '/people' , 'needs people:list' , [ 'a word about tokens' ] ) ;

        $this->assertStringNotContainsString( 'a word about tokens' , $output->fetch() ) ;
    }

    public function testAnotherRefusalIsNotMistakenForOneOfTheThree() :void
    {
        // A 500, a 404 or a 429 are not the preflight's business : they belong to
        // the assertions that follow, which can say something useful about them.
        foreach( [ 404 , 429 , 500 ] as $status )
        {
            $output = new BufferedOutput() ;

            $this->assertTrue
            (
                $this->host( $status )->tryTheDoor( $this->style( $output ) , '/customers' , 'needs customers:list' ) ,
                "a $status should not be read as a closed door"
            ) ;

            $this->assertSame( '' , $output->fetch() ) ;
        }
    }
}
