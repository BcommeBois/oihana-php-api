<?php

namespace tests\oihana\api\commands\tests\auth\traits;

use ReflectionMethod;
use SensitiveParameter;

use GuzzleHttp\Client;

use PHPUnit\Framework\TestCase;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

use oihana\api\commands\tests\auth\traits\ApiClientTrait;

/**
 * The tokens a live test command starts with : the ones it is given, and the ones it asks for.
 *
 * Nothing here reaches the network. What a terminal shows of an answer is held by the essays of `askSecret()`, in
 * `oihana/php-commands` ; these hold what the command does with it, and that it never writes it.
 *
 * @package tests\oihana\api\commands\tests\auth\traits
 * @author  Marc Alcaraz
 */
final class ApiClientTraitTest extends TestCase
{
    private const string MISSING  = 'No access token given' ;
    private const string REMINDER = 'A token on the command line is shown' ;
    private const string SECOND   = 'Second token' ;
    private const string URL      = 'https://api.example.com' ;

    /**
     * A command with the options of the API client, and the second token when asked.
     */
    private function command( bool $target = false ) :Command
    {
        $command = new class( 'test' ) extends Command
        {
            use ApiClientTrait ;

            public function token() :?string
            {
                return $this->resolvedToken ;
            }

            public function targetToken() :?string
            {
                return $this->resolvedTargetToken ;
            }
        } ;

        $command->configureApiClientOptions() ;

        if( $target )
        {
            $command->configureTargetTokenOption() ;
        }

        return $command ;
    }

    /**
     * Builds the client with the options given and the answers typed.
     *
     * @param array<string,string|null> $options
     *
     * @return array{0:Client|null,1:string,2:ArrayInput,3:SymfonyStyle} The client, what is written, the input and its style.
     */
    private function build( Command $command , array $options , string $answers = '' , bool $interactive = true ) :array
    {
        $stream = fopen( 'php://memory' , 'r+' ) ;

        fwrite( $stream , $answers ) ;
        rewind( $stream ) ;

        $input  = new ArrayInput( $options , $command->getDefinition() ) ;
        $output = new BufferedOutput() ;

        $input->setStream( $stream ) ;
        $input->setInteractive( $interactive ) ;

        $io     = new SymfonyStyle( $input , $output ) ;
        $client = $command->buildApiClient( $input , $io ) ;

        return [ $client , $output->fetch() , $input , $io ] ;
    }

    // ================================================================ one token

    public function testAMissingTokenIsAskedForAndNeverWritten() :void
    {
        $command = $this->command() ;

        [ $client , $written , $input ] = $this->build( $command , [ '--url' => self::URL ] , "fake-token\n" ) ;

        $this->assertInstanceOf( Client::class , $client ) ;
        $this->assertSame( 'fake-token' , $command->token() ) ;
        $this->assertSame( 'fake-token' , $input->getOption( 'token' ) ) ;

        $this->assertStringContainsString( 'token received (10 characters)' , $written ) ;
        $this->assertStringNotContainsString( 'fake-token' , $written ) ;
        $this->assertStringNotContainsString( self::REMINDER , $written ) ;
        $this->assertStringNotContainsString( self::SECOND , $written ) ;
    }

    public function testTheServerIsNamedBeforeTheQuestion() :void
    {
        [ , $written ] = $this->build( $this->command() , [ '--url' => self::URL ] , "fake-token\n" ) ;

        $this->assertMatchesRegularExpression( '~' . preg_quote( self::URL , '~' ) . '.*Access token~s' , $written ) ;
    }

    public function testWithoutAServerNothingIsAsked() :void
    {
        [ $client , $written ] = $this->build( $this->command() , [] , "fake-token\n" ) ;

        $this->assertNull( $client ) ;
        $this->assertStringContainsString( 'No API base URL resolved' , $written ) ;
        $this->assertStringNotContainsString( 'Access token' , $written ) ;
    }

    public function testNoAnswerStopsTheCommand() :void
    {
        $command = $this->command( target : true ) ;

        [ $client , $written ] = $this->build( $command , [ '--url' => self::URL ] , "\nfake-second\n" ) ;

        $this->assertNull( $client ) ;
        $this->assertNull( $command->token() ) ;
        $this->assertStringContainsString( self::MISSING , $written ) ;
        $this->assertStringNotContainsString( self::SECOND , $written ) ;
    }

    public function testWithoutInteractionNothingIsAsked() :void
    {
        [ $client , $written ] = $this->build( $this->command() , [ '--url' => self::URL ] , "fake-token\n" , interactive : false ) ;

        $this->assertNull( $client ) ;
        $this->assertStringContainsString( self::MISSING , $written ) ;
        $this->assertStringNotContainsString( 'Access token' , $written ) ;
    }

    public function testATerminalThatCannotHideStopsTheCommand() :void
    {
        $terminal = proc_open( [ 'cat' ] , [ [ 'pty' ] , [ 'pty' ] , [ 'pty' ] ] , $pipes ) ;
        $path     = (string) getenv( 'PATH' ) ;
        $command  = $this->command() ;
        $input    = new ArrayInput( [ '--url' => self::URL ] , $command->getDefinition() ) ;
        $output   = new BufferedOutput() ;

        $input->setStream( $pipes[ 0 ] ) ;

        try
        {
            putenv( 'PATH=/nonexistent' ) ; // `stty`, which hides what is typed, is not found

            $client = $command->buildApiClient( $input , new SymfonyStyle( $input , $output ) ) ;
        }
        finally
        {
            putenv( "PATH=$path" ) ;
            proc_terminate( $terminal ) ;
            array_map( 'fclose' , $pipes ) ;
            proc_close( $terminal ) ;
        }

        $written = $output->fetch() ;

        $this->assertNull( $client ) ;
        $this->assertStringContainsString( 'The terminal cannot hide what is typed' , $written ) ;
        $this->assertStringNotContainsString( 'Access token' , $written ) ;
    }

    public function testATokenGivenIsUsedWithAReminder() :void
    {
        $command = $this->command() ;

        [ $client , $written ] = $this->build( $command , [ '--url' => self::URL , '--token' => 'fake-token' ] , "fake-other\n" ) ;

        $this->assertInstanceOf( Client::class , $client ) ;
        $this->assertSame( 'fake-token' , $command->token() ) ;

        $this->assertSame( 1 , substr_count( $written , self::REMINDER ) ) ;
        $this->assertStringNotContainsString( 'fake-token' , $written ) ;
        $this->assertStringNotContainsString( 'Access token' , $written ) ;
    }

    // ================================================================ two tokens

    public function testBothTokensAreAskedForInTurn() :void
    {
        $command = $this->command( target : true ) ;

        [ , $written , $input , $io ] = $this->build( $command , [ '--url' => self::URL ] , "fake-first\nfake-second\n" ) ;

        $this->assertInstanceOf( Client::class , $command->buildTargetApiClient( $input , $io ) ) ;
        $this->assertSame( 'fake-first'  , $command->token() ) ;
        $this->assertSame( 'fake-second' , $command->targetToken() ) ;
        $this->assertStringNotContainsString( 'fake-' , $written ) ;
    }

    public function testTheSecondTokenMayBeLeftOut() :void
    {
        $command = $this->command( target : true ) ;

        [ $client , $written , $input , $io ] = $this->build( $command , [ '--url' => self::URL ] , "fake-first\n\n" ) ;

        $this->assertInstanceOf( Client::class , $client ) ;
        $this->assertNull( $command->buildTargetApiClient( $input , $io ) ) ;
        $this->assertStringContainsString( 'no second token' , $written ) ;
    }

    public function testTheSecondTokenIsAskedForWhenOnlyTheFirstIsGiven() :void
    {
        [ , $written , $input ] = $this->build( $this->command( target : true ) , [ '--url' => self::URL , '--token' => 'fake-first' ] , "fake-second\n" ) ;

        $this->assertSame( 'fake-second' , $input->getOption( 'target-token' ) ) ;
        $this->assertSame( 1 , substr_count( $written , self::REMINDER ) ) ;
    }

    public function testTwoTokensGivenHaveOneReminder() :void
    {
        $options = [ '--url' => self::URL , '--token' => 'fake-first' , '--target-token' => 'fake-second' ] ;

        [ $client , $written ] = $this->build( $this->command( target : true ) , $options ) ;

        $this->assertInstanceOf( Client::class , $client ) ;
        $this->assertSame( 1 , substr_count( $written , self::REMINDER ) ) ;
        $this->assertStringNotContainsString( self::SECOND , $written ) ;
    }

    public function testWithoutInteractionTheSecondTokenIsLeftOut() :void
    {
        $options = [ '--url' => self::URL , '--token' => 'fake-first' ] ;

        [ $client , , $input ] = $this->build( $this->command( target : true ) , $options , "fake-second\n" , interactive : false ) ;

        $this->assertInstanceOf( Client::class , $client ) ;
        $this->assertNull( $input->getOption( 'target-token' ) ) ;
    }

    // ================================================================ traces

    public function testTheTokenOfAClientIsLeftOutOfTheTraces() :void
    {
        $token = new ReflectionMethod( $this->command() , 'buildBearerClient' )->getParameters()[ 1 ] ;

        $this->assertSame( 'token' , $token->getName() ) ;
        $this->assertCount( 1 , $token->getAttributes( SensitiveParameter::class ) ) ;
    }
}
