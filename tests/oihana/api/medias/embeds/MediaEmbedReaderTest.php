<?php

namespace tests\oihana\api\medias\embeds ;

use InvalidArgumentException ;
use Stringable ;

use GuzzleHttp\Client ;
use GuzzleHttp\Exception\ConnectException ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Middleware ;
use GuzzleHttp\Psr7\Request ;
use GuzzleHttp\Psr7\Response ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\AbstractLogger ;

use oihana\api\medias\embeds\MediaEmbed ;
use oihana\api\medias\embeds\MediaEmbedFacts ;
use oihana\api\medias\embeds\MediaEmbedReader ;
use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\embeds\Vimeo ;
use oihana\api\medias\exceptions\MediaEmbedNotFoundException ;
use oihana\enums\http\GuzzleOption ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;

final class MediaEmbedReaderTest extends TestCase
{
    /**
     * The key of a video that is not listed.
     */
    private const string KEY = '0a1b2c3d4e' ;

    /**
     * The page of the video asked, its key included.
     */
    private const string PAGE = 'https://vimeo.com/76979871/' . self::KEY ;

    /**
     * The calls made.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $calls = [] ;

    /**
     * The lines written in the log.
     *
     * @var list<string>
     */
    private array $lines = [] ;

    private static function embed() :MediaEmbed
    {
        $embed = new MediaEmbeds()->read( self::PAGE ) ;

        self::assertNotNull( $embed ) ;

        return $embed ;
    }

    private function reader( Response|ConnectException $answer ) :MediaEmbedReader
    {
        $stack = HandlerStack::create( new MockHandler( [ $answer ] ) ) ;

        $stack->push( Middleware::history( $this->calls ) ) ;

        $logger = new class( $this->lines ) extends AbstractLogger
        {
            /**
             * @param list<string> $lines
             */
            public function __construct( private array &$lines ) {}

            /**
             * @param mixed        $level
             * @param array<mixed> $context
             */
            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->lines[] = ( is_string( $level ) ? $level : '' ) . ' ' . $message ;
            }
        } ;

        return new MediaEmbedReader( new Client( [ GuzzleOption::HANDLER => $stack ] ) , $logger ) ;
    }

    public function testASiteTellsTheTitleTheAuthorAndTheLength() :void
    {
        $facts = $this->reader( new Response( HttpStatusCode::OK , [] , '{"title":"A film","author_name":"Someone","duration":62,"html":"<iframe></iframe>"}' ) )->read( self::embed() ) ;

        $this->assertEquals( new MediaEmbedFacts( 'A film' , 'Someone' , 62.0 ) , $facts ) ;
        $this->assertSame( [] , $this->lines ) ;
    }

    public function testTheOnlyAddressCalledIsTheOneOfTheSite() :void
    {
        $this->reader( new Response( HttpStatusCode::OK , [] , '{}' ) )->read( self::embed() ) ;

        $this->assertCount( 1 , $this->calls ) ;

        $request = $this->calls[ 0 ][ 'request' ] ;
        $options = $this->calls[ 0 ][ 'options' ] ;

        $this->assertInstanceOf( Request::class , $request ) ;
        $this->assertSame( HttpMethod::GET , $request->getMethod() ) ;
        $this->assertSame( Vimeo::ENDPOINT , (string) $request->getUri()->withQuery( '' ) ) ;

        parse_str( $request->getUri()->getQuery() , $query ) ;

        $this->assertSame( [ 'url' => self::PAGE , 'format' => 'json' ] , $query , 'the page is a parameter, encoded' ) ;

        $this->assertIsArray( $options ) ;
        $this->assertFalse( $options[ GuzzleOption::ALLOW_REDIRECTS ] ) ;
        $this->assertSame( MediaEmbedReader::TIMEOUT         , $options[ GuzzleOption::TIMEOUT ] ) ;
        $this->assertSame( MediaEmbedReader::CONNECT_TIMEOUT , $options[ GuzzleOption::CONNECT_TIMEOUT ] ) ;
        $this->assertTrue( $options[ GuzzleOption::VERIFY ] , 'the certificate of the site is checked' ) ;
    }

    /**
     * @return array<string, array{ int }>
     */
    public static function missing() :array
    {
        return
        [
            'mistaken'  => [ HttpStatusCode::BAD_REQUEST  ] ,
            'private'   => [ HttpStatusCode::UNAUTHORIZED ] ,
            'forbidden' => [ HttpStatusCode::FORBIDDEN    ] ,
            'not there' => [ HttpStatusCode::NOT_FOUND    ] ,
        ] ;
    }

    #[ DataProvider( 'missing' ) ]
    public function testAMediaTheSiteDoesNotHaveIsSaid( int $status ) :void
    {
        try
        {
            $this->reader( new Response( $status , [] , 'Not Found' ) )->read( self::embed() ) ;
            $this->fail( 'The media is not there.' ) ;
        }
        catch ( MediaEmbedNotFoundException $exception )
        {
            $this->assertStringContainsString( 'Vimeo has no media 76979871' , $exception->getMessage() ) ;
            $this->assertStringContainsString( (string) $status , $exception->getMessage() ) ;
            $this->assertStringNotContainsString( self::KEY , $exception->getMessage() ) ;
            $this->assertSame( [ 'notice ' . $exception->getMessage() ] , $this->lines , 'a site that keeps the server away is seen in the log' ) ;
        }
    }

    /**
     * @return array<string, array{ Response|ConnectException }>
     */
    public static function silent() :array
    {
        return
        [
            'no answer in time'     => [ new ConnectException( 'Timed out for ' . Vimeo::ENDPOINT . '?url=' . self::PAGE , new Request( HttpMethod::GET , Vimeo::ENDPOINT ) ) ] ,
            'another address'       => [ new Response( HttpStatusCode::FOUND , [ HttpHeader::LOCATION => 'https://example.org/' ] , '{"title":"Elsewhere"}' ) ] ,
            'too many calls'        => [ new Response( HttpStatusCode::TOO_MANY_REQUESTS , [] , '{"title":"Later"}' ) ] ,
            'an error of the site'  => [ new Response( HttpStatusCode::INTERNAL_SERVER_ERROR ) ] ,
            'no JSON'               => [ new Response( HttpStatusCode::OK , [] , '<html></html>' ) ] ,
            'a JSON that is a text' => [ new Response( HttpStatusCode::OK , [] , '"Invalid"' ) ] ,
            'nothing'               => [ new Response( HttpStatusCode::OK ) ] ,
            'too large'             => [ new Response( HttpStatusCode::OK , [] , '{"title":"Large","html":"' . str_repeat( 'a' , MediaEmbedReader::MAX_BYTES ) . '"}' ) ] ,
        ] ;
    }

    #[ DataProvider( 'silent' ) ]
    public function testASiteThatDoesNotAnswerTellsNothingAndIsWrittenInTheLog( Response|ConnectException $answer ) :void
    {
        $this->assertEquals( new MediaEmbedFacts() , $this->reader( $answer )->read( self::embed() ) ) ;

        $this->assertCount( 1 , $this->calls , 'no second call' ) ;
        $this->assertCount( 1 , $this->lines ) ;
        $this->assertStringStartsWith( 'warning Vimeo told nothing of the media 76979871 : ' , $this->lines[ 0 ] ) ;
        $this->assertStringNotContainsString( self::KEY , $this->lines[ 0 ] , 'the key of a video never goes in a log' ) ;
    }

    public function testATimeIsPositive() :void
    {
        foreach ( [ [ 0.0 , 1.0 ] , [ 1.0 , 0.0 ] ] as [ $timeout , $connectTimeout ] )
        {
            try
            {
                new MediaEmbedReader( timeout : $timeout , connectTimeout : $connectTimeout ) ;
                $this->fail( 'A time of zero waits for ever.' ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $this->assertStringContainsString( 'positive' , $exception->getMessage() ) ;
            }
        }
    }
}
