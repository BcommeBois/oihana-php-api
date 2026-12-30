<?php

namespace tests\oihana\api\controllers\traits ;

use RuntimeException ;
use Throwable ;

use oihana\api\controllers\traits\AnswerRefusalTrait ;
use oihana\api\exceptions\InvalidFieldsException ;
use oihana\api\exceptions\RefusedException ;
use oihana\controllers\Controller ;
use oihana\exceptions\http\Error400 ;
use oihana\exceptions\http\Error403 ;
use oihana\exceptions\http\Error404 ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * What a route answers to each refusal.
 *
 * @package tests\oihana\api\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( AnswerRefusalTrait::class )]
#[CoversClass( RefusedException::class )]
final class AnswerRefusalTraitTest extends TestCase
{
    /**
     * Runs a route that throws, and returns its answer.
     *
     * @return array{int, array<string, mixed>}
     */
    private static function answerTo( Throwable $refusal ) :array
    {
        $controller = new class( ControllerContainer::create() ) extends Controller
        {
            use AnswerRefusalTrait ;

            /**
             * Runs a route that throws.
             */
            public function run( Throwable $refusal ) :mixed
            {
                $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.com/sheets' ) ;

                return $this->answer( $request , new Response() , static fn() => throw $refusal ) ;
            }
        } ;

        $response = $controller->run( $refusal ) ;

        return [ $response->getStatusCode() , json_decode( (string) $response->getBody() , true ) ] ;
    }

    /**
     * Returns the refusal of a state.
     */
    private static function refused( ?string $message = null ) :RefusedException
    {
        return new class( 'sheet_changed' , $message ) extends RefusedException {} ;
    }

    #[DataProvider( 'refusals' )]
    public function testARefusalHasItsStatus( Throwable $refusal , int $status ) :void
    {
        $this->assertSame( $status , self::answerTo( $refusal )[ 0 ] ) ;
    }

    /**
     * @return iterable<string, array{Throwable, int}>
     */
    public static function refusals() :iterable
    {
        yield 'a parameter' => [ new Error400( 'No' )                         , 400 ] ;
        yield 'a right'     => [ new Error403( 'No' )                         , 403 ] ;
        yield 'an unknown'  => [ new Error404( 'No' )                         , 404 ] ;
        yield 'a state'     => [ self::refused()                              , 409 ] ;
        yield 'a field'     => [ new InvalidFieldsException( [ 'a' => 'No' ] ) , 422 ] ;
    }

    public function testWhatIsWrongIsTold() :void
    {
        $this->assertSame( [ 'a' => 'a is required' ] , self::answerTo( new InvalidFieldsException( [ 'a' => 'a is required' ] ) )[ 1 ][ 'errors' ] ) ;
        $this->assertSame( 'sheet_changed'            , self::answerTo( self::refused() )[ 1 ][ 'reason' ] ) ;
    }

    public function testTheSentenceIsTheOneGiven() :void
    {
        $this->assertSame( 'The sheet changed' , self::refused( 'The sheet changed' )->getMessage() ) ;
        $this->assertSame( RefusedException::DEFAULT_MESSAGE , self::refused()->getMessage() ) ;
    }

    public function testAFailureIsNotARefusal() :void
    {
        $this->expectExceptionObject( new RuntimeException( 'down' ) ) ;

        self::answerTo( new RuntimeException( 'down' ) ) ;
    }
}
